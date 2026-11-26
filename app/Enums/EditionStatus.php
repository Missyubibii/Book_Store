<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái kinh doanh của từng phiên bản sách (`book_editions.status`).
 *
 * Quy tắc nghiệp vụ:
 * - Phiên bản `active` được phép hiển thị giá bán và mở bán khi tác phẩm ở trạng thái `published`.
 * - Phiên bản `inactive` tạm ẩn khỏi lựa chọn mua nhưng vẫn giữ toàn vẹn dữ liệu lịch sử.
 */
enum EditionStatus: string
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
     * Nhãn hiển thị tiếng Việt chuẩn hóa cho trạng thái phiên bản.
     */
    public function label(): string
    {
        return __('enums.edition_status.'.$this->value);
    }
}
