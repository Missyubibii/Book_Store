<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Services\CatalogImport\CatalogTaxonomyGeneratorService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Điều phối giao diện quản trị Cấu trúc Danh mục Sách (Cây Cha -> Con -> Thẻ) và Bảng độ phủ dữ liệu.
 *
 * Luồng xử lý:
 * GET /quan-tri/danh-muc-sach/cau-truc -> Hiển thị bảng độ phủ thực tế & rà soát tệp đề xuất cấu trúc danh mục
 * POST /quan-tri/danh-muc-sach/cau-truc/tao-de-xuat -> Tạo tệp đề xuất dry-run (không ghi CSDL)
 * POST /quan-tri/danh-muc-sach/cau-truc/{manifestId}/phe-duyet -> Nhập có kiểm soát khi bảng `book_tags` đã sẵn sàng.
 */
class CatalogStructureController extends Controller
{
    public function __construct(
        private readonly CatalogTaxonomyGeneratorService $generator,
    ) {}

    /**
     * Hiển thị màn hình Thống kê danh mục (Production-safe business analytics):
     * KPI quản trị danh mục thực tế và bảng cây danh mục phân cấp thu gọn/mở rộng với đếm sách DISTINCT.
     *
     * Entry point: GET /quan-tri/danh-muc-sach/thong-ke (`admin.catalog.statistics.index`)
     * Output: View `admin.catalog.statistics`
     */
    public function statistics(Request $request): View
    {
        Gate::authorize('viewAny', BookCategory::class);

        $search = trim((string) $request->query('q', ''));
        $filter = trim((string) $request->query('filter', 'all'));
        $allowedFilters = ['all', 'published', 'draft_only', 'empty'];
        if (! in_array($filter, $allowedFilters, true)) {
            $filter = 'all';
        }

        $analytics = $this->buildCatalogStatisticsPayload($request, $search, $filter);

        return view('admin.catalog.statistics', [
            'kpis' => $analytics['kpis'],
            'rootPaginator' => $analytics['root_paginator'],
            'totalRootsCount' => $analytics['total_roots_count'],
            'filteredRootsCount' => $analytics['filtered_roots_count'],
            'search' => $search,
            'activeFilter' => $filter,
            'hasActiveServerFilter' => $search !== '' || $filter !== 'all',
        ]);
    }

    /**
     * Hiển thị giao diện rà soát cấu trúc danh mục sách và bảng độ phủ số lượng sách theo danh mục/thẻ.
     *
     * Entry point: GET /quan-tri/danh-muc-sach/cau-truc (`admin.catalog.structure.index`)
     * Output: View `admin.catalog.structure`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', BookCategory::class);

        $proposals = $this->generator->listTaxonomyManifests(10);
        $selectedId = trim((string) $request->query('manifest', ''));
        $activeProposal = null;

        if ($selectedId !== '') {
            try {
                $activeProposal = $this->generator->loadTaxonomyManifest($selectedId);
            } catch (RuntimeException) {
                $activeProposal = $proposals[0] ?? null;
            }
        } elseif ($proposals !== []) {
            $activeProposal = $proposals[0];
        }

        return view('admin.catalog.structure', [
            'coverage' => $this->generator->coverageSummary(),
            'proposals' => $proposals,
            'activeProposal' => $activeProposal,
        ]);
    }

    /**
     * Tạo tệp đề xuất cấu trúc danh mục mới ở chế độ dry-run (không sửa CSDL).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/cau-truc/tao-de-xuat (`admin.catalog.structure.generate`)
     */
    public function generate(Request $request): RedirectResponse
    {
        Gate::authorize('create', BookCategory::class);

        $enableGemini = $request->boolean('enable_gemini', false);
        $manifest = $this->generator->generateProposal(['enable_gemini' => $enableGemini]);

        return redirect()
            ->route('admin.catalog.structure.index', ['manifest' => $manifest['manifest_id']])
            ->with('success', "Đã tạo đề xuất cấu trúc {$manifest['manifest_id']} ({$manifest['summary']['parent_categories']} cha, {$manifest['summary']['child_categories']} con, {$manifest['summary']['distinct_tags']} thẻ dùng chung).");
    }

    /**
     * Phê duyệt và nhập có kiểm soát một tệp đề xuất cấu trúc danh mục vào CSDL (giao dịch nguyên tử, idempotent).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/cau-truc/{manifestId}/phe-duyet (`admin.catalog.structure.approve`)
     */
    public function approve(string $manifestId): RedirectResponse
    {
        Gate::authorize('create', BookCategory::class);

        try {
            $report = $this->generator->importTaxonomyManifest($manifestId);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('admin.catalog.structure.index', ['manifest' => $manifestId])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.structure.index', ['manifest' => $manifestId])
            ->with('success', "Đã nhập cấu trúc danh mục: +{$report['parents_created']} cha, +{$report['children_created']} con, +{$report['tags_created']} thẻ, {$report['associations_synced']} liên kết.");
    }

    /**
     * Tổng hợp KPI quản trị danh mục thực tế và cây danh mục phân cấp đếm sách DISTINCT.
     *
     * @return array{
     *     kpis: array<string, int>,
     *     root_paginator: LengthAwarePaginator,
     *     total_roots_count: int,
     *     filtered_roots_count: int
     * }
     */
    private function buildCatalogStatisticsPayload(Request $request, string $search, string $filter): array
    {
        $totalBooks = Schema::hasTable('books') ? Book::query()->count() : 0;
        $publishedBooks = Schema::hasTable('books')
            ? Book::query()->where('status', BookStatus::Published->value)->count()
            : 0;
        $draftBooks = Schema::hasTable('books')
            ? Book::query()->where('status', BookStatus::Draft->value)->count()
            : 0;

        $uncategorizedBooks = 0;
        if (Schema::hasTable('books') && Schema::hasTable('book_category')) {
            $uncategorizedBooks = (int) DB::table('books')
                ->whereNotExists(static function ($sub): void {
                    $sub->selectRaw('1')
                        ->from('book_category')
                        ->whereColumn('book_category.book_id', 'books.id');
                })
                ->count();
        }

        // Phiên bản sách in & tồn kho khả dụng theo từng book_id
        $editionsByBook = [];
        $activePrintedEditionsCount = 0;
        $totalAvailablePrintedStock = 0;

        if (Schema::hasTable('book_editions')) {
            $activePrintedEditionsCount = BookEdition::query()
                ->where('format', BookFormat::Printed->value)
                ->where('status', EditionStatus::Active->value)
                ->count();

            if (Schema::hasTable('inventory_lots')) {
                $lotAvailSub = DB::table('inventory_lots')
                    ->whereNotNull('branch_id')
                    ->where('remaining_quantity', '>', 0)
                    ->groupBy('book_edition_id')
                    ->select([
                        'book_edition_id',
                        DB::raw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as avail_qty'),
                    ]);

                $editionAggRows = DB::table('book_editions')
                    ->leftJoinSub($lotAvailSub, 'lot_avail', static function ($join): void {
                        $join->on('lot_avail.book_edition_id', '=', 'book_editions.id');
                    })
                    ->where('book_editions.format', BookFormat::Printed->value)
                    ->where('book_editions.status', EditionStatus::Active->value)
                    ->groupBy('book_editions.book_id')
                    ->select([
                        'book_editions.book_id',
                        DB::raw('COUNT(*) as editions_cnt'),
                        DB::raw('COALESCE(SUM(COALESCE(lot_avail.avail_qty, 0)), 0) as avail_stock'),
                    ])
                    ->get();
            } else {
                $editionAggRows = DB::table('book_editions')
                    ->where('format', BookFormat::Printed->value)
                    ->where('status', EditionStatus::Active->value)
                    ->groupBy('book_id')
                    ->select([
                        'book_id',
                        DB::raw('COUNT(*) as editions_cnt'),
                        DB::raw('COALESCE(SUM(stock_quantity), 0) as avail_stock'),
                    ])
                    ->get();
            }

            foreach ($editionAggRows as $row) {
                $stock = (int) $row->avail_stock;
                $editionsByBook[(int) $row->book_id] = [
                    'editions_count' => (int) $row->editions_cnt,
                    'available_stock' => $stock,
                ];
                $totalAvailablePrintedStock += $stock;
            }
        }

        // Doanh thu & số lượng bán 30 ngày gần nhất theo từng book_id (chỉ tính đơn thanh toán/hoàn tất hợp lệ)
        $sales30dByBook = [];
        if (Schema::hasTable('order_items') && Schema::hasTable('orders')) {
            $tz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
            $endUtc = CarbonImmutable::now($tz)->endOfDay()->utc();
            $startUtc = CarbonImmutable::now($tz)->subDays(29)->startOfDay()->utc();

            $salesRows = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->whereNotNull('order_items.book_id')
                ->where(static function ($q): void {
                    $q->where('orders.payment_status', PaymentStatus::Paid->value)
                        ->orWhere('orders.status', OrderStatus::Completed->value);
                })
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
                ->whereRaw(
                    'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                )
                ->groupBy('order_items.book_id')
                ->select([
                    'order_items.book_id',
                    DB::raw('COALESCE(SUM(order_items.quantity), 0) as units_sold'),
                    DB::raw('COALESCE(SUM(order_items.line_total_vnd), 0) as revenue_vnd'),
                ])
                ->get();

            foreach ($salesRows as $row) {
                $sales30dByBook[(int) $row->book_id] = [
                    'units_sold' => (int) $row->units_sold,
                    'revenue_vnd' => (int) $row->revenue_vnd,
                ];
            }
        }

        // Tải toàn bộ danh mục và quan hệ book_category -> books
        $categories = Schema::hasTable('book_categories')
            ? BookCategory::query()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'slug', 'parent_id', 'is_active', 'sort_order'])
            : collect();

        $directBooksByCategory = [];
        $bookStatusMap = [];
        if ($categories->isNotEmpty() && Schema::hasTable('book_category') && Schema::hasTable('books')) {
            $pivotRows = DB::table('book_category')
                ->join('books', 'books.id', '=', 'book_category.book_id')
                ->select(['book_category.book_category_id', 'books.id as book_id', 'books.status'])
                ->get();

            foreach ($pivotRows as $row) {
                $catId = (int) $row->book_category_id;
                $bookId = (int) $row->book_id;
                $directBooksByCategory[$catId][$bookId] = true;
                $bookStatusMap[$bookId] = (string) $row->status;
            }
        }

        $childrenMap = [];
        $categoryIds = $categories->pluck('id')->all();
        $categoryIdLookup = array_flip($categoryIds);
        $roots = [];

        foreach ($categories as $category) {
            $parentId = $category->parent_id !== null ? (int) $category->parent_id : null;
            if ($parentId === null || ! isset($categoryIdLookup[$parentId]) || $parentId === $category->id) {
                $roots[] = $category;
            } else {
                $childrenMap[$parentId][] = $category;
            }
        }

        $emptyCategoriesCount = 0;
        $draftOnlyCategoriesCount = 0;
        $builtRoots = [];

        foreach ($roots as $rootCategory) {
            [$node] = $this->buildCategoryTreeNode(
                $rootCategory,
                0,
                $childrenMap,
                $directBooksByCategory,
                $bookStatusMap,
                $editionsByBook,
                $sales30dByBook,
                $emptyCategoriesCount,
                $draftOnlyCategoriesCount,
            );
            $builtRoots[] = $node;
        }

        $totalRootsCount = count($builtRoots);

        // Lọc theo tìm kiếm & trạng thái trên toàn bộ danh mục gốc (giữ nguyên đường dẫn cha-con)
        $filteredRoots = [];
        $normalizedSearch = mb_strtolower($search, 'UTF-8');

        foreach ($builtRoots as $rootNode) {
            if ($this->categorySubtreeMatches($rootNode, $normalizedSearch, $filter)) {
                $filteredRoots[] = $rootNode;
            }
        }

        $filteredRootsCount = count($filteredRoots);

        // Phân trang theo nhóm danh mục gốc (7 danh mục gốc / trang)
        $perPage = 7;
        $currentPage = max(1, (int) $request->query('page', 1));
        $pageItems = array_slice($filteredRoots, ($currentPage - 1) * $perPage, $perPage);

        $rootPaginator = new LengthAwarePaginator(
            items: $pageItems,
            total: $filteredRootsCount,
            perPage: $perPage,
            currentPage: $currentPage,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return [
            'kpis' => [
                'total_books' => $totalBooks,
                'published_books' => $publishedBooks,
                'draft_books' => $draftBooks,
                'root_categories' => $totalRootsCount,
                'empty_categories' => $emptyCategoriesCount,
                'draft_only_categories' => $draftOnlyCategoriesCount,
                'uncategorized_books' => $uncategorizedBooks,
                'active_printed_editions' => $activePrintedEditionsCount,
                'available_printed_stock' => $totalAvailablePrintedStock,
            ],
            'root_paginator' => $rootPaginator,
            'total_roots_count' => $totalRootsCount,
            'filtered_roots_count' => $filteredRootsCount,
        ];
    }

    /**
     * Xây dựng đệ quy nút cây danh mục với tập hợp `book_id` DISTINCT trên toàn cây con.
     *
     * @param  array<int, list<BookCategory>>  $childrenMap
     * @param  array<int, array<int, bool>>  $directBooksByCategory
     * @param  array<int, string>  $bookStatusMap
     * @param  array<int, array{editions_count: int, available_stock: int}>  $editionsByBook
     * @param  array<int, array{units_sold: int, revenue_vnd: int}>  $sales30dByBook
     * @return array{0: array<string, mixed>, 1: array<int, bool>}
     */
    private function buildCategoryTreeNode(
        BookCategory $category,
        int $depth,
        array $childrenMap,
        array $directBooksByCategory,
        array $bookStatusMap,
        array $editionsByBook,
        array $sales30dByBook,
        int &$emptyCategoriesCount,
        int &$draftOnlyCategoriesCount,
    ): array {
        $distinctBookIds = $directBooksByCategory[$category->id] ?? [];
        $childNodes = [];
        $descendantsCount = 0;

        foreach ($childrenMap[$category->id] ?? [] as $childCategory) {
            [$childNode, $childBookIds] = $this->buildCategoryTreeNode(
                $childCategory,
                $depth + 1,
                $childrenMap,
                $directBooksByCategory,
                $bookStatusMap,
                $editionsByBook,
                $sales30dByBook,
                $emptyCategoriesCount,
                $draftOnlyCategoriesCount,
            );
            $childNodes[] = $childNode;
            $descendantsCount += 1 + (int) $childNode['descendants_count'];
            foreach ($childBookIds as $bookId => $_) {
                $distinctBookIds[$bookId] = true;
            }
        }

        $distinctCount = count($distinctBookIds);
        $publishedCount = 0;
        $draftCount = 0;
        $printedEditionsCount = 0;
        $availableStock = 0;
        $unitsSold30d = 0;
        $revenue30dVnd = 0;

        foreach (array_keys($distinctBookIds) as $bookId) {
            $status = $bookStatusMap[$bookId] ?? '';
            if ($status === BookStatus::Published->value) {
                $publishedCount++;
            } elseif ($status === BookStatus::Draft->value) {
                $draftCount++;
            }

            if (isset($editionsByBook[$bookId])) {
                $printedEditionsCount += $editionsByBook[$bookId]['editions_count'];
                $availableStock += $editionsByBook[$bookId]['available_stock'];
            }

            if (isset($sales30dByBook[$bookId])) {
                $unitsSold30d += $sales30dByBook[$bookId]['units_sold'];
                $revenue30dVnd += $sales30dByBook[$bookId]['revenue_vnd'];
            }
        }

        if ($distinctCount === 0) {
            $emptyCategoriesCount++;
            $stateFlag = 'empty';
        } elseif ($publishedCount === 0 && $draftCount > 0) {
            $draftOnlyCategoriesCount++;
            $stateFlag = 'draft_only';
        } elseif ($publishedCount > 0) {
            $stateFlag = 'published';
        } else {
            $stateFlag = 'other';
        }

        return [
            [
                'id' => $category->id,
                'parent_id' => $category->parent_id !== null ? (int) $category->parent_id : null,
                'name' => (string) $category->name,
                'slug' => (string) $category->slug,
                'is_active' => (bool) $category->is_active,
                'depth' => $depth,
                'distinct_books' => $distinctCount,
                'published_books' => $publishedCount,
                'draft_books' => $draftCount,
                'printed_editions_count' => $printedEditionsCount,
                'available_stock' => $availableStock,
                'units_sold_30d' => $unitsSold30d,
                'revenue_30d_vnd' => $revenue30dVnd,
                'state_flag' => $stateFlag,
                'direct_children_count' => count($childNodes),
                'descendants_count' => $descendantsCount,
                'children' => $childNodes,
            ],
            $distinctBookIds,
        ];
    }

    /**
     * Kiểm tra một nhánh danh mục (nút hiện tại hoặc bất kỳ danh mục con nào) có khớp điều kiện tìm kiếm và bộ lọc không.
     *
     * @param  array<string, mixed>  $node
     */
    private function categorySubtreeMatches(array $node, string $normalizedSearch, string $filter): bool
    {
        $nameMatches = $normalizedSearch === ''
            || str_contains(mb_strtolower((string) $node['name'], 'UTF-8'), $normalizedSearch)
            || str_contains(mb_strtolower((string) $node['slug'], 'UTF-8'), $normalizedSearch);

        $filterMatches = match ($filter) {
            'published' => (int) $node['published_books'] > 0,
            'draft_only' => (int) $node['published_books'] === 0 && (int) $node['draft_books'] > 0,
            'empty' => (int) $node['distinct_books'] === 0,
            default => true,
        };

        if ($nameMatches && $filterMatches) {
            return true;
        }

        foreach ($node['children'] as $child) {
            if ($this->categorySubtreeMatches($child, $normalizedSearch, $filter)) {
                return true;
            }
        }

        return false;
    }
}
