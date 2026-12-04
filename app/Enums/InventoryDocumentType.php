<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Loại chứng từ kho đặc biệt có kiểm soát phê duyệt và ghi sổ.
 */
enum InventoryDocumentType: string
{
    case ExceptionalReceipt = 'exceptional_receipt';
    case ExceptionalIssue = 'exceptional_issue';
    case InventoryCount = 'inventory_count';

    public function label(): string
    {
        return match ($this) {
            self::ExceptionalReceipt => 'Phiếu nhập kho đặc biệt',
            self::ExceptionalIssue => 'Phiếu xuất kho khác',
            self::InventoryCount => 'Phiếu điều chỉnh kiểm kê',
        };
    }

    public function codePrefix(): string
    {
        return match ($this) {
            self::ExceptionalReceipt => 'PNDB',
            self::ExceptionalIssue => 'PXK',
            self::InventoryCount => 'PKK',
        };
    }

    /**
     * Danh sách loại nghiệp vụ con hợp lệ theo từng loại chứng từ.
     *
     * @return array<string, string>
     */
    public function allowedSubtypes(): array
    {
        return match ($this) {
            self::ExceptionalReceipt => [
                'opening_balance' => 'Khai báo tồn kho đầu kỳ',
                'gift' => 'Tiếp nhận hàng tài trợ, biếu tặng',
            ],
            self::ExceptionalIssue => [
                'damaged' => 'Xử lý sách hỏng',
                'gift' => 'Biếu tặng',
                'internal_use' => 'Sử dụng nội bộ',
            ],
            self::InventoryCount => [
                'count_adjustment' => 'Điều chỉnh chênh lệch kiểm kê',
            ],
        };
    }
}
