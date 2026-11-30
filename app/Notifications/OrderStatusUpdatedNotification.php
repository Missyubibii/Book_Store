<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Order;
use App\Support\Formatters;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Thông báo email đồng bộ gửi tới khách hàng khi trạng thái đơn hàng hoặc thanh toán được cập nhật.
 */
class OrderStatusUpdatedNotification extends Notification
{
    public function __construct(
        public readonly Order $order,
        public readonly ?string $note = null,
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
        $statusLabel = $this->order->status?->label() ?? 'Đã cập nhật';
        $paymentLabel = $this->order->payment_status?->label() ?? 'Chưa thanh toán';
        $grandTotal = Formatters::formatVnd((int) $this->order->grand_total_vnd);

        $message = (new MailMessage())
            ->subject("Book_Store — Cập nhật đơn hàng {$this->order->order_code}: {$statusLabel}")
            ->greeting("Xin chào {$this->order->recipient_name},")
            ->line("Đơn hàng {$this->order->order_code} của bạn vừa được cập nhật.")
            ->line("Trạng thái đơn hàng: {$statusLabel}")
            ->line("Trạng thái thanh toán: {$paymentLabel}")
            ->line("Tổng thanh toán: {$grandTotal}");

        if ($this->note !== null && trim($this->note) !== '') {
            $message->line('Ghi chú từ Book_Store: ' . trim($this->note));
        }

        return $message
            ->action('Theo dõi đơn hàng', $orderUrl)
            ->salutation('Trân trọng, Đội ngũ Book_Store');
    }
}
