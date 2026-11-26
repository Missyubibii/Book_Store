<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Environment\DeveloperToolsGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware chặn truy cập các tuyến đường chỉ dành cho nhà phát triển khi ở chế độ Production
 * hoặc khi cờ `BOOKSTORE_DEV_TOOLS_ENABLED` chưa được bật trong môi trường `local`.
 *
 * Luồng xử lý:
 * Request -> EnsureDeveloperToolsEnabled::handle() -> DeveloperToolsGate::isEnabled()
 * -> Nếu tắt: Trả về HTTP 404 (fail-closed, ẩn hoàn toàn sự tồn tại của route phát triển).
 */
class EnsureDeveloperToolsEnabled
{
    /**
     * Xử lý yêu cầu HTTP đến các tuyến đường công cụ phát triển.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! DeveloperToolsGate::isEnabled()) {
            abort(404);
        }

        return $next($request);
    }
}
