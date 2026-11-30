<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mô hình Giao dịch thanh toán của đơn hàng (bảng `payments`).
 *
 * Quy tắc bất biến:
 * - Một đơn hàng có thể phát sinh một hoặc nhiều bản ghi thanh toán theo vòng đời nghiệp vụ.
 * - Mọi số tiền (`expected_amount_vnd`, `paid_amount_vnd`) luôn lưu dạng số nguyên VNĐ.
 * - Trạng thái thanh toán (`status`) được quản lý tập trung qua `OrderPaymentService`.
 */
class Payment extends Model
{
    /**
     * @var string
     */
    protected $table = 'payments';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'payment_code',
        'idempotency_key',
        'provider_name',
        'provider_transaction_ref',
        'method',
        'status',
        'expected_amount_vnd',
        'paid_amount_vnd',
        'currency',
        'confirmed_by',
        'confirmed_at',
        'reconciliation_status',
        'reconciled_by',
        'reconciled_at',
        'collection_reference',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'expected_amount_vnd' => 'integer',
            'paid_amount_vnd' => 'integer',
            'confirmed_at' => 'datetime',
            'reconciled_at' => 'datetime',
        ];
    }

    /**
     * Đơn hàng gắn với giao dịch thanh toán này.
     *
     * Flow: `Payment` -> `Order` (`payments.order_id`).
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Nhân sự quản trị đã xác nhận thu tiền (ví dụ xác nhận thu COD).
     *
     * Flow: `Payment` -> `User` (`payments.confirmed_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Nhân sự quản trị đã thực hiện đối soát giao dịch COD.
     *
     * Flow: `Payment` -> `User` (`payments.reconciled_by`).
     *
     * @return BelongsTo<User, $this>
     */
    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    /**
     * Định dạng số tiền dự kiến phải thu theo chuẩn VNĐ (`150.000 ₫`).
     */
    public function formattedExpectedAmount(): string
    {
        return Formatters::formatVnd((int) $this->expected_amount_vnd);
    }

    /**
     * Định dạng số tiền thực thu theo chuẩn VNĐ (`150.000 ₫`).
     */
    public function formattedPaidAmount(): string
    {
        return Formatters::formatVnd((int) $this->paid_amount_vnd);
    }
}
