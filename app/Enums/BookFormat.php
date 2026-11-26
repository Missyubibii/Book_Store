<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Định dạng bán hàng của một phiên bản sách (`book_editions.format`).
 *
 * Quy tắc nghiệp vụ:
 * - Một tác phẩm có thể sở hữu đồng thời nhiều phiên bản sách in (`printed`) và sách điện tử (`ebook`).
 * - Hai định dạng dùng chung thông tin tác phẩm nhưng khác biệt về thuộc tính vật lý và quy tắc giao nhận/bản quyền.
 */
enum BookFormat: string
{
    case Printed = 'printed';
    case Ebook = 'ebook';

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
     * Nhãn hiển thị tiếng Việt chuẩn hóa cho định dạng phiên bản.
     */
    public function label(): string
    {
        return __('enums.book_format.'.$this->value);
    }

    /**
     * Biến thể màu badge tương ứng trong giao diện quản trị.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Printed => 'info',
            self::Ebook => 'success',
        };
    }
}
