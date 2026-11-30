<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái hóa đơn thương mại nội bộ của đơn hàng (`invoices.status`).
 *
 * Lưu ý nghiệp vụ:
 * - Hóa đơn thương mại nội bộ KHÔNG thay thế hóa đơn giá trị gia tăng / hóa đơn thuế điện tử.
 * - Hóa đơn đã phát hành không bao giờ bị xóa khỏi lịch sử; khi cần hủy sẽ chuyển sang `cancelled`.
 */
enum InvoiceStatus: string
{
    case Issued = 'issued';
    case Cancelled = 'cancelled';
    case Corrected = 'corrected';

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
        $key = 'enums.invoice_status.'.$this->value;
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Issued => 'Đã phát hành',
            self::Cancelled => 'Đã hủy',
            self::Corrected => 'Đã điều chỉnh',
        };
    }

    /**
     * Biến thể màu badge dùng với component `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Issued => 'success',
            self::Cancelled => 'danger',
            self::Corrected => 'warning',
        };
    }
}
