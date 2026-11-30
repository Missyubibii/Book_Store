<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mô hình Hóa đơn thương mại nội bộ của đơn hàng (`invoices`).
 *
 * Lưu ý nghiệp vụ:
 * - Bản ghi là biên nhận / hóa đơn thương mại nội bộ (`is_internal_commercial_receipt = true`),
 *   KHÔNG phải hóa đơn thuế điện tử theo quy định cơ quan thuế.
 * - Lưu ảnh chụp bất biến (snapshot) khách hàng, sản phẩm và số tiền nguyên VNĐ tại thời điểm phát hành.
 */
class Invoice extends Model
{
    protected $table = 'invoices';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'invoice_number',
        'order_id',
        'status',
        'is_internal_commercial_receipt',
        'currency',
        'subtotal_vnd',
        'discount_vnd',
        'shipping_fee_vnd',
        'grand_total_vnd',
        'customer_name_snapshot',
        'customer_phone_snapshot',
        'customer_email_snapshot',
        'billing_address_snapshot',
        'items_snapshot',
        'issued_by',
        'issued_at',
        'cancelled_by',
        'cancelled_at',
        'cancel_reason',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvoiceStatus::class,
            'is_internal_commercial_receipt' => 'boolean',
            'subtotal_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'shipping_fee_vnd' => 'integer',
            'grand_total_vnd' => 'integer',
            'items_snapshot' => 'array',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Đơn hàng gốc gắn với hóa đơn.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Nhân sự đã phát hành hóa đơn (nếu phát hành thủ công hoặc xác nhận đơn).
     *
     * @return BelongsTo<User, $this>
     */
    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    /**
     * Nhân sự đã hủy hóa đơn (nếu trạng thái là `cancelled`).
     *
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function formattedSubtotal(): string
    {
        return Formatters::formatVnd((int) $this->subtotal_vnd);
    }

    public function formattedDiscount(): string
    {
        return Formatters::formatVnd((int) $this->discount_vnd);
    }

    public function formattedShippingFee(): string
    {
        return Formatters::formatVnd((int) $this->shipping_fee_vnd);
    }

    public function formattedGrandTotal(): string
    {
        return Formatters::formatVnd((int) $this->grand_total_vnd);
    }
}
