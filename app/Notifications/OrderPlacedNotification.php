<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Support\Formatters;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Thông báo email đồng bộ gửi tới khách hàng ngay sau khi đơn hàng được tạo thành công.
 *
 * Bảo mật & vận hành:
 * - Gửi đồng bộ qua kênh `mail` (không yêu cầu queue worker riêng).
 * - Chỉ chứa mã đơn hàng, tổng tiền nguyên VNĐ và liên kết tra cứu; tuyệt đối không chứa dữ liệu nhạy cảm.
 */
class OrderPlacedNotification extends Notification
{
    public function __construct(
        public readonly Order $order,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $orderUrl = route('storefront.orders.show', ['orderCode' => $this->order->order_code]);
        $grandTotal = Formatters::formatVnd((int) $this->order->grand_total_vnd);
        $paymentLabel = $this->order->payment_method?->label() ?? 'Thanh toán khi nhận hàng (COD)';

        return (new MailMessage())
            ->subject("Book_Store — Xác nhận tiếp nhận đơn hàng {$this->order->order_code}")
            ->greeting("Xin chào {$this->order->recipient_name},")
            ->line("Cảm ơn bạn đã đặt mua sách tại Book_Store. Hệ thống đã tiếp nhận đơn hàng {$this->order->order_code}.")
            ->line("Tổng giá trị đơn hàng: {$grandTotal}")
            ->line("Phương thức thanh toán: {$paymentLabel}")
            ->line('Đơn hàng hiện đang ở trạng thái Chờ xác nhận. Chúng tôi sẽ cập nhật ngay khi đơn được duyệt và chuẩn bị giao.')
            ->action('Xem chi tiết đơn hàng', $orderUrl)
            ->salutation('Trân trọng, Đội ngũ Book_Store');
    }
}
