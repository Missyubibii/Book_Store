<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Liên kết tài khoản người dùng (`users`) với một Nhà cung cấp cụ thể (`supplier_users`).
 *
 * Bảo đảm cách ly dữ liệu: tài khoản đại diện chỉ được xem/cập nhật báo giá và xác nhận
 * đơn đặt mua thuộc đúng nhà cung cấp đang hoạt động mà mình được gắn.
 */
class SupplierUser extends Model
{
    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'role_label' => 'representative',
        'is_active' => true,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'supplier_id',
        'user_id',
        'role_label',
        'is_active',
        'assigned_by',
        'assigned_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'assigned_at' => 'datetime',
        ];
    }

    /**
     * Nhà cung cấp được liên kết.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Tài khoản người dùng đại diện.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Quản trị viên đã gán liên kết.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
