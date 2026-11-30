<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Loại biến động tồn kho trong sổ cái `inventory_movements` (`inventory_movements.movement_type`).
 *
 * Ghi nhận đầy đủ các thao tác trừ kho khi đặt hàng, hoàn kho khi hủy đơn và điều chỉnh tồn kho thủ công.
 */
enum InventoryMovementType: string
{
    case OrderDeduction = 'order_deduction';
    case OrderCancellationRestore = 'order_cancellation_restore';
    case ManualReceipt = 'manual_receipt';
    case ManualIssue = 'manual_issue';
    case ManualAdjustment = 'manual_adjustment';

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
        $key = 'enums.inventory_movement_type.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::OrderDeduction => 'Trừ kho khi đặt hàng',
            self::OrderCancellationRestore => 'Hoàn kho khi hủy đơn',
            self::ManualReceipt => 'Nhập kho thủ công',
            self::ManualIssue => 'Xuất kho thủ công',
            self::ManualAdjustment => 'Điều chỉnh tồn kho thủ công',
        };
    }

    /**
     * Biến thể huy hiệu giao diện cho từng loại biến động tồn kho.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::ManualReceipt, self::OrderCancellationRestore => 'success',
            self::ManualIssue, self::OrderDeduction => 'danger',
            self::ManualAdjustment => 'info',
        };
    }
}
