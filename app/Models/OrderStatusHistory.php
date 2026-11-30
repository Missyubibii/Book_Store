<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lịch sử chuyển đổi trạng thái đơn hàng (`order_status_histories`).
 */
class OrderStatusHistory extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'actor_id',
        'actor_type',
        'note',
        'occurred_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_status' => OrderStatus::class,
            'to_status' => OrderStatus::class,
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * Đơn hàng gắn với sự kiện chuyển trạng thái.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Tài khoản đã thực hiện thay đổi trạng thái (khách hàng hoặc quản trị viên).
     *
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * Nhãn tiếng Việt mô tả loại tác nhân thực hiện.
     */
    public function actorTypeLabel(): string
    {
        return match ($this->actor_type) {
            'customer' => 'Khách hàng',
            'admin' => 'Quản trị viên',
            default => 'Hệ thống',
        };
    }
}
