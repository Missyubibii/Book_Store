<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItemLotAllocation;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ trung tâm quản lý tồn kho vật lý nguyên tử trên `book_editions.stock_quantity`,
 * sổ cái biến động `inventory_movements` và nhật ký kiểm toán `audit_logs`.
 *
 * Luồng nghiệp vụ:
 * - Đặt hàng: `OrderService::placeOrder` -> `OrderInventoryService::deductForOrder` -> cập nhật nguyên tử
 *   `book_editions.stock_quantity` + ghi sổ `inventory_movements` + đánh dấu `orders.stock_deducted_at`.
 * - Hủy đơn: `OrderService::cancelByCustomer` / `cancelByAdmin` -> `OrderInventoryService::restoreForOrder`
 *   -> hoàn kho nguyên tử + ghi sổ `inventory_movements` + đánh dấu `orders.stock_restored_at`.
 * - Quản trị kho: `Admin\InventoryController` -> `receiveStock` / `issueStock` / `adjustStock` / `bulkReceiveStock`
 *   -> giao dịch nguyên tử + ghi `inventory_movements` + ghi `audit_logs` (`AuditAction::InventoryAdjusted`).
 *
 * Quy tắc bất biến:
 * - Chống bán vượt tồn kho và chống tồn kho âm bằng điều kiện nguyên tử ở tầng SQL (`WHERE stock_quantity >= ?`).
 * - Bất biến lũy đẳng (idempotency): không bao giờ trừ kho 2 lần hoặc hoàn kho 2 lần cho cùng một đơn hàng;
 *   hỗ trợ khóa chống gửi trùng `idempotencyKey` cho các thao tác kho quản trị.
 * - Phiên bản `ebook` không áp dụng tồn kho vật lý và bị từ chối trên mọi thao tác nhập/xuất/điều chỉnh.
 */
class OrderInventoryService
{
    public const MAX_STOCK_QUANTITY = 1000000;

    public const LOW_STOCK_THRESHOLD = 5;

    private const IDEMPOTENCY_TTL_SECONDS = 600;

    public function __construct(
        private ?WarehouseInventoryService $warehouseInventory = null,
    ) {}

    private function warehouse(): WarehouseInventoryService
    {
        return $this->warehouseInventory ??= app(WarehouseInventoryService::class);
    }

    /**
     * Trừ tồn kho vật lý nguyên tử cho các mục sách in trong đơn hàng.
     *
     * Bắt buộc thực thi trong giao dịch cơ sở dữ liệu (`DB::transaction`); nếu bất kỳ sản phẩm nào
     * không đủ tồn kho sẽ ném `DomainInvariantException` để hoàn tác toàn bộ đơn hàng.
     *
     * @throws DomainInvariantException
     */
    public function deductForOrder(Order $order, ?User $actor = null, ?int $branchId = null): void
    {
        DB::transaction(function () use ($order, $actor, $branchId): void {
            $freshOrder = Order::query()->find($order->id);
            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng để thực hiện trừ tồn kho.',
                    'order_not_found',
                    404,
                );
            }

            if ($freshOrder->stock_deducted_at !== null) {
                $order->stock_deducted_at = $freshOrder->stock_deducted_at;

                return;
            }

            $now = now();
            $items = $order->relationLoaded('items')
                ? $order->items
                : $freshOrder->items()->get();

            $printedEditionIds = [];
            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue === BookFormat::Printed->value && $item->book_edition_id !== null && (int) $item->quantity > 0) {
                    $printedEditionIds[] = (int) $item->book_edition_id;
                }
            }

            $useFifoLots = false;
            if ($printedEditionIds !== [] && Schema::hasTable('inventory_lots')) {
                $distinctEditions = array_values(array_unique($printedEditionIds));

                $trackedEditionIds = InventoryLot::query()
                    ->whereIn('book_edition_id', $distinctEditions)
                    ->distinct()
                    ->pluck('book_edition_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                $untrackedEditionIds = array_values(array_diff($distinctEditions, $trackedEditionIds));
                if ($untrackedEditionIds !== []) {
                    $untrackedEditions = BookEdition::query()
                        ->whereIn('id', $untrackedEditionIds)
                        ->where('stock_quantity', '>', 0)
                        ->get(['id', 'stock_quantity']);

                    foreach ($untrackedEditions as $untrackedEdition) {
                        $openingQty = (int) $untrackedEdition->stock_quantity;
                        if ($openingQty > 0) {
                            $this->warehouse()->createLot([
                                'book_edition_id' => (int) $untrackedEdition->id,
                                'branch_id' => null,
                                'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
                                'unit_cost_vnd' => null,
                                'original_quantity' => $openingQty,
                                'remaining_quantity' => $openingQty,
                                'acquired_at' => $now->copy()->subSecond(),
                                'notes' => 'Tự động kết chuyển tồn đầu kỳ trước khi phân bổ FIFO cho đơn hàng',
                            ]);
                        }
                    }
                }

                $lotTrackedCount = InventoryLot::query()
                    ->whereIn('book_edition_id', $distinctEditions)
                    ->distinct()
                    ->count('book_edition_id');

                $useFifoLots = $lotTrackedCount === count($distinctEditions);
            }

            if ($useFifoLots) {
                $result = $this->warehouse()->allocateFifoForOrder($freshOrder, $branchId, $actor);

                $freshOrder->stock_deducted_at = $now;
                $freshOrder->save();

                $order->stock_deducted_at = $now;
                if (Schema::hasColumn('orders', 'cogs_vnd')) {
                    $order->cogs_vnd = $result['cogs_vnd'];
                    $order->has_unknown_cost = $result['has_unknown_cost'];
                }

                return;
            }

            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                // Phiên bản eBook không áp dụng trừ tồn kho vật lý.
                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $quantity = (int) $item->quantity;
                if ($quantity <= 0) {
                    continue;
                }

                $editionId = (int) $item->book_edition_id;

                $affected = BookEdition::query()
                    ->where('id', $editionId)
                    ->where('stock_quantity', '>=', $quantity)
                    ->decrement('stock_quantity', $quantity);

                if ($affected === 0) {
                    $title = trim((string) ($item->book_title_snapshot ?? ''));
                    $editionLabel = trim((string) ($item->edition_label_snapshot ?? ''));
                    $displayName = $title !== ''
                        ? ($editionLabel !== '' ? sprintf('%s (%s)', $title, $editionLabel) : $title)
                        : sprintf('phiên bản #%d', $editionId);

                    throw new DomainInvariantException(
                        sprintf(
                            'Sản phẩm "%s" hiện không đủ tồn kho để đặt %d bản. Vui lòng kiểm tra lại giỏ hàng.',
                            $displayName,
                            $quantity,
                        ),
                        'insufficient_stock',
                        422,
                    );
                }

                $stockAfter = (int) BookEdition::query()
                    ->where('id', $editionId)
                    ->value('stock_quantity');
                $stockBefore = $stockAfter + $quantity;

                InventoryMovement::query()->create([
                    'book_edition_id' => $editionId,
                    'order_id' => (int) $freshOrder->id,
                    'actor_id' => $actor?->id,
                    'movement_type' => InventoryMovementType::OrderDeduction,
                    'quantity_delta' => -$quantity,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => sprintf('Trừ tồn kho cho đơn hàng %s', (string) $freshOrder->order_code),
                    'occurred_at' => $now,
                ]);
            }

            $freshOrder->stock_deducted_at = $now;
            if (
                $printedEditionIds !== []
                && Schema::hasColumn('orders', 'cogs_vnd')
                && Schema::hasColumn('orders', 'has_unknown_cost')
            ) {
                $freshOrder->has_unknown_cost = true;
                $freshOrder->cogs_vnd = null;
                $order->has_unknown_cost = true;
                $order->cogs_vnd = null;
            }
            $freshOrder->save();

            $order->stock_deducted_at = $now;
        });
    }

    /**
     * Hoàn tồn kho vật lý nguyên tử khi đơn hàng bị hủy.
     *
     * Đảm bảo bất biến lũy đẳng: chỉ hoàn kho đúng 1 lần nếu đơn đã từng trừ kho
     * (`stock_deducted_at !== null`) và chưa từng hoàn kho (`stock_restored_at === null`).
     *
     * @return bool `true` nếu đã hoàn kho thành công trong lần gọi này; `false` nếu đã hoàn trước đó hoặc chưa từng trừ kho.
     */
    public function restoreForOrder(Order $order, ?User $actor = null, string $reason = ''): bool
    {
        return DB::transaction(function () use ($order, $actor, $reason): bool {
            $freshOrder = Order::query()->find($order->id);
            if (
                $freshOrder === null
                || $freshOrder->stock_deducted_at === null
                || $freshOrder->stock_restored_at !== null
            ) {
                return false;
            }

            $now = now();

            // Khóa nguyên tử mốc hoàn kho để ngăn hoàn kho trùng lặp khi có yêu cầu hủy đồng thời.
            $claimed = Order::query()
                ->where('id', $freshOrder->id)
                ->whereNotNull('stock_deducted_at')
                ->whereNull('stock_restored_at')
                ->update(['stock_restored_at' => $now]);

            if ($claimed === 0) {
                return false;
            }

            $trimmedReason = trim($reason);
            $movementReason = $trimmedReason !== ''
                ? $trimmedReason
                : sprintf('Hoàn tồn kho do hủy đơn hàng %s', (string) $freshOrder->order_code);

            if (
                Schema::hasTable('order_item_lot_allocations')
                && OrderItemLotAllocation::query()->where('order_id', $freshOrder->id)->exists()
            ) {
                $this->warehouse()->restoreOrderLotAllocations(
                    order: $freshOrder,
                    receivingBranchId: null,
                    itemMaxQuantities: null,
                    actor: $actor,
                    reason: $movementReason,
                );

                $order->stock_restored_at = $now;

                return true;
            }

            $items = $freshOrder->items()->get();

            foreach ($items as $item) {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                if ($formatValue !== BookFormat::Printed->value || $item->book_edition_id === null) {
                    continue;
                }

                $quantity = (int) $item->quantity;
                if ($quantity <= 0) {
                    continue;
                }

                $editionId = (int) $item->book_edition_id;

                if (
                    Schema::hasTable('inventory_lots')
                    && InventoryLot::query()->where('book_edition_id', $editionId)->exists()
                ) {
                    $returnLot = $this->warehouse()->createLot([
                        'book_edition_id' => $editionId,
                        'branch_id' => null,
                        'origin_type' => InventoryLotOrigin::ReturnRestock,
                        'unit_cost_vnd' => null,
                        'original_quantity' => $quantity,
                        'remaining_quantity' => $quantity,
                        'acquired_at' => $now,
                        'notes' => $movementReason,
                    ]);

                    $stockAfter = $this->warehouse()->syncEditionProjection($editionId);
                    $stockBefore = $stockAfter - $quantity;

                    $this->warehouse()->createInventoryMovementRecord(
                        editionId: $editionId,
                        movementType: InventoryMovementType::OrderCancellationRestore,
                        quantityDelta: $quantity,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: $movementReason,
                        actorId: $actor?->id,
                        orderId: (int) $freshOrder->id,
                        branchId: null,
                        inventoryLotId: (int) $returnLot->id,
                        referenceType: 'order_restore_legacy',
                        referenceId: (int) $freshOrder->id,
                        occurredAt: $now,
                    );

                    continue;
                }

                $affected = BookEdition::query()
                    ->where('id', $editionId)
                    ->increment('stock_quantity', $quantity);

                if ($affected === 0) {
                    continue;
                }

                $stockAfter = (int) BookEdition::query()
                    ->where('id', $editionId)
                    ->value('stock_quantity');
                $stockBefore = $stockAfter - $quantity;

                InventoryMovement::query()->create([
                    'book_edition_id' => $editionId,
                    'order_id' => (int) $freshOrder->id,
                    'actor_id' => $actor?->id,
                    'movement_type' => InventoryMovementType::OrderCancellationRestore,
                    'quantity_delta' => $quantity,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stockAfter,
                    'reason' => $movementReason,
                    'occurred_at' => $now,
                ]);
            }

            $order->stock_restored_at = $now;

            return true;
        });
    }

    /**
     * Nhập kho vật lý nguyên tử cho một phiên bản sách in, ghi sổ `inventory_movements` và `audit_logs`.
     *
     * Entry point: `Admin\InventoryController::receive()` hoặc `OrderInventoryService::bulkReceiveStock()`
     *
     * @throws DomainInvariantException
     */
    public function receiveStock(
        BookEdition $edition,
        int $quantity,
        ?User $actor,
        string $reason,
        ?string $notes = null,
        ?string $idempotencyKey = null,
        ?int $branchId = null,
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new DomainInvariantException(
                'Số lượng nhập kho phải là số nguyên dương lớn hơn 0.',
                'inventory.invalid_quantity',
                422,
            );
        }

        if ($quantity > self::MAX_STOCK_QUANTITY) {
            throw new DomainInvariantException(
                sprintf('Số lượng nhập kho không được vượt quá giới hạn tối đa (%s cuốn).', number_format(self::MAX_STOCK_QUANTITY, 0, ',', '.')),
                'inventory.max_stock_exceeded',
                422,
            );
        }

        $cleanReason = $this->normalizeReason($reason);
        $cleanNotes = $this->normalizeNotes($notes);
        $cleanKey = $this->normalizeIdempotencyKey($idempotencyKey);

        if ($cleanKey !== null) {
            $cacheLockKey = "inv_idem:{$cleanKey}";
            $cacheResultKey = "inv_idem:movement:{$cleanKey}";

            if (! Cache::add($cacheLockKey, true, self::IDEMPOTENCY_TTL_SECONDS)) {
                $existingId = Cache::get($cacheResultKey);
                if (is_int($existingId)) {
                    $existingMovement = InventoryMovement::query()->find($existingId);
                    if ($existingMovement !== null) {
                        return $existingMovement;
                    }
                }

                throw new DomainInvariantException(
                    'Yêu cầu nhập kho này đã được xử lý hoặc đang được thực thi. Vui lòng tải lại trang để kiểm tra tồn kho mới nhất.',
                    'inventory.duplicate_submission',
                    409,
                );
            }
        }

        try {
            /** @var InventoryMovement $movement */
            $movement = DB::transaction(function () use ($edition, $quantity, $actor, $cleanReason, $cleanNotes, $branchId): InventoryMovement {
                $freshEdition = $this->resolvePhysicalEdition($edition->id);
                $currentStock = (int) $freshEdition->stock_quantity;

                if ($currentStock + $quantity > self::MAX_STOCK_QUANTITY) {
                    throw new DomainInvariantException(
                        sprintf(
                            'Tồn kho sau khi nhập (%s) vượt quá giới hạn tối đa cho phép (%s cuốn).',
                            number_format($currentStock + $quantity, 0, ',', '.'),
                            number_format(self::MAX_STOCK_QUANTITY, 0, ',', '.'),
                        ),
                        'inventory.max_stock_exceeded',
                        422,
                    );
                }

                $now = now();
                $createdLotId = null;
                $targetBranchId = null;

                if (Schema::hasTable('inventory_lots')) {
                    $targetBranchId = $branchId ?? $this->warehouse()->findActiveCentralWarehouseId();
                    $hasLots = InventoryLot::query()->where('book_edition_id', $freshEdition->id)->exists();

                    if (! $hasLots && $currentStock > 0) {
                        $this->warehouse()->createLot([
                            'book_edition_id' => $freshEdition->id,
                            'branch_id' => null,
                            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
                            'unit_cost_vnd' => null,
                            'original_quantity' => $currentStock,
                            'remaining_quantity' => $currentStock,
                            'acquired_at' => $now->copy()->subSecond(),
                            'notes' => 'Tự động kết chuyển tồn đầu kỳ trước khi ghi nhận lô nhập thủ công',
                        ]);
                    }

                    $newLot = $this->warehouse()->createLot([
                        'book_edition_id' => $freshEdition->id,
                        'branch_id' => $targetBranchId,
                        'origin_type' => InventoryLotOrigin::ManualReceipt,
                        'unit_cost_vnd' => null,
                        'original_quantity' => $quantity,
                        'remaining_quantity' => $quantity,
                        'acquired_at' => $now,
                        'notes' => $this->formatMovementReason($cleanReason, $cleanNotes),
                    ]);

                    $createdLotId = (int) $newLot->id;
                    $stockAfter = $this->warehouse()->syncEditionProjection((int) $freshEdition->id);
                    $stockBefore = $stockAfter - $quantity;

                    $movement = $this->warehouse()->createInventoryMovementRecord(
                        editionId: (int) $freshEdition->id,
                        movementType: InventoryMovementType::ManualReceipt,
                        quantityDelta: $quantity,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: $this->formatMovementReason($cleanReason, $cleanNotes),
                        actorId: $actor?->id,
                        orderId: null,
                        branchId: $targetBranchId,
                        inventoryLotId: $createdLotId,
                        referenceType: 'manual_receipt',
                        referenceId: $createdLotId,
                        occurredAt: $now,
                    );
                } else {
                    $affected = BookEdition::query()
                        ->where('id', $freshEdition->id)
                        ->where('format', BookFormat::Printed->value)
                        ->whereRaw('stock_quantity + ? <= ?', [$quantity, self::MAX_STOCK_QUANTITY])
                        ->increment('stock_quantity', $quantity);

                    if ($affected === 0) {
                        throw new DomainInvariantException(
                            'Không thể cập nhật nhập kho do tồn kho đã thay đổi đồng thời hoặc vượt giới hạn tối đa.',
                            'inventory.max_stock_exceeded',
                            422,
                        );
                    }

                    $stockAfter = (int) BookEdition::query()
                        ->where('id', $freshEdition->id)
                        ->value('stock_quantity');
                    $stockBefore = $stockAfter - $quantity;

                    $movement = InventoryMovement::query()->create([
                        'book_edition_id' => $freshEdition->id,
                        'order_id' => null,
                        'actor_id' => $actor?->id,
                        'movement_type' => InventoryMovementType::ManualReceipt,
                        'quantity_delta' => $quantity,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'reason' => $this->formatMovementReason($cleanReason, $cleanNotes),
                        'occurred_at' => $now,
                    ]);
                }

                $newValues = [
                    'stock_quantity' => $stockAfter,
                    'delta' => $quantity,
                    'movement_type' => InventoryMovementType::ManualReceipt->value,
                    'sku' => $freshEdition->sku,
                ];
                if ($cleanNotes !== null) {
                    $newValues['notes'] = $cleanNotes;
                }

                $this->recordInventoryAuditLog(
                    actor: $actor,
                    edition: $freshEdition,
                    oldValues: [
                        'stock_quantity' => $stockBefore,
                        'sku' => $freshEdition->sku,
                    ],
                    newValues: $newValues,
                    reason: $cleanReason,
                    occurredAt: $now,
                );

                $edition->stock_quantity = $stockAfter;

                return $movement;
            });

            if ($cleanKey !== null) {
                Cache::put("inv_idem:movement:{$cleanKey}", (int) $movement->id, self::IDEMPOTENCY_TTL_SECONDS);
            }

            return $movement;
        } catch (\Throwable $exception) {
            if ($cleanKey !== null) {
                Cache::forget("inv_idem:{$cleanKey}");
            }

            throw $exception;
        }
    }

    /**
     * Xuất kho vật lý nguyên tử cho một phiên bản sách in, ngăn tuyệt đối tồn kho âm.
     *
     * Entry point: `Admin\InventoryController::issue()`
     *
     * @throws DomainInvariantException
     */
    public function issueStock(
        BookEdition $edition,
        int $quantity,
        ?User $actor,
        string $reason,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new DomainInvariantException(
                'Số lượng xuất kho phải là số nguyên dương lớn hơn 0.',
                'inventory.invalid_quantity',
                422,
            );
        }

        if ($quantity > self::MAX_STOCK_QUANTITY) {
            throw new DomainInvariantException(
                sprintf('Số lượng xuất kho không được vượt quá giới hạn tối đa (%s cuốn).', number_format(self::MAX_STOCK_QUANTITY, 0, ',', '.')),
                'inventory.max_stock_exceeded',
                422,
            );
        }

        $cleanReason = $this->normalizeReason($reason);
        $cleanNotes = $this->normalizeNotes($notes);
        $cleanKey = $this->normalizeIdempotencyKey($idempotencyKey);

        if ($cleanKey !== null) {
            $cacheLockKey = "inv_idem:{$cleanKey}";
            $cacheResultKey = "inv_idem:movement:{$cleanKey}";

            if (! Cache::add($cacheLockKey, true, self::IDEMPOTENCY_TTL_SECONDS)) {
                $existingId = Cache::get($cacheResultKey);
                if (is_int($existingId)) {
                    $existingMovement = InventoryMovement::query()->find($existingId);
                    if ($existingMovement !== null) {
                        return $existingMovement;
                    }
                }

                throw new DomainInvariantException(
                    'Yêu cầu xuất kho này đã được xử lý hoặc đang được thực thi. Vui lòng tải lại trang để kiểm tra tồn kho mới nhất.',
                    'inventory.duplicate_submission',
                    409,
                );
            }
        }

        try {
            /** @var InventoryMovement $movement */
            $movement = DB::transaction(function () use ($edition, $quantity, $actor, $cleanReason, $cleanNotes): InventoryMovement {
                $freshEdition = $this->resolvePhysicalEdition($edition->id);
                $now = now();

                if (Schema::hasTable('inventory_lots') && InventoryLot::query()->where('book_edition_id', $freshEdition->id)->exists()) {
                    $this->deductFifoFromEditionLots((int) $freshEdition->id, $quantity, $freshEdition->sku);
                    $stockAfter = $this->warehouse()->syncEditionProjection((int) $freshEdition->id);
                    $stockBefore = $stockAfter + $quantity;

                    $movement = $this->warehouse()->createInventoryMovementRecord(
                        editionId: (int) $freshEdition->id,
                        movementType: InventoryMovementType::ManualIssue,
                        quantityDelta: -$quantity,
                        stockBefore: $stockBefore,
                        stockAfter: $stockAfter,
                        reason: $this->formatMovementReason($cleanReason, $cleanNotes),
                        actorId: $actor?->id,
                        orderId: null,
                        branchId: null,
                        inventoryLotId: null,
                        referenceType: 'manual_issue',
                        referenceId: null,
                        occurredAt: $now,
                    );
                } else {
                    $affected = BookEdition::query()
                        ->where('id', $freshEdition->id)
                        ->where('format', BookFormat::Printed->value)
                        ->where('stock_quantity', '>=', $quantity)
                        ->decrement('stock_quantity', $quantity);

                    if ($affected === 0) {
                        $availableStock = (int) BookEdition::query()
                            ->where('id', $freshEdition->id)
                            ->value('stock_quantity');

                        throw new DomainInvariantException(
                            sprintf(
                                'Số lượng xuất kho (%d) vượt quá tồn kho hiện có (%d) của phiên bản "%s". Không thể để tồn kho âm.',
                                $quantity,
                                $availableStock,
                                $freshEdition->sku !== '' ? $freshEdition->sku : '#'.$freshEdition->id,
                            ),
                            'inventory.insufficient_stock',
                            422,
                        );
                    }

                    $stockAfter = (int) BookEdition::query()
                        ->where('id', $freshEdition->id)
                        ->value('stock_quantity');
                    $stockBefore = $stockAfter + $quantity;

                    $movement = InventoryMovement::query()->create([
                        'book_edition_id' => $freshEdition->id,
                        'order_id' => null,
                        'actor_id' => $actor?->id,
                        'movement_type' => InventoryMovementType::ManualIssue,
                        'quantity_delta' => -$quantity,
                        'stock_before' => $stockBefore,
                        'stock_after' => $stockAfter,
                        'reason' => $this->formatMovementReason($cleanReason, $cleanNotes),
                        'occurred_at' => $now,
                    ]);
                }

                $newValues = [
                    'stock_quantity' => $stockAfter,
                    'delta' => -$quantity,
                    'movement_type' => InventoryMovementType::ManualIssue->value,
                    'sku' => $freshEdition->sku,
                ];
                if ($cleanNotes !== null) {
                    $newValues['notes'] = $cleanNotes;
                }

                $this->recordInventoryAuditLog(
                    actor: $actor,
                    edition: $freshEdition,
                    oldValues: [
                        'stock_quantity' => $stockBefore,
                        'sku' => $freshEdition->sku,
                    ],
                    newValues: $newValues,
                    reason: $cleanReason,
                    occurredAt: $now,
                );

                $edition->stock_quantity = $stockAfter;

                return $movement;
            });

            if ($cleanKey !== null) {
                Cache::put("inv_idem:movement:{$cleanKey}", (int) $movement->id, self::IDEMPOTENCY_TTL_SECONDS);
            }

            return $movement;
        } catch (\Throwable $exception) {
            if ($cleanKey !== null) {
                Cache::forget("inv_idem:{$cleanKey}");
            }

            throw $exception;
        }
    }

    /**
     * Điều chỉnh kiểm kê tồn kho về số lượng mục tiêu cho một phiên bản sách in.
     *
     * Trả về `null` (không ghi sổ cái và không ghi `AuditLog`) nếu số lượng mục tiêu trùng với tồn kho hiện có.
     * Sử dụng khóa lạc quan (`WHERE stock_quantity = $before`) để chống ghi đè đồng thời.
     *
     * Entry point: `Admin\InventoryController::adjust()`
     *
     * @throws DomainInvariantException
     */
    public function adjustStock(
        BookEdition $edition,
        int $targetQuantity,
        ?User $actor,
        string $reason,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): ?InventoryMovement {
        if ($targetQuantity < 0) {
            throw new DomainInvariantException(
                'Số lượng tồn kho mục tiêu không được nhỏ hơn 0.',
                'inventory.invalid_target_quantity',
                422,
            );
        }

        if ($targetQuantity > self::MAX_STOCK_QUANTITY) {
            throw new DomainInvariantException(
                sprintf('Số lượng tồn kho mục tiêu không được vượt quá giới hạn tối đa (%s cuốn).', number_format(self::MAX_STOCK_QUANTITY, 0, ',', '.')),
                'inventory.max_stock_exceeded',
                422,
            );
        }

        $cleanReason = $this->normalizeReason($reason);
        $cleanNotes = $this->normalizeNotes($notes);
        $cleanKey = $this->normalizeIdempotencyKey($idempotencyKey);

        if ($cleanKey !== null) {
            $cacheLockKey = "inv_idem:{$cleanKey}";
            $cacheResultKey = "inv_idem:movement:{$cleanKey}";

            if (! Cache::add($cacheLockKey, true, self::IDEMPOTENCY_TTL_SECONDS)) {
                $existingResult = Cache::get($cacheResultKey);
                if ($existingResult === 'noop') {
                    return null;
                }
                if (is_int($existingResult)) {
                    $existingMovement = InventoryMovement::query()->find($existingResult);
                    if ($existingMovement !== null) {
                        return $existingMovement;
                    }
                }

                throw new DomainInvariantException(
                    'Yêu cầu điều chỉnh tồn kho này đã được xử lý hoặc đang được thực thi. Vui lòng tải lại trang để kiểm tra tồn kho mới nhất.',
                    'inventory.duplicate_submission',
                    409,
                );
            }
        }

        try {
            /** @var InventoryMovement|null $movement */
            $movement = DB::transaction(function () use ($edition, $targetQuantity, $actor, $cleanReason, $cleanNotes): ?InventoryMovement {
                $freshEdition = $this->resolvePhysicalEdition($edition->id);
                $before = (int) $freshEdition->stock_quantity;

                if ($targetQuantity === $before) {
                    return null;
                }

                $delta = $targetQuantity - $before;
                $now = now();

                if (Schema::hasTable('inventory_lots') && InventoryLot::query()->where('book_edition_id', $freshEdition->id)->exists()) {
                    $lotBefore = $this->warehouse()->syncEditionProjection((int) $freshEdition->id);
                    if ($lotBefore !== $before) {
                        throw new DomainInvariantException(
                            'Tồn kho của phiên bản này đã thay đổi đồng thời bởi thao tác khác. Vui lòng tải lại trang và thực hiện kiểm kê lại.',
                            'inventory.concurrent_modification',
                            409,
                        );
                    }

                    if ($delta > 0) {
                        $this->warehouse()->createLot([
                            'book_edition_id' => $freshEdition->id,
                            'branch_id' => $this->warehouse()->findActiveCentralWarehouseId(),
                            'origin_type' => InventoryLotOrigin::ManualReceipt,
                            'unit_cost_vnd' => null,
                            'original_quantity' => $delta,
                            'remaining_quantity' => $delta,
                            'acquired_at' => $now,
                            'notes' => $this->formatMovementReason($cleanReason, $cleanNotes),
                        ]);
                    } else {
                        $this->deductFifoFromEditionLots((int) $freshEdition->id, abs($delta), $freshEdition->sku);
                    }

                    $stockAfter = $this->warehouse()->syncEditionProjection((int) $freshEdition->id);

                    $movement = $this->warehouse()->createInventoryMovementRecord(
                        editionId: (int) $freshEdition->id,
                        movementType: InventoryMovementType::ManualAdjustment,
                        quantityDelta: $delta,
                        stockBefore: $before,
                        stockAfter: $stockAfter,
                        reason: $this->formatMovementReason($cleanReason, $cleanNotes),
                        actorId: $actor?->id,
                        orderId: null,
                        branchId: null,
                        inventoryLotId: null,
                        referenceType: 'manual_adjustment',
                        referenceId: null,
                        occurredAt: $now,
                    );
                } else {
                    $affected = BookEdition::query()
                        ->where('id', $freshEdition->id)
                        ->where('format', BookFormat::Printed->value)
                        ->where('stock_quantity', $before)
                        ->update(['stock_quantity' => $targetQuantity]);

                    if ($affected === 0) {
                        throw new DomainInvariantException(
                            'Tồn kho của phiên bản này đã thay đổi đồng thời bởi thao tác khác. Vui lòng tải lại trang và thực hiện kiểm kê lại.',
                            'inventory.concurrent_modification',
                            409,
                        );
                    }

                    $movement = InventoryMovement::query()->create([
                        'book_edition_id' => $freshEdition->id,
                        'order_id' => null,
                        'actor_id' => $actor?->id,
                        'movement_type' => InventoryMovementType::ManualAdjustment,
                        'quantity_delta' => $delta,
                        'stock_before' => $before,
                        'stock_after' => $targetQuantity,
                        'reason' => $this->formatMovementReason($cleanReason, $cleanNotes),
                        'occurred_at' => $now,
                    ]);
                }

                $newValues = [
                    'stock_quantity' => $targetQuantity,
                    'delta' => $delta,
                    'movement_type' => InventoryMovementType::ManualAdjustment->value,
                    'sku' => $freshEdition->sku,
                ];
                if ($cleanNotes !== null) {
                    $newValues['notes'] = $cleanNotes;
                }

                $this->recordInventoryAuditLog(
                    actor: $actor,
                    edition: $freshEdition,
                    oldValues: [
                        'stock_quantity' => $before,
                        'sku' => $freshEdition->sku,
                    ],
                    newValues: $newValues,
                    reason: $cleanReason,
                    occurredAt: $now,
                );

                $edition->stock_quantity = $targetQuantity;

                return $movement;
            });

            if ($cleanKey !== null) {
                Cache::put(
                    "inv_idem:movement:{$cleanKey}",
                    $movement !== null ? (int) $movement->id : 'noop',
                    self::IDEMPOTENCY_TTL_SECONDS,
                );
            }

            return $movement;
        } catch (\Throwable $exception) {
            if ($cleanKey !== null) {
                Cache::forget("inv_idem:{$cleanKey}");
            }

            throw $exception;
        }
    }

    /**
     * Nhập kho hàng loạt nhiều phiên bản sách in trong MỘT giao dịch cơ sở dữ liệu nguyên tử.
     * Nếu bất kỳ mục nào không hợp lệ (ví dụ eBook, không tồn tại, vượt giới hạn), toàn bộ lô nhập sẽ hoàn tác.
     *
     * Entry point: `Admin\InventoryController::bulkReceive()`
     *
     * @param  list<array{book_edition_id: int|string, quantity: int|string}>  $items
     * @return list<InventoryMovement>
     *
     * @throws DomainInvariantException
     */
    public function bulkReceiveStock(
        array $items,
        ?User $actor,
        string $reason,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): array {
        if ($items === []) {
            throw new DomainInvariantException(
                'Danh sách nhập kho hàng loạt không được để trống.',
                'inventory.empty_bulk_items',
                422,
            );
        }

        $cleanReason = $this->normalizeReason($reason);
        $cleanNotes = $this->normalizeNotes($notes);
        $cleanKey = $this->normalizeIdempotencyKey($idempotencyKey);

        $normalizedItems = [];
        $seenEditionIds = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new DomainInvariantException(
                    'Dữ liệu dòng nhập kho hàng loạt không hợp lệ.',
                    'inventory.invalid_bulk_item',
                    422,
                );
            }

            $editionId = (int) ($item['book_edition_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($editionId <= 0) {
                throw new DomainInvariantException(
                    'Mã phiên bản sách trong danh sách nhập kho hàng loạt không hợp lệ.',
                    'inventory.invalid_edition',
                    422,
                );
            }

            if (isset($seenEditionIds[$editionId])) {
                throw new DomainInvariantException(
                    'Danh sách nhập kho hàng loạt chứa phiên bản sách bị trùng lặp. Vui lòng gộp số lượng cho cùng một phiên bản.',
                    'inventory.duplicate_bulk_edition',
                    422,
                );
            }

            if ($quantity <= 0 || $quantity > self::MAX_STOCK_QUANTITY) {
                throw new DomainInvariantException(
                    sprintf('Số lượng nhập kho phải nằm trong khoảng từ 1 đến %s cuốn.', number_format(self::MAX_STOCK_QUANTITY, 0, ',', '.')),
                    'inventory.invalid_quantity',
                    422,
                );
            }

            $seenEditionIds[$editionId] = true;
            $normalizedItems[] = [
                'book_edition_id' => $editionId,
                'quantity' => $quantity,
            ];
        }

        if ($cleanKey !== null) {
            $cacheLockKey = "inv_idem:{$cleanKey}";
            $cacheResultKey = "inv_idem:bulk:{$cleanKey}";

            if (! Cache::add($cacheLockKey, true, self::IDEMPOTENCY_TTL_SECONDS)) {
                $existingIds = Cache::get($cacheResultKey);
                if (is_array($existingIds) && $existingIds !== []) {
                    $existingMap = InventoryMovement::query()
                        ->whereIn('id', $existingIds)
                        ->get()
                        ->keyBy('id');

                    $ordered = [];
                    foreach ($existingIds as $id) {
                        $found = $existingMap->get((int) $id);
                        if ($found !== null) {
                            $ordered[] = $found;
                        }
                    }

                    if ($ordered !== []) {
                        return $ordered;
                    }
                }

                throw new DomainInvariantException(
                    'Yêu cầu nhập kho hàng loạt này đã được xử lý hoặc đang được thực thi. Vui lòng tải lại trang để kiểm tra tồn kho mới nhất.',
                    'inventory.duplicate_submission',
                    409,
                );
            }
        }

        try {
            /** @var list<InventoryMovement> $movements */
            $movements = DB::transaction(function () use ($normalizedItems, $actor, $cleanReason, $cleanNotes): array {
                $editionIds = array_column($normalizedItems, 'book_edition_id');
                $editions = BookEdition::query()
                    ->whereIn('id', $editionIds)
                    ->get()
                    ->keyBy('id');

                $createdMovements = [];

                foreach ($normalizedItems as $entry) {
                    /** @var BookEdition|null $edition */
                    $edition = $editions->get($entry['book_edition_id']);
                    if ($edition === null) {
                        throw new DomainInvariantException(
                            sprintf('Không tìm thấy phiên bản sách #%d trong hệ thống. Toàn bộ phiếu nhập đã được hoàn tác.', $entry['book_edition_id']),
                            'inventory.edition_not_found',
                            404,
                        );
                    }

                    $createdMovements[] = $this->receiveStock(
                        edition: $edition,
                        quantity: $entry['quantity'],
                        actor: $actor,
                        reason: $cleanReason,
                        notes: $cleanNotes,
                        idempotencyKey: null,
                    );
                }

                return $createdMovements;
            });

            if ($cleanKey !== null) {
                Cache::put(
                    "inv_idem:bulk:{$cleanKey}",
                    array_map(static fn (InventoryMovement $movement): int => (int) $movement->id, $movements),
                    self::IDEMPOTENCY_TTL_SECONDS,
                );
            }

            return $movements;
        } catch (\Throwable $exception) {
            if ($cleanKey !== null) {
                Cache::forget("inv_idem:{$cleanKey}");
            }

            throw $exception;
        }
    }

    /**
     * Tổng hợp chỉ số tồn kho sách in thực tế từ bảng `book_editions` (`format = printed`).
     *
     * @return array{
     *     total_physical_editions: int,
     *     total_available_units: int,
     *     out_of_stock_count: int,
     *     low_stock_count: int,
     *     low_stock_threshold: int
     * }
     */
    public function getOverviewMetrics(): array
    {
        $stats = BookEdition::query()
            ->where('format', BookFormat::Printed->value)
            ->selectRaw(
                'COUNT(*) as total_physical_editions, '
                .'COALESCE(SUM(stock_quantity), 0) as total_available_units, '
                .'SUM(CASE WHEN stock_quantity <= 0 THEN 1 ELSE 0 END) as out_of_stock_count, '
                .'SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= ? THEN 1 ELSE 0 END) as low_stock_count',
                [self::LOW_STOCK_THRESHOLD],
            )
            ->first();

        return [
            'total_physical_editions' => (int) ($stats?->total_physical_editions ?? 0),
            'total_available_units' => (int) ($stats?->total_available_units ?? 0),
            'out_of_stock_count' => (int) ($stats?->out_of_stock_count ?? 0),
            'low_stock_count' => (int) ($stats?->low_stock_count ?? 0),
            'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
        ];
    }

    /**
     * Phân trang danh sách phiên bản sách in kèm tìm kiếm và lọc theo tình trạng tồn kho, địa điểm kho.
     *
     * @param  array{search?: string, stock_status?: string, branch_id?: int|string|null}  $filters
     */
    public function paginatePhysicalEditions(array $filters = [], int $perPage = 15, string $pageName = 'page'): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $stockStatus = trim((string) ($filters['stock_status'] ?? 'all'));
        $rawBranchId = $filters['branch_id'] ?? null;
        $isUnallocated = $rawBranchId === 'unallocated';
        $branchId = ! $isUnallocated && is_numeric($rawBranchId) && (int) $rawBranchId > 0
            ? (int) $rawBranchId
            : null;
        $hasLotsTable = ($isUnallocated || $branchId !== null) && Schema::hasTable('inventory_lots');

        return BookEdition::query()
            ->with(['book.authors', 'book.publisher'])
            ->where('format', BookFormat::Printed->value)
            ->when($hasLotsTable && $branchId !== null, static function (Builder $query) use ($branchId): void {
                $query->whereIn('id', InventoryLot::query()
                    ->select('book_edition_id')
                    ->where('branch_id', $branchId));
            })
            ->when($hasLotsTable && $isUnallocated, static function (Builder $query): void {
                $query->whereIn('id', InventoryLot::query()
                    ->select('book_edition_id')
                    ->whereNull('branch_id')
                    ->where('remaining_quantity', '>', 0));
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $nested) use ($like): void {
                    $nested->where('sku', 'like', $like)
                        ->orWhere('isbn', 'like', $like)
                        ->orWhere('edition_label', 'like', $like)
                        ->orWhereHas('book', static function (Builder $bookQuery) use ($like): void {
                            $bookQuery->where('title', 'like', $like)
                                ->orWhereHas('authors', static function (Builder $authorQuery) use ($like): void {
                                    $authorQuery->where('name', 'like', $like);
                                });
                        });
                });
            })
            ->when($stockStatus === 'out_of_stock', static function (Builder $query): void {
                $query->where('stock_quantity', '<=', 0);
            })
            ->when($stockStatus === 'low_stock', static function (Builder $query): void {
                $query->where('stock_quantity', '>', 0)
                    ->where('stock_quantity', '<=', self::LOW_STOCK_THRESHOLD);
            })
            ->when($stockStatus === 'in_stock', static function (Builder $query): void {
                $query->where('stock_quantity', '>', 0);
            })
            ->orderBy('stock_quantity', 'asc')
            ->orderByDesc('updated_at')
            ->orderBy('id', 'asc')
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    /**
     * Phân trang sổ cái biến động tồn kho (`inventory_movements`) kèm lọc theo phiên bản, loại biến động và từ khóa.
     *
     * @param  array{edition_id?: int|string, movement_type?: string, search?: string}  $filters
     */
    public function paginateMovements(array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $editionId = (int) ($filters['edition_id'] ?? 0);
        $movementType = trim((string) ($filters['movement_type'] ?? ''));
        $search = trim((string) ($filters['search'] ?? ''));

        return InventoryMovement::query()
            ->with(['bookEdition.book', 'order', 'actor'])
            ->when($editionId > 0, static function (Builder $query) use ($editionId): void {
                $query->where('book_edition_id', $editionId);
            })
            ->when($movementType !== '' && InventoryMovementType::tryFrom($movementType) !== null, static function (Builder $query) use ($movementType): void {
                $query->where('movement_type', $movementType);
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $nested) use ($like): void {
                    $nested->where('reason', 'like', $like)
                        ->orWhereHas('bookEdition', static function (Builder $editionQuery) use ($like): void {
                            $editionQuery->where('sku', 'like', $like)
                                ->orWhereHas('book', static function (Builder $bookQuery) use ($like): void {
                                    $bookQuery->where('title', 'like', $like);
                                });
                        })
                        ->orWhereHas('order', static function (Builder $orderQuery) use ($like): void {
                            $orderQuery->where('order_code', 'like', $like);
                        });
                });
            })
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Tải bản ghi `BookEdition` mới nhất từ CSDL và xác thực bắt buộc là phiên bản sách in (`printed`).
     *
     * @throws DomainInvariantException
     */
    private function resolvePhysicalEdition(int $editionId): BookEdition
    {
        /** @var BookEdition|null $freshEdition */
        $freshEdition = BookEdition::query()->find($editionId);

        if ($freshEdition === null) {
            throw new DomainInvariantException(
                'Không tìm thấy phiên bản sách trong hệ thống.',
                'inventory.edition_not_found',
                404,
            );
        }

        if (! $freshEdition->isPrinted()) {
            throw new DomainInvariantException(
                'Phiên bản eBook không áp dụng tồn kho vật lý; chỉ hỗ trợ nhập, xuất và điều chỉnh tồn kho cho phiên bản sách in.',
                'inventory.ebook_not_supported',
                422,
            );
        }

        return $freshEdition;
    }

    /**
     * Ghi nhận nhật ký kiểm toán tập trung (`audit_logs`) trong cùng giao dịch CSDL.
     *
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    private function recordInventoryAuditLog(
        ?User $actor,
        BookEdition $edition,
        array $oldValues,
        array $newValues,
        string $reason,
        \DateTimeInterface $occurredAt,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'target_user_id' => null,
            'branch_id' => null,
            'action' => AuditAction::InventoryAdjusted,
            'subject_type' => 'book_edition',
            'subject_id' => $edition->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ? Str::limit((string) request()->userAgent(), 255, '') : null,
            'occurred_at' => $occurredAt,
        ]);
    }

    /**
     * Chuẩn hóa lý do thao tác tồn kho (bắt buộc không rỗng).
     *
     * @throws DomainInvariantException
     */
    private function normalizeReason(string $reason): string
    {
        $trimmed = trim($reason);
        if ($trimmed === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập lý do thực hiện thao tác tồn kho.',
                'inventory.reason_required',
                422,
            );
        }

        return Str::limit($trimmed, 255, '');
    }

    private function normalizeNotes(?string $notes): ?string
    {
        if ($notes === null) {
            return null;
        }

        $trimmed = trim($notes);
        if ($trimmed === '') {
            return null;
        }

        return Str::limit($trimmed, 500, '');
    }

    private function normalizeIdempotencyKey(?string $idempotencyKey): ?string
    {
        if ($idempotencyKey === null) {
            return null;
        }

        $trimmed = trim($idempotencyKey);
        if ($trimmed === '') {
            return null;
        }

        return Str::limit($trimmed, 120, '');
    }

    private function formatMovementReason(string $cleanReason, ?string $cleanNotes): string
    {
        if ($cleanNotes === null) {
            return $cleanReason;
        }

        return Str::limit("{$cleanReason} — {$cleanNotes}", 255, '');
    }

    /**
     * Trừ tồn kho theo thứ tự FIFO `(acquired_at ASC, id ASC)` trên các lô của một phiên bản sách in.
     *
     * @throws DomainInvariantException
     */
    private function deductFifoFromEditionLots(int $editionId, int $quantity, string $sku): void
    {
        $needed = $quantity;
        $lots = InventoryLot::query()
            ->where('book_edition_id', $editionId)
            ->whereRaw('remaining_quantity > reserved_quantity')
            ->orderBy('acquired_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        foreach ($lots as $lot) {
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
                    'Tồn kho lô FIFO đã thay đổi đồng thời. Vui lòng thử lại.',
                    'inventory.insufficient_stock',
                    422,
                );
            }

            $needed -= $take;
        }

        if ($needed > 0) {
            $availableStock = $this->warehouse()->getEditionAvailability($editionId);

            throw new DomainInvariantException(
                sprintf(
                    'Số lượng xuất kho (%d) vượt quá tồn kho hiện có (%d) của phiên bản "%s". Không thể để tồn kho âm.',
                    $quantity,
                    $availableStock,
                    $sku !== '' ? $sku : '#'.$editionId,
                ),
                'inventory.insufficient_stock',
                422,
            );
        }
    }
}
