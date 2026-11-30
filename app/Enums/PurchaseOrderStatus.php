<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái vòng đời của Đơn đặt mua hàng nhà cung cấp (`purchase_orders.status`).
 *
 * Quy tắc chuyển trạng thái:
 * - `draft` -> `submitted` | `cancelled`
 * - `submitted` -> `supplier_confirmed` | `cancelled`
 * - `supplier_confirmed` -> `partially_received` | `received` | `cancelled` (chỉ hủy khi chưa nhận hàng)
 * - `partially_received` -> `received`
 * - `received`, `cancelled`: trạng thái kết thúc.
 */
enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case SupplierConfirmed = 'supplier_confirmed';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Cancelled = 'cancelled';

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
        $key = 'enums.purchase_order_status.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Draft => 'Bản nháp',
            self::Submitted => 'Đã gửi nhà cung cấp',
            self::SupplierConfirmed => 'Nhà cung cấp đã xác nhận',
            self::PartiallyReceived => 'Đã nhận một phần',
            self::Received => 'Đã nhận đủ hàng',
            self::Cancelled => 'Đã hủy',
        };
    }

    /**
     * Biến thể màu huy hiệu dùng với `<x-admin.status-badge>`.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Submitted => 'warning',
            self::SupplierConfirmed => 'info',
            self::PartiallyReceived => 'brand',
            self::Received => 'success',
            self::Cancelled => 'danger',
        };
    }
}
