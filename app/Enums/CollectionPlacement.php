<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Vị trí hiển thị công khai của bộ sưu tập sách trên cửa hàng (cột `book_collections.placement`).
 */
enum CollectionPlacement: string
{
    case Homepage = 'homepage';
    case Catalog = 'catalog';
    case BookDetail = 'book_detail';
    case AuthorPublisher = 'author_publisher';
    case All = 'all';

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
        return __('enums.collection_placement.'.$this->value);
    }
}
