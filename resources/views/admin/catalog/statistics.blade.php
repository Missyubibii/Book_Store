{{--
    Thống kê Danh mục Sách (Production-Safe Business Analytics) — Book_Store Liquid White
    - Entry point: GET /quan-tri/danh-muc-sach/thong-ke (`admin.catalog.statistics.index`)
    - Data source: CatalogStructureController::statistics
    - Hiển thị KPI quản trị danh mục thực tế và bảng cây danh mục phân cấp thu gọn/mở rộng với đếm sách DISTINCT.
    - Không sử dụng Alpine.js; tương tác bằng HTML máy chủ + Vanilla JS (`initCatalogStatisticsUi`).
--}}
@extends('layouts.admin')

@section('title', 'Thống kê danh mục — Book_Store')
@section('header_title', 'Thống kê danh mục')

@section('content')
@php
    $flatRows = [];
    $flattenTree = static function (array $nodes, array $ancestors = []) use (&$flattenTree, &$flatRows): void {
        foreach ($nodes as $node) {
            $childIds = [];
            $collectDescendantIds = static function (array $children) use (&$collectDescendantIds, &$childIds): void {
                foreach ($children as $ch) {
                    $childIds[] = 'cat-row-'.$ch['id'];
                    if (! empty($ch['children'])) {
                        $collectDescendantIds($ch['children']);
                    }
                }
            };
            if (! empty($node['children'])) {
                $collectDescendantIds($node['children']);
            }

            $flatRows[] = [
                'node' => $node,
                'ancestors' => $ancestors,
                'descendant_row_ids' => $childIds,
            ];

            if (! empty($node['children'])) {
                $flattenTree($node['children'], array_merge($ancestors, [$node['id']]));
            }
        }
    };
    $flattenTree($rootPaginator->items());

    $filterChips = [
        'all' => 'Tất cả',
        'published' => 'Có sách phát hành',
        'draft_only' => 'Chỉ bản nháp',
        'empty' => 'Danh mục trống',
    ];
@endphp

<div class="bs-cr-canvas" data-cs-root>
    <x-admin.page-header
        title="Thống kê danh mục"
        subtitle="Tổng quan sức khỏe danh mục sách, phân bổ đầu sách riêng biệt (DISTINCT) theo cây phân cấp, tồn kho sách in và doanh thu 30 ngày."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Thống kê danh mục</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.catalog.taxonomy.index')">
                Phân loại danh mục
            </x-admin.button>
            <x-admin.button variant="primary" size="sm" :href="route('admin.books.create')">
                + Thêm sách mới
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 1. KPI QUẢN TRỊ DANH MỤC THỰC TẾ ==================== --}}
    <section aria-labelledby="cs-kpi-heading" class="bs-cr-section">
        <h2 id="cs-kpi-heading" class="sr-only">Chỉ số tổng quan danh mục sách</h2>
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Tổng đầu sách (DISTINCT)</div>
                <div class="bs-cr-kpi-value">{{ number_format($kpis['total_books'], 0, ',', '.') }}</div>
                <div class="bs-cr-kpi-note">
                    Phát hành: <strong>{{ number_format($kpis['published_books'], 0, ',', '.') }}</strong> · Nháp: <strong>{{ number_format($kpis['draft_books'], 0, ',', '.') }}</strong>
                </div>
            </article>

            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">Sách đang phát hành</div>
                <div class="bs-cr-kpi-value">{{ number_format($kpis['published_books'], 0, ',', '.') }}</div>
                <div class="bs-cr-kpi-note">
                    Bản nháp chờ hoàn thiện: {{ number_format($kpis['draft_books'], 0, ',', '.') }} đầu sách
                </div>
            </article>

            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Cấu trúc danh mục gốc</div>
                <div class="bs-cr-kpi-value">{{ number_format($kpis['root_categories'], 0, ',', '.') }} danh mục</div>
                <div class="bs-cr-kpi-note">
                    Trống (0 sách): <strong>{{ number_format($kpis['empty_categories'], 0, ',', '.') }}</strong> · Chỉ bản nháp: <strong>{{ number_format($kpis['draft_only_categories'], 0, ',', '.') }}</strong>
                </div>
            </article>

            <article class="bs-cr-kpi-card {{ $kpis['uncategorized_books'] > 0 ? 'bs-cr-kpi-tone-warning' : 'bs-cr-kpi-tone-neutral' }}">
                <div class="bs-cr-kpi-label">Phiên bản in &amp; Tồn khả dụng</div>
                <div class="bs-cr-kpi-value">{{ number_format($kpis['active_printed_editions'], 0, ',', '.') }} ấn bản</div>
                <div class="bs-cr-kpi-note">
                    Tồn khả dụng: <strong>{{ number_format($kpis['available_printed_stock'], 0, ',', '.') }}</strong> cuốn · Chưa gắn danh mục: <strong>{{ number_format($kpis['uncategorized_books'], 0, ',', '.') }}</strong>
                </div>
            </article>
        </div>
    </section>

    {{-- ==================== 2. CÂY DANH MỤC PHÂN CẤP FULL-WIDTH ==================== --}}
    <x-admin.content-card title="Cây phân bổ sách theo Danh mục" heading-id="cs-category-tree-heading">
        <x-slot:headerActions>
            <span class="bs-cr-chip" data-cs-result-count>
                {{ number_format($filteredRootsCount, 0, ',', '.') }} / {{ number_format($totalRootsCount, 0, ',', '.') }} danh mục gốc
            </span>
        </x-slot:headerActions>

        {{-- Thanh công cụ tìm kiếm, lọc trạng thái và mở rộng / thu gọn cây --}}
        <div class="bs-ad-card-body bs-cs-toolbar-wrap">
            <div class="bs-cs-toolbar">
                <form method="GET" action="{{ route('admin.catalog.statistics.index') }}" class="bs-cs-search-form" data-cs-search-form>
                    @if ($activeFilter !== 'all')
                        <input type="hidden" name="filter" value="{{ $activeFilter }}">
                    @endif
                    <label for="cs-category-search" class="sr-only">Tìm danh mục theo tên hoặc đường dẫn</label>
                    <div class="bs-cs-search-input-wrap">
                        <svg class="bs-cs-search-icon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="8"/>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                        </svg>
                        <input
                            id="cs-category-search"
                            type="search"
                            name="q"
                            value="{{ $search }}"
                            placeholder="Tìm tên danh mục (lọc trực tiếp hoặc nhấn Enter tìm toàn bộ)..."
                            class="bs-cs-search-input"
                            data-cs-search-input
                            autocomplete="off"
                        >
                        <button
                            type="button"
                            class="bs-cs-clear-btn"
                            data-cs-search-clear
                            aria-label="Xóa từ khóa tìm kiếm"
                            @if ($search === '') hidden @endif
                        >
                            ×
                        </button>
                    </div>
                    <x-admin.button type="submit" variant="secondary" size="sm">
                        Tìm toàn bộ
                    </x-admin.button>
                </form>

                <div class="bs-cs-tree-actions" role="group" aria-label="Điều khiển đóng mở cây danh mục">
                    <x-admin.button type="button" variant="secondary" size="sm" data-cs-expand-all>
                        Mở rộng tất cả
                    </x-admin.button>
                    <x-admin.button type="button" variant="secondary" size="sm" data-cs-collapse-all>
                        Thu gọn tất cả
                    </x-admin.button>
                </div>
            </div>

            <div class="bs-cs-filter-chips" role="group" aria-label="Lọc danh mục theo tình trạng sách">
                @foreach ($filterChips as $chipKey => $chipLabel)
                    @php
                        $chipQuery = array_filter([
                            'q' => $search !== '' ? $search : null,
                            'filter' => $chipKey !== 'all' ? $chipKey : null,
                        ], static fn ($v) => $v !== null);
                    @endphp
                    <a
                        href="{{ route('admin.catalog.statistics.index', $chipQuery) }}"
                        class="bs-cs-chip-link {{ $activeFilter === $chipKey ? 'is-active' : '' }}"
                        data-cs-filter-chip="{{ $chipKey }}"
                        @if ($activeFilter === $chipKey) aria-current="page" @endif
                    >
                        {{ $chipLabel }}
                    </a>
                @endforeach
            </div>
        </div>

        @if ($flatRows === [])
            <div class="bs-ad-card-body">
                <x-admin.empty-state
                    title="{{ $hasActiveServerFilter ? 'Không tìm thấy danh mục phù hợp' : 'Chưa có danh mục sách nào' }}"
                    description="{{ $hasActiveServerFilter ? 'Thử xóa từ khóa hoặc chuyển bộ lọc sang Tất cả để xem toàn bộ cây danh mục.' : 'Tạo thể loại tại trang Phân loại danh mục để bắt đầu theo dõi thống kê.' }}"
                >
                    @if ($hasActiveServerFilter)
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.catalog.statistics.index')">
                            Đặt lại bộ lọc
                        </x-admin.button>
                    @else
                        <x-admin.button variant="primary" size="sm" :href="route('admin.catalog.taxonomy.index')">
                            Mở Phân loại danh mục
                        </x-admin.button>
                    @endif
                </x-admin.empty-state>
            </div>
        @else
            <div class="bs-cr-table-viewport" tabindex="0" aria-label="Bảng cây danh mục sách phân cấp">
                <table class="bs-ad-table bs-cs-tree-table" data-cs-tree-table>
                    <thead>
                        <tr>
                            <th>Danh mục</th>
                            <th class="text-right">Tổng sách (DISTINCT)</th>
                            <th class="text-right">Phát hành / Nháp</th>
                            <th class="text-right">Phiên bản in / Tồn kho</th>
                            <th class="text-right">Doanh thu 30 ngày</th>
                            <th class="text-right">Hành động</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($flatRows as $entry)
                            @php
                                $node = $entry['node'];
                                $depth = (int) $node['depth'];
                                $hasChildren = (int) $node['direct_children_count'] > 0;
                                $isCollapsedByDefault = $depth > 0 && ! $hasActiveServerFilter;
                                $isExpandedInitially = $hasChildren && $hasActiveServerFilter;
                            @endphp
                            <tr
                                id="cat-row-{{ $node['id'] }}"
                                class="bs-cs-row {{ $depth === 0 ? 'bs-cs-row-root' : 'bs-cs-row-child' }}"
                                data-cs-row
                                data-cat-id="{{ $node['id'] }}"
                                data-parent-id="{{ $node['parent_id'] ?? '' }}"
                                data-ancestor-ids="{{ implode(',', $entry['ancestors']) }}"
                                data-depth="{{ $depth }}"
                                data-state-flag="{{ $node['state_flag'] }}"
                                data-search-text="{{ mb_strtolower($node['name'].' '.$node['slug'], 'UTF-8') }}"
                                @if ($isCollapsedByDefault) hidden @endif
                            >
                                <td>
                                    <div class="bs-cs-cat-cell bs-cs-depth-{{ min($depth, 4) }}">
                                        @if ($hasChildren)
                                            <button
                                                type="button"
                                                class="bs-cs-toggle-btn"
                                                data-cs-toggle="{{ $node['id'] }}"
                                                aria-expanded="{{ $isExpandedInitially ? 'true' : 'false' }}"
                                                aria-controls="{{ implode(' ', $entry['descendant_row_ids']) }}"
                                                aria-label="Mở rộng hoặc thu gọn danh mục {{ $node['name'] }}"
                                            >
                                                <svg class="bs-cs-chevron" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                    <polyline points="9 18 15 12 9 6"/>
                                                </svg>
                                            </button>
                                        @else
                                            <span class="bs-cs-leaf-marker" aria-hidden="true">
                                                @if ($depth === 0)
                                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                        <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/>
                                                    </svg>
                                                @else
                                                    <span class="bs-cs-branch-dot"></span>
                                                @endif
                                            </span>
                                        @endif

                                        <div class="bs-cs-cat-info">
                                            <div class="bs-cs-cat-title-line">
                                                <span class="{{ $depth === 0 ? 'bs-cs-root-name' : 'bs-cs-child-name' }}">
                                                    {{ $node['name'] }}
                                                </span>
                                                @if ($hasChildren)
                                                    <span class="bs-cs-child-count">
                                                        {{ $node['direct_children_count'] }} danh mục con
                                                    </span>
                                                @endif
                                                @if (! $node['is_active'])
                                                    <x-admin.status-badge variant="neutral">Đang ẩn</x-admin.status-badge>
                                                @endif
                                            </div>
                                            <div class="bs-cr-row-meta">{{ $node['slug'] }}</div>
                                        </div>
                                    </div>
                                </td>

                                <td class="text-right font-semibold">
                                    {{ number_format($node['distinct_books'], 0, ',', '.') }}
                                </td>

                                <td class="text-right">
                                    <span class="bs-cr-text-success font-semibold">{{ number_format($node['published_books'], 0, ',', '.') }}</span>
                                    <span class="bs-cr-muted">/</span>
                                    <span>{{ number_format($node['draft_books'], 0, ',', '.') }}</span>
                                </td>

                                <td class="text-right">
                                    <div>{{ number_format($node['printed_editions_count'], 0, ',', '.') }} ấn bản</div>
                                    <div class="bs-cr-row-meta">{{ number_format($node['available_stock'], 0, ',', '.') }} cuốn khả dụng</div>
                                </td>

                                <td class="text-right">
                                    <div class="font-semibold">{{ \App\Support\Formatters::formatVnd($node['revenue_30d_vnd']) }}</div>
                                    <div class="bs-cr-row-meta">{{ number_format($node['units_sold_30d'], 0, ',', '.') }} cuốn bán</div>
                                </td>

                                <td class="text-right">
                                    <x-admin.button
                                        variant="secondary"
                                        size="sm"
                                        :href="route('admin.books.index', ['category_id' => $node['id']])"
                                    >
                                        Xem sách
                                    </x-admin.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                {{-- Trạng thái trống khi lọc trực tiếp bằng Vanilla JS không có kết quả trên trang hiện tại --}}
                <div class="bs-cs-client-empty" data-cs-client-empty hidden>
                    Không có danh mục nào khớp từ khóa trên trang hiện tại. Nhấn <strong>Tìm toàn bộ</strong> để tìm trên tất cả danh mục.
                </div>
            </div>

            <div class="bs-ad-card-body bs-cs-footer">
                <p class="bs-cr-footnote">
                    Mỗi cuốn sách gắn nhiều danh mục con chỉ được tính đúng <strong>1 lần (DISTINCT)</strong> tại danh mục cha tương ứng.
                </p>

                @if ($rootPaginator->hasPages())
                    <div class="bs-cs-pagination">
                        {{ $rootPaginator->links() }}
                    </div>
                @endif
            </div>
        @endif
    </x-admin.content-card>
</div>
@endsection
