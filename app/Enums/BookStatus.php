<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái phát hành của tác phẩm sách (`books.status`).
 *
 * Quy tắc nghiệp vụ:
 * - Chỉ tác phẩm ở trạng thái `published` mới được phép hiển thị công khai trên storefront.
 * - `draft` dùng khi biên tập nội dung chưa hoàn thiện; `archived` dùng khi ngừng kinh doanh nhưng giữ lịch sử.
 */
enum BookStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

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
     * Nhãn hiển thị tiếng Việt chuẩn hóa cho trạng thái tác phẩm.
     */
    public function label(): string
    {
        return __('enums.book_status.'.$this->value);
    }

    /**
     * Biến thể màu badge tương ứng trong giao diện quản trị.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Published => 'success',
            self::Draft => 'warning',
            self::Archived => 'neutral',
        };
    }
}
