<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Enums\BranchType;
use App\Enums\StaffAccessStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Publisher;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Staff\StaffAdministrationService;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ Tìm kiếm Toàn cục Khu vực Quản trị (Authorization-Aware Global Admin Search).
 *
 * Luồng xử lý:
 * GlobalSearchController -> AdminGlobalSearchService
 * -> Đánh giá ngữ cảnh phân quyền (Gate / Policy / AuthorizationService / StaffAdministrationService)
 * -> Truy vấn có giới hạn theo phạm vi chi nhánh/kho trên từng phân hệ được phép
 * -> Chuẩn hóa tiếng Việt có dấu / không dấu & xếp hạng kết quả phía máy chủ
 * -> Trả về JSON gợi ý nhóm (`suggest`) hoặc danh sách phân trang (`searchFull`).
 *
 * Quy tắc bảo mật bắt buộc:
 * - Kiểm tra quyền và phạm vi chi nhánh TRƯỚC khi truy vấn, đếm số lượng hoặc trả dữ liệu.
 * - Tuyệt đối không lộ tuyến đường công cụ phát triển (`dev.tools`) hoặc trường bí mật/mật khẩu.
 */
class AdminGlobalSearchService
{
    public const SUGGEST_PER_GROUP_LIMIT = 4;

    public const SUGGEST_TOTAL_LIMIT = 20;

    public const QUICK_NAV_LIMIT = 6;

    public const FULL_PAGE_PER_PAGE = 15;

    private const CANDIDATE_SQL_LIMIT = 40;

    private const CANDIDATE_FALLBACK_LIMIT = 120;

    /**
     * Danh mục nhóm kết quả chuẩn theo thứ tự ưu tiên hiển thị.
     *
     * @var array<string, array{label: string, badge: string}>
     */
    private const GROUP_META = [
        'pages' => ['label' => 'Trang quản trị', 'badge' => 'Điều hướng'],
        'books' => ['label' => 'Sách & Phiên bản', 'badge' => 'Sách'],
        'orders' => ['label' => 'Đơn hàng', 'badge' => 'Đơn hàng'],
        'invoices' => ['label' => 'Hóa đơn', 'badge' => 'Hóa đơn'],
        'shipments' => ['label' => 'Vận đơn', 'badge' => 'Vận đơn'],
        'suppliers' => ['label' => 'Nhà cung cấp', 'badge' => 'NCC'],
        'purchase_orders' => ['label' => 'Đơn đặt mua', 'badge' => 'PO'],
        'goods_receipts' => ['label' => 'Phiếu nhập kho', 'badge' => 'Nhập kho'],
        'transfers' => ['label' => 'Điều chuyển kho', 'badge' => 'Điều chuyển'],
        'inventory_lots' => ['label' => 'Lô tồn kho FIFO', 'badge' => 'Lô FIFO'],
        'categories' => ['label' => 'Thể loại sách', 'badge' => 'Thể loại'],
        'authors' => ['label' => 'Tác giả', 'badge' => 'Tác giả'],
        'publishers' => ['label' => 'Nhà xuất bản', 'badge' => 'NXB'],
        'branches' => ['label' => 'Chi nhánh & Kho', 'badge' => 'Chi nhánh'],
        'accounts' => ['label' => 'Tài khoản & Nhân sự', 'badge' => 'Tài khoản'],
    ];

    /**
     * Bảng ánh xạ bỏ dấu tiếng Việt 1-1 theo từng ký tự (bảo toàn chỉ mục chuỗi cho highlight).
     *
     * @var array<string, string>
     */
    private const VIETNAMESE_CHAR_MAP = [
        'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a',
        'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a',
        'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a',
        'À' => 'a', 'Á' => 'a', 'Ả' => 'a', 'Ã' => 'a', 'Ạ' => 'a',
        'Ă' => 'a', 'Ằ' => 'a', 'Ắ' => 'a', 'Ẳ' => 'a', 'Ẵ' => 'a', 'Ặ' => 'a',
        'Â' => 'a', 'Ầ' => 'a', 'Ấ' => 'a', 'Ẩ' => 'a', 'Ẫ' => 'a', 'Ậ' => 'a',
        'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e',
        'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e',
        'È' => 'e', 'É' => 'e', 'Ẻ' => 'e', 'Ẽ' => 'e', 'Ẹ' => 'e',
        'Ê' => 'e', 'Ề' => 'e', 'Ế' => 'e', 'Ể' => 'e', 'Ễ' => 'e', 'Ệ' => 'e',
        'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
        'Ì' => 'i', 'Í' => 'i', 'Ỉ' => 'i', 'Ĩ' => 'i', 'Ị' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o',
        'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o',
        'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o',
        'Ò' => 'o', 'Ó' => 'o', 'Ỏ' => 'o', 'Õ' => 'o', 'Ọ' => 'o',
        'Ô' => 'o', 'Ồ' => 'o', 'Ố' => 'o', 'Ổ' => 'o', 'Ỗ' => 'o', 'Ộ' => 'o',
        'Ơ' => 'o', 'Ờ' => 'o', 'Ớ' => 'o', 'Ở' => 'o', 'Ỡ' => 'o', 'Ợ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u',
        'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u',
        'Ù' => 'u', 'Ú' => 'u', 'Ủ' => 'u', 'Ũ' => 'u', 'Ụ' => 'u',
        'Ư' => 'u', 'Ừ' => 'u', 'Ứ' => 'u', 'Ử' => 'u', 'Ữ' => 'u', 'Ự' => 'u',
        'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
        'Ỳ' => 'y', 'Ý' => 'y', 'Ỷ' => 'y', 'Ỹ' => 'y', 'Ỵ' => 'y',
        'đ' => 'd', 'Đ' => 'd',
    ];

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly StaffAdministrationService $staffService,
    ) {}

    /**
     * Trả về kết quả gợi ý nhanh cho Command Palette (tối đa 4 mục/nhóm, tổng tối đa 20 mục).
     * Khi từ khóa rỗng hoặc < 2 ký tự, trả về tối đa 6 trang điều hướng nhanh được cấp phép.
     *
     * @return array{
     *     mode: 'quick_nav'|'search',
     *     query: string,
     *     groups: list<array{key: string, label: string, total: int, items: list<array<string, mixed>>}>,
     *     total_matches: int,
     *     all_results_url: string
     * }
     */
    public function suggest(User $user, string $rawQuery): array
    {
        $query = $this->sanitizeQuery($rawQuery);
        $context = $this->resolveAccessContext($user);

        if (mb_strlen($query) < 2) {
            $quickPages = array_slice($this->authorizedPages($context), 0, self::QUICK_NAV_LIMIT);

            $groups = $quickPages !== [] ? [[
                'key' => 'pages',
                'label' => 'Điều hướng nhanh',
                'total' => count($quickPages),
                'items' => $quickPages,
            ]] : [];

            return [
                'mode' => 'quick_nav',
                'query' => $query,
                'groups' => $groups,
                'total_matches' => count($quickPages),
                'all_results_url' => route('admin.search.index'),
            ];
        }

        $allByGroup = $this->collectAuthorizedMatches($user, $context, $query);

        $groups = [];
        $totalMatches = 0;
        $emittedCount = 0;

        foreach (array_keys(self::GROUP_META) as $groupKey) {
            $items = $allByGroup[$groupKey] ?? [];
            $groupTotal = count($items);
            if ($groupTotal === 0) {
                continue;
            }

            $totalMatches += $groupTotal;

            $remainingBudget = self::SUGGEST_TOTAL_LIMIT - $emittedCount;
            if ($remainingBudget <= 0) {
                continue;
            }

            $sliceLimit = min(self::SUGGEST_PER_GROUP_LIMIT, $remainingBudget);
            $sliced = array_slice($items, 0, $sliceLimit);
            $emittedCount += count($sliced);

            $groups[] = [
                'key' => $groupKey,
                'label' => self::GROUP_META[$groupKey]['label'],
                'total' => $groupTotal,
                'items' => $sliced,
            ];
        }

        return [
            'mode' => 'search',
            'query' => $query,
            'groups' => $groups,
            'total_matches' => $totalMatches,
            'all_results_url' => route('admin.search.index', ['q' => $query]),
        ];
    }

    /**
     * Thực hiện tìm kiếm đầy đủ có lọc theo loại đối tượng và phân trang (15 mục/trang).
     *
     * @return array{
     *     query: string,
     *     active_type: string,
     *     tabs: list<array{key: string, label: string, count: int}>,
     *     results: LengthAwarePaginator,
     *     total_matches: int,
     *     quick_pages: list<array<string, mixed>>
     * }
     */
    public function searchFull(
        User $user,
        string $rawQuery,
        string $requestedType = 'all',
        int $page = 1,
        string $path = '',
        array $queryParams = [],
    ): array {
        $query = $this->sanitizeQuery($rawQuery);
        $context = $this->resolveAccessContext($user);
        $authorizedTypes = $this->authorizedGroupKeys($context);

        $activeType = ($requestedType === 'all' || in_array($requestedType, $authorizedTypes, true))
            ? $requestedType
            : 'all';

        $quickPages = array_slice($this->authorizedPages($context), 0, self::QUICK_NAV_LIMIT);

        if (mb_strlen($query) < 2) {
            $tabs = [['key' => 'all', 'label' => 'Tất cả', 'count' => 0]];
            foreach ($authorizedTypes as $typeKey) {
                $tabs[] = [
                    'key' => $typeKey,
                    'label' => self::GROUP_META[$typeKey]['label'],
                    'count' => 0,
                ];
            }

            $emptyPaginator = new LengthAwarePaginator(
                [],
                0,
                self::FULL_PAGE_PER_PAGE,
                max(1, $page),
                ['path' => $path !== '' ? $path : route('admin.search.index'), 'query' => $queryParams],
            );

            return [
                'query' => $query,
                'active_type' => $activeType,
                'tabs' => $tabs,
                'results' => $emptyPaginator,
                'total_matches' => 0,
                'quick_pages' => $quickPages,
            ];
        }

        $allByGroup = $this->collectAuthorizedMatches($user, $context, $query);

        $totalMatches = 0;
        $tabs = [['key' => 'all', 'label' => 'Tất cả', 'count' => 0]];

        foreach ($authorizedTypes as $typeKey) {
            $count = count($allByGroup[$typeKey] ?? []);
            $totalMatches += $count;
            $tabs[] = [
                'key' => $typeKey,
                'label' => self::GROUP_META[$typeKey]['label'],
                'count' => $count,
            ];
        }
        $tabs[0]['count'] = $totalMatches;

        if ($activeType === 'all') {
            $merged = [];
            foreach ($authorizedTypes as $typeKey) {
                foreach ($allByGroup[$typeKey] ?? [] as $item) {
                    $merged[] = $item;
                }
            }
            usort($merged, static function (array $a, array $b): int {
                $scoreCmp = ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }

                return strcmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
            });
            $filtered = $merged;
        } else {
            $filtered = $allByGroup[$activeType] ?? [];
        }

        $currentPage = max(1, $page);
        $offset = ($currentPage - 1) * self::FULL_PAGE_PER_PAGE;
        $slice = array_slice($filtered, $offset, self::FULL_PAGE_PER_PAGE);

        $paginator = new LengthAwarePaginator(
            $slice,
            count($filtered),
            self::FULL_PAGE_PER_PAGE,
            $currentPage,
            ['path' => $path !== '' ? $path : route('admin.search.index'), 'query' => $queryParams],
        );

        return [
            'query' => $query,
            'active_type' => $activeType,
            'tabs' => $tabs,
            'results' => $paginator,
            'total_matches' => $totalMatches,
            'quick_pages' => $quickPages,
        ];
    }

    /**
     * Chuẩn hóa chuỗi tiếng Việt về chữ thường không dấu để so khớp ổn định trên SQLite/MySQL.
     */
    public static function normalizeVietnamese(string $text): string
    {
        $folded = strtr(mb_strtolower($text, 'UTF-8'), self::VIETNAMESE_CHAR_MAP);
        $collapsed = preg_replace('/\s+/u', ' ', $folded);

        return trim($collapsed ?? $folded);
    }

    /**
     * Tách chuỗi thành các phân đoạn an toàn để tô sáng từ khóa trên Blade (không dùng raw HTML / `{!! !!}`).
     * Hỗ trợ tô sáng khớp cả tiếng Việt có dấu lẫn không dấu.
     *
     * @return list<array{text: string, match: bool}>
     */
    public static function highlightSegments(string $text, string $query): array
    {
        $trimmedQuery = trim($query);
        if ($text === '' || mb_strlen($trimmedQuery) < 2) {
            return [['text' => $text, 'match' => false]];
        }

        $foldedQuery = self::normalizeVietnamese($trimmedQuery);
        if ($foldedQuery === '') {
            return [['text' => $text, 'match' => false]];
        }

        $chars = mb_str_split($text, 1, 'UTF-8');
        $foldedChars = array_map(
            static fn (string $ch): string => strtr(mb_strtolower($ch, 'UTF-8'), self::VIETNAMESE_CHAR_MAP),
            $chars,
        );
        $foldedText = implode('', $foldedChars);

        $queryLen = mb_strlen($foldedQuery, 'UTF-8');
        $textLen = count($chars);

        $segments = [];
        $cursor = 0;
        $searchFrom = 0;

        while ($searchFrom < $textLen) {
            $pos = mb_strpos($foldedText, $foldedQuery, $searchFrom, 'UTF-8');
            if ($pos === false) {
                break;
            }

            if ($pos > $cursor) {
                $segments[] = [
                    'text' => implode('', array_slice($chars, $cursor, $pos - $cursor)),
                    'match' => false,
                ];
            }

            $segments[] = [
                'text' => implode('', array_slice($chars, $pos, $queryLen)),
                'match' => true,
            ];

            $cursor = $pos + $queryLen;
            $searchFrom = $cursor;
        }

        if ($cursor < $textLen) {
            $segments[] = [
                'text' => implode('', array_slice($chars, $cursor)),
                'match' => false,
            ];
        }

        return $segments !== [] ? $segments : [['text' => $text, 'match' => false]];
    }

    /**
     * Làm sạch từ khóa đầu vào (giới hạn độ dài tối đa 100 ký tự).
     */
    private function sanitizeQuery(string $rawQuery): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($rawQuery)) ?? trim($rawQuery);

        return mb_substr($collapsed, 0, 100, 'UTF-8');
    }

    /**
     * Tổng hợp ngữ cảnh phân quyền của người dùng hiện tại một lần duy nhất cho phiên tìm kiếm.
     *
     * @return array{
     *     is_super_admin: bool,
     *     can_access_central_warehouse: bool,
     *     can_view_branches: bool,
     *     accessible_branch_ids: list<int>,
     *     accessible_commerce_branch_ids: list<int>|null,
     *     can_access_commerce: bool,
     *     can_view_orders: bool,
     *     can_view_invoices: bool,
     *     can_view_suppliers: bool,
     *     can_view_catalog: bool,
     *     can_view_staff: bool,
     *     staff_viewable_branch_ids: list<int>,
     *     can_approve_staff: bool
     * }
     */
    private function resolveAccessContext(User $user): array
    {
        $isSuperAdmin = $this->authorization->isEffectiveSuperAdmin($user);
        $canAccessCentralWarehouse = $this->authorization->canAccessCentralWarehouse($user);
        $canViewBranches = Gate::forUser($user)->allows('viewAny', Branch::class);
        $accessibleBranchIds = $this->authorization->accessibleBranches($user)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $accessibleCommerceBranchIds = $this->authorization->accessibleCommerceBranchIds($user);
        $canAccessCommerce = $accessibleCommerceBranchIds === null || $accessibleCommerceBranchIds !== [];

        $canViewOrders = $canAccessCommerce && Gate::forUser($user)->allows('viewAny', Order::class);
        $canViewInvoices = $canAccessCommerce && Gate::forUser($user)->allows('viewAny', Invoice::class);
        $canViewSuppliers = Gate::forUser($user)->allows('viewAny', Supplier::class);
        $canViewCatalog = Gate::forUser($user)->allows('viewAny', BookCategory::class);
        $canViewStaff = $this->staffService->canViewStaffDirectory($user);
        $staffViewableBranchIds = (! $isSuperAdmin && $canViewStaff)
            ? $this->staffService->manageableBranchesFor($user, 'staff.view')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all()
            : [];
        $canApproveStaff = $this->authorization->hasGlobalPermission($user, 'staff.approve_activation');

        return [
            'is_super_admin' => $isSuperAdmin,
            'can_access_central_warehouse' => $canAccessCentralWarehouse,
            'can_view_branches' => $canViewBranches,
            'accessible_branch_ids' => $accessibleBranchIds,
            'accessible_commerce_branch_ids' => $accessibleCommerceBranchIds,
            'can_access_commerce' => $canAccessCommerce,
            'can_view_orders' => $canViewOrders,
            'can_view_invoices' => $canViewInvoices,
            'can_view_suppliers' => $canViewSuppliers,
            'can_view_catalog' => $canViewCatalog,
            'can_view_staff' => $canViewStaff,
            'staff_viewable_branch_ids' => $staffViewableBranchIds,
            'can_approve_staff' => $canApproveStaff,
        ];
    }

    /**
     * Danh sách khóa nhóm thực thể mà người dùng hiện tại được phép tìm kiếm.
     *
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    private function authorizedGroupKeys(array $context): array
    {
        $keys = ['pages'];

        if ($context['can_view_catalog']) {
            $keys[] = 'books';
        }
        if ($context['can_view_orders']) {
            $keys[] = 'orders';
        }
        if ($context['can_view_invoices']) {
            $keys[] = 'invoices';
        }
        if ($context['can_view_orders']) {
            $keys[] = 'shipments';
        }
        if ($context['can_view_suppliers']) {
            $keys[] = 'suppliers';
            $keys[] = 'purchase_orders';
            $keys[] = 'goods_receipts';
        }
        if ($context['can_access_commerce']) {
            $keys[] = 'transfers';
            $keys[] = 'inventory_lots';
        }
        if ($context['can_view_catalog']) {
            $keys[] = 'categories';
            $keys[] = 'authors';
            $keys[] = 'publishers';
        }
        if ($context['can_view_branches'] || $context['accessible_branch_ids'] !== []) {
            $keys[] = 'branches';
        }
        if ($context['is_super_admin'] || $context['can_view_staff']) {
            $keys[] = 'accounts';
        }

        return $keys;
    }

    /**
     * Thu thập toàn bộ kết quả tìm kiếm theo nhóm từ các phân hệ được phép.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, list<array<string, mixed>>>
     */
    private function collectAuthorizedMatches(User $user, array $context, string $query): array
    {
        $normalizedQuery = self::normalizeVietnamese($query);
        $results = [];

        $results['pages'] = $this->searchPages($context, $query, $normalizedQuery);

        if ($context['can_view_catalog']) {
            $results['books'] = $this->searchBooks($query, $normalizedQuery);
            $results['categories'] = $this->searchCategories($query, $normalizedQuery);
            $results['authors'] = $this->searchAuthors($query, $normalizedQuery);
            $results['publishers'] = $this->searchPublishers($query, $normalizedQuery);
        }

        if ($context['can_view_orders']) {
            $results['orders'] = $this->searchOrders($context, $query, $normalizedQuery);
            $results['shipments'] = $this->searchShipments($context, $query, $normalizedQuery);
        }

        if ($context['can_view_invoices']) {
            $results['invoices'] = $this->searchInvoices($context, $query, $normalizedQuery);
        }

        if ($context['can_view_suppliers']) {
            $results['suppliers'] = $this->searchSuppliers($query, $normalizedQuery);
            $results['purchase_orders'] = $this->searchPurchaseOrders($query, $normalizedQuery);
            $results['goods_receipts'] = $this->searchGoodsReceipts($query, $normalizedQuery);
        }

        if ($context['can_access_commerce']) {
            $results['transfers'] = $this->searchTransfers($context, $query, $normalizedQuery);
            $results['inventory_lots'] = $this->searchInventoryLots($context, $query, $normalizedQuery);
        }

        if ($context['can_view_branches'] || $context['accessible_branch_ids'] !== []) {
            $results['branches'] = $this->searchBranches($user, $context, $query, $normalizedQuery);
        }

        if ($context['is_super_admin'] || $context['can_view_staff']) {
            $results['accounts'] = $this->searchAccounts($context, $query, $normalizedQuery);
        }

        return $results;
    }

    /**
     * Danh sách trang quản trị được phép truy cập cho người dùng hiện tại.
     * Tuyệt đối KHÔNG bao gồm các tuyến đường công cụ phát triển (`dev.tools`).
     *
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function authorizedPages(array $context): array
    {
        $pages = [];

        if ($context['is_super_admin']) {
            $pages[] = $this->makePageItem(
                'Tổng quan quản trị',
                'Bảng điều khiển chỉ số vận hành toàn hệ thống',
                route('admin.dashboard'),
                'dashboard tong quan he thong bang dieu khien',
            );
        }

        if ($context['can_access_central_warehouse']) {
            $pages[] = $this->makePageItem(
                'Kho trung tâm',
                'Giám sát tồn kho FIFO, lô hàng và điều phối tại Kho trung tâm',
                route('admin.central-warehouse.show'),
                'kho trung tam central warehouse ton kho',
            );
        }

        if ($context['can_view_orders']) {
            $pages[] = $this->makePageItem(
                'Đơn hàng',
                'Xác nhận đơn, xử lý giao hàng và đối soát thu hộ COD',
                route('admin.orders.index'),
                'don hang order cod ban hang',
            );
            $pages[] = $this->makePageItem(
                'Vận đơn',
                'Theo dõi bàn giao vận chuyển và tiếp nhận hoàn kho',
                route('admin.shipments.index'),
                'van don giao hang shipment van chuyen',
            );
        }

        if ($context['can_view_invoices']) {
            $pages[] = $this->makePageItem(
                'Hóa đơn',
                'Quản lý hóa đơn thương mại nội bộ theo đơn hàng',
                route('admin.invoices.index'),
                'hoa don invoice bien nhan',
            );
        }

        if ($context['can_access_commerce']) {
            $pages[] = $this->makePageItem(
                'Báo cáo kinh doanh',
                'Doanh thu, giá vốn FIFO và phân tích tồn kho theo chi nhánh',
                route('admin.reports.commerce'),
                'bao cao kinh doanh doanh thu gia von fifo report',
            );
            $pages[] = $this->makePageItem(
                'Kho hàng & Lô FIFO',
                'Theo dõi tồn kho sách in, lô nhập FIFO và sổ cái kho',
                route('admin.inventory.index'),
                'ton kho kho hang lo fifo inventory',
            );
            $pages[] = $this->makePageItem(
                'Điều chuyển kho',
                'Quản lý phiếu điều chuyển tồn kho qua Kho trung tâm',
                route('admin.transfers.index'),
                'dieu chuyen kho transfer luan chuyen',
            );
        }

        if ($context['can_view_suppliers']) {
            $pages[] = $this->makePageItem(
                'Đơn nhập hàng',
                'Quản lý đơn đặt mua (PO) và phiếu nhập kho từ nhà cung cấp',
                route('admin.procurement.index'),
                'nhap hang don dat mua po purchase order procurement',
            );
            $pages[] = $this->makePageItem(
                'Nhà cung cấp',
                'Danh sách nhà cung cấp, báo giá và tài khoản đối tác',
                route('admin.suppliers.index'),
                'nha cung cap supplier doi tac',
            );
        }

        if ($context['can_view_catalog']) {
            $pages[] = $this->makePageItem(
                'Quản lý sách',
                'Danh mục tác phẩm, phiên bản sách in và eBook',
                route('admin.books.index'),
                'quan ly sach book catalog phien ban ebook',
            );
            $pages[] = $this->makePageItem(
                'Phân loại danh mục',
                'Quản trị thể loại sách, tác giả và nhà xuất bản',
                route('admin.catalog.taxonomy.index'),
                'phan loai danh muc the loai tac gia nha xuat ban taxonomy',
            );
            $pages[] = $this->makePageItem(
                'Thống kê danh mục',
                'Phân tích độ phủ danh mục, thể loại và phiên bản sách',
                route('admin.catalog.statistics.index'),
                'thong ke danh muc do phu sach',
            );
            $pages[] = $this->makePageItem(
                'Bộ sưu tập sách',
                'Quản lý bộ sưu tập tuyển chọn và quy tắc hiển thị',
                route('admin.collections.index'),
                'bo suu tap sach collection',
            );
        }

        if ($context['can_view_branches']) {
            $pages[] = $this->makePageItem(
                'Quản lý chi nhánh',
                'Danh sách chi nhánh bán lẻ và cấu hình hoạt động',
                route('admin.branches.index'),
                'chi nhanh branch cua hang',
            );
        }

        if ($context['can_view_staff']) {
            $pages[] = $this->makePageItem(
                'Quản lý nhân sự',
                'Hồ sơ nhân sự, phân công chi nhánh và vai trò',
                route('admin.staff.index'),
                'nhan su staff phan cong vai tro',
            );
        }

        if ($context['can_approve_staff']) {
            $pages[] = $this->makePageItem(
                'Phê duyệt nhân sự',
                'Xem xét và phê duyệt đề xuất kích hoạt tài khoản nhân sự',
                route('admin.staff.approvals.index'),
                'phe duyet nhan su kich hoat approval',
            );
        }

        if ($context['is_super_admin']) {
            $pages[] = $this->makePageItem(
                'Quản lý tài khoản',
                'Trung tâm quản trị tài khoản khách hàng và nhân sự',
                route('admin.accounts.index'),
                'tai khoan khach hang nguoi dung account',
            );
            $pages[] = $this->makePageItem(
                'Nhật ký hoạt động',
                'Tra cứu lịch sử kiểm toán và thay đổi quản trị hệ thống',
                route('admin.audit-logs.index'),
                'nhat ky hoat dong audit log kiem toan',
            );
        }

        return $pages;
    }

    /**
     * @return array<string, mixed>
     */
    private function makePageItem(string $title, string $subtitle, string $url, string $keywords): array
    {
        return [
            'id' => 'page:'.md5($url),
            'type' => 'pages',
            'type_label' => self::GROUP_META['pages']['label'],
            'badge' => self::GROUP_META['pages']['badge'],
            'title' => $title,
            'subtitle' => $subtitle,
            'meta' => 'Trang quản trị',
            'url' => $url,
            'score' => 50,
            '_keywords' => $keywords,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchPages(array $context, string $query, string $normalizedQuery): array
    {
        $matched = [];

        foreach ($this->authorizedPages($context) as $page) {
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [],
                [$page['title'], $page['subtitle'], (string) ($page['_keywords'] ?? '')],
            );

            if ($score > 0) {
                unset($page['_keywords']);
                $page['score'] = $score;
                $matched[] = $page;
            }
        }

        return $this->sortScoredItems($matched);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchBooks(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('books')) {
            return [];
        }

        $hasEditions = Schema::hasTable('book_editions');
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $baseQuery = fn (): Builder => Book::query()
            ->when($hasEditions, static fn (Builder $q) => $q->with([
                'editions:id,book_id,sku,isbn,isbn_10,format,edition_label,price_vnd',
            ]))
            ->select(['id', 'title', 'slug', 'subtitle', 'original_title', 'status']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms, $hasEditions): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('title', 'like', $like)
                        ->orWhere('slug', 'like', $like)
                        ->orWhere('subtitle', 'like', $like)
                        ->orWhere('original_title', 'like', $like);
                }
                if ($hasEditions) {
                    $q->orWhereHas('editions', static function (Builder $eq) use ($likeTerms): void {
                        $eq->where(static function (Builder $nested) use ($likeTerms): void {
                            foreach ($likeTerms as $like) {
                                $nested->orWhere('sku', 'like', $like)
                                    ->orWhere('isbn', 'like', $like)
                                    ->orWhere('isbn_10', 'like', $like)
                                    ->orWhere('edition_label', 'like', $like);
                            }
                        });
                    });
                }
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $book) {
            $codeFields = [];
            $textFields = [$book->title, $book->slug, (string) $book->subtitle, (string) $book->original_title];
            $editionSummaries = [];

            if ($hasEditions) {
                foreach ($book->editions as $edition) {
                    if ($edition->sku) {
                        $codeFields[] = (string) $edition->sku;
                    }
                    if ($edition->isbn) {
                        $codeFields[] = (string) $edition->isbn;
                    }
                    if ($edition->isbn_10) {
                        $codeFields[] = (string) $edition->isbn_10;
                    }
                    $formatLabel = $edition->format?->label() ?? (string) $edition->format;
                    $textFields[] = $formatLabel;
                    if ($edition->edition_label) {
                        $textFields[] = (string) $edition->edition_label;
                    }
                    $editionSummaries[] = trim($formatLabel.($edition->sku ? ' · '.$edition->sku : ''));
                }
            }

            $score = $this->scoreMatch($query, $normalizedQuery, $codeFields, $textFields);
            if ($score <= 0) {
                continue;
            }

            $subtitleParts = array_filter([
                $editionSummaries !== [] ? implode(' | ', array_slice($editionSummaries, 0, 2)) : null,
                $book->slug ? 'Slug: '.$book->slug : null,
            ]);

            $items[] = [
                'id' => 'book:'.$book->id,
                'type' => 'books',
                'type_label' => self::GROUP_META['books']['label'],
                'badge' => $book->status?->label() ?? self::GROUP_META['books']['badge'],
                'title' => (string) $book->title,
                'subtitle' => implode(' — ', $subtitleParts) ?: 'Tác phẩm trong danh mục',
                'meta' => $hasEditions ? $book->editions->count().' phiên bản' : 'Tác phẩm',
                'url' => route('admin.books.show', $book),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchCategories(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('book_categories')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => BookCategory::query()->select(['id', 'name', 'slug', 'is_active']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('name', 'like', $like)->orWhere('slug', 'like', $like);
                }
            })
            ->orderBy('name')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderBy('name')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $category) {
            $score = $this->scoreMatch($query, $normalizedQuery, [(string) $category->slug], [(string) $category->name]);
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'category:'.$category->id,
                'type' => 'categories',
                'type_label' => self::GROUP_META['categories']['label'],
                'badge' => $category->is_active ? 'Đang hiển thị' : 'Đang ẩn',
                'title' => (string) $category->name,
                'subtitle' => 'Slug: '.$category->slug,
                'meta' => 'Thể loại sách',
                'url' => route('admin.catalog.taxonomy.index', ['tab' => 'categories', 'search' => $category->name]),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchAuthors(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('authors')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => Author::query()->select(['id', 'name', 'slug', 'nationality']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('name', 'like', $like)->orWhere('slug', 'like', $like);
                }
            })
            ->orderBy('name')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderBy('name')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $author) {
            $score = $this->scoreMatch($query, $normalizedQuery, [(string) $author->slug], [(string) $author->name]);
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'author:'.$author->id,
                'type' => 'authors',
                'type_label' => self::GROUP_META['authors']['label'],
                'badge' => self::GROUP_META['authors']['badge'],
                'title' => (string) $author->name,
                'subtitle' => implode(' · ', array_filter(['Slug: '.$author->slug, $author->nationality])),
                'meta' => 'Tác giả',
                'url' => route('admin.catalog.taxonomy.index', ['tab' => 'authors', 'search' => $author->name]),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchPublishers(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('publishers')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => Publisher::query()->select(['id', 'name', 'slug']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('name', 'like', $like)->orWhere('slug', 'like', $like);
                }
            })
            ->orderBy('name')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderBy('name')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $publisher) {
            $score = $this->scoreMatch($query, $normalizedQuery, [(string) $publisher->slug], [(string) $publisher->name]);
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'publisher:'.$publisher->id,
                'type' => 'publishers',
                'type_label' => self::GROUP_META['publishers']['label'],
                'badge' => self::GROUP_META['publishers']['badge'],
                'title' => (string) $publisher->name,
                'subtitle' => 'Slug: '.$publisher->slug,
                'meta' => 'Nhà xuất bản',
                'url' => route('admin.catalog.taxonomy.index', ['tab' => 'publishers', 'search' => $publisher->name]),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchOrders(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('orders')) {
            return [];
        }

        $accessibleBranchIds = $context['accessible_commerce_branch_ids'];
        $canAccessCentralWarehouse = (bool) $context['can_access_central_warehouse'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($accessibleBranchIds, $canAccessCentralWarehouse): Builder {
            return Order::query()
                ->select([
                    'id',
                    'order_code',
                    'recipient_name',
                    'recipient_phone',
                    'recipient_email',
                    'status',
                    'grand_total_vnd',
                    'fulfillment_branch_id',
                    'pickup_branch_id',
                ])
                ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                    $q->where(static function (Builder $nested) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                        $nested->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                            ->orWhereIn('pickup_branch_id', $accessibleBranchIds);

                        if ($canAccessCentralWarehouse) {
                            $nested->orWhere(static function (Builder $unassigned): void {
                                $unassigned->whereNull('fulfillment_branch_id')
                                    ->whereNull('pickup_branch_id');
                            });
                        }
                    });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('order_code', 'like', $like)
                        ->orWhere('recipient_name', 'like', $like)
                        ->orWhere('recipient_phone', 'like', $like)
                        ->orWhere('recipient_email', 'like', $like);
                }
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $order) {
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $order->order_code, (string) $order->recipient_phone, (string) $order->recipient_email],
                [(string) $order->recipient_name],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'order:'.$order->id,
                'type' => 'orders',
                'type_label' => self::GROUP_META['orders']['label'],
                'badge' => $order->status?->label() ?? self::GROUP_META['orders']['badge'],
                'title' => (string) $order->order_code,
                'subtitle' => implode(' · ', array_filter([
                    $order->recipient_name,
                    $order->recipient_phone,
                    $order->recipient_email,
                ])),
                'meta' => Formatters::formatVnd((int) $order->grand_total_vnd),
                'url' => route('admin.orders.show', $order),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchInvoices(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('invoices') || ! Schema::hasTable('orders')) {
            return [];
        }

        $accessibleBranchIds = $context['accessible_commerce_branch_ids'];
        $canAccessCentralWarehouse = (bool) $context['can_access_central_warehouse'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($accessibleBranchIds, $canAccessCentralWarehouse): Builder {
            return Invoice::query()
                ->with(['order:id,order_code,fulfillment_branch_id,pickup_branch_id'])
                ->select(['id', 'invoice_number', 'order_id', 'status', 'customer_name_snapshot', 'customer_phone_snapshot', 'grand_total_vnd'])
                ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                    $q->whereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                        $orderQuery->where(static function (Builder $nested) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                            $nested->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                                ->orWhereIn('pickup_branch_id', $accessibleBranchIds);

                            if ($canAccessCentralWarehouse) {
                                $nested->orWhere(static function (Builder $unassigned): void {
                                    $unassigned->whereNull('fulfillment_branch_id')
                                        ->whereNull('pickup_branch_id');
                                });
                            }
                        });
                    });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('invoice_number', 'like', $like)
                        ->orWhere('customer_name_snapshot', 'like', $like)
                        ->orWhere('customer_phone_snapshot', 'like', $like);
                }
                $q->orWhereHas('order', static function (Builder $oq) use ($likeTerms): void {
                    $oq->where(static function (Builder $nested) use ($likeTerms): void {
                        foreach ($likeTerms as $like) {
                            $nested->orWhere('order_code', 'like', $like);
                        }
                    });
                });
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $invoice) {
            $orderCode = (string) ($invoice->order?->order_code ?? '');
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $invoice->invoice_number, $orderCode, (string) $invoice->customer_phone_snapshot],
                [(string) $invoice->customer_name_snapshot],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'invoice:'.$invoice->id,
                'type' => 'invoices',
                'type_label' => self::GROUP_META['invoices']['label'],
                'badge' => $invoice->status?->label() ?? self::GROUP_META['invoices']['badge'],
                'title' => (string) $invoice->invoice_number,
                'subtitle' => implode(' · ', array_filter([
                    $invoice->customer_name_snapshot,
                    $orderCode !== '' ? 'Đơn '.$orderCode : null,
                ])),
                'meta' => Formatters::formatVnd((int) $invoice->grand_total_vnd),
                'url' => route('admin.invoices.show', $invoice),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchShipments(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('shipments')) {
            return [];
        }

        $accessibleBranchIds = $context['accessible_commerce_branch_ids'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($accessibleBranchIds): Builder {
            return Shipment::query()
                ->with(['order:id,order_code,fulfillment_branch_id,pickup_branch_id'])
                ->select([
                    'id',
                    'shipment_code',
                    'order_id',
                    'branch_id',
                    'status',
                    'carrier_name',
                    'tracking_number',
                    'recipient_name_snapshot',
                    'recipient_phone_snapshot',
                ])
                ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds): void {
                    $q->where(static function (Builder $nested) use ($accessibleBranchIds): void {
                        $nested->whereIn('branch_id', $accessibleBranchIds)
                            ->orWhereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds): void {
                                $orderQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                                    ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                            });
                    });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('shipment_code', 'like', $like)
                        ->orWhere('tracking_number', 'like', $like)
                        ->orWhere('carrier_name', 'like', $like)
                        ->orWhere('recipient_name_snapshot', 'like', $like)
                        ->orWhere('recipient_phone_snapshot', 'like', $like);
                }
                $q->orWhereHas('order', static function (Builder $oq) use ($likeTerms): void {
                    $oq->where(static function (Builder $nested) use ($likeTerms): void {
                        foreach ($likeTerms as $like) {
                            $nested->orWhere('order_code', 'like', $like);
                        }
                    });
                });
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $shipment) {
            $orderCode = (string) ($shipment->order?->order_code ?? '');
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $shipment->shipment_code, (string) $shipment->tracking_number, $orderCode],
                [(string) $shipment->carrier_name, (string) $shipment->recipient_name_snapshot],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'shipment:'.$shipment->id,
                'type' => 'shipments',
                'type_label' => self::GROUP_META['shipments']['label'],
                'badge' => $shipment->status?->label() ?? self::GROUP_META['shipments']['badge'],
                'title' => (string) $shipment->shipment_code,
                'subtitle' => implode(' · ', array_filter([
                    $shipment->recipient_name_snapshot,
                    $shipment->carrier_name,
                    $shipment->tracking_number ? 'Mã vận chuyển: '.$shipment->tracking_number : null,
                    $orderCode !== '' ? 'Đơn '.$orderCode : null,
                ])),
                'meta' => $shipment->carrier_name ?: 'Vận đơn',
                'url' => route('admin.shipments.show', $shipment),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchSuppliers(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('suppliers')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => Supplier::query()
            ->select(['id', 'code', 'name', 'status', 'contact_name', 'contact_phone', 'contact_email']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('contact_phone', 'like', $like)
                        ->orWhere('contact_email', 'like', $like);
                }
            })
            ->orderBy('name')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderBy('name')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $supplier) {
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $supplier->code, (string) $supplier->contact_phone, (string) $supplier->contact_email],
                [(string) $supplier->name, (string) $supplier->contact_name],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'supplier:'.$supplier->id,
                'type' => 'suppliers',
                'type_label' => self::GROUP_META['suppliers']['label'],
                'badge' => $supplier->status?->label() ?? self::GROUP_META['suppliers']['badge'],
                'title' => (string) $supplier->name,
                'subtitle' => implode(' · ', array_filter([
                    'Mã: '.$supplier->code,
                    $supplier->contact_phone,
                    $supplier->contact_email,
                ])),
                'meta' => (string) $supplier->code,
                'url' => route('admin.suppliers.show', $supplier),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchPurchaseOrders(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('purchase_orders')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => PurchaseOrder::query()
            ->with(['supplier:id,code,name'])
            ->select(['id', 'po_code', 'supplier_id', 'status', 'total_amount_vnd']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('po_code', 'like', $like);
                }
                $q->orWhereHas('supplier', static function (Builder $sq) use ($likeTerms): void {
                    $sq->where(static function (Builder $nested) use ($likeTerms): void {
                        foreach ($likeTerms as $like) {
                            $nested->orWhere('name', 'like', $like)->orWhere('code', 'like', $like);
                        }
                    });
                });
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $po) {
            $supplierName = (string) ($po->supplier?->name ?? '');
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $po->po_code, (string) ($po->supplier?->code ?? '')],
                [$supplierName],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'po:'.$po->id,
                'type' => 'purchase_orders',
                'type_label' => self::GROUP_META['purchase_orders']['label'],
                'badge' => $po->status?->label() ?? self::GROUP_META['purchase_orders']['badge'],
                'title' => (string) $po->po_code,
                'subtitle' => $supplierName !== '' ? 'NCC: '.$supplierName : 'Đơn đặt mua hàng',
                'meta' => Formatters::formatVnd((int) $po->total_amount_vnd),
                'url' => route('admin.procurement.show', $po),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchGoodsReceipts(string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('goods_receipts')) {
            return [];
        }

        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);
        $baseQuery = fn (): Builder => GoodsReceipt::query()
            ->with(['purchaseOrder:id,po_code', 'supplier:id,name'])
            ->select(['id', 'receipt_code', 'purchase_order_id', 'supplier_id', 'total_quantity_received', 'total_cost_vnd']);

        $sqlCandidates = $baseQuery()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('receipt_code', 'like', $like);
                }
                $q->orWhereHas('purchaseOrder', static function (Builder $pq) use ($likeTerms): void {
                    $pq->where(static function (Builder $nested) use ($likeTerms): void {
                        foreach ($likeTerms as $like) {
                            $nested->orWhere('po_code', 'like', $like);
                        }
                    });
                });
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $baseQuery()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $receipt) {
            $poCode = (string) ($receipt->purchaseOrder?->po_code ?? '');
            $supplierName = (string) ($receipt->supplier?->name ?? '');
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $receipt->receipt_code, $poCode],
                [$supplierName],
            );
            if ($score <= 0) {
                continue;
            }

            $url = $receipt->purchase_order_id
                ? route('admin.procurement.show', $receipt->purchase_order_id)
                : route('admin.procurement.index');

            $items[] = [
                'id' => 'receipt:'.$receipt->id,
                'type' => 'goods_receipts',
                'type_label' => self::GROUP_META['goods_receipts']['label'],
                'badge' => self::GROUP_META['goods_receipts']['badge'],
                'title' => (string) $receipt->receipt_code,
                'subtitle' => implode(' · ', array_filter([
                    $poCode !== '' ? 'PO: '.$poCode : null,
                    $supplierName !== '' ? 'NCC: '.$supplierName : null,
                ])),
                'meta' => $receipt->total_quantity_received.' cuốn · '.Formatters::formatVnd((int) $receipt->total_cost_vnd),
                'url' => $url,
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchTransfers(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('stock_transfers')) {
            return [];
        }

        $accessibleBranchIds = $context['accessible_commerce_branch_ids'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($accessibleBranchIds): Builder {
            return StockTransfer::query()
                ->with(['sourceBranch:id,name,code', 'destinationBranch:id,name,code'])
                ->select(['id', 'transfer_code', 'source_branch_id', 'destination_branch_id', 'status'])
                ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds): void {
                    $q->where(static function (Builder $nested) use ($accessibleBranchIds): void {
                        $nested->whereIn('source_branch_id', $accessibleBranchIds)
                            ->orWhereIn('destination_branch_id', $accessibleBranchIds);
                    });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('transfer_code', 'like', $like);
                }
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $transfer) {
            $sourceName = (string) ($transfer->sourceBranch?->name ?? '');
            $destName = (string) ($transfer->destinationBranch?->name ?? '');
            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $transfer->transfer_code],
                [$sourceName, $destName],
            );
            if ($score <= 0) {
                continue;
            }

            $items[] = [
                'id' => 'transfer:'.$transfer->id,
                'type' => 'transfers',
                'type_label' => self::GROUP_META['transfers']['label'],
                'badge' => $transfer->status?->label() ?? self::GROUP_META['transfers']['badge'],
                'title' => (string) $transfer->transfer_code,
                'subtitle' => trim($sourceName.' → '.$destName, ' →'),
                'meta' => 'Điều chuyển kho',
                'url' => route('admin.transfers.show', $transfer),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchInventoryLots(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('inventory_lots')) {
            return [];
        }

        $accessibleBranchIds = $context['accessible_commerce_branch_ids'];
        $canAccessCentralWarehouse = (bool) $context['can_access_central_warehouse'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($accessibleBranchIds, $canAccessCentralWarehouse): Builder {
            return InventoryLot::query()
                ->with(['bookEdition:id,book_id,sku,isbn', 'bookEdition.book:id,title', 'branch:id,name,code'])
                ->select(['id', 'lot_code', 'book_edition_id', 'branch_id', 'remaining_quantity', 'reserved_quantity', 'unit_cost_vnd'])
                ->when($accessibleBranchIds !== null, static function (Builder $q) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                    $q->where(static function (Builder $nested) use ($accessibleBranchIds, $canAccessCentralWarehouse): void {
                        $nested->whereIn('branch_id', $accessibleBranchIds);
                        if ($canAccessCentralWarehouse) {
                            $nested->orWhereNull('branch_id');
                        }
                    });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('lot_code', 'like', $like);
                }
                $q->orWhereHas('bookEdition', static function (Builder $eq) use ($likeTerms): void {
                    $eq->where(static function (Builder $nested) use ($likeTerms): void {
                        foreach ($likeTerms as $like) {
                            $nested->orWhere('sku', 'like', $like)->orWhere('isbn', 'like', $like);
                        }
                        $nested->orWhereHas('book', static function (Builder $bq) use ($likeTerms): void {
                            $bq->where(static function (Builder $bn) use ($likeTerms): void {
                                foreach ($likeTerms as $like) {
                                    $bn->orWhere('title', 'like', $like);
                                }
                            });
                        });
                    });
                });
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $lot) {
            $sku = (string) ($lot->bookEdition?->sku ?? '');
            $bookTitle = (string) ($lot->bookEdition?->book?->title ?? '');
            $branchName = (string) ($lot->branch?->name ?? 'Chưa phân bổ');

            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $lot->lot_code, $sku],
                [$bookTitle, $branchName],
            );
            if ($score <= 0) {
                continue;
            }

            $available = max(0, (int) $lot->remaining_quantity - (int) $lot->reserved_quantity);
            $routeParams = ['lot_search' => $lot->lot_code];
            if ($lot->branch_id !== null) {
                $routeParams['branch_id'] = $lot->branch_id;
            }

            $items[] = [
                'id' => 'lot:'.$lot->id,
                'type' => 'inventory_lots',
                'type_label' => self::GROUP_META['inventory_lots']['label'],
                'badge' => self::GROUP_META['inventory_lots']['badge'],
                'title' => (string) $lot->lot_code,
                'subtitle' => implode(' · ', array_filter([$bookTitle, $sku !== '' ? 'SKU: '.$sku : null, $branchName])),
                'meta' => 'Khả dụng: '.$available.' cuốn',
                'url' => route('admin.inventory.index', $routeParams),
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchBranches(User $user, array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('branches')) {
            return [];
        }

        $canViewAllBranches = (bool) $context['can_view_branches'];
        $accessibleBranchIds = $context['accessible_branch_ids'];
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($canViewAllBranches, $accessibleBranchIds): Builder {
            return Branch::query()
                ->select(['id', 'code', 'name', 'type', 'status', 'address', 'phone'])
                ->when(! $canViewAllBranches, static fn (Builder $q) => $q->whereIn('id', $accessibleBranchIds));
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('code', 'like', $like)
                        ->orWhere('name', 'like', $like)
                        ->orWhere('address', 'like', $like);
                }
            })
            ->orderBy('name')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderBy('name')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $branch) {
            if (! Gate::forUser($user)->allows('view', $branch)
                && ! ($branch->type === BranchType::CentralWarehouse && $context['can_access_central_warehouse'])
            ) {
                continue;
            }

            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $branch->code, (string) $branch->phone],
                [(string) $branch->name, (string) $branch->address],
            );
            if ($score <= 0) {
                continue;
            }

            $url = $branch->type === BranchType::CentralWarehouse && $context['can_access_central_warehouse']
                ? route('admin.central-warehouse.show')
                : route('admin.branches.show', $branch);

            $items[] = [
                'id' => 'branch:'.$branch->id,
                'type' => 'branches',
                'type_label' => self::GROUP_META['branches']['label'],
                'badge' => $branch->type?->label() ?? self::GROUP_META['branches']['badge'],
                'title' => (string) $branch->name,
                'subtitle' => implode(' · ', array_filter(['Mã: '.$branch->code, $branch->address])),
                'meta' => $branch->status?->label() ?? '',
                'url' => $url,
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * Tìm kiếm tài khoản khách hàng & nhân sự với giới hạn phân quyền nghiêm ngặt.
     * - Super Admin: tìm toàn bộ tài khoản (khách hàng và nhân sự).
     * - Quản trị viên chi nhánh có quyền `staff.view`: CHỈ tìm nhân sự thuộc chi nhánh được phân công.
     * Tuyệt đối KHÔNG trả về mật khẩu, mật khẩu tạm hoặc dữ liệu bí mật.
     *
     * @param  array<string, mixed>  $context
     * @return list<array<string, mixed>>
     */
    private function searchAccounts(array $context, string $query, string $normalizedQuery): array
    {
        if (! Schema::hasTable('users')) {
            return [];
        }

        $isSuperAdmin = (bool) $context['is_super_admin'];
        $staffBranchIds = $context['staff_viewable_branch_ids'];

        if (! $isSuperAdmin && $staffBranchIds === []) {
            return [];
        }

        $hasStaffProfiles = Schema::hasTable('staff_profiles');
        $likeTerms = $this->buildLikeTerms($query, $normalizedQuery);

        $scopedBase = function () use ($isSuperAdmin, $staffBranchIds, $hasStaffProfiles): Builder {
            return User::query()
                ->when($hasStaffProfiles, static fn (Builder $q) => $q->with(['staffProfile:id,user_id,staff_code,job_title']))
                ->select(['id', 'name', 'email', 'account_status', 'staff_access_status'])
                ->when(! $isSuperAdmin, static function (Builder $q) use ($staffBranchIds): void {
                    $q->where('staff_access_status', '!=', StaffAccessStatus::NotApplicable->value)
                        ->where(static function (Builder $nested) use ($staffBranchIds): void {
                            $nested->whereHas('branchAssignments', static function (Builder $ba) use ($staffBranchIds): void {
                                $ba->whereIn('branch_id', $staffBranchIds);
                            })->orWhereHas('staffActivationProposals', static function (Builder $sp) use ($staffBranchIds): void {
                                $sp->whereIn('branch_id', $staffBranchIds);
                            });
                        });
                });
        };

        $sqlCandidates = $scopedBase()
            ->where(function (Builder $q) use ($likeTerms, $hasStaffProfiles): void {
                foreach ($likeTerms as $like) {
                    $q->orWhere('name', 'like', $like)->orWhere('email', 'like', $like);
                }
                if ($hasStaffProfiles) {
                    $q->orWhereHas('staffProfile', static function (Builder $sp) use ($likeTerms): void {
                        $sp->where(static function (Builder $nested) use ($likeTerms): void {
                            foreach ($likeTerms as $like) {
                                $nested->orWhere('staff_code', 'like', $like);
                            }
                        });
                    });
                }
            })
            ->orderByDesc('id')
            ->limit(self::CANDIDATE_SQL_LIMIT)
            ->get();

        $candidates = $this->mergeWithFallbackCandidates(
            $sqlCandidates,
            fn () => $scopedBase()->orderByDesc('id')->limit(self::CANDIDATE_FALLBACK_LIMIT)->get(),
        );

        $items = [];
        foreach ($candidates as $account) {
            $staffCode = $hasStaffProfiles ? (string) ($account->staffProfile?->staff_code ?? '') : '';
            $jobTitle = $hasStaffProfiles ? (string) ($account->staffProfile?->job_title ?? '') : '';
            $isStaff = $account->staff_access_status !== StaffAccessStatus::NotApplicable;

            $score = $this->scoreMatch(
                $query,
                $normalizedQuery,
                [(string) $account->email, $staffCode],
                [(string) $account->name, $jobTitle],
            );
            if ($score <= 0) {
                continue;
            }

            $url = $isStaff
                ? route('admin.staff.show', $account)
                : route('admin.accounts.customer.show', $account);

            $items[] = [
                'id' => 'account:'.$account->id,
                'type' => 'accounts',
                'type_label' => self::GROUP_META['accounts']['label'],
                'badge' => $isStaff ? 'Nhân sự' : 'Khách hàng',
                'title' => (string) $account->name,
                'subtitle' => implode(' · ', array_filter([
                    $account->email,
                    $staffCode !== '' ? 'Mã NV: '.$staffCode : null,
                    $jobTitle !== '' ? $jobTitle : null,
                ])),
                'meta' => $account->account_status?->label() ?? '',
                'url' => $url,
                'score' => $score,
            ];
        }

        return $this->sortScoredItems($items);
    }

    /**
     * Tạo danh sách mẫu `LIKE` gồm từ khóa gốc và bản không dấu (nếu khác nhau).
     *
     * @return list<string>
     */
    private function buildLikeTerms(string $query, string $normalizedQuery): array
    {
        $terms = ['%'.$query.'%'];
        if ($normalizedQuery !== '' && mb_strtolower($query, 'UTF-8') !== $normalizedQuery) {
            $terms[] = '%'.$normalizedQuery.'%';
        }

        return $terms;
    }

    /**
     * Hợp nhất kết quả truy vấn SQL `LIKE` với tập ứng viên có giới hạn nhằm bắt chính xác
     * bản ghi tiếng Việt có dấu khi người dùng gõ không dấu trên SQLite.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, TModel>  $sqlCandidates
     * @param  callable(): \Illuminate\Database\Eloquent\Collection<int, TModel>  $fallbackLoader
     * @return list<TModel>
     */
    private function mergeWithFallbackCandidates($sqlCandidates, callable $fallbackLoader): array
    {
        $merged = [];
        foreach ($sqlCandidates as $model) {
            $merged[$model->getKey()] = $model;
        }

        if (count($merged) < self::CANDIDATE_SQL_LIMIT) {
            foreach ($fallbackLoader() as $model) {
                $key = $model->getKey();
                if (! isset($merged[$key])) {
                    $merged[$key] = $model;
                }
            }
        }

        return array_values($merged);
    }

    /**
     * Chấm điểm độ khớp phía máy chủ:
     * - 100: Khớp chính xác mã định danh (SKU, ISBN, mã đơn, mã hóa đơn, mã vận đơn, mã PO, mã lô...)
     * - 90: Khớp chính xác tiêu đề / tên chính
     * - 85: Khớp tiền tố trên mã định danh
     * - 80: Khớp tiền tố trên tiêu đề / tên chính
     * - 60: Khớp chuỗi con giữ nguyên dấu (không phân biệt hoa thường)
     * - 45: Khớp chuỗi con tiếng Việt không dấu
     * - 40: Khớp đủ mọi từ khóa thành phần (không dấu)
     *
     * @param  list<string>  $codeFields
     * @param  list<string>  $textFields
     */
    private function scoreMatch(string $rawQuery, string $normalizedQuery, array $codeFields, array $textFields): int
    {
        if ($normalizedQuery === '') {
            return 0;
        }

        $lowerQuery = mb_strtolower($rawQuery, 'UTF-8');
        $best = 0;

        foreach ($codeFields as $field) {
            $trimmed = trim($field);
            if ($trimmed === '') {
                continue;
            }
            $lowerField = mb_strtolower($trimmed, 'UTF-8');
            $normField = self::normalizeVietnamese($trimmed);

            if ($lowerField === $lowerQuery || $normField === $normalizedQuery) {
                return 100;
            }
            if (str_starts_with($lowerField, $lowerQuery) || str_starts_with($normField, $normalizedQuery)) {
                $best = max($best, 85);
            } elseif (str_contains($lowerField, $lowerQuery)) {
                $best = max($best, 65);
            } elseif (str_contains($normField, $normalizedQuery)) {
                $best = max($best, 50);
            }
        }

        $combinedNormalized = [];
        foreach ($textFields as $index => $field) {
            $trimmed = trim($field);
            if ($trimmed === '') {
                continue;
            }
            $lowerField = mb_strtolower($trimmed, 'UTF-8');
            $normField = self::normalizeVietnamese($trimmed);
            $combinedNormalized[] = $normField;

            if ($index === 0 && ($lowerField === $lowerQuery || $normField === $normalizedQuery)) {
                $best = max($best, 90);
            } elseif ($index === 0 && (str_starts_with($lowerField, $lowerQuery) || str_starts_with($normField, $normalizedQuery))) {
                $best = max($best, 80);
            } elseif (str_contains($lowerField, $lowerQuery)) {
                $best = max($best, 60);
            } elseif (str_contains($normField, $normalizedQuery)) {
                $best = max($best, 45);
            }
        }

        if ($best === 0 && $combinedNormalized !== []) {
            $tokens = array_values(array_filter(explode(' ', $normalizedQuery), static fn (string $t): bool => $t !== ''));
            if (count($tokens) > 1) {
                $haystack = implode(' ', $combinedNormalized);
                $allMatched = true;
                foreach ($tokens as $token) {
                    if (! str_contains($haystack, $token)) {
                        $allMatched = false;
                        break;
                    }
                }
                if ($allMatched) {
                    $best = 40;
                }
            }
        }

        return $best;
    }

    /**
     * Sắp xếp kết quả giảm dần theo điểm khớp, sau đó tăng dần theo tiêu đề.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function sortScoredItems(array $items): array
    {
        usort($items, static function (array $a, array $b): int {
            $scoreCmp = ($b['score'] ?? 0) <=> ($a['score'] ?? 0);
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return strcmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
        });

        return $items;
    }
}
