<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Authorization\AuthorizationService;
use App\Services\Search\AdminGlobalSearchService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Điều phối HTTP cho Tìm kiếm Toàn cục Khu vực Quản trị (Command Palette & Trang kết quả đầy đủ).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\GlobalSearchController -> AuthorizationService -> AdminGlobalSearchService
 * -> JSON (`admin.search.suggest`) hoặc Blade View (`admin.search.index`).
 */
class GlobalSearchController extends Controller
{
    public function __construct(
        private readonly AdminGlobalSearchService $searchService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Trả về gợi ý tìm kiếm nhanh theo nhóm (JSON) cho hộp thoại Command Palette (`Ctrl+K`).
     *
     * Entry point: GET /quan-tri/tim-kiem/goi-y (`admin.search.suggest`)
     * Output: JsonResponse (`mode`, `query`, `groups`, `total_matches`, `all_results_url`)
     */
    public function suggest(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            $user !== null && $this->authorization->hasEffectiveStaffAuthorization($user),
            403,
            'Bạn không có quyền sử dụng tìm kiếm quản trị.',
        );

        $query = (string) $request->query('q', '');
        $payload = $this->searchService->suggest($user, $query);

        return response()->json($payload, 200, [
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Hiển thị trang kết quả tìm kiếm toàn cục đầy đủ kèm bộ lọc phân loại và phân trang.
     *
     * Entry point: GET /quan-tri/tim-kiem (`admin.search.index`)
     * Output: View `admin.search.index`
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(
            $user !== null && $this->authorization->hasEffectiveStaffAuthorization($user),
            403,
            'Bạn không có quyền sử dụng tìm kiếm quản trị.',
        );

        $query = (string) $request->query('q', '');
        $type = trim((string) $request->query('type', 'all'));
        $page = max(1, $request->integer('page', 1));

        $resultData = $this->searchService->searchFull(
            user: $user,
            rawQuery: $query,
            requestedType: $type !== '' ? $type : 'all',
            page: $page,
            path: route('admin.search.index'),
            queryParams: array_filter([
                'q' => trim($query) !== '' ? trim($query) : null,
                'type' => ($type !== '' && $type !== 'all') ? $type : null,
            ], static fn (mixed $v): bool => $v !== null),
        );

        $homeUrl = match (true) {
            $this->authorization->isEffectiveSuperAdmin($user) => route('admin.dashboard'),
            $this->authorization->canAccessCentralWarehouse($user) => route('admin.central-warehouse.show'),
            default => route('admin.orders.index'),
        };

        return view('admin.search.index', [
            'query' => $resultData['query'],
            'activeType' => $resultData['active_type'],
            'tabs' => $resultData['tabs'],
            'results' => $resultData['results'],
            'totalMatches' => $resultData['total_matches'],
            'quickPages' => $resultData['quick_pages'],
            'homeUrl' => $homeUrl,
        ]);
    }
}
