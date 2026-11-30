<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái vận đơn giao hàng vật lý (`shipments.status`).
 *
 * Quy tắc chuyển trạng thái chuẩn:
 * - `preparing` -> `dispatched`
 * - `dispatched` -> `in_transit` | `delivered` | `delivery_failed`
 * - `in_transit` -> `delivered` | `delivery_failed`
 * - `delivery_failed` -> `return_in_transit` | `returned`
 * - `return_in_transit` -> `returned`
 */
enum ShipmentStatus: string
{
    case Preparing = 'preparing';
    case Dispatched = 'dispatched';
    case InTransit = 'in_transit';
    case Delivered = 'delivered';
    case DeliveryFailed = 'delivery_failed';
    case ReturnInTransit = 'return_in_transit';
    case Returned = 'returned';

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
        $key = 'enums.shipment_status.'.$this->value;
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Preparing => 'Đang chuẩn bị vận đơn',
            self::Dispatched => 'Đã bàn giao vận chuyển',
            self::InTransit => 'Đang vận chuyển',
            self::Delivered => 'Đã giao thành công',
            self::DeliveryFailed => 'Giao hàng thất bại',
            self::ReturnInTransit => 'Đang hoàn trả về kho',
            self::Returned => 'Đã hoàn về kho',
        };
    }

    /**
     * Biến thể màu badge dùng với component `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Preparing => 'warning',
            self::Dispatched, self::InTransit => 'info',
            self::Delivered => 'success',
            self::DeliveryFailed => 'danger',
            self::ReturnInTransit => 'warning',
            self::Returned => 'neutral',
        };
    }
}
