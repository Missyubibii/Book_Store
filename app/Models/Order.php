<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FulfillmentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Mô hình Đơn hàng khách hàng (`orders`).
 *
 * Quy tắc bảo mật & bất biến:
 * - Tuyệt đối KHÔNG gán hàng loạt `status`, `payment_status`, `grand_total_vnd` hay các trường
 *   tài chính/tồn kho từ dữ liệu biểu mẫu người dùng; mọi thay đổi trạng thái và tính tiền đều do
 *   `OrderService`, `OrderPaymentService` và `OrderInventoryService` điều phối.
 * - Mọi số tiền đều lưu trữ và tính toán bằng số nguyên VNĐ (`int`), không dùng số thực.
 */
class Order extends Model
{
    /**
     * Chỉ cho phép gán hàng loạt các trường thông tin nhận hàng / siêu dữ liệu an toàn.
     * Trạng thái đơn hàng, trạng thái thanh toán và tổng tiền được gán tường minh qua tầng dịch vụ.
     *
     * @var list<string>
     */
    protected $fillable = [
        'recipient_name',
        'recipient_phone',
        'recipient_email',
        'shipping_address',
        'pickup_branch_id',
        'pickup_branch_name_snapshot',
        'delivery_note',
        'cancel_reason',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'fulfillment_method' => FulfillmentMethod::class,
            'payment_method' => PaymentMethod::class,
            'payment_status' => PaymentStatus::class,
            'subtotal_vnd' => 'integer',
            'discount_vnd' => 'integer',
            'shipping_fee_vnd' => 'integer',
            'grand_total_vnd' => 'integer',
            'cogs_vnd' => 'integer',
            'has_unknown_cost' => 'boolean',
            'placed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'stock_deducted_at' => 'datetime',
            'stock_restored_at' => 'datetime',
        ];
    }

    /**
     * Tài khoản khách hàng đặt đơn.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Danh sách dòng sản phẩm đã chụp bất biến của đơn hàng.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /**
     * Lịch sử chuyển đổi trạng thái đơn hàng theo thứ tự thời gian.
     *
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderByDesc('occurred_at')->orderByDesc('id');
    }

    /**
     * Các bản ghi giao dịch thanh toán gắn với đơn hàng.
     *
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderByDesc('id');
    }

    /**
     * Bản ghi giao dịch thanh toán mới nhất của đơn hàng.
     *
     * @return HasOne<Payment, $this>
     */
    public function latestPayment(): HasOne
    {
        return $this->hasOne(Payment::class)->latestOfMany('id');
    }

    /**
     * Chi nhánh nhận hàng tại quầy (nếu chọn `branch_pickup`).
     *
     * @return BelongsTo<Branch, $this>
     */
    public function pickupBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'pickup_branch_id');
    }

    /**
     * Chi nhánh hoặc kho trung tâm được phân bổ xử lý xuất hàng cho đơn.
     *
     * @return BelongsTo<Branch, $this>
     */
    public function fulfillmentBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'fulfillment_branch_id');
    }

    /**
     * Các phân bổ lô hàng FIFO gắn với đơn hàng này.
     *
     * @return HasMany<OrderItemLotAllocation, $this>
     */
    public function lotAllocations(): HasMany
    {
        return $this->hasMany(OrderItemLotAllocation::class)->orderBy('id');
    }

    /**
     * Các hóa đơn thương mại nội bộ của đơn hàng.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class)->orderByDesc('id');
    }

    /**
     * Hóa đơn thương mại nội bộ mới nhất của đơn hàng.
     *
     * @return HasOne<Invoice, $this>
     */
    public function latestInvoice(): HasOne
    {
        return $this->hasOne(Invoice::class)->latestOfMany('id');
    }

    /**
     * Các vận đơn giao hàng gắn với đơn hàng.
     *
     * @return HasMany<Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class)->orderByDesc('id');
    }

    /**
     * Vận đơn giao hàng mới nhất của đơn hàng.
     *
     * @return HasOne<Shipment, $this>
     */
    public function latestShipment(): HasOne
    {
        return $this->hasOne(Shipment::class)->latestOfMany('id');
    }

    /**
     * Các phiếu hoàn hàng / nhập trả kho phát sinh từ đơn hàng.
     *
     * @return HasMany<OrderReturn, $this>
     */
    public function returns(): HasMany
    {
        return $this->hasMany(OrderReturn::class)->orderByDesc('id');
    }

    /**
     * Sổ cái biến động tồn kho phát sinh từ đơn hàng này.
     *
     * @return HasMany<InventoryMovement, $this>
     */
    public function inventoryMovements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class)->orderByDesc('occurred_at')->orderByDesc('id');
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

    /**
     * Kiểm tra khách hàng có thể tự hủy đơn hàng ở trạng thái hiện tại hay không.
     */
    public function canBeCancelledByCustomer(): bool
    {
        return $this->status === OrderStatus::PendingConfirmation;
    }

    /**
     * Kiểm tra đơn hàng có chứa ít nhất một phiên bản sách in hay không.
     */
    public function hasPrintedItems(): bool
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        return $items->contains(static fn (OrderItem $item): bool => $item->isPrinted());
    }

    /**
     * Kiểm tra đơn hàng có chứa ít nhất một phiên bản eBook hay không.
     */
    public function hasEbookItems(): bool
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();

        return $items->contains(static fn (OrderItem $item): bool => $item->isEbook());
    }
}
