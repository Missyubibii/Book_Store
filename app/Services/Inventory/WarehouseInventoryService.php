<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\StockTransferStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItemLotAllocation;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferLotAllocation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Động cơ tồn kho theo địa điểm (Kho trung tâm & Chi nhánh), kế toán giá vốn theo lô FIFO
 * và điều chuyển nội bộ qua Kho trung tâm (Module 08).
 *
 * Quy tắc bất biến:
 * - Thứ tự xuất kho FIFO tất định theo `(acquired_at ASC, id ASC)`.
 * - `book_editions.stock_quantity` được đồng bộ làm bản chiếu tổng hợp từ `SUM(MAX(0, remaining_quantity - reserved_quantity))` của `inventory_lots`.
 * - Tồn đầu kỳ chưa phân bổ (`branch_id = null`) KHÔNG bao giờ được tính là tồn sẵn tại chi nhánh nhận tại quầy.
 * - Tuyệt đối cấm điều chuyển trực tiếp giữa 2 chi nhánh bán lẻ; mọi điều chuyển 1 chặng bắt buộc phải có Kho trung tâm là kho xuất hoặc kho nhận.
 * - Điều chuyển nội bộ luôn bảo toàn `source_lot_id`, `acquired_at`, `unit_cost_vnd`, `supplier_id` và không bao giờ tạo doanh thu thương mại.
 * - Không bao giờ hủy âm thầm phiếu điều chuyển đã rời kho (`in_transit`).
 */
class WarehouseInventoryService
{
    /**
     * Tạo mới một lô tồn kho FIFO và đồng bộ bản chiếu `book_editions.stock_quantity`.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainInvariantException
     */
    public function createLot(array $data): InventoryLot
    {
        $editionId = (int) ($data['book_edition_id'] ?? 0);
        $originalQty = (int) ($data['original_quantity'] ?? 0);
        $remainingQty = array_key_exists('remaining_quantity', $data)
            ? (int) $data['remaining_quantity']
            : $originalQty;

        if ($editionId <= 0 || $originalQty <= 0 || $remainingQty < 0 || $remainingQty > $originalQty) {
            throw new DomainInvariantException(
                'Thông tin số lượng lô tồn kho FIFO không hợp lệ.',
                'inventory.invalid_lot_quantity',
                422,
            );
        }

        return DB::transaction(function () use ($data, $editionId, $originalQty, $remainingQty): InventoryLot {
            /** @var BookEdition|null $edition */
            $edition = BookEdition::query()->find($editionId);
            if ($edition === null || ! $edition->isPrinted()) {
                throw new DomainInvariantException(
                    'Chỉ có thể tạo lô tồn kho FIFO cho phiên bản sách in hợp lệ.',
                    'inventory.ebook_not_supported',
                    422,
                );
            }

            $origin = $data['origin_type'] ?? InventoryLotOrigin::Procurement;
            if (is_string($origin)) {
                $origin = InventoryLotOrigin::tryFrom($origin) ?? InventoryLotOrigin::Procurement;
            }

            $acquiredAt = $data['acquired_at'] ?? now();
            if (is_string($acquiredAt)) {
                $acquiredAt = Carbon::parse($acquiredAt);
            }

            $lot = InventoryLot::query()->create([
                'lot_code' => isset($data['lot_code']) && trim((string) $data['lot_code']) !== ''
                    ? trim((string) $data['lot_code'])
                    : $this->generateUniqueLotCode(),
                'book_edition_id' => $editionId,
                'branch_id' => isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null,
                'origin_type' => $origin,
                'supplier_id' => isset($data['supplier_id']) && $data['supplier_id'] !== '' ? (int) $data['supplier_id'] : null,
                'purchase_order_id' => isset($data['purchase_order_id']) && $data['purchase_order_id'] !== '' ? (int) $data['purchase_order_id'] : null,
                'goods_receipt_id' => isset($data['goods_receipt_id']) && $data['goods_receipt_id'] !== '' ? (int) $data['goods_receipt_id'] : null,
                'source_lot_id' => isset($data['source_lot_id']) && $data['source_lot_id'] !== '' ? (int) $data['source_lot_id'] : null,
                'unit_cost_vnd' => array_key_exists('unit_cost_vnd', $data) && $data['unit_cost_vnd'] !== null
                    ? (int) $data['unit_cost_vnd']
                    : null,
                'original_quantity' => $originalQty,
                'remaining_quantity' => $remainingQty,
                'reserved_quantity' => (int) ($data['reserved_quantity'] ?? 0),
                'acquired_at' => $acquiredAt,
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== ''
                    ? Str::limit(trim((string) $data['notes']), 500, '')
                    : null,
            ]);

            $this->syncEditionProjection($editionId);

            return $lot;
        });
    }

    /**
     * Tính lại chính xác `SUM(MAX(0, remaining_quantity - reserved_quantity))` từ `inventory_lots`
     * và cập nhật bản chiếu `book_editions.stock_quantity`.
     */
    public function syncEditionProjection(int $editionId): int
    {
        if (! Schema::hasTable('inventory_lots')) {
            return (int) (BookEdition::query()->where('id', $editionId)->value('stock_quantity') ?? 0);
        }

        return DB::transaction(function () use ($editionId): int {
            $edition = BookEdition::query()->with('book:id,title')->find($editionId);
            $previousQty = (int) ($edition?->stock_quantity ?? 0);

            $projected = (int) (InventoryLot::query()
                ->where('book_edition_id', $editionId)
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_total')
                ->value('available_total') ?? 0);

            BookEdition::query()
                ->where('id', $editionId)
                ->update(['stock_quantity' => $projected]);

            if ($edition !== null && $projected < $previousQty) {
                app(\App\Services\Notifications\AdminNotificationService::class)->notifyStockThresholdTransition(
                    edition: $edition,
                    previousAvailable: $previousQty,
                    currentAvailable: $projected,
                );
            }

            return $projected;
        });
    }

    /**
     * Lấy số lượng khả dụng của một phiên bản sách in (toàn mạng lưới hoặc tại một kho/chi nhánh cụ thể).
     *
     * Lưu ý: Tồn đầu kỳ chưa phân bổ (`branch_id = null`) KHÔNG bao giờ được tính khi lọc theo `$branchId`.
     */
    public function getEditionAvailability(int $editionId, ?int $branchId = null): int
    {
        if (Schema::hasTable('inventory_lots')) {
            $hasLots = InventoryLot::query()
                ->where('book_edition_id', $editionId)
                ->exists();

            if ($hasLots) {
                $query = InventoryLot::query()
                    ->where('book_edition_id', $editionId)
                    ->where('remaining_quantity', '>', 0);

                if ($branchId !== null) {
                    $query->where('branch_id', $branchId);
                }

                return (int) ($query
                    ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_total')
                    ->value('available_total') ?? 0);
            }
        }

        if ($branchId !== null) {
            return 0;
        }

        return (int) (BookEdition::query()->where('id', $editionId)->value('stock_quantity') ?? 0);
    }

    /**
     * Trả về bản đồ tồn kho khả dụng theo từng địa điểm đang hoạt động, kèm `unallocated` và `in_transit`.
     *
     * @return array<int|string, int>
     */
    public function getBranchAvailabilityMap(int $editionId): array
    {
        $map = [];

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get(['id']);

        foreach ($activeBranches as $branch) {
            $map[(int) $branch->id] = 0;
        }

        $unallocated = 0;
        $inTransit = 0;

        if (Schema::hasTable('inventory_lots')) {
            $rows = InventoryLot::query()
                ->where('book_edition_id', $editionId)
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('branch_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                ->groupBy('branch_id')
                ->get();

            foreach ($rows as $row) {
                $qty = (int) ($row->available_qty ?? 0);
                if ($row->branch_id === null) {
                    $unallocated += $qty;
                } else {
                    $bid = (int) $row->branch_id;
                    $map[$bid] = ($map[$bid] ?? 0) + $qty;
                }
            }
        }

        if (Schema::hasTable('stock_transfers') && Schema::hasTable('stock_transfer_lot_allocations')) {
            $inTransit = (int) (StockTransferLotAllocation::query()
                ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lot_allocations.stock_transfer_id')
                ->where('stock_transfer_lot_allocations.book_edition_id', $editionId)
                ->where('stock_transfers.status', StockTransferStatus::InTransit->value)
                ->selectRaw('COALESCE(SUM(CASE WHEN stock_transfer_lot_allocations.quantity > stock_transfer_lot_allocations.received_quantity THEN stock_transfer_lot_allocations.quantity - stock_transfer_lot_allocations.received_quantity ELSE 0 END), 0) as in_transit_qty')
                ->value('in_transit_qty') ?? 0);
        }

        $map['unallocated'] = $unallocated;
        $map['in_transit'] = $inTransit;

        return $map;
    }

    /**
     * Tìm địa điểm xuất đơn tốt nhất có thể đáp ứng TRỌN VẸN toàn bộ `$editionQuantities`.
     *
     * Giữ chữ ký tương thích ngược; ủy quyền toàn bộ logic xếp hạng tất định cho `resolveBestFulfillmentBranch()`.
     *
     * @param  array<int, int>  $editionQuantities  Map `[book_edition_id => required_quantity]`
     */
    public function findBestFulfillmentBranch(array $editionQuantities): ?int
    {
        return $this->resolveBestFulfillmentBranch($editionQuantities)['branch_id'];
    }

    /**
     * Xếp hạng tất định chi nhánh bán lẻ xuất đơn tối ưu cho đơn giao hàng tận nơi kèm lý do minh bạch.
     *
     * Quy tắc bất biến:
     * 1. Loại trừ hoàn toàn chi nhánh ngừng hoạt động (`inactive`).
     * 2. Loại trừ `central_warehouse` khỏi quy kết chi nhánh bán lẻ (chỉ dùng Kho trung tâm khi hệ thống
     *    chưa có bất kỳ chi nhánh bán lẻ đang hoạt động nào).
     * 3. Ưu tiên các chi nhánh bán lẻ đang hoạt động có đủ tồn kho khả dụng cho TRỌN VẸN đơn hàng.
     * 4. Tiêu chí phân định tất định khi nhiều chi nhánh cùng đủ tồn:
     *    - Tải đơn đang mở thấp hơn (`pending_confirmation`, `confirmed`, `processing`, `shipping`)
     *    - Tổng tồn khả dụng cho các phiên bản trong đơn cao hơn
     *    - `branch.id` nhỏ hơn (tất định tuyệt đối)
     * 5. Nếu không có chi nhánh đơn lẻ nào đáp ứng trọn đơn -> trả về `branch_id = null` để giữ nguyên quy trình gom hàng.
     *
     * @param  array<int, int>  $editionQuantities
     * @return array{
     *     branch_id: ?int,
     *     branch_name: ?string,
     *     reason_code: string,
     *     reason_label: string,
     *     candidates_count: int,
     *     open_orders_count: ?int,
     *     available_stock_sum: ?int
     * }
     */
    public function resolveBestFulfillmentBranch(array $editionQuantities): array
    {
        $normalized = [];
        foreach ($editionQuantities as $editionId => $qty) {
            $eid = (int) $editionId;
            $q = (int) $qty;
            if ($eid > 0 && $q > 0) {
                $normalized[$eid] = ($normalized[$eid] ?? 0) + $q;
            }
        }

        if ($normalized === [] || ! Schema::hasTable('inventory_lots')) {
            return [
                'branch_id' => null,
                'branch_name' => null,
                'reason_code' => 'not_applicable',
                'reason_label' => 'Đơn hàng chưa có dữ liệu lô tồn kho để phân bổ chi nhánh tự động.',
                'candidates_count' => 0,
                'open_orders_count' => null,
                'available_stock_sum' => null,
            ];
        }

        $editionIds = array_keys($normalized);

        $branchStocks = InventoryLot::query()
            ->whereIn('book_edition_id', $editionIds)
            ->whereNotNull('branch_id')
            ->where('remaining_quantity', '>', 0)
            ->selectRaw('branch_id, book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
            ->groupBy('branch_id', 'book_edition_id')
            ->get();

        /** @var array<int, array<int, int>> $matrix */
        $matrix = [];
        foreach ($branchStocks as $row) {
            $matrix[(int) $row->branch_id][(int) $row->book_edition_id] = (int) ($row->available_qty ?? 0);
        }

        $retailBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->where('type', BranchType::RetailBranch->value)
            ->orderBy('id')
            ->get(['id', 'code', 'name']);

        /** @var list<array{branch: Branch, available_sum: int}> $eligibleRetail */
        $eligibleRetail = [];
        foreach ($retailBranches as $branch) {
            $bid = (int) $branch->id;
            $branchMatrix = $matrix[$bid] ?? [];
            if ($this->branchSatisfiesAll($branchMatrix, $normalized)) {
                $availSum = 0;
                foreach ($editionIds as $eid) {
                    $availSum += (int) ($branchMatrix[$eid] ?? 0);
                }
                $eligibleRetail[] = [
                    'branch' => $branch,
                    'available_sum' => $availSum,
                ];
            }
        }

        if ($eligibleRetail !== []) {
            $eligibleIds = array_map(static fn (array $entry): int => (int) $entry['branch']->id, $eligibleRetail);

            $openOrderCounts = [];
            if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'fulfillment_branch_id')) {
                $openOrderCounts = Order::query()
                    ->whereIn('fulfillment_branch_id', $eligibleIds)
                    ->whereIn('status', [
                        OrderStatus::PendingConfirmation->value,
                        OrderStatus::Confirmed->value,
                        OrderStatus::Processing->value,
                        OrderStatus::Shipping->value,
                    ])
                    ->selectRaw('fulfillment_branch_id, COUNT(*) as open_count')
                    ->groupBy('fulfillment_branch_id')
                    ->pluck('open_count', 'fulfillment_branch_id')
                    ->map(static fn ($count): int => (int) $count)
                    ->all();
            }

            usort($eligibleRetail, static function (array $a, array $b) use ($openOrderCounts): int {
                $aId = (int) $a['branch']->id;
                $bId = (int) $b['branch']->id;
                $aWorkload = $openOrderCounts[$aId] ?? 0;
                $bWorkload = $openOrderCounts[$bId] ?? 0;

                if ($aWorkload !== $bWorkload) {
                    return $aWorkload <=> $bWorkload;
                }

                if ($a['available_sum'] !== $b['available_sum']) {
                    return $b['available_sum'] <=> $a['available_sum'];
                }

                return $aId <=> $bId;
            });

            $winner = $eligibleRetail[0];
            /** @var Branch $winnerBranch */
            $winnerBranch = $winner['branch'];
            $winnerWorkload = $openOrderCounts[(int) $winnerBranch->id] ?? 0;
            $winnerAvailSum = (int) $winner['available_sum'];
            $candidatesCount = count($eligibleRetail);

            $reasonLabel = $candidatesCount === 1
                ? sprintf(
                    'Phân bổ tự động cho chi nhánh bán lẻ duy nhất đủ tồn kho trọn đơn: %s (%s).',
                    $winnerBranch->name,
                    $winnerBranch->code,
                )
                : sprintf(
                    'Phân bổ tự động cho %s (%s) trong %d chi nhánh đủ tồn (tải đơn đang mở: %d đơn, tồn khả dụng các sách trong đơn: %s cuốn).',
                    $winnerBranch->name,
                    $winnerBranch->code,
                    $candidatesCount,
                    $winnerWorkload,
                    number_format($winnerAvailSum, 0, ',', '.'),
                );

            return [
                'branch_id' => (int) $winnerBranch->id,
                'branch_name' => (string) $winnerBranch->name,
                'reason_code' => $candidatesCount === 1 ? 'retail_branch_sole_eligible' : 'retail_branch_ranked_workload_stock',
                'reason_label' => $reasonLabel,
                'candidates_count' => $candidatesCount,
                'open_orders_count' => $winnerWorkload,
                'available_stock_sum' => $winnerAvailSum,
            ];
        }

        // Nếu chưa có chi nhánh bán lẻ đơn lẻ nào đủ tồn kho trọn đơn, kiểm tra Kho trung tâm đang hoạt động.
        $centralWarehouse = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->where('type', BranchType::CentralWarehouse->value)
            ->first(['id', 'code', 'name']);

        if ($centralWarehouse !== null) {
            $cid = (int) $centralWarehouse->id;
            $centralMatrix = $matrix[$cid] ?? [];
            if ($this->branchSatisfiesAll($centralMatrix, $normalized)) {
                $availSum = 0;
                foreach ($editionIds as $eid) {
                    $availSum += (int) ($centralMatrix[$eid] ?? 0);
                }

                return [
                    'branch_id' => $cid,
                    'branch_name' => (string) $centralWarehouse->name,
                    'reason_code' => $retailBranches->isEmpty()
                        ? 'central_warehouse_fallback_no_retail'
                        : 'central_warehouse_fallback_no_retail_stock',
                    'reason_label' => $retailBranches->isEmpty()
                        ? sprintf(
                            'Phân bổ dự phòng về %s (%s) do hệ thống chưa có chi nhánh bán lẻ đang hoạt động.',
                            $centralWarehouse->name,
                            $centralWarehouse->code,
                        )
                        : sprintf(
                            'Chưa có chi nhánh bán lẻ đơn lẻ nào đủ tồn kho trọn đơn — xuất trực tiếp từ %s (%s).',
                            $centralWarehouse->name,
                            $centralWarehouse->code,
                        ),
                    'candidates_count' => 1,
                    'open_orders_count' => null,
                    'available_stock_sum' => $availSum,
                ];
            }
        }

        return [
            'branch_id' => null,
            'branch_name' => null,
            'reason_code' => 'consolidation_required',
            'reason_label' => 'Chưa có chi nhánh bán lẻ đơn lẻ nào đủ tồn kho trọn đơn — chuyển trạng thái chờ gom hàng qua Kho trung tâm.',
            'candidates_count' => 0,
            'open_orders_count' => null,
            'available_stock_sum' => null,
        ];
    }

    /**
     * Phân bổ và trừ tồn kho FIFO nguyên tử cho các dòng sách in trong đơn hàng.
     *
     * Thứ tự xuất kho:
     * - Nếu chỉ định `$branchId`: chỉ trừ các lô tại `$branchId` theo `ORDER BY acquired_at ASC, id ASC`.
     * - Nếu `$branchId === null`: ưu tiên Kho trung tâm -> các Chi nhánh đang hoạt động -> Tồn đầu kỳ chưa phân bổ (`branch_id IS NULL`),
     *   mỗi tầng tuân thủ tuyệt đối `ORDER BY acquired_at ASC, id ASC`.
     *
     * @return array{cogs_vnd: ?int, has_unknown_cost: bool}
     *
     * @throws DomainInvariantException
     */
    public function allocateFifoForOrder(Order $order, ?int $branchId = null, ?User $actor = null): array
    {
        if (! Schema::hasTable('inventory_lots') || ! Schema::hasTable('order_item_lot_allocations')) {
            return [
                'cogs_vnd' => null,
                'has_unknown_cost' => true,
            ];
        }

        return DB::transaction(function () use ($order, $branchId, $actor): array {
            $existingAllocations = OrderItemLotAllocation::query()
                ->where('order_id', $order->id)
                ->get();

            if ($existingAllocations->isNotEmpty()) {
                return $this->summarizeAllocationCogs($existingAllocations->all());
            }

            $now = now();
            $items = $order->relationLoaded('items')
                ? $order->items
                : $order->items()->get();

            $centralWarehouseId = $this->findActiveCentralWarehouseId();
            $activeRetailIds = Branch::query()
                ->where('status', BranchStatus::Active->value)
                ->where('type', BranchType::RetailBranch->value)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $totalCogs = 0;
            $hasUnknownCost = false;
            $allocatedAny = false;

            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $needed = (int) $item->quantity;
                if ($needed <= 0) {
                    continue;
                }

                $editionId = (int) $item->book_edition_id;
                $eligibleLots = $this->getEligibleFifoLots($editionId, $branchId, $centralWarehouseId, $activeRetailIds);

                foreach ($eligibleLots as $lot) {
                    if ($needed <= 0) {
                        break;
                    }

                    $available = $lot->availableQuantity();
                    if ($available <= 0) {
                        continue;
                    }

                    $take = min($needed, $available);

                    $affected = InventoryLot::query()
                        ->where('id', $lot->id)
                        ->whereRaw('(remaining_quantity - reserved_quantity) >= ?', [$take])
                        ->decrement('remaining_quantity', $take);

                    if ($affected === 0) {
                        throw new DomainInvariantException(
                            'Tồn kho lô FIFO đã thay đổi đồng thời. Vui lòng thử đặt hàng lại.',
                            'insufficient_stock',
                            422,
                        );
                    }

                    $unitCost = $lot->unit_cost_vnd !== null ? (int) $lot->unit_cost_vnd : null;
                    $sliceTotalCost = $unitCost !== null ? $unitCost * $take : null;

                    if ($unitCost === null) {
                        $hasUnknownCost = true;
                    } else {
                        $totalCogs += $sliceTotalCost;
                    }

                    OrderItemLotAllocation::query()->create([
                        'order_id' => (int) $order->id,
                        'order_item_id' => (int) $item->id,
                        'book_edition_id' => $editionId,
                        'inventory_lot_id' => (int) $lot->id,
                        'branch_id' => $lot->branch_id !== null ? (int) $lot->branch_id : null,
                        'quantity' => $take,
                        'restored_quantity' => 0,
                        'unit_cost_vnd' => $unitCost,
                        'total_cost_vnd' => $sliceTotalCost,
                        'allocated_at' => $now,
                    ]);

                    $stockAfter = $this->syncEditionProjection($editionId);
                    $stockBefore = $stockAfter + $take;

                    $this->createInventoryMovementRecord(
                        editionId: $editionId,
                        movementType: InventoryMovementType::OrderDeduction,
                        quantityDelta: -$take,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: sprintf('Trừ tồn kho FIFO (lô %s) cho đơn hàng %s', (string) $lot->lot_code, (string) $order->order_code),
                        actorId: $actor?->id,
                        orderId: (int) $order->id,
                        branchId: $lot->branch_id !== null ? (int) $lot->branch_id : null,
                        inventoryLotId: (int) $lot->id,
                        referenceType: 'order',
                        referenceId: (int) $order->id,
                        occurredAt: $now,
                    );

                    $needed -= $take;
                    $allocatedAny = true;
                }

                if ($needed > 0) {
                    $title = trim((string) ($item->book_title_snapshot ?? ''));
                    $editionLabel = trim((string) ($item->edition_label_snapshot ?? ''));
                    $displayName = $title !== ''
                        ? ($editionLabel !== '' ? sprintf('%s (%s)', $title, $editionLabel) : $title)
                        : sprintf('phiên bản #%d', $editionId);

                    throw new DomainInvariantException(
                        sprintf(
                            'Sản phẩm "%s" hiện không đủ tồn kho khả dụng để đặt %d bản. Vui lòng kiểm tra lại giỏ hàng.',
                            $displayName,
                            (int) $item->quantity,
                        ),
                        'insufficient_stock',
                        422,
                    );
                }
            }

            $cogsVnd = (! $allocatedAny)
                ? 0
                : ($hasUnknownCost ? null : $totalCogs);

            if (Schema::hasColumn('orders', 'cogs_vnd') && Schema::hasColumn('orders', 'has_unknown_cost')) {
                Order::query()
                    ->where('id', $order->id)
                    ->update([
                        'cogs_vnd' => $cogsVnd,
                        'has_unknown_cost' => $hasUnknownCost,
                    ]);
                $order->cogs_vnd = $cogsVnd;
                $order->has_unknown_cost = $hasUnknownCost;
            }

            return [
                'cogs_vnd' => $cogsVnd,
                'has_unknown_cost' => $hasUnknownCost,
            ];
        });
    }

    /**
     * Giữ chỗ (`reserved_quantity`) trên các lô tồn kho FIFO đang hoạt động cho đơn hàng cần gom hàng
     * (`pending_consolidation`) mà KHÔNG trừ `remaining_quantity` ngay lúc đặt hàng.
     *
     * Đồng bộ ngay `book_editions.stock_quantity` để các đơn hàng đồng thời thấy tồn khả dụng giảm tương ứng.
     *
     * @throws DomainInvariantException
     */
    public function reserveLotsForOrder(Order $order, ?User $actor = null): void
    {
        if (! Schema::hasTable('inventory_lots')) {
            return;
        }

        DB::transaction(function () use ($order): void {
            $now = now();
            $items = $order->relationLoaded('items')
                ? $order->items
                : $order->items()->get();

            $centralWarehouseId = $this->findActiveCentralWarehouseId();
            $activeRetailIds = Branch::query()
                ->where('status', BranchStatus::Active->value)
                ->where('type', BranchType::RetailBranch->value)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $needed = (int) $item->quantity;
                if ($needed <= 0) {
                    continue;
                }

                $editionId = (int) $item->book_edition_id;

                if (InventoryLot::query()->where('book_edition_id', $editionId)->doesntExist()) {
                    $openingStock = (int) (BookEdition::query()->where('id', $editionId)->value('stock_quantity') ?? 0);
                    if ($openingStock > 0) {
                        $this->createLot([
                            'book_edition_id' => $editionId,
                            'branch_id' => null,
                            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
                            'unit_cost_vnd' => null,
                            'original_quantity' => $openingStock,
                            'remaining_quantity' => $openingStock,
                            'acquired_at' => $now->copy()->subSecond(),
                            'notes' => 'Tự động kết chuyển tồn đầu kỳ trước khi giữ chỗ gom hàng',
                        ]);
                    }
                }

                $eligibleLots = $this->getEligibleFifoLots($editionId, null, $centralWarehouseId, $activeRetailIds);

                foreach ($eligibleLots as $lot) {
                    if ($needed <= 0) {
                        break;
                    }

                    $available = $lot->availableQuantity();
                    if ($available <= 0) {
                        continue;
                    }

                    $take = min($needed, $available);

                    $affected = InventoryLot::query()
                        ->where('id', $lot->id)
                        ->whereRaw('(remaining_quantity - reserved_quantity) >= ?', [$take])
                        ->increment('reserved_quantity', $take);

                    if ($affected === 0) {
                        throw new DomainInvariantException(
                            'Tồn kho lô FIFO đã thay đổi đồng thời trong quá trình giữ chỗ gom hàng. Vui lòng thử đặt hàng lại.',
                            'insufficient_stock',
                            422,
                        );
                    }

                    $needed -= $take;
                }

                if ($needed > 0) {
                    $title = trim((string) ($item->book_title_snapshot ?? ''));
                    $editionLabel = trim((string) ($item->edition_label_snapshot ?? ''));
                    $displayName = $title !== ''
                        ? ($editionLabel !== '' ? sprintf('%s (%s)', $title, $editionLabel) : $title)
                        : sprintf('phiên bản #%d', $editionId);

                    throw new DomainInvariantException(
                        sprintf(
                            'Sản phẩm "%s" hiện không đủ tồn kho khả dụng để giữ chỗ %d bản.',
                            $displayName,
                            (int) $item->quantity,
                        ),
                        'insufficient_stock',
                        422,
                    );
                }

                $this->syncEditionProjection($editionId);
            }
        });
    }

    /**
     * Giải phóng an toàn số lượng đã giữ chỗ (`reserved_quantity`) khi hủy đơn hàng đang chờ gom hàng
     * (`pending_consolidation`), không bao giờ giảm `reserved_quantity` xuống dưới 0.
     */
    public function releaseOrderReservations(Order $order): void
    {
        if (! Schema::hasTable('inventory_lots')) {
            return;
        }

        DB::transaction(function () use ($order): void {
            $items = $order->relationLoaded('items')
                ? $order->items
                : $order->items()->get();

            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $toRelease = (int) $item->quantity;
                if ($toRelease <= 0) {
                    continue;
                }

                $editionId = (int) $item->book_edition_id;

                $reservedLots = InventoryLot::query()
                    ->where('book_edition_id', $editionId)
                    ->where('reserved_quantity', '>', 0)
                    ->orderBy('acquired_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($reservedLots as $lot) {
                    if ($toRelease <= 0) {
                        break;
                    }

                    $reserved = max(0, (int) $lot->reserved_quantity);
                    if ($reserved <= 0) {
                        continue;
                    }

                    $release = min($toRelease, $reserved);

                    $affected = InventoryLot::query()
                        ->where('id', $lot->id)
                        ->where('reserved_quantity', '>=', $release)
                        ->decrement('reserved_quantity', $release);

                    if ($affected > 0) {
                        $toRelease -= $release;
                    }
                }

                $this->syncEditionProjection($editionId);
            }
        });
    }

    /**
     * Xác nhận và khấu trừ FIFO DUY NHẤT MỘT LẦN tại chi nhánh xuất đơn (`$fulfillmentBranchId`)
     * sau khi hoàn tất gom hàng cho đơn `pending_consolidation`.
     *
     * @return array{cogs_vnd: ?int, has_unknown_cost: bool}
     *
     * @throws DomainInvariantException
     */
    public function consumeConsolidatedOrderAtBranch(Order $order, int $fulfillmentBranchId, ?User $actor = null): array
    {
        if (! Schema::hasTable('inventory_lots') || ! Schema::hasTable('order_item_lot_allocations')) {
            return [
                'cogs_vnd' => null,
                'has_unknown_cost' => true,
            ];
        }

        return DB::transaction(function () use ($order, $fulfillmentBranchId, $actor): array {
            $existingAllocations = OrderItemLotAllocation::query()
                ->where('order_id', $order->id)
                ->get();

            if ($existingAllocations->isNotEmpty()) {
                return $this->summarizeAllocationCogs($existingAllocations->all());
            }

            $items = $order->relationLoaded('items')
                ? $order->items
                : $order->items()->get();

            /** @var array<int, int> $requiredByEdition */
            $requiredByEdition = [];
            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $qty = (int) $item->quantity;
                if ($qty > 0) {
                    $edId = (int) $item->book_edition_id;
                    $requiredByEdition[$edId] = ($requiredByEdition[$edId] ?? 0) + $qty;
                }
            }

            // Giải phóng trước các suất giữ chỗ đang nằm sẵn tại chính chi nhánh xuất đơn (nếu có)
            // để phần tồn đã giữ sẵn tại điểm gom có thể được phân bổ FIFO nguyên tử.
            foreach ($requiredByEdition as $editionId => $qty) {
                $toReleaseAtBranch = $qty;
                $branchReservedLots = InventoryLot::query()
                    ->where('book_edition_id', $editionId)
                    ->where('branch_id', $fulfillmentBranchId)
                    ->where('reserved_quantity', '>', 0)
                    ->orderBy('acquired_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                foreach ($branchReservedLots as $lot) {
                    if ($toReleaseAtBranch <= 0) {
                        break;
                    }

                    $release = min($toReleaseAtBranch, max(0, (int) $lot->reserved_quantity));
                    if ($release <= 0) {
                        continue;
                    }

                    $affected = InventoryLot::query()
                        ->where('id', $lot->id)
                        ->where('reserved_quantity', '>=', $release)
                        ->decrement('reserved_quantity', $release);

                    if ($affected > 0) {
                        $toReleaseAtBranch -= $release;
                    }
                }

                if ($branchReservedLots->isNotEmpty()) {
                    $this->syncEditionProjection($editionId);
                }
            }

            foreach ($requiredByEdition as $editionId => $qty) {
                $availableAtBranch = $this->getEditionAvailability($editionId, $fulfillmentBranchId);
                if ($availableAtBranch < $qty) {
                    throw new DomainInvariantException(
                        sprintf(
                            'Chi nhánh xuất đơn hiện không đủ tồn kho khả dụng cho phiên bản #%d (cần %d, hiện có %d).',
                            $editionId,
                            $qty,
                            $availableAtBranch,
                        ),
                        'insufficient_stock',
                        422,
                    );
                }
            }

            return $this->allocateFifoForOrder($order, $fulfillmentBranchId, $actor);
        });
    }

    /**
     * Hoàn tồn kho chính xác về đúng các lô gốc đã phân bổ cho đơn hàng (`order_item_lot_allocations`).
     *
     * - Không bao giờ hoàn vượt quá `quantity - restored_quantity` của phân bổ gốc.
     * - Không bao giờ hoàn nhầm sang lô khác không liên quan.
     * - Nếu `$receivingBranchId` khác kho của lô gốc, tạo lô hoàn trả liên kết (`ReturnRestock`) bảo toàn
     *   `source_lot_id`, `acquired_at`, `unit_cost_vnd` và `supplier_id`.
     *
     * @param  array<int, int>|int|null  $itemMaxQuantities  Giới hạn hoàn theo `[order_item_id => qty]` hoặc tổng số cuốn tối đa (`int`) hoặc `null` để hoàn hết.
     */
    public function restoreOrderLotAllocations(
        Order $order,
        ?int $receivingBranchId = null,
        array|int|null $itemMaxQuantities = null,
        ?User $actor = null,
        string $reason = '',
    ): int {
        if (! Schema::hasTable('inventory_lots') || ! Schema::hasTable('order_item_lot_allocations')) {
            return 0;
        }

        return DB::transaction(function () use ($order, $receivingBranchId, $itemMaxQuantities, $actor, $reason): int {
            $allocations = OrderItemLotAllocation::query()
                ->with('inventoryLot')
                ->where('order_id', $order->id)
                ->whereColumn('restored_quantity', '<', 'quantity')
                ->orderByDesc('id')
                ->get();

            if ($allocations->isEmpty()) {
                return 0;
            }

            $now = now();
            $trimmedReason = trim($reason);
            $movementReason = $trimmedReason !== ''
                ? $trimmedReason
                : sprintf('Hoàn tồn kho FIFO cho đơn hàng %s', (string) $order->order_code);

            $remainingGlobalBudget = is_int($itemMaxQuantities) ? max(0, $itemMaxQuantities) : null;
            /** @var array<int, int>|null $perItemBudget */
            $perItemBudget = is_array($itemMaxQuantities) ? $itemMaxQuantities : null;

            $totalRestored = 0;

            foreach ($allocations as $allocation) {
                if ($remainingGlobalBudget !== null && $remainingGlobalBudget <= 0) {
                    break;
                }

                $restorable = $allocation->restorableQuantity();
                if ($restorable <= 0) {
                    continue;
                }

                $toRestore = $restorable;

                if ($remainingGlobalBudget !== null) {
                    $toRestore = min($toRestore, $remainingGlobalBudget);
                }

                if ($perItemBudget !== null) {
                    $orderItemId = (int) $allocation->order_item_id;
                    $editionId = (int) $allocation->book_edition_id;
                    $budgetKey = array_key_exists($orderItemId, $perItemBudget)
                        ? $orderItemId
                        : (array_key_exists($editionId, $perItemBudget) ? $editionId : null);

                    if ($budgetKey === null) {
                        continue;
                    }

                    $itemBudget = max(0, (int) $perItemBudget[$budgetKey]);
                    if ($itemBudget <= 0) {
                        continue;
                    }

                    $toRestore = min($toRestore, $itemBudget);
                    $perItemBudget[$budgetKey] = $itemBudget - $toRestore;
                }

                if ($toRestore <= 0) {
                    continue;
                }

                $claimed = OrderItemLotAllocation::query()
                    ->where('id', $allocation->id)
                    ->whereRaw('(quantity - restored_quantity) >= ?', [$toRestore])
                    ->increment('restored_quantity', $toRestore);

                if ($claimed === 0) {
                    continue;
                }

                /** @var InventoryLot|null $originalLot */
                $originalLot = $allocation->inventoryLot;
                $editionId = (int) $allocation->book_edition_id;
                $targetLotId = (int) $allocation->inventory_lot_id;
                $targetBranchId = $originalLot?->branch_id !== null ? (int) $originalLot->branch_id : null;

                if ($originalLot !== null && ($receivingBranchId === null || $receivingBranchId === $targetBranchId)) {
                    InventoryLot::query()
                        ->where('id', $originalLot->id)
                        ->increment('remaining_quantity', $toRestore);
                } else {
                    $destBranchId = $receivingBranchId ?? $targetBranchId;
                    $returnLot = InventoryLot::query()->create([
                        'lot_code' => $this->generateUniqueLotCode('RET'),
                        'book_edition_id' => $editionId,
                        'branch_id' => $destBranchId,
                        'origin_type' => InventoryLotOrigin::ReturnRestock,
                        'supplier_id' => $originalLot?->supplier_id,
                        'purchase_order_id' => $originalLot?->purchase_order_id,
                        'goods_receipt_id' => $originalLot?->goods_receipt_id,
                        'source_lot_id' => $originalLot?->id,
                        'unit_cost_vnd' => $allocation->unit_cost_vnd,
                        'original_quantity' => $toRestore,
                        'remaining_quantity' => $toRestore,
                        'reserved_quantity' => 0,
                        'acquired_at' => $originalLot?->acquired_at ?? $allocation->allocated_at ?? $now,
                        'notes' => Str::limit($movementReason, 500, ''),
                    ]);

                    $targetLotId = (int) $returnLot->id;
                    $targetBranchId = $destBranchId;
                }

                $stockAfter = $this->syncEditionProjection($editionId);
                $stockBefore = $stockAfter - $toRestore;

                $this->createInventoryMovementRecord(
                    editionId: $editionId,
                    movementType: InventoryMovementType::OrderCancellationRestore,
                    quantityDelta: $toRestore,
                    stockBefore: $stockBefore,
                    stockAfter: $stockAfter,
                    reason: $movementReason,
                    actorId: $actor?->id,
                    orderId: (int) $order->id,
                    branchId: $targetBranchId,
                    inventoryLotId: $targetLotId,
                    referenceType: 'order_restore',
                    referenceId: (int) $order->id,
                    occurredAt: $now,
                );

                $totalRestored += $toRestore;
                if ($remainingGlobalBudget !== null) {
                    $remainingGlobalBudget -= $toRestore;
                }
            }

            return $totalRestored;
        });
    }

    /**
     * Tạo phiếu điều chuyển nội bộ 1 chặng (BẮT BUỘC có Kho trung tâm là kho xuất hoặc kho nhận).
     *
     * @param  list<array{book_edition_id: int|string, quantity: int|string}>  $items
     *
     * @throws DomainInvariantException
     */
    public function createTransfer(
        User $actor,
        int $sourceBranchId,
        int $destBranchId,
        array $items,
        ?int $linkedOrderId = null,
        ?int $parentTransferId = null,
        ?string $notes = null,
    ): StockTransfer {
        if ($sourceBranchId === $destBranchId) {
            throw new DomainInvariantException(
                'Kho xuất và kho nhận không được trùng nhau.',
                'transfer.same_branch',
                422,
            );
        }

        $normalizedItems = $this->normalizeTransferItems($items);

        return DB::transaction(function () use ($actor, $sourceBranchId, $destBranchId, $normalizedItems, $linkedOrderId, $parentTransferId, $notes): StockTransfer {
            /** @var Branch|null $sourceBranch */
            $sourceBranch = Branch::query()->find($sourceBranchId);
            /** @var Branch|null $destBranch */
            $destBranch = Branch::query()->find($destBranchId);

            if ($sourceBranch === null || ! $sourceBranch->isActive()) {
                throw new DomainInvariantException(
                    'Kho hoặc chi nhánh xuất hàng không tồn tại hoặc đã ngừng hoạt động.',
                    'transfer.invalid_source_branch',
                    422,
                );
            }

            if ($destBranch === null || ! $destBranch->isActive()) {
                throw new DomainInvariantException(
                    'Kho hoặc chi nhánh nhận hàng không tồn tại hoặc đã ngừng hoạt động.',
                    'transfer.invalid_destination_branch',
                    422,
                );
            }

            // QUY TẮC BẤT BIẾN KHO TRUNG TÂM: Cấm điều chuyển trực tiếp giữa 2 chi nhánh bán lẻ.
            if (! $sourceBranch->isCentralWarehouse() && ! $destBranch->isCentralWarehouse()) {
                throw new DomainInvariantException(
                    'Không được phép điều chuyển trực tiếp giữa hai chi nhánh bán lẻ. Mọi luồng điều chuyển liên chi nhánh bắt buộc phải đi qua Kho trung tâm.',
                    'transfer.central_warehouse_hub_required',
                    422,
                );
            }

            $editionIds = array_column($normalizedItems, 'book_edition_id');
            $editions = BookEdition::query()->whereIn('id', $editionIds)->get()->keyBy('id');

            foreach ($normalizedItems as $entry) {
                /** @var BookEdition|null $edition */
                $edition = $editions->get($entry['book_edition_id']);
                if ($edition === null || ! $edition->isPrinted()) {
                    throw new DomainInvariantException(
                        sprintf('Phiên bản sách #%d không hợp lệ hoặc không phải sách in vật lý.', $entry['book_edition_id']),
                        'transfer.invalid_edition',
                        422,
                    );
                }
            }

            if ($linkedOrderId !== null) {
                /** @var Order|null $linkedOrder */
                $linkedOrder = Order::query()->find($linkedOrderId);
                if ($linkedOrder === null) {
                    throw new DomainInvariantException(
                        'Đơn hàng liên kết với phiếu điều chuyển không tồn tại.',
                        'transfer.linked_order_not_found',
                        404,
                    );
                }

                if (in_array($linkedOrder->status, [OrderStatus::Cancelled, OrderStatus::Completed], true)) {
                    throw new DomainInvariantException(
                        'Không thể tạo phiếu điều chuyển liên kết với đơn hàng đã hủy hoặc đã hoàn tất.',
                        'transfer.invalid_linked_order_status',
                        422,
                    );
                }
            }

            $now = now();
            $cleanNotes = $notes !== null && trim($notes) !== '' ? Str::limit(trim($notes), 1000, '') : null;

            $transfer = StockTransfer::query()->create([
                'transfer_code' => $this->generateUniqueTransferCode(),
                'source_branch_id' => $sourceBranch->id,
                'destination_branch_id' => $destBranch->id,
                'parent_transfer_id' => $parentTransferId,
                'linked_order_id' => $linkedOrderId,
                'status' => StockTransferStatus::Draft,
                'created_by' => $actor->id,
                'notes' => $cleanNotes,
            ]);

            foreach ($normalizedItems as $entry) {
                StockTransferItem::query()->create([
                    'stock_transfer_id' => $transfer->id,
                    'book_edition_id' => $entry['book_edition_id'],
                    'requested_quantity' => $entry['quantity'],
                    'dispatched_quantity' => 0,
                    'received_quantity' => 0,
                ]);
            }

            $this->recordTransferAuditLog(
                actor: $actor,
                actionName: 'stock_transfer_created',
                transfer: $transfer,
                oldValues: null,
                newValues: [
                    'transfer_code' => $transfer->transfer_code,
                    'source_branch_id' => $transfer->source_branch_id,
                    'destination_branch_id' => $transfer->destination_branch_id,
                    'parent_transfer_id' => $transfer->parent_transfer_id,
                    'linked_order_id' => $transfer->linked_order_id,
                    'status' => StockTransferStatus::Draft->value,
                    'item_count' => count($normalizedItems),
                ],
                reason: sprintf('Tạo phiếu điều chuyển nội bộ %s', $transfer->transfer_code),
                occurredAt: $now,
            );

            $loadedTransfer = $transfer->load(['sourceBranch', 'destinationBranch', 'items.bookEdition.book']);
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyTransferAwaitingApproval($loadedTransfer, $actor);

            return $loadedTransfer;
        });
    }

    /**
     * Tạo chuỗi 2 phiếu điều chuyển liên kết giữa 2 chi nhánh bán lẻ đi qua Kho trung tâm:
     * - Chặng 1 (`leg1`): Chi nhánh xuất -> Kho trung tâm
     * - Chặng 2 (`leg2`): Kho trung tâm -> Chi nhánh nhận (`parent_transfer_id = leg1.id`)
     *
     * @param  list<array{book_edition_id: int|string, quantity: int|string}>  $items
     * @return array{leg1: StockTransfer, leg2: StockTransfer}
     *
     * @throws DomainInvariantException
     */
    public function createLinkedBranchToBranchTransfer(
        User $actor,
        int $sourceRetailBranchId,
        int $destRetailBranchId,
        array $items,
        ?int $linkedOrderId = null,
        ?string $notes = null,
    ): array {
        if ($sourceRetailBranchId === $destRetailBranchId) {
            throw new DomainInvariantException(
                'Chi nhánh xuất và chi nhánh nhận không được trùng nhau.',
                'transfer.same_branch',
                422,
            );
        }

        $centralWarehouseId = $this->findActiveCentralWarehouseId();
        if ($centralWarehouseId === null) {
            throw new DomainInvariantException(
                'Hệ thống chưa có Kho trung tâm đang hoạt động để làm điểm trung chuyển.',
                'transfer.central_warehouse_missing',
                422,
            );
        }

        if ($sourceRetailBranchId === $centralWarehouseId || $destRetailBranchId === $centralWarehouseId) {
            throw new DomainInvariantException(
                'Luồng điều chuyển 2 chặng chỉ áp dụng giữa hai chi nhánh bán lẻ. Nếu một đầu là Kho trung tâm, vui lòng tạo phiếu 1 chặng.',
                'transfer.use_single_leg',
                422,
            );
        }

        return DB::transaction(function () use ($actor, $sourceRetailBranchId, $destRetailBranchId, $centralWarehouseId, $items, $linkedOrderId, $notes): array {
            $baseNote = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
            $leg1Note = $baseNote !== null
                ? "[Chặng 1/2: Về Kho trung tâm] {$baseNote}"
                : '[Chặng 1/2: Chi nhánh xuất -> Kho trung tâm]';
            $leg2Note = $baseNote !== null
                ? "[Chặng 2/2: Từ Kho trung tâm đến Chi nhánh nhận] {$baseNote}"
                : '[Chặng 2/2: Kho trung tâm -> Chi nhánh nhận]';

            $leg1 = $this->createTransfer(
                actor: $actor,
                sourceBranchId: $sourceRetailBranchId,
                destBranchId: $centralWarehouseId,
                items: $items,
                linkedOrderId: $linkedOrderId,
                parentTransferId: null,
                notes: $leg1Note,
            );

            $leg2 = $this->createTransfer(
                actor: $actor,
                sourceBranchId: $centralWarehouseId,
                destBranchId: $destRetailBranchId,
                items: $items,
                linkedOrderId: $linkedOrderId,
                parentTransferId: $leg1->id,
                notes: $leg2Note,
            );

            return [
                'leg1' => $leg1,
                'leg2' => $leg2,
            ];
        });
    }

    /**
     * Phê duyệt phiếu điều chuyển từ `draft` -> `approved`.
     *
     * @throws DomainInvariantException
     */
    public function approveTransfer(User $actor, StockTransfer $transfer): StockTransfer
    {
        return DB::transaction(function () use ($actor, $transfer): StockTransfer {
            /** @var StockTransfer|null $fresh */
            $fresh = StockTransfer::query()->find($transfer->id);
            if ($fresh === null) {
                throw new DomainInvariantException('Không tìm thấy phiếu điều chuyển.', 'transfer.not_found', 404);
            }

            if ($fresh->status !== StockTransferStatus::Draft) {
                throw new DomainInvariantException(
                    'Chỉ có thể phê duyệt phiếu điều chuyển đang ở trạng thái Bản nháp.',
                    'transfer.invalid_transition',
                    422,
                );
            }

            $now = now();
            $affected = StockTransfer::query()
                ->where('id', $fresh->id)
                ->where('status', StockTransferStatus::Draft->value)
                ->update([
                    'status' => StockTransferStatus::Approved->value,
                    'approved_by' => $actor->id,
                    'approved_at' => $now,
                ]);

            if ($affected === 0) {
                throw new DomainInvariantException(
                    'Trạng thái phiếu điều chuyển đã thay đổi đồng thời. Vui lòng tải lại trang.',
                    'transfer.concurrent_modification',
                    409,
                );
            }

            $fresh->refresh();

            $this->recordTransferAuditLog(
                actor: $actor,
                actionName: 'stock_transfer_created',
                transfer: $fresh,
                oldValues: ['status' => StockTransferStatus::Draft->value],
                newValues: ['status' => StockTransferStatus::Approved->value, 'approved_by' => $actor->id],
                reason: sprintf('Phê duyệt phiếu điều chuyển %s', $fresh->transfer_code),
                occurredAt: $now,
            );

            return $fresh;
        });
    }

    /**
     * Xuất kho điều chuyển (lũy đẳng theo `idempotencyKey`), phân bổ lô FIFO tại kho xuất,
     * chuyển sang trạng thái `in_transit` (KHÔNG cộng kho nhận trước khi xác nhận nhận hàng).
     *
     * @throws DomainInvariantException
     */
    public function dispatchTransfer(User $actor, StockTransfer $transfer, ?string $idempotencyKey = null): StockTransfer
    {
        $cleanKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? Str::limit(trim($idempotencyKey), 64, '')
            : null;

        return DB::transaction(function () use ($actor, $transfer, $cleanKey): StockTransfer {
            /** @var StockTransfer|null $fresh */
            $fresh = StockTransfer::query()->with(['items', 'parentTransfer'])->find($transfer->id);
            if ($fresh === null) {
                throw new DomainInvariantException('Không tìm thấy phiếu điều chuyển.', 'transfer.not_found', 404);
            }

            if ($cleanKey !== null && $fresh->dispatch_idempotency_key === $cleanKey) {
                return $fresh;
            }

            if ($fresh->status === StockTransferStatus::InTransit || $fresh->status === StockTransferStatus::Received) {
                if ($cleanKey === null) {
                    return $fresh;
                }

                throw new DomainInvariantException(
                    'Phiếu điều chuyển này đã được xuất kho trước đó.',
                    'transfer.already_dispatched',
                    409,
                );
            }

            if ($fresh->status !== StockTransferStatus::Approved) {
                throw new DomainInvariantException(
                    'Chỉ có thể xuất kho cho phiếu điều chuyển ở trạng thái Đã duyệt.',
                    'transfer.invalid_transition',
                    422,
                );
            }

            if ($fresh->parent_transfer_id !== null && $fresh->parentTransfer?->status !== StockTransferStatus::Received) {
                throw new DomainInvariantException(
                    'Chặng 1 về Kho trung tâm chưa hoàn tất nhập kho; chưa thể xuất hàng chặng 2.',
                    'transfer.parent_not_received',
                    422,
                );
            }

            $now = now();
            $claimed = StockTransfer::query()
                ->where('id', $fresh->id)
                ->where('status', StockTransferStatus::Approved->value)
                ->update([
                    'status' => StockTransferStatus::InTransit->value,
                    'dispatched_by' => $actor->id,
                    'dispatched_at' => $now,
                    'dispatch_idempotency_key' => $cleanKey,
                ]);

            if ($claimed === 0) {
                throw new DomainInvariantException(
                    'Phiếu điều chuyển đã được xử lý đồng thời bởi thao tác khác.',
                    'transfer.concurrent_modification',
                    409,
                );
            }

            $isLinkedOrderTransfer = $fresh->linked_order_id !== null;

            foreach ($fresh->items as $item) {
                $needed = (int) $item->requested_quantity;
                $editionId = (int) $item->book_edition_id;

                $sourceLotsQuery = InventoryLot::query()
                    ->where('book_edition_id', $editionId)
                    ->where('branch_id', $fresh->source_branch_id);

                if ($isLinkedOrderTransfer) {
                    $sourceLotsQuery->where('remaining_quantity', '>', 0);
                } else {
                    $sourceLotsQuery->whereRaw('remaining_quantity > reserved_quantity');
                }

                $sourceLots = $sourceLotsQuery
                    ->orderBy('acquired_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                $dispatchedForItem = 0;

                foreach ($sourceLots as $lot) {
                    if ($needed <= 0) {
                        break;
                    }

                    $dispatchable = $isLinkedOrderTransfer
                        ? max(0, (int) $lot->remaining_quantity)
                        : $lot->availableQuantity();

                    if ($dispatchable <= 0) {
                        continue;
                    }

                    $take = min($needed, $dispatchable);
                    $releaseReserved = $isLinkedOrderTransfer
                        ? min($take, max(0, (int) $lot->reserved_quantity))
                        : 0;

                    if ($releaseReserved > 0) {
                        $unreservedTake = $take - $releaseReserved;
                        $affected = InventoryLot::query()
                            ->where('id', $lot->id)
                            ->where('remaining_quantity', '>=', $take)
                            ->where('reserved_quantity', '>=', $releaseReserved)
                            ->whereRaw('(remaining_quantity - reserved_quantity) >= ?', [$unreservedTake])
                            ->update([
                                'remaining_quantity' => DB::raw('remaining_quantity - '.$take),
                                'reserved_quantity' => DB::raw('reserved_quantity - '.$releaseReserved),
                            ]);
                    } else {
                        $affected = InventoryLot::query()
                            ->where('id', $lot->id)
                            ->whereRaw('(remaining_quantity - reserved_quantity) >= ?', [$take])
                            ->decrement('remaining_quantity', $take);
                    }

                    if ($affected === 0) {
                        throw new DomainInvariantException(
                            'Tồn kho tại kho xuất đã thay đổi đồng thời. Vui lòng thử xuất kho lại.',
                            'transfer.insufficient_source_stock',
                            422,
                        );
                    }

                    StockTransferLotAllocation::query()->create([
                        'stock_transfer_id' => $fresh->id,
                        'stock_transfer_item_id' => $item->id,
                        'source_lot_id' => $lot->id,
                        'destination_lot_id' => null,
                        'book_edition_id' => $editionId,
                        'supplier_id' => $lot->supplier_id,
                        'quantity' => $take,
                        'received_quantity' => 0,
                        'unit_cost_vnd' => $lot->unit_cost_vnd,
                        'acquired_at' => $lot->acquired_at,
                    ]);

                    $stockAfter = $this->syncEditionProjection($editionId);
                    $stockBefore = $stockAfter + ($take - $releaseReserved);

                    $this->createInventoryMovementRecord(
                        editionId: $editionId,
                        movementType: InventoryMovementType::ManualIssue,
                        quantityDelta: -$take,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: sprintf('Xuất điều chuyển nội bộ %s (lô %s)', $fresh->transfer_code, (string) $lot->lot_code),
                        actorId: $actor->id,
                        orderId: $fresh->linked_order_id,
                        branchId: (int) $fresh->source_branch_id,
                        inventoryLotId: (int) $lot->id,
                        referenceType: 'stock_transfer_dispatch',
                        referenceId: (int) $fresh->id,
                        occurredAt: $now,
                    );

                    $needed -= $take;
                    $dispatchedForItem += $take;
                }

                if ($needed > 0) {
                    throw new DomainInvariantException(
                        sprintf('Kho xuất không đủ tồn kho khả dụng cho phiên bản #%d (còn thiếu %d cuốn).', $editionId, $needed),
                        'transfer.insufficient_source_stock',
                        422,
                    );
                }

                $item->dispatched_quantity = $dispatchedForItem;
                $item->save();
            }

            $fresh->refresh();

            $this->recordTransferAuditLog(
                actor: $actor,
                actionName: 'stock_transfer_dispatched',
                transfer: $fresh,
                oldValues: ['status' => StockTransferStatus::Approved->value],
                newValues: [
                    'status' => StockTransferStatus::InTransit->value,
                    'dispatched_by' => $actor->id,
                    'source_branch_id' => $fresh->source_branch_id,
                    'destination_branch_id' => $fresh->destination_branch_id,
                ],
                reason: sprintf('Xuất kho phiếu điều chuyển nội bộ %s', $fresh->transfer_code),
                occurredAt: $now,
            );

            $dispatchedTransfer = $fresh->load(['sourceBranch', 'destinationBranch', 'items.bookEdition.book', 'lotAllocations.sourceLot']);
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyTransferAwaitingReceipt($dispatchedTransfer, $actor);

            return $dispatchedTransfer;
        });
    }

    /**
     * Xác nhận nhận hàng tại kho đích (lũy đẳng theo `idempotencyKey`), tạo lô FIFO mới tại kho đích
     * bảo toàn nguyên vẹn `source_lot_id`, `acquired_at`, `unit_cost_vnd`, `supplier_id`.
     * Tuyệt đối không tạo doanh thu thương mại.
     *
     * @param  array<int, int>|null  $receivedQuantities  Tùy chọn `[stock_transfer_item_id => qty]` hoặc `[book_edition_id => qty]`
     *
     * @throws DomainInvariantException
     */
    public function receiveTransfer(
        User $actor,
        StockTransfer $transfer,
        ?array $receivedQuantities = null,
        ?string $idempotencyKey = null,
    ): StockTransfer {
        $cleanKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? Str::limit(trim($idempotencyKey), 64, '')
            : null;

        return DB::transaction(function () use ($actor, $transfer, $receivedQuantities, $cleanKey): StockTransfer {
            /** @var StockTransfer|null $fresh */
            $fresh = StockTransfer::query()
                ->with(['items', 'lotAllocations.sourceLot'])
                ->find($transfer->id);

            if ($fresh === null) {
                throw new DomainInvariantException('Không tìm thấy phiếu điều chuyển.', 'transfer.not_found', 404);
            }

            if ($cleanKey !== null && $fresh->receive_idempotency_key === $cleanKey) {
                return $fresh;
            }

            if ($fresh->status === StockTransferStatus::Received) {
                if ($cleanKey === null) {
                    return $fresh;
                }

                throw new DomainInvariantException(
                    'Phiếu điều chuyển này đã được xác nhận nhận hàng trước đó.',
                    'transfer.already_received',
                    409,
                );
            }

            if ($fresh->status !== StockTransferStatus::InTransit) {
                throw new DomainInvariantException(
                    'Chỉ có thể xác nhận nhận hàng cho phiếu điều chuyển đang ở trạng thái Đang vận chuyển.',
                    'transfer.not_in_transit',
                    422,
                );
            }

            $now = now();
            $claimed = StockTransfer::query()
                ->where('id', $fresh->id)
                ->where('status', StockTransferStatus::InTransit->value)
                ->update([
                    'status' => StockTransferStatus::Received->value,
                    'received_by' => $actor->id,
                    'received_at' => $now,
                    'receive_idempotency_key' => $cleanKey,
                ]);

            if ($claimed === 0) {
                throw new DomainInvariantException(
                    'Phiếu điều chuyển đã được xác nhận nhận hàng đồng thời bởi thao tác khác.',
                    'transfer.concurrent_modification',
                    409,
                );
            }

            /** @var array<int, int> $itemBudgets */
            $itemBudgets = [];
            if ($receivedQuantities !== null) {
                foreach ($fresh->items as $item) {
                    if (array_key_exists((int) $item->id, $receivedQuantities)) {
                        $itemBudgets[(int) $item->id] = max(0, (int) $receivedQuantities[(int) $item->id]);
                    } elseif (array_key_exists((int) $item->book_edition_id, $receivedQuantities)) {
                        $itemBudgets[(int) $item->id] = max(0, (int) $receivedQuantities[(int) $item->book_edition_id]);
                    } else {
                        $itemBudgets[(int) $item->id] = (int) $item->dispatched_quantity;
                    }
                }
            }

            /** @var array<int, int> $receivedByItem */
            $receivedByItem = [];
            $totalDiscrepancyReturned = 0;

            foreach ($fresh->lotAllocations as $allocation) {
                $itemId = (int) $allocation->stock_transfer_item_id;
                $allocQty = (int) $allocation->quantity;

                if ($receivedQuantities !== null) {
                    $budget = $itemBudgets[$itemId] ?? 0;
                    $receiveQty = min($allocQty, max(0, $budget));
                    $itemBudgets[$itemId] = max(0, $budget - $receiveQty);
                } else {
                    $receiveQty = $allocQty;
                }

                $sourceLot = $allocation->sourceLot;
                $editionId = (int) $allocation->book_edition_id;
                $discrepancyQty = max(0, $allocQty - $receiveQty);

                if ($receiveQty > 0) {
                    $destLot = InventoryLot::query()->create([
                        'lot_code' => $this->generateUniqueLotCode('TRF'),
                        'book_edition_id' => $editionId,
                        'branch_id' => (int) $fresh->destination_branch_id,
                        'origin_type' => InventoryLotOrigin::Transfer,
                        'supplier_id' => $allocation->supplier_id,
                        'purchase_order_id' => $sourceLot?->purchase_order_id,
                        'goods_receipt_id' => $sourceLot?->goods_receipt_id,
                        'source_lot_id' => (int) $allocation->source_lot_id,
                        'unit_cost_vnd' => $allocation->unit_cost_vnd,
                        'original_quantity' => $receiveQty,
                        'remaining_quantity' => $receiveQty,
                        'reserved_quantity' => 0,
                        'acquired_at' => $allocation->acquired_at,
                        'notes' => sprintf('Nhận từ phiếu điều chuyển %s', $fresh->transfer_code),
                    ]);

                    $allocation->destination_lot_id = $destLot->id;
                    $allocation->received_quantity = $receiveQty;
                    $allocation->save();

                    $receivedByItem[$itemId] = ($receivedByItem[$itemId] ?? 0) + $receiveQty;

                    $stockAfter = $this->syncEditionProjection($editionId);
                    $stockBefore = $stockAfter - $receiveQty;

                    $this->createInventoryMovementRecord(
                        editionId: $editionId,
                        movementType: InventoryMovementType::ManualReceipt,
                        quantityDelta: $receiveQty,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: sprintf('Nhận điều chuyển nội bộ %s (lô mới %s)', $fresh->transfer_code, (string) $destLot->lot_code),
                        actorId: $actor->id,
                        orderId: $fresh->linked_order_id,
                        branchId: (int) $fresh->destination_branch_id,
                        inventoryLotId: (int) $destLot->id,
                        referenceType: 'stock_transfer_receive',
                        referenceId: (int) $fresh->id,
                        occurredAt: $now,
                    );
                }

                // Hoàn trả phần chênh lệch chưa nhận về lại lô gốc tại kho xuất để bảo toàn tổng tồn vật lý (0 cuốn thất thoát âm thầm).
                if ($discrepancyQty > 0) {
                    InventoryLot::query()
                        ->where('id', (int) $allocation->source_lot_id)
                        ->increment('remaining_quantity', $discrepancyQty);

                    $stockAfter = $this->syncEditionProjection($editionId);
                    $stockBefore = $stockAfter - $discrepancyQty;

                    $this->createInventoryMovementRecord(
                        editionId: $editionId,
                        movementType: InventoryMovementType::ManualAdjustment,
                        quantityDelta: $discrepancyQty,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: sprintf(
                            'Hoàn trả chênh lệch điều chuyển nội bộ %s (%d/%d cuốn chưa nhận) về kho xuất',
                            $fresh->transfer_code,
                            $discrepancyQty,
                            $allocQty,
                        ),
                        actorId: $actor->id,
                        orderId: $fresh->linked_order_id,
                        branchId: (int) $fresh->source_branch_id,
                        inventoryLotId: (int) $allocation->source_lot_id,
                        referenceType: 'stock_transfer_discrepancy_return',
                        referenceId: (int) $fresh->id,
                        occurredAt: $now,
                    );

                    $totalDiscrepancyReturned += $discrepancyQty;
                }
            }

            foreach ($fresh->items as $item) {
                $item->received_quantity = $receivedByItem[(int) $item->id] ?? 0;
                $item->save();
            }

            $fresh->refresh();

            $this->recordTransferAuditLog(
                actor: $actor,
                actionName: 'stock_transfer_received',
                transfer: $fresh,
                oldValues: ['status' => StockTransferStatus::InTransit->value],
                newValues: [
                    'status' => StockTransferStatus::Received->value,
                    'received_by' => $actor->id,
                    'destination_branch_id' => $fresh->destination_branch_id,
                    'discrepancy_returned_quantity' => $totalDiscrepancyReturned,
                ],
                reason: $totalDiscrepancyReturned > 0
                    ? sprintf('Xác nhận nhận hàng phiếu điều chuyển nội bộ %s (hoàn trả %d cuốn chênh lệch về kho xuất)', $fresh->transfer_code, $totalDiscrepancyReturned)
                    : sprintf('Nhận đủ hàng phiếu điều chuyển nội bộ %s', $fresh->transfer_code),
                occurredAt: $now,
            );

            return $fresh->load(['items.bookEdition.book', 'lotAllocations.destinationLot']);
        });
    }

    /**
     * Hủy phiếu điều chuyển nội bộ — CHỈ cho phép khi ở trạng thái `draft` hoặc `approved`.
     * Tuyệt đối KHÔNG hủy âm thầm phiếu đang vận chuyển (`in_transit`) hoặc đã nhận (`received`).
     *
     * @throws DomainInvariantException
     */
    public function cancelTransfer(User $actor, StockTransfer $transfer, ?string $reason = null): StockTransfer
    {
        return DB::transaction(function () use ($actor, $transfer, $reason): StockTransfer {
            /** @var StockTransfer|null $fresh */
            $fresh = StockTransfer::query()->find($transfer->id);
            if ($fresh === null) {
                throw new DomainInvariantException('Không tìm thấy phiếu điều chuyển.', 'transfer.not_found', 404);
            }

            if ($fresh->status === StockTransferStatus::InTransit) {
                throw new DomainInvariantException(
                    'Không thể hủy phiếu điều chuyển đang trên đường vận chuyển. Hàng đã rời kho xuất cần được đối soát nhận hàng tại kho đích.',
                    'transfer.cannot_cancel_in_transit',
                    422,
                );
            }

            if ($fresh->status !== StockTransferStatus::Draft && $fresh->status !== StockTransferStatus::Approved) {
                throw new DomainInvariantException(
                    'Chỉ có thể hủy phiếu điều chuyển ở trạng thái Bản nháp hoặc Đã duyệt.',
                    'transfer.invalid_transition',
                    422,
                );
            }

            $oldStatus = $fresh->status->value;
            $now = now();
            $cleanReason = $reason !== null && trim($reason) !== ''
                ? Str::limit(trim($reason), 500, '')
                : 'Hủy phiếu điều chuyển theo yêu cầu quản trị viên';

            $affected = StockTransfer::query()
                ->where('id', $fresh->id)
                ->whereIn('status', [StockTransferStatus::Draft->value, StockTransferStatus::Approved->value])
                ->update([
                    'status' => StockTransferStatus::Cancelled->value,
                    'cancelled_by' => $actor->id,
                    'cancelled_at' => $now,
                    'cancel_reason' => $cleanReason,
                ]);

            if ($affected === 0) {
                throw new DomainInvariantException(
                    'Trạng thái phiếu điều chuyển đã thay đổi đồng thời. Không thể hủy.',
                    'transfer.concurrent_modification',
                    409,
                );
            }

            $fresh->refresh();

            $this->recordTransferAuditLog(
                actor: $actor,
                actionName: 'stock_transfer_cancelled',
                transfer: $fresh,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => StockTransferStatus::Cancelled->value, 'cancel_reason' => $cleanReason],
                reason: $cleanReason,
                occurredAt: $now,
            );

            // Hủy dây chuyền các phiếu chặng sau đang ở trạng thái draft/approved để tránh mồ côi Chặng 2.
            $childTransfers = StockTransfer::query()
                ->where('parent_transfer_id', $fresh->id)
                ->whereIn('status', [StockTransferStatus::Draft->value, StockTransferStatus::Approved->value])
                ->get();

            foreach ($childTransfers as $child) {
                $childOldStatus = $child->status->value;
                $childReason = Str::limit(
                    sprintf('Tự động hủy theo phiếu chặng trước %s: %s', $fresh->transfer_code, $cleanReason),
                    500,
                    '',
                );

                $childAffected = StockTransfer::query()
                    ->where('id', $child->id)
                    ->whereIn('status', [StockTransferStatus::Draft->value, StockTransferStatus::Approved->value])
                    ->update([
                        'status' => StockTransferStatus::Cancelled->value,
                        'cancelled_by' => $actor->id,
                        'cancelled_at' => $now,
                        'cancel_reason' => $childReason,
                    ]);

                if ($childAffected > 0) {
                    $child->refresh();
                    $this->recordTransferAuditLog(
                        actor: $actor,
                        actionName: 'stock_transfer_cancelled',
                        transfer: $child,
                        oldValues: ['status' => $childOldStatus],
                        newValues: [
                            'status' => StockTransferStatus::Cancelled->value,
                            'cancel_reason' => $childReason,
                            'cascade_from_parent_transfer_id' => $fresh->id,
                        ],
                        reason: $childReason,
                        occurredAt: $now,
                    );
                }
            }

            return $fresh;
        });
    }

    /**
     * Phân bổ một phần hoặc toàn bộ lô tồn đầu kỳ chưa gán vị trí (`opening_balance_unallocated`, `branch_id = null`)
     * vào Kho trung tâm hoặc Chi nhánh bán lẻ thực tế, giữ nguyên `unit_cost_vnd = null` (chưa xác định giá vốn).
     *
     * @throws DomainInvariantException
     */
    public function reconcileUnallocatedLot(
        InventoryLot $lot,
        int $targetBranchId,
        int $quantity,
        ?User $actor,
        string $reason,
        ?string $idempotencyKey = null,
    ): InventoryLot {
        if ($quantity <= 0) {
            throw new DomainInvariantException(
                'Số lượng phân bổ tồn đầu kỳ phải lớn hơn 0.',
                'inventory.invalid_quantity',
                422,
            );
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập lý do phân bổ tồn kho đầu kỳ.',
                'inventory.reason_required',
                422,
            );
        }

        $cleanKey = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? Str::limit(trim($idempotencyKey), 120, '')
            : null;

        if ($cleanKey !== null) {
            $cacheLockKey = "inv_reconcile:{$cleanKey}";
            $cacheResultKey = "inv_reconcile:lot:{$cleanKey}";

            if (! Cache::add($cacheLockKey, true, 600)) {
                $existingLotId = Cache::get($cacheResultKey);
                if (is_int($existingLotId)) {
                    $existingLot = InventoryLot::query()->find($existingLotId);
                    if ($existingLot !== null) {
                        return $existingLot;
                    }
                }

                throw new DomainInvariantException(
                    'Yêu cầu phân bổ tồn đầu kỳ này đã được xử lý hoặc đang thực thi. Vui lòng tải lại trang để kiểm tra.',
                    'inventory.duplicate_submission',
                    409,
                );
            }
        }

        try {
            $allocatedLot = DB::transaction(function () use ($lot, $targetBranchId, $quantity, $actor, $cleanReason): InventoryLot {
                /** @var InventoryLot|null $freshLot */
                $freshLot = InventoryLot::query()->find($lot->id);
                if ($freshLot === null) {
                    throw new DomainInvariantException('Không tìm thấy lô tồn kho đầu kỳ.', 'inventory.lot_not_found', 404);
                }

                if ($freshLot->branch_id !== null || $freshLot->origin_type !== InventoryLotOrigin::OpeningBalanceUnallocated) {
                    throw new DomainInvariantException(
                        'Lô tồn kho này không phải lô tồn đầu kỳ chưa phân bổ vị trí.',
                        'inventory.lot_already_allocated',
                        422,
                    );
                }

                /** @var Branch|null $targetBranch */
                $targetBranch = Branch::query()->find($targetBranchId);
                if ($targetBranch === null || ! $targetBranch->isActive()) {
                    throw new DomainInvariantException(
                        'Kho hoặc chi nhánh nhận phân bổ không tồn tại hoặc đã ngừng hoạt động.',
                        'inventory.invalid_target_branch',
                        422,
                    );
                }

                $affected = InventoryLot::query()
                    ->where('id', $freshLot->id)
                    ->whereNull('branch_id')
                    ->whereRaw('(remaining_quantity - reserved_quantity) >= ?', [$quantity])
                    ->decrement('remaining_quantity', $quantity);

                if ($affected === 0) {
                    throw new DomainInvariantException(
                        sprintf('Số lượng phân bổ (%d) vượt quá tồn khả dụng của lô đầu kỳ (%d).', $quantity, $freshLot->availableQuantity()),
                        'inventory.insufficient_stock',
                        422,
                    );
                }

                $now = now();
                $editionId = (int) $freshLot->book_edition_id;

                $allocatedLot = InventoryLot::query()->create([
                    'lot_code' => $this->generateUniqueLotCode('OPN'),
                    'book_edition_id' => $editionId,
                    'branch_id' => $targetBranch->id,
                    'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
                    'supplier_id' => null,
                    'purchase_order_id' => null,
                    'goods_receipt_id' => null,
                    'source_lot_id' => $freshLot->id,
                    'unit_cost_vnd' => null,
                    'original_quantity' => $quantity,
                    'remaining_quantity' => $quantity,
                    'reserved_quantity' => 0,
                    'acquired_at' => $freshLot->acquired_at,
                    'notes' => Str::limit(sprintf('Phân bổ từ lô đầu kỳ %s — %s', $freshLot->lot_code, $cleanReason), 500, ''),
                ]);

                $stockAfter = $this->syncEditionProjection($editionId);

                $this->createInventoryMovementRecord(
                    editionId: $editionId,
                    movementType: InventoryMovementType::ManualAdjustment,
                    quantityDelta: 0,
                    stockBefore: $stockAfter,
                    stockAfter: $stockAfter,
                    reason: sprintf('Phân bổ %d cuốn tồn đầu kỳ (%s) vào %s: %s', $quantity, $freshLot->lot_code, $targetBranch->name, $cleanReason),
                    actorId: $actor?->id,
                    orderId: null,
                    branchId: $targetBranch->id,
                    inventoryLotId: $allocatedLot->id,
                    referenceType: 'opening_balance_reconciliation',
                    referenceId: $freshLot->id,
                    occurredAt: $now,
                );

                if (Schema::hasTable('audit_logs')) {
                    AuditLog::query()->create([
                        'actor_id' => $actor?->id,
                        'target_user_id' => null,
                        'branch_id' => $targetBranch->id,
                        'action' => AuditAction::InventoryAdjusted,
                        'subject_type' => 'inventory_lot',
                        'subject_id' => $allocatedLot->id,
                        'old_values' => [
                            'source_lot_id' => $freshLot->id,
                            'source_branch_id' => null,
                            'quantity_moved' => $quantity,
                        ],
                        'new_values' => [
                            'allocated_lot_id' => $allocatedLot->id,
                            'target_branch_id' => $targetBranch->id,
                            'quantity_moved' => $quantity,
                            'unit_cost_vnd' => null,
                        ],
                        'reason' => Str::limit($cleanReason, 255, ''),
                        'ip_address' => request()?->ip(),
                        'user_agent' => request()?->userAgent() ? Str::limit((string) request()->userAgent(), 255, '') : null,
                        'occurred_at' => $now,
                    ]);
                }

                return $allocatedLot;
            });

            if ($cleanKey !== null) {
                Cache::put("inv_reconcile:lot:{$cleanKey}", (int) $allocatedLot->id, 600);
            }

            return $allocatedLot;
        } catch (\Throwable $exception) {
            if ($cleanKey !== null) {
                Cache::forget("inv_reconcile:{$cleanKey}");
            }

            throw $exception;
        }
    }

    /**
     * Tìm ID của Kho trung tâm đang hoạt động (nếu có).
     */
    public function findActiveCentralWarehouseId(): ?int
    {
        $id = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->where('status', BranchStatus::Active->value)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Trả về tổng số cuốn đang trên đường điều chuyển nội bộ (`in_transit`) trên toàn hệ thống.
     */
    public function getTotalInTransitUnits(): int
    {
        if (! Schema::hasTable('stock_transfers') || ! Schema::hasTable('stock_transfer_lot_allocations')) {
            return 0;
        }

        return (int) (StockTransferLotAllocation::query()
            ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lot_allocations.stock_transfer_id')
            ->where('stock_transfers.status', StockTransferStatus::InTransit->value)
            ->selectRaw('COALESCE(SUM(CASE WHEN stock_transfer_lot_allocations.quantity > stock_transfer_lot_allocations.received_quantity THEN stock_transfer_lot_allocations.quantity - stock_transfer_lot_allocations.received_quantity ELSE 0 END), 0) as total_in_transit')
            ->value('total_in_transit') ?? 0);
    }

    /**
     * Phân trang danh sách lô tồn kho FIFO (mặc định theo thứ tự FIFO `(acquired_at ASC, id ASC)`,
     * hỗ trợ `lot_sort = newest` để xem nhanh các lô mới nhập gần nhất),
     * ép phạm vi chi nhánh được phép khi `$accessibleBranchIds !== null`.
     *
     * @param  array{
     *     branch_id?: int|string|null,
     *     lot_search?: string,
     *     lot_origin?: string,
     *     lot_status?: string,
     *     lot_sort?: string
     * }  $filters
     * @param  list<int>|null  $accessibleBranchIds
     */
    public function paginateFifoLots(
        array $filters = [],
        int $perPage = 7,
        string $pageName = 'lot_page',
        ?array $accessibleBranchIds = null,
    ): LengthAwarePaginator {
        if (! Schema::hasTable('inventory_lots')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage, 1, [
                'path' => request()->url(),
                'pageName' => $pageName,
            ]);
        }

        $rawBranchId = $filters['branch_id'] ?? null;
        $lotSearch = trim((string) ($filters['lot_search'] ?? ''));
        $lotOrigin = trim((string) ($filters['lot_origin'] ?? ''));
        $lotStatus = trim((string) ($filters['lot_status'] ?? 'all'));
        $lotSort = trim((string) ($filters['lot_sort'] ?? 'fifo_asc'));
        if (! in_array($lotSort, ['fifo_asc', 'newest'], true)) {
            $lotSort = 'fifo_asc';
        }

        $query = InventoryLot::query()
            ->with([
                'bookEdition.book:id,title',
                'branch:id,code,name,type',
                'supplier:id,code,name',
                'purchaseOrder:id,po_code',
                'goodsReceipt:id,receipt_code',
                'sourceLot:id,lot_code',
            ]);

        if ($accessibleBranchIds !== null) {
            $query->whereIn('branch_id', $accessibleBranchIds);
        }

        if ($rawBranchId === 'unallocated' && $accessibleBranchIds === null) {
            $query->whereNull('branch_id');
        } elseif ($rawBranchId !== 'unallocated' && is_numeric($rawBranchId) && (int) $rawBranchId > 0) {
            $query->where('branch_id', (int) $rawBranchId);
        }

        if ($lotSearch !== '') {
            $like = '%'.$lotSearch.'%';
            $query->where(static function (Builder $nested) use ($like): void {
                $nested->where('lot_code', 'like', $like)
                    ->orWhereHas('bookEdition', static function (Builder $editionQuery) use ($like): void {
                        $editionQuery->where('sku', 'like', $like)
                            ->orWhereHas('book', static function (Builder $bookQuery) use ($like): void {
                                $bookQuery->where('title', 'like', $like);
                            });
                    })
                    ->orWhereHas('supplier', static function (Builder $supplierQuery) use ($like): void {
                        $supplierQuery->where('name', 'like', $like);
                    })
                    ->orWhereHas('purchaseOrder', static function (Builder $poQuery) use ($like): void {
                        $poQuery->where('po_code', 'like', $like);
                    });
            });
        }

        if ($lotOrigin !== '' && InventoryLotOrigin::tryFrom($lotOrigin) !== null) {
            $query->where('origin_type', $lotOrigin);
        }

        match ($lotStatus) {
            'available' => $query->whereRaw('remaining_quantity > reserved_quantity'),
            'reserved' => $query->where('reserved_quantity', '>', 0),
            'depleted' => $query->where('remaining_quantity', '<=', 0),
            'active' => $query->where('remaining_quantity', '>', 0),
            default => null,
        };

        if ($lotSort === 'newest') {
            $query->orderByDesc('acquired_at')->orderByDesc('id');
        } else {
            $query->orderBy('acquired_at', 'asc')->orderBy('id', 'asc');
        }

        return $query
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    /**
     * Tính tổng số lượng hàng đang cam kết nhập về / đang vận chuyển tới `$destinationBranchId`
     * theo từng `book_edition_id`, đảm bảo KHÔNG đếm trùng chặng 1 và chặng 2 trong điều chuyển 2 chặng.
     *
     * Quy tắc không đếm trùng:
     * - Chỉ tính các phiếu điều chuyển chưa hoàn tất và chưa hủy (`draft`, `approved`, `in_transit`) có
     *   `destination_branch_id = $destinationBranchId` VÀ không phải phiếu trung chuyển chặng 1 đang có
     *   phiếu chặng 2 hoạt động chuyển tiếp đi nơi khác.
     *
     * @param  list<int>|null  $editionIds
     * @return array<int, int>  Map `[book_edition_id => committed_incoming_qty]`
     */
    public function getCommittedIncomingUnitsByEdition(int $destinationBranchId, ?array $editionIds = null): array
    {
        if (
            $destinationBranchId <= 0
            || ! Schema::hasTable('stock_transfers')
            || ! Schema::hasTable('stock_transfer_items')
        ) {
            return [];
        }

        $activeTransfers = StockTransfer::query()
            ->where('destination_branch_id', $destinationBranchId)
            ->whereIn('status', [
                StockTransferStatus::Draft->value,
                StockTransferStatus::Approved->value,
                StockTransferStatus::InTransit->value,
            ])
            ->whereDoesntHave('childTransfers', static function (Builder $childQuery): void {
                $childQuery->where('status', '!=', StockTransferStatus::Cancelled->value);
            })
            ->get(['id', 'status']);

        if ($activeTransfers->isEmpty()) {
            return [];
        }

        $draftOrApprovedIds = [];
        $inTransitIds = [];
        foreach ($activeTransfers as $transfer) {
            if ($transfer->status === StockTransferStatus::InTransit) {
                $inTransitIds[] = (int) $transfer->id;
            } else {
                $draftOrApprovedIds[] = (int) $transfer->id;
            }
        }

        $result = [];

        if ($draftOrApprovedIds !== []) {
            $plannedRows = StockTransferItem::query()
                ->whereIn('stock_transfer_id', $draftOrApprovedIds)
                ->when($editionIds !== null && $editionIds !== [], static fn (Builder $q) => $q->whereIn('book_edition_id', $editionIds))
                ->selectRaw('book_edition_id, COALESCE(SUM(requested_quantity), 0) as qty')
                ->groupBy('book_edition_id')
                ->get();

            foreach ($plannedRows as $row) {
                $eid = (int) $row->book_edition_id;
                $result[$eid] = ($result[$eid] ?? 0) + max(0, (int) ($row->qty ?? 0));
            }
        }

        if ($inTransitIds !== []) {
            if (Schema::hasTable('stock_transfer_lot_allocations')) {
                $allocTransferIds = StockTransferLotAllocation::query()
                    ->whereIn('stock_transfer_id', $inTransitIds)
                    ->distinct()
                    ->pluck('stock_transfer_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if ($allocTransferIds !== []) {
                    $allocRows = StockTransferLotAllocation::query()
                        ->whereIn('stock_transfer_id', $allocTransferIds)
                        ->when($editionIds !== null && $editionIds !== [], static fn (Builder $q) => $q->whereIn('book_edition_id', $editionIds))
                        ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN quantity > received_quantity THEN quantity - received_quantity ELSE 0 END), 0) as qty')
                        ->groupBy('book_edition_id')
                        ->get();

                    foreach ($allocRows as $row) {
                        $eid = (int) $row->book_edition_id;
                        $result[$eid] = ($result[$eid] ?? 0) + max(0, (int) ($row->qty ?? 0));
                    }
                }

                $fallbackInTransitIds = array_values(array_diff($inTransitIds, $allocTransferIds));
            } else {
                $fallbackInTransitIds = $inTransitIds;
            }

            if ($fallbackInTransitIds !== []) {
                $fallbackRows = StockTransferItem::query()
                    ->whereIn('stock_transfer_id', $fallbackInTransitIds)
                    ->when($editionIds !== null && $editionIds !== [], static fn (Builder $q) => $q->whereIn('book_edition_id', $editionIds))
                    ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN dispatched_quantity > received_quantity THEN dispatched_quantity - received_quantity ELSE requested_quantity END), 0) as qty')
                    ->groupBy('book_edition_id')
                    ->get();

                foreach ($fallbackRows as $row) {
                    $eid = (int) $row->book_edition_id;
                    $result[$eid] = ($result[$eid] ?? 0) + max(0, (int) ($row->qty ?? 0));
                }
            }
        }

        return $result;
    }

    /**
     * Tổng hợp chỉ số tồn kho và điều chuyển nhập hàng tại một chi nhánh cụ thể
     * (bao gồm cả các phiên bản sách in chưa có lô nào tại chi nhánh để không bỏ sót đầu sách hết hàng).
     *
     * @return array{
     *     total_editions_in_scope: int,
     *     physical_units: int,
     *     available_units: int,
     *     reserved_units: int,
     *     out_of_stock_editions: int,
     *     low_stock_editions: int,
     *     committed_incoming_units: int,
     *     pending_transfer_docs: int,
     *     low_stock_threshold: int
     * }
     */
    public function getBranchInventorySummary(int $branchId, int $lowStockThreshold = OrderInventoryService::LOW_STOCK_THRESHOLD): array
    {
        $threshold = max(1, $lowStockThreshold);
        if (! Schema::hasTable('book_editions')) {
            return [
                'total_editions_in_scope' => 0,
                'physical_units' => 0,
                'available_units' => 0,
                'reserved_units' => 0,
                'out_of_stock_editions' => 0,
                'low_stock_editions' => 0,
                'committed_incoming_units' => 0,
                'pending_transfer_docs' => 0,
                'low_stock_threshold' => $threshold,
            ];
        }

        $totalEditions = (int) BookEdition::query()
            ->where('format', BookFormat::Printed->value)
            ->count();

        $physicalUnits = 0;
        $availableUnits = 0;
        $reservedUnits = 0;
        $outOfStockEditions = $totalEditions;
        $lowStockEditions = 0;

        if ($totalEditions > 0 && Schema::hasTable('inventory_lots')) {
            $branchLotSummary = InventoryLot::query()
                ->selectRaw(
                    'book_edition_id, '
                    .'COALESCE(SUM(remaining_quantity), 0) as on_hand_qty, '
                    .'COALESCE(SUM(reserved_quantity), 0) as reserved_qty, '
                    .'COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty'
                )
                ->where('branch_id', $branchId)
                ->where('remaining_quantity', '>', 0)
                ->groupBy('book_edition_id');

            $stats = BookEdition::query()
                ->where('book_editions.format', BookFormat::Printed->value)
                ->leftJoinSub($branchLotSummary, 'branch_lots', static function ($join): void {
                    $join->on('branch_lots.book_edition_id', '=', 'book_editions.id');
                })
                ->selectRaw(
                    'COALESCE(SUM(COALESCE(branch_lots.on_hand_qty, 0)), 0) as total_on_hand, '
                    .'COALESCE(SUM(COALESCE(branch_lots.available_qty, 0)), 0) as total_available, '
                    .'COALESCE(SUM(COALESCE(branch_lots.reserved_qty, 0)), 0) as total_reserved, '
                    .'SUM(CASE WHEN COALESCE(branch_lots.available_qty, 0) <= 0 THEN 1 ELSE 0 END) as out_of_stock_count, '
                    .'SUM(CASE WHEN COALESCE(branch_lots.available_qty, 0) > 0 AND COALESCE(branch_lots.available_qty, 0) <= ? THEN 1 ELSE 0 END) as low_stock_count',
                    [$threshold],
                )
                ->first();

            $physicalUnits = (int) ($stats?->total_on_hand ?? 0);
            $availableUnits = (int) ($stats?->total_available ?? 0);
            $reservedUnits = (int) ($stats?->total_reserved ?? 0);
            $outOfStockEditions = (int) ($stats?->out_of_stock_count ?? 0);
            $lowStockEditions = (int) ($stats?->low_stock_count ?? 0);
        }

        $incomingByEdition = $this->getCommittedIncomingUnitsByEdition($branchId);
        $committedIncomingUnits = array_sum($incomingByEdition);

        $pendingTransferDocs = 0;
        if (Schema::hasTable('stock_transfers')) {
            $pendingTransferDocs = (int) StockTransfer::query()
                ->where(static function (Builder $q) use ($branchId): void {
                    $q->where('destination_branch_id', $branchId)
                        ->orWhere('source_branch_id', $branchId);
                })
                ->whereIn('status', [
                    StockTransferStatus::Draft->value,
                    StockTransferStatus::Approved->value,
                    StockTransferStatus::InTransit->value,
                ])
                ->count();
        }

        return [
            'total_editions_in_scope' => $totalEditions,
            'physical_units' => $physicalUnits,
            'available_units' => $availableUnits,
            'reserved_units' => $reservedUnits,
            'out_of_stock_editions' => $outOfStockEditions,
            'low_stock_editions' => $lowStockEditions,
            'committed_incoming_units' => $committedIncomingUnits,
            'pending_transfer_docs' => $pendingTransferDocs,
            'low_stock_threshold' => $threshold,
        ];
    }

    /**
     * Trả về tổng số lượng đang được giữ chỗ (`reserved_quantity`) trên các lô tồn kho FIFO
     * trong phạm vi chi nhánh được phép.
     *
     * @param  list<int>|null  $accessibleBranchIds
     */
    public function getTotalReservedUnits(?array $accessibleBranchIds = null, ?int $branchId = null): int
    {
        if (! Schema::hasTable('inventory_lots')) {
            return 0;
        }

        $query = InventoryLot::query()
            ->where('reserved_quantity', '>', 0);

        if ($accessibleBranchIds !== null) {
            $query->whereIn('branch_id', $accessibleBranchIds);
        }

        if ($branchId !== null && $branchId > 0) {
            $query->where('branch_id', $branchId);
        }

        return (int) ($query->sum('reserved_quantity') ?? 0);
    }

    /**
     * Trả về tổng số cuốn tồn đầu kỳ chưa phân bổ vị trí (`branch_id IS NULL`).
     */
    public function getTotalUnallocatedOpeningUnits(): int
    {
        if (! Schema::hasTable('inventory_lots')) {
            return 0;
        }

        return (int) (InventoryLot::query()
            ->whereNull('branch_id')
            ->where('origin_type', InventoryLotOrigin::OpeningBalanceUnallocated->value)
            ->where('remaining_quantity', '>', 0)
            ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as total_unallocated')
            ->value('total_unallocated') ?? 0);
    }

    /**
     * Ghi bản ghi sổ cái `inventory_movements` hỗ trợ an toàn cả cột mở rộng M08 (`branch_id`, `inventory_lot_id`, `reference_type`, `reference_id`).
     */
    public function createInventoryMovementRecord(
        int $editionId,
        InventoryMovementType $movementType,
        int $quantityDelta,
        int $stockBefore,
        int $stockAfter,
        string $reason,
        ?int $actorId = null,
        ?int $orderId = null,
        ?int $branchId = null,
        ?int $inventoryLotId = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?\DateTimeInterface $occurredAt = null,
    ): InventoryMovement {
        $movement = new InventoryMovement([
            'book_edition_id' => $editionId,
            'order_id' => $orderId,
            'actor_id' => $actorId,
            'movement_type' => $movementType,
            'quantity_delta' => $quantityDelta,
            'stock_before' => $stockBefore,
            'stock_after' => $stockAfter,
            'reason' => Str::limit($reason, 255, ''),
            'occurred_at' => $occurredAt ?? now(),
        ]);

        if (Schema::hasColumn('inventory_movements', 'branch_id')) {
            $movement->setAttribute('branch_id', $branchId);
            $movement->setAttribute('inventory_lot_id', $inventoryLotId);
            $movement->setAttribute('reference_type', $referenceType);
            $movement->setAttribute('reference_id', $referenceId);
        }

        $movement->save();

        return $movement;
    }

    /**
     * @param  array<int, int>  $availableByEdition
     * @param  array<int, int>  $requiredByEdition
     */
    private function branchSatisfiesAll(array $availableByEdition, array $requiredByEdition): bool
    {
        foreach ($requiredByEdition as $editionId => $requiredQty) {
            if (($availableByEdition[$editionId] ?? 0) < $requiredQty) {
                return false;
            }
        }

        return true;
    }

    /**
     * Lấy danh sách lô FIFO hợp lệ theo thứ tự tất định `(acquired_at ASC, id ASC)`.
     *
     * @param  list<int>  $activeRetailIds
     * @return \Illuminate\Support\Collection<int, InventoryLot>
     */
    private function getEligibleFifoLots(
        int $editionId,
        ?int $branchId,
        ?int $centralWarehouseId,
        array $activeRetailIds,
    ) {
        if ($branchId !== null) {
            $branchIsActive = Branch::query()
                ->where('id', $branchId)
                ->where('status', BranchStatus::Active->value)
                ->exists();

            if (! $branchIsActive) {
                return collect();
            }

            return InventoryLot::query()
                ->where('book_edition_id', $editionId)
                ->where('branch_id', $branchId)
                ->whereRaw('remaining_quantity > reserved_quantity')
                ->orderBy('acquired_at', 'asc')
                ->orderBy('id', 'asc')
                ->get();
        }

        $activeBranchIds = $activeRetailIds;
        if ($centralWarehouseId !== null) {
            $activeBranchIds[] = $centralWarehouseId;
        }

        // Loại trừ hoàn toàn các lô thuộc chi nhánh đã ngừng hoạt động (`BranchStatus::Inactive`).
        $lots = InventoryLot::query()
            ->where('book_edition_id', $editionId)
            ->whereRaw('remaining_quantity > reserved_quantity')
            ->where(static function ($query) use ($activeBranchIds): void {
                $query->whereNull('branch_id');
                if ($activeBranchIds !== []) {
                    $query->orWhereIn('branch_id', $activeBranchIds);
                }
            })
            ->orderBy('acquired_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $activeRetailLookup = array_flip($activeRetailIds);

        return $lots->sortBy(static function (InventoryLot $lot) use ($centralWarehouseId, $activeRetailLookup): array {
            $tier = 2;
            if ($lot->branch_id !== null && $centralWarehouseId !== null && (int) $lot->branch_id === $centralWarehouseId) {
                $tier = 0;
            } elseif ($lot->branch_id !== null && isset($activeRetailLookup[(int) $lot->branch_id])) {
                $tier = 1;
            }

            return [
                $tier,
                $lot->acquired_at?->getTimestamp() ?? 0,
                (int) $lot->id,
            ];
        })->values();
    }

    /**
     * @param  list<OrderItemLotAllocation>  $allocations
     * @return array{cogs_vnd: ?int, has_unknown_cost: bool}
     */
    private function summarizeAllocationCogs(array $allocations): array
    {
        $total = 0;
        $hasUnknown = false;

        foreach ($allocations as $allocation) {
            if ($allocation->unit_cost_vnd === null) {
                $hasUnknown = true;
            } else {
                $total += (int) ($allocation->total_cost_vnd ?? ((int) $allocation->unit_cost_vnd * (int) $allocation->quantity));
            }
        }

        return [
            'cogs_vnd' => $hasUnknown ? null : $total,
            'has_unknown_cost' => $hasUnknown,
        ];
    }

    /**
     * @param  list<array{book_edition_id: int|string, quantity: int|string}>  $items
     * @return list<array{book_edition_id: int, quantity: int}>
     *
     * @throws DomainInvariantException
     */
    private function normalizeTransferItems(array $items): array
    {
        if ($items === []) {
            throw new DomainInvariantException(
                'Phiếu điều chuyển phải có ít nhất một phiên bản sách in.',
                'transfer.empty_items',
                422,
            );
        }

        $normalized = [];
        $seen = [];

        foreach ($items as $item) {
            $editionId = (int) ($item['book_edition_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($editionId <= 0 || $quantity <= 0) {
                throw new DomainInvariantException(
                    'Dòng sản phẩm điều chuyển không hợp lệ (phiên bản và số lượng phải lớn hơn 0).',
                    'transfer.invalid_item',
                    422,
                );
            }

            if (isset($seen[$editionId])) {
                throw new DomainInvariantException(
                    'Mỗi phiên bản sách chỉ được xuất hiện một lần trong cùng phiếu điều chuyển.',
                    'transfer.duplicate_edition',
                    422,
                );
            }

            $seen[$editionId] = true;
            $normalized[] = [
                'book_edition_id' => $editionId,
                'quantity' => $quantity,
            ];
        }

        return $normalized;
    }

    private function generateUniqueLotCode(string $prefix = 'LOT'): string
    {
        $datePart = now()->format('Ymd');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = sprintf('%s-%s-%s', $prefix, $datePart, strtoupper(Str::random(6)));
            if (! InventoryLot::query()->where('lot_code', $code)->exists()) {
                return $code;
            }
        }

        return sprintf('%s-%s-%s', $prefix, $datePart, strtoupper(Str::random(10)));
    }

    private function generateUniqueTransferCode(): string
    {
        $datePart = now()->format('Ymd');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = sprintf('TRF-%s-%04d', $datePart, random_int(1, 9999));
            if (! StockTransfer::query()->where('transfer_code', $code)->exists()) {
                return $code;
            }
        }

        return sprintf('TRF-%s-%s', $datePart, strtoupper(Str::random(6)));
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordTransferAuditLog(
        ?User $actor,
        string $actionName,
        StockTransfer $transfer,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        \DateTimeInterface $occurredAt,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $action = AuditAction::tryFrom($actionName) ?? AuditAction::InventoryAdjusted;

        AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'target_user_id' => null,
            'branch_id' => $transfer->source_branch_id,
            'action' => $action,
            'subject_type' => 'stock_transfer',
            'subject_id' => $transfer->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => Str::limit($reason, 255, ''),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ? Str::limit((string) request()->userAgent(), 255, '') : null,
            'occurred_at' => $occurredAt,
        ]);
    }
}
