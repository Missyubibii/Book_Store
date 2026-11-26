<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Loại hình vận hành của bộ sưu tập sách (cột `book_collections.type`).
 */
enum CollectionType: string
{
    case Manual = 'manual';
    case RuleBased = 'rule_based';
    case AiProposed = 'ai_proposed';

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
        return __('enums.collection_type.'.$this->value);
    }
}
