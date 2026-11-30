<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái phiếu điều chuyển tồn kho nội bộ giữa Kho trung tâm và các Chi nhánh (`stock_transfers.status`).
 *
 * Luồng chuyển trạng thái hợp lệ:
 * - `draft` -> `approved` | `cancelled`
 * - `approved` -> `in_transit` | `cancelled`
 * - `in_transit` -> `received` (tuyệt đối không hủy âm thầm khi hàng đã rời kho xuất)
 * - `received`, `cancelled` -> trạng thái kết thúc
 */
enum StockTransferStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case InTransit = 'in_transit';
    case Received = 'received';
    case Cancelled = 'cancelled';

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
     * Nhãn hiển thị tiếng Việt chuẩn hóa từ `lang/vi/enums.php` (có fallback tiếng Việt an toàn).
     */
    public function label(): string
    {
        $key = 'enums.stock_transfer_status.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Draft => 'Bản nháp',
            self::Approved => 'Đã duyệt',
            self::InTransit => 'Đang vận chuyển',
            self::Received => 'Đã nhận đủ',
            self::Cancelled => 'Đã hủy',
        };
    }

    /**
     * Biến thể huy hiệu giao diện cho từng trạng thái phiếu điều chuyển.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Approved => 'info',
            self::InTransit => 'warning',
            self::Received => 'success',
            self::Cancelled => 'danger',
        };
    }
}
