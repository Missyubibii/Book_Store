<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Nguồn gốc hình thành của Lô tồn kho FIFO (`inventory_lots.origin_type`).
 */
enum InventoryLotOrigin: string
{
    case Procurement = 'procurement';
    case Transfer = 'transfer';
    case OpeningBalanceUnallocated = 'opening_balance_unallocated';
    case ManualReceipt = 'manual_receipt';
    case ReturnRestock = 'return_restock';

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
        $key = 'enums.inventory_lot_origin.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Procurement => 'Nhập từ đơn mua hàng',
            self::Transfer => 'Điều chuyển nội bộ',
            self::OpeningBalanceUnallocated => 'Tồn đầu kỳ chưa phân bổ kho',
            self::ManualReceipt => 'Nhập kho thủ công',
            self::ReturnRestock => 'Nhập hoàn trả hàng bán',
        };
    }
}
