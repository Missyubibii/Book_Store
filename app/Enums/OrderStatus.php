<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái vòng đời chuẩn hóa của đơn hàng (`orders.status`).
 *
 * Quy tắc chuyển trạng thái hợp lệ:
 * - `pending_confirmation` -> `confirmed` | `cancelled`
 * - `confirmed`            -> `processing` | `cancelled`
 * - `processing`           -> `shipping` | `cancelled`
 * - `shipping`             -> `delivered` | `delivery_failed`
 * - `delivered`            -> `completed` (yêu cầu trạng thái thanh toán đã xác nhận `paid`)
 * - `delivery_failed`      -> `cancelled`
 * - `completed`, `cancelled`: trạng thái kết thúc, không chuyển tiếp.
 */
enum OrderStatus: string
{
    case PendingConfirmation = 'pending_confirmation';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipping = 'shipping';
    case Delivered = 'delivered';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case DeliveryFailed = 'delivery_failed';

    /**
     * Danh sách giá trị chuỗi hợp lệ lưu trong cơ sở dữ liệu.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Nhãn hiển thị tiếng Việt chuẩn hóa.
     */
    public function label(): string
    {
        $key = 'enums.order_status.'.$this->value;
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::PendingConfirmation => 'Chờ xác nhận',
            self::Confirmed => 'Đã xác nhận',
            self::Processing => 'Đang chuẩn bị hàng',
            self::Shipping => 'Đang giao hàng',
            self::Delivered => 'Đã giao hàng',
            self::Completed => 'Hoàn tất',
            self::Cancelled => 'Đã hủy',
            self::DeliveryFailed => 'Giao hàng thất bại',
        };
    }

    /**
     * Các trạng thái kế tiếp hợp lệ từ trạng thái hiện tại.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::PendingConfirmation => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Cancelled],
            self::Processing => [self::Shipping, self::Cancelled],
            self::Shipping => [self::Delivered, self::DeliveryFailed],
            self::Delivered => [self::Completed],
            self::DeliveryFailed => [self::Cancelled],
            self::Completed, self::Cancelled => [],
        };
    }

    /**
     * Kiểm tra trạng thái hiện tại có được phép chuyển sang trạng thái đích hay không.
     */
    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * Biến thể màu badge dùng với component `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::PendingConfirmation => 'warning',
            self::Confirmed, self::Processing, self::Shipping => 'info',
            self::Delivered => 'brand',
            self::Completed => 'success',
            self::Cancelled, self::DeliveryFailed => 'danger',
        };
    }

    /**
     * Lớp CSS badge tương ứng cho giao diện quản trị và storefront.
     */
    public function badgeClass(): string
    {
        return match ($this->badgeVariant()) {
            'success' => 'bs-ad-status-badge-success',
            'warning' => 'bs-ad-status-badge-warning',
            'danger' => 'bs-ad-status-badge-danger',
            'info' => 'bs-ad-status-badge-info',
            'brand' => 'bs-ad-status-badge-brand',
            default => 'bs-ad-status-badge-neutral',
        };
    }
}
