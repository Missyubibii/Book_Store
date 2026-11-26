<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Trạng thái làm giàu dữ liệu AI (Gemini) cho từng ứng viên sách trong manifest nhập liệu.
 *
 * Quy tắc tách biệt:
 * - Thất bại của Gemini không bao giờ làm mất dữ liệu siêu dữ liệu sách hợp lệ đã thu thập.
 * - Các bản ghi ở trạng thái `pending` hoặc `failed` có thể chạy làm giàu bổ sung sau.
 */
enum EnrichmentStatus: string
{
    case Completed = 'completed';
    case Pending = 'pending';
    case Failed = 'failed';
    case Skipped = 'skipped';

    /**
     * Nhãn tiếng Việt hiển thị trên giao diện quản trị và báo cáo CLI.
     */
    public function label(): string
    {
        return match ($this) {
            self::Completed => 'Đã làm giàu AI',
            self::Pending => 'Chờ làm giàu AI',
            self::Failed => 'Làm giàu AI lỗi',
            self::Skipped => 'Bỏ qua AI',
        };
    }

    /**
     * Biến thể màu badge tương ứng trong hệ thống Liquid White.
     */
    public function badgeVariant(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Pending => 'warning',
            self::Failed => 'danger',
            self::Skipped => 'neutral',
        };
    }
}
