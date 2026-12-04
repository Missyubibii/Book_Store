<?php

declare(strict_types=1);

namespace App\Services\Procurement;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierUser;
use App\Models\User;
use App\Support\Formatters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ Thu mua (Purchase Orders), Nhập kho (Goods Receipts) và khởi tạo Lô tồn kho FIFO.
 *
 * Quy tắc bất biến:
 * - Đơn đặt mua bắt buộc nhập về Kho trung tâm (`BranchType::CentralWarehouse`).
 * - Xác nhận từ nhà cung cấp (`supplier_confirmed`) KHÔNG làm tăng tồn kho thực tế.
 * - Chỉ thao tác lập Phiếu nhập kho (`receiveGoods`) mới sinh Lô tồn kho FIFO (`inventory_lots`),
 *   ghi sổ biến động (`inventory_movements`), đồng bộ tồn kho hiển thị `book_editions.stock_quantity`
 *   và bảo đảm lũy đẳng theo `idempotency_key`.
 * - Chỉ được hủy đơn đặt mua khi chưa nhận bất kỳ cuốn sách nào (`received_quantity === 0`).
 */
class ProcurementService
{
    /**
     * Phân trang danh sách đơn đặt mua hàng cho khu vực quản trị.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, PurchaseOrder>
     */
    public function paginatePurchaseOrders(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $supplierId = isset($filters['supplier_id']) && $filters['supplier_id'] !== ''
            ? (int) $filters['supplier_id']
            : null;

        $query = PurchaseOrder::query()
            ->with(['supplier:id,code,name', 'warehouseBranch:id,code,name', 'createdBy:id,name'])
            ->withCount(['items', 'goodsReceipts']);

        if ($search !== '') {
            $query->where(static function ($sub) use ($search): void {
                $sub->where('po_code', 'like', "%{$search}%")
                    ->orWhereHas('supplier', static function ($supplierQuery) use ($search): void {
                        $supplierQuery->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%");
                    });
            });
        }

        if ($status !== '' && in_array($status, PurchaseOrderStatus::values(), true)) {
            $query->where('status', $status);
        }

        if ($supplierId !== null && $supplierId > 0) {
            $query->where('supplier_id', $supplierId);
        }

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Tạo mới Đơn đặt mua hàng về Kho trung tâm.
     *
     * @param  array<string, mixed>  $data
     */
    public function createPurchaseOrder(User $actor, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $data): PurchaseOrder {
            $supplier = Supplier::query()->find((int) ($data['supplier_id'] ?? 0));
            if ($supplier === null || $supplier->status !== SupplierStatus::Active) {
                throw new DomainInvariantException(
                    'Nhà cung cấp không tồn tại hoặc đang tạm ngừng hợp tác.',
                    'po_invalid_supplier',
                    422,
                );
            }

            $warehouseBranch = $this->resolveCentralWarehouse(
                isset($data['warehouse_branch_id']) && $data['warehouse_branch_id'] !== ''
                    ? (int) $data['warehouse_branch_id']
                    : null,
            );

            $rawItems = $data['items'] ?? [];
            if (! is_array($rawItems) || $rawItems === []) {
                throw new DomainInvariantException(
                    'Đơn đặt mua hàng phải có ít nhất một sản phẩm sách in.',
                    'po_empty_items',
                    422,
                );
            }

            $submitImmediately = (bool) ($data['submit_immediately'] ?? false)
                || (($data['status'] ?? null) === PurchaseOrderStatus::Submitted->value);

            $status = $submitImmediately ? PurchaseOrderStatus::Submitted : PurchaseOrderStatus::Draft;
            $now = now();

            $preparedItems = [];
            $subtotalVnd = 0;

            foreach ($rawItems as $rawItem) {
                $editionId = (int) ($rawItem['book_edition_id'] ?? 0);
                $orderedQuantity = (int) ($rawItem['ordered_quantity'] ?? 0);
                $unitCostVnd = (int) ($rawItem['unit_cost_vnd'] ?? -1);

                if ($editionId <= 0 || $orderedQuantity <= 0 || $unitCostVnd < 0) {
                    throw new DomainInvariantException(
                        'Mỗi dòng đặt mua phải chọn phiên bản sách hợp lệ, số lượng lớn hơn 0 và đơn giá nhập nguyên VNĐ không âm.',
                        'po_invalid_item',
                        422,
                    );
                }

                $edition = BookEdition::query()->with('book:id,title')->find($editionId);
                if ($edition === null) {
                    throw new DomainInvariantException(
                        sprintf('Không tìm thấy phiên bản sách #%d.', $editionId),
                        'po_edition_not_found',
                        404,
                    );
                }

                if ($edition->format !== BookFormat::Printed) {
                    throw new DomainInvariantException(
                        'Đơn đặt mua kho vật lý chỉ áp dụng cho phiên bản sách in.',
                        'po_printed_only',
                        422,
                    );
                }

                $lineTotalVnd = $orderedQuantity * $unitCostVnd;
                $subtotalVnd += $lineTotalVnd;

                $preparedItems[] = [
                    'book_edition_id' => $edition->id,
                    'book_title_snapshot' => (string) ($edition->book?->title ?? 'Sách không rõ tiêu đề'),
                    'edition_label_snapshot' => (string) $edition->edition_label,
                    'sku_snapshot' => $edition->sku,
                    'ordered_quantity' => $orderedQuantity,
                    'received_quantity' => 0,
                    'unit_cost_vnd' => $unitCostVnd,
                    'line_total_vnd' => $lineTotalVnd,
                ];
            }

            $po = PurchaseOrder::query()->create([
                'po_code' => $this->generateCode('PO'),
                'supplier_id' => $supplier->id,
                'warehouse_branch_id' => $warehouseBranch->id,
                'status' => $status,
                'currency' => 'VND',
                'subtotal_vnd' => $subtotalVnd,
                'total_amount_vnd' => $subtotalVnd,
                'expected_delivery_date' => ! empty($data['expected_delivery_date'])
                    ? (string) $data['expected_delivery_date']
                    : null,
                'created_by' => $actor->id,
                'submitted_by' => $submitImmediately ? $actor->id : null,
                'submitted_at' => $submitImmediately ? $now : null,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? trim((string) $data['notes'])
                    : null,
            ]);

            foreach ($preparedItems as $itemData) {
                $po->items()->create($itemData);
            }

            $this->recordAudit(
                actor: $actor,
                actionName: 'purchase_order_created',
                subject: $po,
                branchId: (int) $warehouseBranch->id,
                oldValues: null,
                newValues: [
                    'po_code' => $po->po_code,
                    'supplier_id' => $supplier->id,
                    'warehouse_branch_id' => $warehouseBranch->id,
                    'status' => $po->status->value,
                    'total_amount_vnd' => (int) $po->total_amount_vnd,
                    'items_count' => count($preparedItems),
                ],
                reason: sprintf('Lập đơn đặt mua %s gửi nhà cung cấp %s.', $po->po_code, $supplier->code),
            );

            return $po->load(['supplier', 'warehouseBranch', 'items']);
        });
    }

    /**
     * Gửi đơn đặt mua từ trạng thái Bản nháp (`draft`) sang Đã gửi nhà cung cấp (`submitted`).
     */
    public function submitPurchaseOrder(User $actor, PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po): PurchaseOrder {
            $freshPo = PurchaseOrder::query()->findOrFail($po->id);

            if ($freshPo->status !== PurchaseOrderStatus::Draft) {
                throw new DomainInvariantException(
                    'Chỉ có thể gửi đơn đặt mua đang ở trạng thái Bản nháp.',
                    'po_invalid_submit_status',
                    422,
                );
            }

            $oldStatus = $freshPo->status->value;
            $freshPo->status = PurchaseOrderStatus::Submitted;
            $freshPo->submitted_by = $actor->id;
            $freshPo->submitted_at = now();
            $freshPo->save();

            $this->recordAudit(
                actor: $actor,
                actionName: 'purchase_order_created',
                subject: $freshPo,
                branchId: (int) $freshPo->warehouse_branch_id,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $freshPo->status->value],
                reason: sprintf('Gửi đơn đặt mua %s cho nhà cung cấp.', $freshPo->po_code),
            );

            return $freshPo->fresh(['supplier', 'warehouseBranch', 'items']);
        });
    }

    /**
     * Nhà cung cấp xác nhận đơn đặt mua (`submitted` -> `supplier_confirmed`).
     *
     * Quy tắc bất biến:
     * - Chỉ tài khoản đại diện đang hoạt động thuộc đúng `$po->supplier_id` mới được xác nhận.
     * - Thao tác xác nhận tuyệt đối KHÔNG tăng tồn kho vật lý tại Kho trung tâm.
     */
    public function confirmBySupplier(User $supplierUser, PurchaseOrder $po, ?string $note = null): PurchaseOrder
    {
        return DB::transaction(function () use ($supplierUser, $po, $note): PurchaseOrder {
            $freshPo = PurchaseOrder::query()->with('supplier')->findOrFail($po->id);

            $isAuthorizedSupplierUser = SupplierUser::query()
                ->where('user_id', $supplierUser->id)
                ->where('supplier_id', $freshPo->supplier_id)
                ->where('is_active', true)
                ->exists();

            if (! $isAuthorizedSupplierUser) {
                throw new DomainInvariantException(
                    'Bạn không có quyền xác nhận đơn đặt mua thuộc nhà cung cấp khác.',
                    'po_supplier_isolation_violation',
                    403,
                );
            }

            if ($freshPo->supplier === null || $freshPo->supplier->status !== SupplierStatus::Active) {
                throw new DomainInvariantException(
                    'Nhà cung cấp của đơn đặt mua này đã ngừng hoạt động nên không thể xác nhận đơn.',
                    'po_inactive_supplier',
                    422,
                );
            }

            if ($freshPo->status !== PurchaseOrderStatus::Submitted) {
                throw new DomainInvariantException(
                    'Chỉ có thể xác nhận đơn đặt mua đang ở trạng thái Đã gửi nhà cung cấp.',
                    'po_invalid_confirm_status',
                    422,
                );
            }

            $oldStatus = $freshPo->status->value;
            $freshPo->status = PurchaseOrderStatus::SupplierConfirmed;
            $freshPo->supplier_confirmed_by = $supplierUser->id;
            $freshPo->supplier_confirmed_at = now();
            $freshPo->supplier_note = $note !== null && trim($note) !== '' ? trim($note) : null;
            $freshPo->save();

            $this->recordAudit(
                actor: $supplierUser,
                actionName: 'purchase_order_confirmed',
                subject: $freshPo,
                branchId: (int) $freshPo->warehouse_branch_id,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'status' => $freshPo->status->value,
                    'supplier_note' => $freshPo->supplier_note,
                ],
                reason: sprintf('Nhà cung cấp xác nhận đơn đặt mua %s.', $freshPo->po_code),
            );

            $confirmedPo = $freshPo->fresh(['supplier', 'warehouseBranch', 'items']);
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyPurchaseOrderConfirmedBySupplier($confirmedPo);

            return $confirmedPo;
        });
    }

    /**
     * Lập Phiếu nhập kho từ đơn đặt mua đã được nhà cung cấp xác nhận, sinh Lô tồn kho FIFO
     * và đồng bộ tồn kho hiển thị.
     *
     * Hỗ trợ lũy đẳng theo `idempotencyKey`: nếu cùng khóa đã từng tạo phiếu nhập kho,
     * trả về nguyên bản `GoodsReceipt` đó mà không tạo trùng lô tồn kho.
     *
     * @param  array<int|string, mixed>  $receivedItems  Dạng `[po_item_id => qty]` hoặc `[['purchase_order_item_id' => id, 'quantity' => qty], ...]`
     */
    public function receiveGoods(
        User $actor,
        PurchaseOrder $po,
        array $receivedItems,
        ?string $idempotencyKey = null,
        ?string $notes = null,
    ): GoodsReceipt {
        $normalizedKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : null;

        if ($normalizedKey !== null) {
            $existingReceipt = GoodsReceipt::query()
                ->where('idempotency_key', $normalizedKey)
                ->with(['purchaseOrder', 'inventoryLots'])
                ->first();

            if ($existingReceipt !== null) {
                return $existingReceipt;
            }
        }

        return DB::transaction(function () use ($actor, $po, $receivedItems, $normalizedKey, $notes): GoodsReceipt {
            if ($normalizedKey !== null) {
                $existingReceipt = GoodsReceipt::query()
                    ->where('idempotency_key', $normalizedKey)
                    ->with(['purchaseOrder', 'inventoryLots'])
                    ->first();

                if ($existingReceipt !== null) {
                    return $existingReceipt;
                }
            }

            $freshPo = PurchaseOrder::query()
                ->with(['items', 'warehouseBranch', 'supplier'])
                ->findOrFail($po->id);

            if (! in_array($freshPo->status, [
                PurchaseOrderStatus::SupplierConfirmed,
                PurchaseOrderStatus::PartiallyReceived,
            ], true)) {
                throw new DomainInvariantException(
                    'Chỉ có thể nhập kho cho đơn đặt mua đã được nhà cung cấp xác nhận hoặc đang nhận một phần.',
                    'po_invalid_receive_status',
                    422,
                );
            }

            $normalizedMap = $this->normalizeReceivedQuantities($receivedItems);
            if ($normalizedMap === []) {
                throw new DomainInvariantException(
                    'Vui lòng nhập số lượng thực nhận lớn hơn 0 cho ít nhất một dòng sản phẩm.',
                    'po_receive_empty_quantity',
                    422,
                );
            }

            $itemsById = $freshPo->items->keyBy('id');
            $now = now();

            $receipt = GoodsReceipt::query()->create([
                'receipt_code' => $this->generateCode('GR'),
                'purchase_order_id' => $freshPo->id,
                'supplier_id' => $freshPo->supplier_id,
                'warehouse_branch_id' => $freshPo->warehouse_branch_id,
                'received_by' => $actor->id,
                'received_at' => $now,
                'total_quantity_received' => 0,
                'total_cost_vnd' => 0,
                'idempotency_key' => $normalizedKey,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
            ]);

            $totalQuantityReceived = 0;
            $totalCostVnd = 0;
            $createdLotIds = [];

            foreach ($normalizedMap as $poItemId => $receiveQty) {
                /** @var PurchaseOrderItem|null $poItem */
                $poItem = $itemsById->get($poItemId);
                if ($poItem === null) {
                    throw new DomainInvariantException(
                        sprintf('Dòng sản phẩm #%d không thuộc đơn đặt mua %s.', $poItemId, $freshPo->po_code),
                        'po_item_mismatch',
                        422,
                    );
                }

                $remaining = $poItem->remainingQuantity();
                if ($receiveQty > $remaining) {
                    throw new DomainInvariantException(
                        sprintf(
                            'Số lượng nhập (%d) cho "%s" vượt quá số lượng còn lại cần nhận (%d).',
                            $receiveQty,
                            $poItem->book_title_snapshot,
                            $remaining,
                        ),
                        'po_receive_exceeds_ordered',
                        422,
                    );
                }

                $poItem->received_quantity = (int) $poItem->received_quantity + $receiveQty;
                $poItem->save();

                $editionId = (int) $poItem->book_edition_id;
                $stockBefore = (int) BookEdition::query()
                    ->where('id', $editionId)
                    ->value('stock_quantity');

                if (
                    $stockBefore > 0
                    && InventoryLot::query()->where('book_edition_id', $editionId)->doesntExist()
                ) {
                    InventoryLot::query()->create([
                        'lot_code' => $this->generateLotCode(),
                        'book_edition_id' => $editionId,
                        'branch_id' => null,
                        'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
                        'supplier_id' => null,
                        'purchase_order_id' => null,
                        'goods_receipt_id' => null,
                        'unit_cost_vnd' => null,
                        'original_quantity' => $stockBefore,
                        'remaining_quantity' => $stockBefore,
                        'reserved_quantity' => 0,
                        'acquired_at' => $now->copy()->subSecond(),
                        'notes' => sprintf('Tự động kết chuyển tồn đầu kỳ trước khi nhập kho PO %s / Phiếu %s', $freshPo->po_code, $receipt->receipt_code),
                    ]);
                }

                $lot = InventoryLot::query()->create([
                    'lot_code' => $this->generateLotCode(),
                    'book_edition_id' => $editionId,
                    'branch_id' => $freshPo->warehouse_branch_id,
                    'origin_type' => InventoryLotOrigin::Procurement,
                    'supplier_id' => $freshPo->supplier_id,
                    'purchase_order_id' => $freshPo->id,
                    'goods_receipt_id' => $receipt->id,
                    'unit_cost_vnd' => (int) $poItem->unit_cost_vnd,
                    'original_quantity' => $receiveQty,
                    'remaining_quantity' => $receiveQty,
                    'reserved_quantity' => 0,
                    'acquired_at' => $now,
                    'notes' => sprintf('Nhập từ PO %s / Phiếu %s', $freshPo->po_code, $receipt->receipt_code),
                ]);

                $stockAfter = $this->syncEditionStockProjection($editionId);

                InventoryMovement::query()->forceCreate([
                    'book_edition_id' => $editionId,
                    'order_id' => null,
                    'branch_id' => $freshPo->warehouse_branch_id,
                    'inventory_lot_id' => $lot->id,
                    'reference_type' => 'goods_receipt',
                    'reference_id' => $receipt->id,
                    'actor_id' => $actor->id,
                    'movement_type' => InventoryMovementType::ManualReceipt,
                    'quantity_delta' => $receiveQty,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => sprintf('Nhập kho theo phiếu %s (PO %s)', $receipt->receipt_code, $freshPo->po_code),
                    'occurred_at' => $now,
                ]);

                $totalQuantityReceived += $receiveQty;
                $totalCostVnd += $receiveQty * (int) $poItem->unit_cost_vnd;
                $createdLotIds[] = $lot->id;
            }

            $receipt->total_quantity_received = $totalQuantityReceived;
            $receipt->total_cost_vnd = $totalCostVnd;
            $receipt->save();

            $freshPo->load('items');
            $allReceived = $freshPo->items->every(
                static fn (PurchaseOrderItem $item): bool => $item->remainingQuantity() === 0
            );

            $oldPoStatus = $freshPo->status->value;
            $freshPo->status = $allReceived
                ? PurchaseOrderStatus::Received
                : PurchaseOrderStatus::PartiallyReceived;
            if ($allReceived) {
                $freshPo->received_at = $now;
            }
            $freshPo->save();

            $this->recordAudit(
                actor: $actor,
                actionName: 'goods_received',
                subject: $receipt,
                branchId: (int) $freshPo->warehouse_branch_id,
                oldValues: ['po_status' => $oldPoStatus],
                newValues: [
                    'receipt_code' => $receipt->receipt_code,
                    'po_code' => $freshPo->po_code,
                    'po_status' => $freshPo->status->value,
                    'total_quantity_received' => $totalQuantityReceived,
                    'total_cost_vnd' => $totalCostVnd,
                    'created_lot_ids' => $createdLotIds,
                ],
                reason: sprintf('Nhập kho %d cuốn theo phiếu %s (PO %s).', $totalQuantityReceived, $receipt->receipt_code, $freshPo->po_code),
            );

            return $receipt->load(['purchaseOrder', 'inventoryLots']);
        });
    }

    /**
     * Hủy Đơn đặt mua hàng (CHỈ cho phép khi chưa nhận bất kỳ sản phẩm nào).
     */
    public function cancelPurchaseOrder(User $actor, PurchaseOrder $po, ?string $reason = null): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $reason): PurchaseOrder {
            $freshPo = PurchaseOrder::query()->with('items')->findOrFail($po->id);

            if (in_array($freshPo->status, [PurchaseOrderStatus::Received, PurchaseOrderStatus::Cancelled], true)) {
                throw new DomainInvariantException(
                    'Không thể hủy đơn đặt mua đã hoàn tất nhập kho hoặc đã bị hủy trước đó.',
                    'po_cannot_cancel_terminal',
                    422,
                );
            }

            $totalReceived = (int) $freshPo->items->sum('received_quantity');
            if ($totalReceived > 0) {
                throw new DomainInvariantException(
                    'Không thể hủy đơn đặt mua đã phát sinh nhập kho một phần. Vui lòng giữ nguyên lịch sử nhập kho.',
                    'po_cannot_cancel_with_receipts',
                    422,
                );
            }

            $oldStatus = $freshPo->status->value;
            $freshPo->status = PurchaseOrderStatus::Cancelled;
            $freshPo->cancelled_by = $actor->id;
            $freshPo->cancelled_at = now();
            $freshPo->cancel_reason = $reason !== null && trim($reason) !== '' ? trim($reason) : 'Hủy theo yêu cầu quản trị.';
            $freshPo->save();

            $this->recordAudit(
                actor: $actor,
                actionName: 'purchase_order_created',
                subject: $freshPo,
                branchId: (int) $freshPo->warehouse_branch_id,
                oldValues: ['status' => $oldStatus],
                newValues: [
                    'status' => $freshPo->status->value,
                    'cancel_reason' => $freshPo->cancel_reason,
                ],
                reason: sprintf('Hủy đơn đặt mua %s: %s', $freshPo->po_code, (string) $freshPo->cancel_reason),
            );

            return $freshPo->fresh(['supplier', 'warehouseBranch', 'items']);
        });
    }

    /**
     * So sánh và xếp hạng các Nhà cung cấp đang hoạt động có báo giá hợp lệ cho một phiên bản sách in.
     *
     * Thứ tự xếp hạng tất định:
     * 1. `quoted_unit_cost_vnd ASC` (giá nhập báo giá thấp nhất)
     * 2. Đủ số lượng khai báo đáp ứng `requestedQty` (`declared_available_qty >= requestedQty`)
     * 3. `lead_time_days ASC` (thời gian giao hàng ngắn nhất, chưa khai báo xếp sau cùng)
     * 4. `supplier_id ASC`
     *
     * Lưu ý nghiệp vụ:
     * - Lợi nhuận gộp và biên lợi nhuận gộp trong bảng so sánh chỉ là ƯỚC TÍNH dựa trên giá bán lẻ hiện tại
     *   trừ đi báo giá nhập, không phải lợi nhuận thực tế đã chốt.
     * - Nếu nhà cung cấp đang chọn trên PO nằm ngoài lát cắt `offset..limit`, vẫn trả rõ tại `selected_supplier_offer`.
     *
     * @return array<string, mixed>
     */
    public function compareSuppliersForEdition(
        int $editionId,
        int $requestedQty = 1,
        ?int $selectedSupplierId = null,
        int $offset = 0,
        int $limit = 3,
    ): array {
        $normalizedQty = max(1, $requestedQty);
        $normalizedOffset = max(0, $offset);
        $normalizedLimit = max(1, min(20, $limit));

        $edition = BookEdition::query()
            ->with('book:id,title')
            ->find($editionId);

        if ($edition === null) {
            throw new DomainInvariantException(
                'Không tìm thấy phiên bản sách cần so sánh nhà cung cấp.',
                'po_edition_not_found',
                404,
            );
        }

        $retailPriceVnd = (int) $edition->price_vnd;

        $offers = SupplierOffer::query()
            ->with('supplier:id,code,name,status,contact_name,contact_phone')
            ->where('book_edition_id', $edition->id)
            ->where('is_active', true)
            ->where('quoted_unit_cost_vnd', '>', 0)
            ->whereHas('supplier', static fn ($query) => $query->where('status', SupplierStatus::Active->value))
            ->get();

        $sorted = $offers->sort(static function (SupplierOffer $a, SupplierOffer $b) use ($normalizedQty): int {
            $costCompare = ((int) $a->quoted_unit_cost_vnd) <=> ((int) $b->quoted_unit_cost_vnd);
            if ($costCompare !== 0) {
                return $costCompare;
            }

            $aSufficient = ((int) $a->declared_available_qty) >= $normalizedQty ? 0 : 1;
            $bSufficient = ((int) $b->declared_available_qty) >= $normalizedQty ? 0 : 1;
            if ($aSufficient !== $bSufficient) {
                return $aSufficient <=> $bSufficient;
            }

            $aLead = $a->lead_time_days === null ? PHP_INT_MAX : (int) $a->lead_time_days;
            $bLead = $b->lead_time_days === null ? PHP_INT_MAX : (int) $b->lead_time_days;
            if ($aLead !== $bLead) {
                return $aLead <=> $bLead;
            }

            return ((int) $a->supplier_id) <=> ((int) $b->supplier_id);
        })->values();

        $lowestUnitCostVnd = $sorted->first() !== null
            ? (int) $sorted->first()->quoted_unit_cost_vnd
            : null;

        $rankedItems = [];
        $selectedSupplierOffer = null;

        foreach ($sorted as $index => $offer) {
            $unitCostVnd = (int) $offer->quoted_unit_cost_vnd;
            $declaredQty = (int) $offer->declared_available_qty;
            $isCapacityDeclared = $declaredQty > 0;
            $isSufficientSupply = $isCapacityDeclared && $declaredQty >= $normalizedQty;
            $isLowestPrice = $lowestUnitCostVnd !== null && $unitCostVnd === $lowestUnitCostVnd;

            $estimatedGrossProfitVnd = $retailPriceVnd - $unitCostVnd;
            $estimatedGrossMarginPercent = $retailPriceVnd > 0
                ? round(($estimatedGrossProfitVnd / $retailPriceVnd) * 100, 1)
                : null;

            $supplyWarning = null;
            if (! $isCapacityDeclared) {
                $supplyWarning = 'Chưa khai báo số lượng cung ứng (không đảm bảo khả năng đáp ứng).';
            } elseif (! $isSufficientSupply) {
                $supplyWarning = sprintf(
                    'Số lượng khai báo (%s cuốn) thấp hơn nhu cầu đặt (%s cuốn).',
                    number_format($declaredQty, 0, ',', '.'),
                    number_format($normalizedQty, 0, ',', '.'),
                );
            }

            $badges = [];
            if ($isLowestPrice) {
                $badges[] = 'Giá thấp nhất';
            }
            if ($isSufficientSupply) {
                $badges[] = 'Đủ số lượng cung ứng';
            }

            $isSelectedSupplier = $selectedSupplierId !== null
                && $selectedSupplierId > 0
                && (int) $offer->supplier_id === $selectedSupplierId;

            $item = [
                'rank' => $index + 1,
                'offer_id' => (int) $offer->id,
                'supplier_id' => (int) $offer->supplier_id,
                'supplier_code' => (string) ($offer->supplier?->code ?? ''),
                'supplier_name' => (string) ($offer->supplier?->name ?? 'Nhà cung cấp'),
                'unit_cost_vnd' => $unitCostVnd,
                'formatted_unit_cost' => Formatters::formatVnd($unitCostVnd),
                'declared_stock_quantity' => $isCapacityDeclared ? $declaredQty : null,
                'declared_stock_label' => $isCapacityDeclared
                    ? number_format($declaredQty, 0, ',', '.').' cuốn'
                    : 'Chưa khai báo',
                'is_capacity_declared' => $isCapacityDeclared,
                'is_sufficient_supply' => $isSufficientSupply,
                'supply_warning' => $supplyWarning,
                'lead_time_days' => $offer->lead_time_days !== null ? (int) $offer->lead_time_days : null,
                'lead_time_label' => $offer->lead_time_days !== null
                    ? sprintf('%d ngày', (int) $offer->lead_time_days)
                    : 'Chưa khai báo',
                'is_lowest_price' => $isLowestPrice,
                'badges' => $badges,
                'estimated_gross_profit_vnd' => $estimatedGrossProfitVnd,
                'formatted_estimated_gross_profit' => Formatters::formatVnd($estimatedGrossProfitVnd),
                'estimated_gross_margin_percent' => $estimatedGrossMarginPercent,
                'estimated_margin_label' => $estimatedGrossMarginPercent !== null
                    ? sprintf(
                        'Ước tính: %s (%s%%)',
                        Formatters::formatVnd($estimatedGrossProfitVnd),
                        number_format($estimatedGrossMarginPercent, 1, ',', '.'),
                    )
                    : 'Ước tính: Chưa có giá bán lẻ',
                'is_selected_supplier' => $isSelectedSupplier,
                'last_quoted_at' => $offer->last_quoted_at !== null
                    ? Formatters::formatDateTime($offer->last_quoted_at)
                    : null,
                'notes' => $offer->notes,
            ];

            $rankedItems[] = $item;

            if ($isSelectedSupplier) {
                $selectedSupplierOffer = $item;
            }
        }

        $totalCount = count($rankedItems);
        $slice = array_values(array_slice($rankedItems, $normalizedOffset, $normalizedLimit));
        $visibleEnd = $normalizedOffset + count($slice);

        return [
            'edition' => [
                'id' => (int) $edition->id,
                'book_title' => (string) ($edition->book?->title ?? 'Sách'),
                'edition_label' => (string) $edition->edition_label,
                'sku' => $edition->sku,
                'current_retail_price_vnd' => $retailPriceVnd,
                'formatted_retail_price' => Formatters::formatVnd($retailPriceVnd),
            ],
            'requested_qty' => $normalizedQty,
            'selected_supplier_id' => $selectedSupplierId,
            'offset' => $normalizedOffset,
            'limit' => $normalizedLimit,
            'total_count' => $totalCount,
            'visible_end' => $visibleEnd,
            'has_more' => $visibleEnd < $totalCount,
            'items' => $slice,
            'selected_supplier_offer' => $selectedSupplierOffer,
        ];
    }

    /**
     * Phân tích cấu trúc giá vốn, biên lợi nhuận và tính giá bán lẻ đề xuất cho một phiên bản sách.
     *
     * Bất biến nghiệp vụ:
     * - Chỉ tính toán phân tích ở đúng cấp độ `BookEdition`; TUYỆT ĐỐI không tự động thay đổi `book_editions.price_vnd`.
     * - Công thức giá bán đề xuất sử dụng BIÊN LỢI NHUẬN GỘP (gross margin), không nhầm với markup:
     *   `Giá bán đề xuất = ceil(Giá vốn tham chiếu / (1 - Biên lợi nhuận gộp mục tiêu))` với `0 <= targetMargin < 95`.
     * - Giá vốn bình quân gia quyền chỉ tính trên các lô tồn còn lại đã biết giá vốn (`unit_cost_vnd !== null`),
     *   đồng thời báo cáo rõ số cuốn tồn chưa xác định giá vốn.
     *
     * @return array<string, mixed>
     */
    public function analyzeEditionPricing(
        BookEdition $edition,
        string $costBasis = 'weighted_avg',
        float $targetMarginPercent = 30.0,
    ): array {
        if ($targetMarginPercent < 0.0 || $targetMarginPercent >= 95.0) {
            throw new DomainInvariantException(
                'Biên lợi nhuận gộp mục tiêu phải nằm trong khoảng từ 0% đến dưới 95%.',
                'pricing_invalid_target_margin',
                422,
            );
        }

        $allowedBases = ['weighted_avg', 'latest_lot', 'highest_lot', 'next_fifo', 'best_quote'];
        $resolvedBasis = in_array($costBasis, $allowedBases, true) ? $costBasis : 'weighted_avg';

        $latestKnownLot = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->whereNotNull('unit_cost_vnd')
            ->orderByDesc('acquired_at')
            ->orderByDesc('id')
            ->first(['id', 'unit_cost_vnd', 'acquired_at']);

        $latestAcquisitionCostVnd = $latestKnownLot !== null
            ? (int) $latestKnownLot->unit_cost_vnd
            : null;

        $remainingLots = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('acquired_at')
            ->orderBy('id')
            ->get(['id', 'unit_cost_vnd', 'remaining_quantity', 'acquired_at']);

        $knownRemainingUnits = 0;
        $knownRemainingValueVnd = 0;
        $unknownCostRemainingUnits = 0;
        $highestKnownLotCostVnd = null;

        foreach ($remainingLots as $lot) {
            $qty = (int) $lot->remaining_quantity;
            if ($lot->unit_cost_vnd === null) {
                $unknownCostRemainingUnits += $qty;
                continue;
            }

            $cost = (int) $lot->unit_cost_vnd;
            $knownRemainingUnits += $qty;
            $knownRemainingValueVnd += ($qty * $cost);
            if ($highestKnownLotCostVnd === null || $cost > $highestKnownLotCostVnd) {
                $highestKnownLotCostVnd = $cost;
            }
        }

        $weightedAvgKnownCostVnd = $knownRemainingUnits > 0
            ? (int) round($knownRemainingValueVnd / $knownRemainingUnits)
            : null;

        $firstRemainingLot = $remainingLots->first();
        $nextFifoLotCostVnd = ($firstRemainingLot !== null && $firstRemainingLot->unit_cost_vnd !== null)
            ? (int) $firstRemainingLot->unit_cost_vnd
            : null;

        $bestOffer = SupplierOffer::query()
            ->with('supplier:id,code,name')
            ->where('book_edition_id', $edition->id)
            ->where('is_active', true)
            ->where('quoted_unit_cost_vnd', '>', 0)
            ->whereHas('supplier', static fn ($query) => $query->where('status', SupplierStatus::Active->value))
            ->orderBy('quoted_unit_cost_vnd')
            ->orderBy('supplier_id')
            ->first();

        $bestSupplierQuoteVnd = $bestOffer !== null
            ? (int) $bestOffer->quoted_unit_cost_vnd
            : null;

        $costBases = [
            'weighted_avg' => [
                'key' => 'weighted_avg',
                'label' => 'Giá vốn bình quân gia quyền (tồn còn lại)',
                'cost_vnd' => $weightedAvgKnownCostVnd,
                'formatted_cost' => $weightedAvgKnownCostVnd !== null ? Formatters::formatVnd($weightedAvgKnownCostVnd) : 'Chưa có dữ liệu',
            ],
            'latest_lot' => [
                'key' => 'latest_lot',
                'label' => 'Giá nhập thực tế gần nhất',
                'cost_vnd' => $latestAcquisitionCostVnd,
                'formatted_cost' => $latestAcquisitionCostVnd !== null ? Formatters::formatVnd($latestAcquisitionCostVnd) : 'Chưa có dữ liệu',
            ],
            'highest_lot' => [
                'key' => 'highest_lot',
                'label' => 'Giá vốn lô còn tồn cao nhất',
                'cost_vnd' => $highestKnownLotCostVnd,
                'formatted_cost' => $highestKnownLotCostVnd !== null ? Formatters::formatVnd($highestKnownLotCostVnd) : 'Chưa có dữ liệu',
            ],
            'next_fifo' => [
                'key' => 'next_fifo',
                'label' => 'Giá vốn lô xuất FIFO kế tiếp',
                'cost_vnd' => $nextFifoLotCostVnd,
                'formatted_cost' => $nextFifoLotCostVnd !== null ? Formatters::formatVnd($nextFifoLotCostVnd) : 'Chưa xác định',
            ],
            'best_quote' => [
                'key' => 'best_quote',
                'label' => 'Báo giá nhà cung cấp tốt nhất hiện tại',
                'cost_vnd' => $bestSupplierQuoteVnd,
                'formatted_cost' => $bestSupplierQuoteVnd !== null ? Formatters::formatVnd($bestSupplierQuoteVnd) : 'Chưa có báo giá',
            ],
        ];

        $referenceCostVnd = $costBases[$resolvedBasis]['cost_vnd'];
        $currentRetailPriceVnd = (int) $edition->price_vnd;
        $marginDecimal = $targetMarginPercent / 100.0;

        $suggestedRetailPriceVnd = null;
        if ($referenceCostVnd !== null) {
            $suggestedRetailPriceVnd = $referenceCostVnd > 0
                ? (int) ceil($referenceCostVnd / (1.0 - $marginDecimal))
                : 0;
        }

        $currentGrossProfitVnd = $referenceCostVnd !== null
            ? ($currentRetailPriceVnd - $referenceCostVnd)
            : null;

        $currentGrossMarginPercent = ($referenceCostVnd !== null && $currentRetailPriceVnd > 0)
            ? round(($currentGrossProfitVnd / $currentRetailPriceVnd) * 100, 1)
            : null;

        $isBelowCost = $referenceCostVnd !== null && $currentRetailPriceVnd < $referenceCostVnd;
        $isBelowTargetMargin = $referenceCostVnd !== null
            && $suggestedRetailPriceVnd !== null
            && $currentRetailPriceVnd < $suggestedRetailPriceVnd;

        $warnings = [];
        if ($isBelowCost) {
            $warnings[] = 'Cảnh báo: Giá bán lẻ hiện tại thấp hơn giá vốn tham chiếu (đang bán dưới giá vốn theo cơ sở đã chọn).';
        } elseif ($isBelowTargetMargin) {
            $warnings[] = sprintf(
                'Giá bán lẻ hiện tại (%s) thấp hơn mức đề xuất (%s) để đạt biên lợi nhuận gộp mục tiêu %s%%.',
                Formatters::formatVnd($currentRetailPriceVnd),
                Formatters::formatVnd((int) $suggestedRetailPriceVnd),
                rtrim(rtrim(number_format($targetMarginPercent, 1, '.', ''), '0'), '.'),
            );
        }

        if ($unknownCostRemainingUnits > 0) {
            $warnings[] = sprintf(
                'Còn %s cuốn tồn kho chưa xác định giá vốn (tồn đầu kỳ chưa đối soát); giá vốn bình quân gia quyền chỉ tính trên %s cuốn đã biết giá vốn.',
                number_format($unknownCostRemainingUnits, 0, ',', '.'),
                number_format($knownRemainingUnits, 0, ',', '.'),
            );
        }

        return [
            'edition_id' => (int) $edition->id,
            'cost_basis' => $resolvedBasis,
            'target_margin_percent' => $targetMarginPercent,
            'current_retail_price_vnd' => $currentRetailPriceVnd,
            'latest_acquisition_cost_vnd' => $latestAcquisitionCostVnd,
            'best_supplier_quote_vnd' => $bestSupplierQuoteVnd,
            'best_supplier_quote_supplier_name' => $bestOffer?->supplier?->name,
            'weighted_avg_known_cost_vnd' => $weightedAvgKnownCostVnd,
            'highest_known_lot_cost_vnd' => $highestKnownLotCostVnd,
            'next_fifo_lot_cost_vnd' => $nextFifoLotCostVnd,
            'known_cost_remaining_units' => $knownRemainingUnits,
            'unknown_cost_remaining_units' => $unknownCostRemainingUnits,
            'total_remaining_units' => $knownRemainingUnits + $unknownCostRemainingUnits,
            'reference_cost_vnd' => $referenceCostVnd,
            'suggested_retail_price_vnd' => $suggestedRetailPriceVnd,
            'current_gross_profit_vnd' => $currentGrossProfitVnd,
            'current_gross_margin_percent' => $currentGrossMarginPercent,
            'is_below_cost' => $isBelowCost,
            'is_below_target_margin' => $isBelowTargetMargin,
            'warnings' => $warnings,
            'cost_bases' => $costBases,
            'formula_note' => 'Giá bán đề xuất = ceil(Giá vốn tham chiếu / (1 - Biên lợi nhuận gộp mục tiêu)). Biên lợi nhuận gộp tính trên giá bán, khác với tỷ lệ cộng thêm (markup) trên giá vốn.',
        ];
    }

    /**
     * Xác thực và trả về Kho trung tâm hợp lệ (`BranchType::CentralWarehouse` đang hoạt động).
     */
    private function resolveCentralWarehouse(?int $warehouseBranchId): Branch
    {
        if ($warehouseBranchId !== null) {
            $branch = Branch::query()->find($warehouseBranchId);
            if (
                $branch === null
                || $branch->type !== BranchType::CentralWarehouse
                || $branch->status !== BranchStatus::Active
            ) {
                throw new DomainInvariantException(
                    'Đơn đặt mua hàng chỉ được phép nhập trực tiếp về Kho trung tâm đang hoạt động.',
                    'po_must_target_central_warehouse',
                    422,
                );
            }

            return $branch;
        }

        $centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->where('status', BranchStatus::Active->value)
            ->first();

        if ($centralWarehouse === null) {
            throw new DomainInvariantException(
                'Hệ thống chưa có Kho trung tâm đang hoạt động để lập đơn đặt mua.',
                'po_central_warehouse_missing',
                422,
            );
        }

        return $centralWarehouse;
    }

    /**
     * Chuẩn hóa dữ liệu số lượng nhập kho thành bản đồ `[purchase_order_item_id => quantity]`.
     *
     * @param  array<int|string, mixed>  $receivedItems
     * @return array<int, int>
     */
    private function normalizeReceivedQuantities(array $receivedItems): array
    {
        $map = [];

        foreach ($receivedItems as $key => $value) {
            if (is_array($value)) {
                $itemId = (int) ($value['purchase_order_item_id'] ?? $value['item_id'] ?? $key);
                $qty = (int) ($value['quantity'] ?? 0);
            } else {
                $itemId = (int) $key;
                $qty = (int) $value;
            }

            if ($itemId > 0 && $qty > 0) {
                $map[$itemId] = ($map[$itemId] ?? 0) + $qty;
            }
        }

        return $map;
    }

    /**
     * Đồng bộ `book_editions.stock_quantity` từ tổng số lượng khả dụng của các lô `inventory_lots`.
     */
    private function syncEditionStockProjection(int $editionId): int
    {
        $warehouseServiceClass = 'App\\Services\\Inventory\\WarehouseInventoryService';
        if (class_exists($warehouseServiceClass)) {
            $service = app($warehouseServiceClass);
            if (method_exists($service, 'syncEditionProjection')) {
                return (int) $service->syncEditionProjection($editionId);
            }
        }

        $totalAvailable = (int) InventoryLot::query()
            ->where('book_edition_id', $editionId)
            ->where('remaining_quantity', '>', 0)
            ->get(['remaining_quantity', 'reserved_quantity'])
            ->sum(static fn (InventoryLot $lot): int => $lot->availableQuantity());

        BookEdition::query()
            ->where('id', $editionId)
            ->update(['stock_quantity' => $totalAvailable]);

        return $totalAvailable;
    }

    private function generateCode(string $prefix): string
    {
        $datePart = now()->format('Ymd');
        $modelClass = $prefix === 'GR' ? GoodsReceipt::class : PurchaseOrder::class;
        $column = $prefix === 'GR' ? 'receipt_code' : 'po_code';

        do {
            $code = sprintf('%s-%s-%s', $prefix, $datePart, strtoupper(Str::random(4)));
        } while ($modelClass::query()->where($column, $code)->exists());

        return $code;
    }

    private function generateLotCode(): string
    {
        $datePart = now()->format('Ymd');

        do {
            $code = sprintf('LOT-%s-%s', $datePart, strtoupper(Str::random(6)));
        } while (InventoryLot::query()->where('lot_code', $code)->exists());

        return $code;
    }

    /**
     * Ghi nhận nhật ký kiểm toán tập trung trong cùng giao dịch cơ sở dữ liệu.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAudit(
        User $actor,
        string $actionName,
        \Illuminate\Database\Eloquent\Model $subject,
        ?int $branchId,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
    ): void {
        $action = AuditAction::tryFrom($actionName) ?? AuditAction::InventoryAdjusted;

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'branch_id' => $branchId,
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->getKey(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
