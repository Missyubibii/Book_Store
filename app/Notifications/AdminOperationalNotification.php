<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Thông báo vận hành bền vững lưu vào bảng `notifications` chuẩn của Laravel cho nhân sự quản trị.
 *
 * Bảo mật & vận hành:
 * - Gửi đồng bộ qua kênh `database` (không cần Message Queue hay WebSocket).
 * - Chỉ lưu tiêu đề, mô tả ngắn, loại sự kiện, mã tham chiếu nghiệp vụ và đích điều hướng hợp lệ;
 *   tuyệt đối không lưu mật khẩu, token, hay dữ liệu nhạy cảm.
 */
class AdminOperationalNotification extends Notification
{
    /**
     * @param  string  $eventType  Mã loại sự kiện nghiệp vụ (vd: `order_placed`, `delivery_failed`, `stock_low`)
     * @param  string  $title  Tiêu đề tiếng Việt ngắn gọn
     * @param  string  $description  Mô tả nghiệp vụ súc tích
     * @param  string  $icon  Biểu tượng ngữ nghĩa (`order`, `cancel`, `procurement`, `transfer`, `shipment`, `payment`, `stock`, `staff`)
     * @param  string  $url  Đường dẫn tương đối/tuyệt đối đến bản ghi nghiệp vụ liên quan (vẫn qua kiểm tra phân quyền độc lập)
     * @param  string|null  $referenceCode  Mã nghiệp vụ (mã đơn, mã PO, mã điều chuyển, mã vận đơn, SKU)
     * @param  int|null  $branchId  ID chi nhánh/kho liên quan (nếu có)
     * @param  string  $dedupKey  Khóa chống trùng lặp thông báo cho cùng sự kiện/bản ghi
     * @param  string|null  $occurredAtIso  Mốc thời gian thực tế phát sinh sự kiện (ISO-8601)
     */
    public function __construct(
        public readonly string $eventType,
        public readonly string $title,
        public readonly string $description,
        public readonly string $icon,
        public readonly string $url,
        public readonly ?string $referenceCode = null,
        public readonly ?int $branchId = null,
        public readonly string $dedupKey = '',
        public readonly ?string $occurredAtIso = null,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Dữ liệu JSON an toàn lưu trong cột `notifications.data`.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event_type' => $this->eventType,
            'title' => $this->title,
            'description' => $this->description,
            'icon' => $this->icon,
            'url' => $this->url,
            'reference_code' => $this->referenceCode,
            'branch_id' => $this->branchId,
            'dedup_key' => $this->dedupKey,
            'occurred_at' => $this->occurredAtIso ?? now()->toIso8601String(),
        ];
    }
}
