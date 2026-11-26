<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái rà soát của đề xuất cập nhật bộ sưu tập sách (cột `book_collection_proposals.status`).
 */
enum CollectionProposalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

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
        return __('enums.collection_proposal_status.'.$this->value);
    }

    /**
     * Biến thể màu nhãn trạng thái tương thích `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Approved => 'success',
            self::Rejected => 'danger',
        };
    }
}
