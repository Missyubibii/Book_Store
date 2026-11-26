<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái vòng đời của bộ sưu tập sách (cột `book_collections.status`).
 *
 * Chỉ các bộ sưu tập ở trạng thái `published` mới được phép hiển thị công khai trên cửa hàng.
 */
enum CollectionStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Published = 'published';
    case Hidden = 'hidden';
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
     * Nhãn hiển thị tiếng Việt chuẩn hóa từ `lang/vi/enums.php`.
     */
    public function label(): string
    {
        return __('enums.collection_status.'.$this->value);
    }

    /**
     * Kiểm tra chuyển đổi trạng thái hợp lệ trong vòng đời quản trị bộ sưu tập.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        return match ($this) {
            self::Draft => in_array($next, [self::PendingReview, self::Published, self::Hidden, self::Archived], true),
            self::PendingReview => in_array($next, [self::Draft, self::Published, self::Hidden, self::Archived], true),
            self::Published => in_array($next, [self::Hidden, self::Archived, self::PendingReview], true),
            self::Hidden => in_array($next, [self::Published, self::Draft, self::Archived], true),
            self::Archived => in_array($next, [self::Draft, self::Hidden], true),
        };
    }

    /**
     * Biến thể màu nhãn trạng thái tương thích `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::PendingReview => 'warning',
            self::Published => 'success',
            self::Hidden => 'info',
            self::Archived => 'danger',
        };
    }
}
