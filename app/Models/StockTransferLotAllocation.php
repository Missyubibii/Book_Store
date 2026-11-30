<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chi tiết phân bổ lô FIFO trong một phiếu điều chuyển nội bộ (`stock_transfer_lot_allocations`).
 *
 * Lưu trữ liên kết giữa lô nguồn (`source_lot_id`) và lô đích (`destination_lot_id`),
 * bảo toàn nguyên vẹn `unit_cost_vnd`, `acquired_at` và `supplier_id` khi hàng di chuyển qua Kho trung tâm.
 */
class StockTransferLotAllocation extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'received_quantity' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'stock_transfer_id',
        'stock_transfer_item_id',
        'source_lot_id',
        'destination_lot_id',
        'book_edition_id',
        'supplier_id',
        'quantity',
        'received_quantity',
        'unit_cost_vnd',
        'acquired_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'received_quantity' => 'integer',
            'unit_cost_vnd' => 'integer',
            'acquired_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StockTransfer, $this>
     */
    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    /**
     * @return BelongsTo<StockTransferItem, $this>
     */
    public function stockTransferItem(): BelongsTo
    {
        return $this->belongsTo(StockTransferItem::class);
    }

    /**
     * @return BelongsTo<InventoryLot, $this>
     */
    public function sourceLot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'source_lot_id');
    }

    /**
     * @return BelongsTo<InventoryLot, $this>
     */
    public function destinationLot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class, 'destination_lot_id');
    }

    /**
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
