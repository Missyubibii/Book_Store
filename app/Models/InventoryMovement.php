<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InventoryMovementType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mô hình Sổ cái biến động tồn kho sách in (bảng `inventory_movements`).
 *
 * Lưu trữ lịch sử trừ kho khi đặt hàng, hoàn kho khi hủy đơn và điều chỉnh thủ công
 * kèm ảnh chụp chính xác `stock_before` và `stock_after` tại thời điểm biến động.
 */
class InventoryMovement extends Model
{
    /**
     * Sổ cái sử dụng `occurred_at` làm mốc thời gian phát sinh nghiệp vụ.
     */
    public $timestamps = false;

    /**
     * @var string
     */
    protected $table = 'inventory_movements';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'book_edition_id',
        'order_id',
        'actor_id',
        'movement_type',
        'quantity_delta',
        'stock_before',
        'stock_after',
        'reason',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'movement_type' => InventoryMovementType::class,
            'quantity_delta' => 'integer',
            'stock_before' => 'integer',
            'stock_after' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * Phiên bản sách in chịu biến động tồn kho.
     *
     * Flow: `InventoryMovement` -> `BookEdition` (`inventory_movements.book_edition_id`).
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function bookEdition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class);
    }

    /**
     * Đơn hàng phát sinh biến động tồn kho (nếu có).
     *
     * Flow: `InventoryMovement` -> `Order` (`inventory_movements.order_id`).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Người dùng thực hiện hoặc kích hoạt biến động tồn kho (nếu có).
     *
     * Flow: `InventoryMovement` -> `User` (`inventory_movements.actor_id`).
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
