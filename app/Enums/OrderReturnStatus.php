<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái phiếu hoàn hàng / nhập trả kho từ đơn hàng (`order_returns.status`).
 */
enum OrderReturnStatus: string
{
    case Pending = 'pending';
    case Received = 'received';
    case Closed = 'closed';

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
        $key = 'enums.order_return_status.'.$this->value;
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Pending => 'Chờ tiếp nhận hoàn kho',
            self::Received => 'Đã tiếp nhận hoàn kho',
            self::Closed => 'Đã đóng phiếu hoàn',
        };
    }

    /**
     * Biến thể màu badge dùng với component `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Received => 'info',
            self::Closed => 'success',
        };
    }
}
