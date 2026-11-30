<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderReturnStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mô hình Phiếu hoàn hàng / nhập trả kho (`order_returns`).
 *
 * Quy tắc bất biến:
 * - Phân tách minh bạch số lượng bán lại được (`sellable_quantity`) và số lượng hư hỏng (`damaged_quantity`).
 * - Chỉ `sellable_quantity` được hoàn trả vào tồn kho khả dụng (theo lô FIFO gốc); `damaged_quantity` không cộng lại vào tồn bán.
 */
class OrderReturn extends Model
{
    protected $table = 'order_returns';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'return_code',
        'order_id',
        'shipment_id',
        'receiving_branch_id',
        'status',
        'sellable_quantity',
        'damaged_quantity',
        'reason',
        'received_by',
        'received_at',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderReturnStatus::class,
            'sellable_quantity' => 'integer',
            'damaged_quantity' => 'integer',
            'received_at' => 'datetime',
        ];
    }

    /**
     * Đơn hàng phát sinh hoàn trả.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Vận đơn hoàn trả (nếu có).
     *
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * Chi nhánh hoặc kho trung tâm tiếp nhận hàng hoàn.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function receivingBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'receiving_branch_id');
    }

    /**
     * Nhân sự tiếp nhận và kiểm đếm hàng hoàn.
     *
     * @return BelongsTo<User, $this>
     */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /**
     * Tổng số lượng hàng đã tiếp nhận trên phiếu hoàn (bán lại được + hư hỏng).
     */
    public function totalQuantity(): int
    {
        return (int) $this->sellable_quantity + (int) $this->damaged_quantity;
    }
}
