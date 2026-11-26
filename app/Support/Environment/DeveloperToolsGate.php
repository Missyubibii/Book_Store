<?php

declare(strict_types=1);

namespace App\Support\Environment;

/**
 * Cổng kiểm soát tập trung chế độ Công cụ Phát triển (Development vs Production Mode).
 *
 * Quy tắc bảo mật bất biến:
 * - Công cụ phát triển (sinh cấu trúc danh mục tự động, thu thập & nhập sách hàng loạt, xem manifest thô)
 *   CHỈ được phép hoạt động khi ĐỒNG THỜI thỏa mãn cả 2 điều kiện:
 *   1. Môi trường ứng dụng là `local` (`config('app.env') === 'local'`).
 *   2. Cờ tính năng được bật tường minh (`config('bookstore.dev_tools_enabled') === true`).
 * - Tuyệt đối KHÔNG dựa vào `APP_DEBUG=true` và KHÔNG cho phép bật trên môi trường `production`.
 */
final class DeveloperToolsGate
{
    /**
     * Kiểm tra các công cụ chỉ dành cho nhà phát triển có được phép truy cập hay không.
     */
    public static function isEnabled(): bool
    {
        $environment = strtolower(trim((string) config('app.env', 'production')));
        if ($environment !== 'local') {
            return false;
        }

        return (bool) config('bookstore.dev_tools_enabled', false) === true;
    }
}
