<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Chi tiết phân bổ lô tồn kho FIFO cho từng dòng sản phẩm của đơn hàng (`order_item_lot_allocations`).
 *
 * Là căn cứ duy nhất để tính giá vốn hàng bán (COGS) chính xác theo FIFO và hoàn kho
 * đúng lô gốc (không hoàn vượt quá số lượng đã xuất) khi hủy đơn hoặc nhận hàng hoàn trả bán lại được.
 */
class OrderItemLotAllocation extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'restored_quantity' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'order_item_id',
        'book_edition_id',
        'inventory_lot_id',
        'branch_id',
        'quantity',
        'restored_quantity',
        'unit_cost_vnd',
        'total_cost_vnd',
        'allocated_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'restored_quantity' => 'integer',
            'unit_cost_vnd' => 'integer',
            'total_cost_vnd' => 'integer',
            'allocated_at' => 'datetime',
        ];
    }

    /**
     * Số lượng còn có thể hoàn trả về kho từ phân bổ này (`max(0, quantity - restored_quantity)`).
     */
    public function restorableQuantity(): int
    {
        return max(0, (int) $this->quantity - (int) $this->restored_quantity);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<OrderItem, $this>
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    /**
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * @return BelongsTo<InventoryLot, $this>
     */
    public function inventoryLot(): BelongsTo
    {
        return $this->belongsTo(InventoryLot::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
