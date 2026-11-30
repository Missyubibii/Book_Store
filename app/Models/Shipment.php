<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ShipmentStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Vận đơn giao hàng vật lý (`shipments`).
 *
 * Quy tắc bất biến:
 * - Vận đơn chỉ được tạo khi đơn hàng không còn bị chặn gom hàng (`consolidation_status !== 'pending_consolidation'`).
 * - Giao hàng thất bại (`delivery_failed`) KHÔNG tự động hoàn tồn kho cho đến khi kho tiếp nhận hàng hoàn qua `OrderReturn`.
 */
class Shipment extends Model
{
    protected $table = 'shipments';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'shipment_code',
        'order_id',
        'branch_id',
        'status',
        'carrier_name',
        'tracking_number',
        'recipient_name_snapshot',
        'recipient_phone_snapshot',
        'shipping_address_snapshot',
        'cod_amount_vnd',
        'created_by',
        'dispatched_by',
        'dispatched_at',
        'delivered_at',
        'failed_at',
        'returned_at',
        'failure_reason',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'cod_amount_vnd' => 'integer',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    /**
     * Đơn hàng gắn với vận đơn.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Chi nhánh / kho xuất vận đơn.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Nhân sự tạo vận đơn.
     *
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Nhân sự xác nhận bàn giao cho đơn vị vận chuyển.
     *
     * @return BelongsTo<User, $this>
     */
    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by');
    }

    /**
     * Các phiếu hoàn hàng gắn với vận đơn này.
     *
     * @return HasMany<OrderReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class)->orderByDesc('id');
    }

    public function formattedCodAmount(): string
    {
        return Formatters::formatVnd((int) $this->cod_amount_vnd);
    }
}
