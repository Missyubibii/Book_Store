<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Notifications\AdminNotificationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Điều phối Trung tâm Thông báo cá nhân bền vững cho nhân sự quản trị.
 *
 * Luồng xử lý:
 * - GET  /quan-tri/thong-bao/tom-tat (`admin.notifications.summary`) -> JSON cho chuông header & polling 30s.
 * - GET  /quan-tri/thong-bao (`admin.notifications.index`) -> Trang lịch sử thông báo có phân trang.
 * - POST /quan-tri/thong-bao/{notification}/da-doc (`admin.notifications.read`) -> Đánh dấu đã đọc (chỉ chủ sở hữu).
 * - POST /quan-tri/thong-bao/doc-tat-ca (`admin.notifications.read-all`) -> Đánh dấu tất cả đã đọc của chính người dùng.
 *
 * Quy tắc bảo mật:
 * - Mọi truy vấn đều ràng buộc nghiêm ngặt qua `$request->user()->notifications()`.
 * - Người dùng tuyệt đối không thể xem hoặc cập nhật thông báo của tài khoản khác (trả về 404).
 */
class NotificationController extends Controller
{
    public function __construct(
        private readonly AdminNotificationService $notifications,
    ) {}

    /**
     * Trả về danh sách 7 thông báo gần nhất và số lượng chưa đọc cho chuông header.
     *
     * Entry point: GET /quan-tri/thong-bao/tom-tat (`admin.notifications.summary`)
     */
    public function summary(Request $request): JsonResponse
    {
        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';

        return response()->json(
            $this->notifications->getHeaderSummary($request->user(), $filter, 7)
        );
    }

    /**
     * Trang lịch sử thông báo cá nhân có bộ lọc Tất cả / Chưa đọc và phân trang.
     *
     * Entry point: GET /quan-tri/thong-bao (`admin.notifications.index`)
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $filter = $request->query('filter') === 'unread' ? 'unread' : 'all';
        $tableReady = $this->notifications->isStorageReady();

        if (! $tableReady) {
            $paginator = new LengthAwarePaginator([], 0, 15, 1, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]);

            return view('admin.notifications.index', [
                'notifications' => $paginator,
                'unreadCount' => 0,
                'totalCount' => 0,
                'filter' => $filter,
                'tableReady' => false,
            ]);
        }

        $unreadCount = $user->unreadNotifications()->count();
        $totalCount = $user->notifications()->count();

        $query = $filter === 'unread'
            ? $user->unreadNotifications()
            : $user->notifications();

        $paginator = $query
            ->orderByDesc('created_at')
            ->paginate(15)
            ->withQueryString();

        $paginator->through(
            fn (DatabaseNotification $item): array => $this->notifications->formatNotification($item)
        );

        return view('admin.notifications.index', [
            'notifications' => $paginator,
            'unreadCount' => $unreadCount,
            'totalCount' => $totalCount,
            'filter' => $filter,
            'tableReady' => true,
        ]);
    }

    /**
     * Đánh dấu một thông báo thuộc sở hữu của người dùng hiện tại là đã đọc.
     *
     * Entry point: POST /quan-tri/thong-bao/{notification}/da-doc (`admin.notifications.read`)
     */
    public function markAsRead(Request $request, string $notification): JsonResponse|RedirectResponse
    {
        abort_unless($this->notifications->isStorageReady(), 404, 'Hệ thống thông báo chưa được khởi tạo.');

        /** @var DatabaseNotification $record */
        $record = $request->user()
            ->notifications()
            ->where('id', $notification)
            ->firstOrFail();

        if ($record->read_at === null) {
            $record->markAsRead();
        }

        $formatted = $this->notifications->formatNotification($record->fresh() ?? $record);

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => $request->user()->unreadNotifications()->count(),
                'notification' => $formatted,
            ]);
        }

        if ($request->boolean('open', false)) {
            return redirect()->to($formatted['url']);
        }

        return redirect()
            ->back()
            ->with('success', 'Đã đánh dấu thông báo là đã đọc.');
    }

    /**
     * Đánh dấu toàn bộ thông báo chưa đọc của người dùng hiện tại là đã đọc.
     *
     * Entry point: POST /quan-tri/thong-bao/doc-tat-ca (`admin.notifications.read-all`)
     */
    public function markAllAsRead(Request $request): JsonResponse|RedirectResponse
    {
        if ($this->notifications->isStorageReady()) {
            $request->user()->unreadNotifications()->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if ($request->expectsJson() || $request->wantsJson()) {
            return response()->json([
                'ok' => true,
                'unread_count' => 0,
            ]);
        }

        return redirect()
            ->back()
            ->with('success', 'Đã đánh dấu tất cả thông báo là đã đọc.');
    }
}
