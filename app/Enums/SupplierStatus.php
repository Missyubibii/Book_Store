<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái hoạt động của Nhà cung cấp (`suppliers.status`).
 */
enum SupplierStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';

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
        $key = 'enums.supplier_status.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Active => 'Đang hợp tác',
            self::Inactive => 'Tạm ngừng hợp tác',
        };
    }

    /**
     * Biến thể màu huy hiệu dùng với `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Inactive => 'neutral',
        };
    }
}
