<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Phương thức nhận hàng của đơn hàng (`orders.fulfillment_method`).
 */
enum FulfillmentMethod: string
{
    case StandardDelivery = 'standard_delivery';
    case BranchPickup = 'branch_pickup';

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
        $key = 'enums.fulfillment_method.'.$this->value;
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::StandardDelivery => 'Giao hàng tận nơi',
            self::BranchPickup => 'Nhận tại chi nhánh Book_Store',
        };
    }
}
