<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái thanh toán của đơn hàng và giao dịch thanh toán (`orders.payment_status`, `payments.status`).
 *
 * Trạng thái thanh toán luôn tách biệt độc lập khỏi trạng thái giao vận (`OrderStatus`)
 * và quyền truy cập nội dung số (eBook entitlement).
 */
enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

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
     * Nhãn hiển thị tiếng Việt chuẩn hóa từ `lang/vi/enums.php`.
     */
    public function label(): string
    {
        $key = 'enums.payment_status.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Unpaid => 'Chưa thanh toán',
            self::Paid => 'Đã thanh toán',
            self::Failed => 'Thanh toán thất bại',
            self::Cancelled => 'Đã hủy',
            self::Refunded => 'Đã hoàn tiền',
        };
    }

    /**
     * Biến thể màu nhãn trạng thái tương thích `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Unpaid => 'warning',
            self::Paid => 'success',
            self::Failed => 'danger',
            self::Cancelled => 'neutral',
            self::Refunded => 'info',
        };
    }

    /**
     * Lớp CSS badge Liquid White dùng trực tiếp cho giao diện quản trị và khách hàng.
     */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Unpaid => 'bs-ad-status-badge-warning',
            self::Paid => 'bs-ad-status-badge-success',
            self::Failed => 'bs-ad-status-badge-danger',
            self::Cancelled => 'bs-ad-status-badge-neutral',
            self::Refunded => 'bs-ad-status-badge-info',
        };
    }
}
