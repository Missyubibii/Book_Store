<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Phương thức thanh toán chính thức của đơn hàng (`orders.payment_method`, `payments.method`).
 *
 * Giai đoạn hiện tại hỗ trợ thanh toán khi nhận hàng (COD) và thiết kế sẵn dạng Enum chuẩn hóa
 * để mở rộng sang các phương thức thanh toán trực tuyến ở các giai đoạn tiếp theo.
 */
enum PaymentMethod: string
{
    case Cod = 'cod';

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
        $key = 'enums.payment_method.'.$this->value;
        $translated = __($key);

        if (is_string($translated) && $translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Cod => 'Thanh toán khi nhận hàng (COD)',
        };
    }
}
