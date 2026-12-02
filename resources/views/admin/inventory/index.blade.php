{{--
    Màn hình Quản lý kho hàng & Lô FIFO (`/quan-tri/kho-hang`)
    - Entry point: GET /quan-tri/kho-hang (`admin.inventory.index`)
    - Thao tác nhanh: Nhập kho (`admin.inventory.receive`), Xuất kho (`admin.inventory.issue`),
      Điều chỉnh kiểm kê (`admin.inventory.adjust`), Nhập kho hàng loạt (`admin.inventory.bulk-receive`),
      Phân bổ tồn đầu kỳ (`admin.inventory.reconcile-opening`).
    - Sổ cái đầy đủ: GET /quan-tri/kho-hang/lich-su (`admin.inventory.movements`).
    - Tương tác modal và phân trang từng phần (`[data-wh-table-section]`): `resources/js/admin.js`.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý kho hàng — Book_Store')
@section('header_title', 'Quản lý kho hàng')

@section('content')
@php
    $lowStockThreshold = (int) ($metrics['low_stock_threshold'] ?? \App\Services\Inventory\OrderInventoryService::LOW_STOCK_THRESHOLD);
    $selectedBranchId = $selectedBranchId ?? null;
    $branchEditionStockMap = $branchEditionStockMap ?? [];
    $lotFilters = $lotFilters ?? ['lot_search' => '', 'lot_origin' => '', 'lot_status' => 'all'];
    $lotOrigins = $lotOrigins ?? \App\Enums\InventoryLotOrigin::cases();
    $reservedUnits = (int) ($reservedUnits ?? 0);
    $canManageUnallocated = (bool) ($canManageUnallocated ?? false);

    $hasActiveFilters = $filters['search'] !== '' || $filters['stock_status'] !== 'all' || $selectedBranchId !== null;
    $hasLotFilters = $lotFilters['lot_search'] !== '' || $lotFilters['lot_origin'] !== '' || $lotFilters['lot_status'] !== 'all';

    $stockStatusOptions = [
        'all' => 'Tất cả trạng thái',
        'in_stock' => 'Còn hàng',
        'low_stock' => 'Sắp hết hàng',
        'out_of_stock' => 'Hết hàng',
    ];

    $lotStatusOptions = [
        'all' => 'Tất cả trạng thái lô',
        'available' => 'Còn khả dụng',
        'reserved' => 'Đang giữ chỗ',
        'active' => 'Còn tồn kho',
        'depleted' => 'Đã xuất hết',
    ];

    $selectedBranch = is_int($selectedBranchId)
        ? ($activeBranches ?? collect())->firstWhere('id', $selectedBranchId)
        : null;

    $totalScopedLocationUnits = array_sum(array_map(
        static fn (array $row): int => (int) ($row['available_qty'] ?? 0),
        $branchStockSummary ?? [],
    )) + (int) ($unallocatedUnits ?? 0);

    $buildLocationUrl = static function (int|string|null $targetBranchId) use ($filters, $lotFilters): string {
        $params = array_filter([
            'branch_id' => $targetBranchId,
            'search' => $filters['search'] !== '' ? $filters['search'] : null,
            'stock_status' => $filters['stock_status'] !== 'all' ? $filters['stock_status'] : null,
            'lot_search' => $lotFilters['lot_search'] !== '' ? $lotFilters['lot_search'] : null,
            'lot_origin' => $lotFilters['lot_origin'] !== '' ? $lotFilters['lot_origin'] : null,
            'lot_status' => $lotFilters['lot_status'] !== 'all' ? $lotFilters['lot_status'] : null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        return route('admin.inventory.index', $params);
    };

    $clearStockFilterUrl = route('admin.inventory.index', array_filter([
        'lot_search' => $lotFilters['lot_search'] !== '' ? $lotFilters['lot_search'] : null,
        'lot_origin' => $lotFilters['lot_origin'] !== '' ? $lotFilters['lot_origin'] : null,
        'lot_status' => $lotFilters['lot_status'] !== 'all' ? $lotFilters['lot_status'] : null,
        'lot_page' => isset($fifoLots) && $fifoLots->currentPage() > 1 ? $fifoLots->currentPage() : null,
    ], static fn ($value): bool => $value !== null && $value !== ''));

    $clearLotFilterUrl = route('admin.inventory.index', array_filter([
        'branch_id' => $selectedBranchId,
        'search' => $filters['search'] !== '' ? $filters['search'] : null,
        'stock_status' => $filters['stock_status'] !== 'all' ? $filters['stock_status'] : null,
        'stock_page' => $editions->currentPage() > 1 ? $editions->currentPage() : null,
    ], static fn ($value): bool => $value !== null && $value !== ''));
@endphp

<div class="bs-ad-dashboard-canvas" data-inventory-page>
    {{-- ==================== PHẦN A. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Quản lý kho hàng"
        subtitle="Theo dõi tồn kho theo phiên bản sách in, phân bổ địa điểm và truy xuất lô FIFO"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Quản lý kho hàng</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button
                type="button"
                variant="primary"
                size="sm"
                data-inv-open-quick-receive
                :disabled="$physicalEditionOptions->isEmpty()"
            >
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 5v14"/>
                    <path d="M5 12h14"/>
                </svg>
                <span>Nhập kho</span>
            </x-admin.button>

            <x-admin.button
                type="button"
                variant="secondary"
                size="sm"
                data-inv-open-bulk
                :disabled="$physicalEditionOptions->isEmpty()"
            >
                <span>Nhập kho hàng loạt</span>
            </x-admin.button>

            @if (\Illuminate\Support\Facades\Route::has('admin.transfers.index'))
                <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                    <span>Điều chuyển nội bộ</span>
                </x-admin.button>
            @endif

            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <polyline points="12 6 12 12 16 14"/>
                </svg>
                <span>Lịch sử biến động kho</span>
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== PHẦN B. KPI COMPACT ==================== --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Phiên bản sách in"
            :value="number_format((int) ($metrics['total_physical_editions'] ?? 0), 0, ',', '.')"
            subtext="Phiên bản vật lý theo dõi tồn kho"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Cuốn khả dụng"
            :value="number_format((int) ($metrics['total_available_units'] ?? 0), 0, ',', '.')"
            subtext="Tổng tồn kho sách in sẵn sàng bán"
            variant="green"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Hết hàng"
            :value="number_format((int) ($metrics['out_of_stock_count'] ?? 0), 0, ',', '.')"
            subtext="Tồn kho bằng 0, cần nhập bổ sung"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/>
                    <line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            :label="'Sắp hết hàng (<= '.$lowStockThreshold.' cuốn)'"
            :value="number_format((int) ($metrics['low_stock_count'] ?? 0), 0, ',', '.')"
            :subtext="'Còn từ 1 đến '.$lowStockThreshold.' cuốn trong kho'"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                    <line x1="12" y1="9" x2="12" y2="13"/>
                    <line x1="12" y1="17" x2="12.01" y2="17"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Đang giữ chỗ"
            :value="number_format($reservedUnits, 0, ',', '.')"
            :subtext="$selectedBranch ? 'Tại '.$selectedBranch->name : 'Giữ chỗ trên các lô FIFO'"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Hàng đang vận chuyển"
            :value="number_format((int) ($inTransitUnits ?? 0), 0, ',', '.')"
            subtext="Đang luân chuyển nội bộ"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="1" y="3" width="15" height="13"/>
                    <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/>
                    <circle cx="5.5" cy="18.5" r="2.5"/>
                    <circle cx="18.5" cy="18.5" r="2.5"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== PHẦN C. PHÂN BỔ ĐỊA ĐIỂM ==================== --}}
    @if (! empty($branchStockSummary) || ($inTransitUnits ?? 0) > 0 || ($unallocatedUnits ?? 0) > 0)
        <x-admin.content-card title="Phân bổ tồn kho theo địa điểm và lô FIFO" heading-id="inventory-location-breakdown-heading">
            <x-slot:headerActions>
                @if ($selectedBranchId !== null)
                    <x-admin.button variant="ghost" size="sm" :href="$buildLocationUrl(null)">
                        Xem tất cả địa điểm
                    </x-admin.button>
                @endif
                @if (\Illuminate\Support\Facades\Route::has('admin.transfers.create'))
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.create')">
                        + Tạo phiếu điều chuyển
                    </x-admin.button>
                @endif
            </x-slot:headerActions>

            <div class="bs-ad-card-body">
                <div class="bs-wh-location-grid" role="navigation" aria-label="Lọc nhanh tồn kho theo địa điểm">
                    <a
                        href="{{ $buildLocationUrl(null) }}"
                        class="bs-wh-location-card {{ $selectedBranchId === null ? 'is-active' : '' }}"
                        @if ($selectedBranchId === null) aria-current="true" @endif
                    >
                        <span class="text-xs font-medium text-[#6E6E73]">Toàn mạng lưới được phép</span>
                        <span class="text-sm font-semibold text-[#1C1C1E]">Tất cả địa điểm</span>
                        <span class="text-lg font-bold text-[#1E4D3B]">
                            {{ number_format($totalScopedLocationUnits, 0, ',', '.') }}
                            <span class="text-xs font-normal text-[#6E6E73]">cuốn khả dụng</span>
                        </span>
                    </a>

                    @foreach ($branchStockSummary ?? [] as $row)
                        @php
                            $br = $row['branch'];
                            $isBranchActive = is_int($selectedBranchId) && $selectedBranchId === (int) $br->id;
                        @endphp
                        <a
                            href="{{ $buildLocationUrl((int) $br->id) }}"
                            class="bs-wh-location-card {{ $isBranchActive ? 'is-active' : '' }}"
                            @if ($isBranchActive) aria-current="true" @endif
                        >
                            <span class="text-xs font-medium text-[#6E6E73] break-words">
                                {{ $br->isCentralWarehouse() ? 'Kho trung tâm' : 'Chi nhánh bán lẻ' }} · {{ $br->code }}
                            </span>
                            <span class="text-sm font-semibold text-[#1C1C1E] break-words">{{ $br->name }}</span>
                            <span class="text-lg font-bold text-[#007AFF]">
                                {{ number_format((int) $row['available_qty'], 0, ',', '.') }}
                                <span class="text-xs font-normal text-[#6E6E73]">cuốn khả dụng</span>
                            </span>
                        </a>
                    @endforeach

                    @if (\Illuminate\Support\Facades\Route::has('admin.transfers.index'))
                        <a href="{{ route('admin.transfers.index') }}" class="bs-wh-location-card is-transit">
                            <span class="text-xs font-medium text-[#92400E]">Đang luân chuyển nội bộ</span>
                            <span class="text-sm font-semibold text-[#1C1C1E]">Hàng đang vận chuyển</span>
                            <span class="text-lg font-bold text-[#B45309]">
                                {{ number_format((int) ($inTransitUnits ?? 0), 0, ',', '.') }}
                                <span class="text-xs font-normal text-[#92400E]">cuốn</span>
                            </span>
                        </a>
                    @else
                        <div class="bs-wh-location-card is-transit">
                            <span class="text-xs font-medium text-[#92400E]">Đang luân chuyển nội bộ</span>
                            <span class="text-sm font-semibold text-[#1C1C1E]">Hàng đang vận chuyển</span>
                            <span class="text-lg font-bold text-[#B45309]">
                                {{ number_format((int) ($inTransitUnits ?? 0), 0, ',', '.') }}
                                <span class="text-xs font-normal text-[#92400E]">cuốn</span>
                            </span>
                        </div>
                    @endif

                    @if ($canManageUnallocated && (($unallocatedUnits ?? 0) > 0 || $selectedBranchId === 'unallocated'))
                        <a
                            href="{{ $buildLocationUrl('unallocated') }}"
                            class="bs-wh-location-card is-unallocated {{ $selectedBranchId === 'unallocated' ? 'is-active' : '' }}"
                            @if ($selectedBranchId === 'unallocated') aria-current="true" @endif
                        >
                            <span class="text-xs font-medium text-[#991B1B]">Cần phân bổ địa điểm</span>
                            <span class="text-sm font-semibold text-[#1C1C1E]">Tồn đầu kỳ chưa phân bổ</span>
                            <span class="text-lg font-bold text-[#D70015]">
                                {{ number_format((int) ($unallocatedUnits ?? 0), 0, ',', '.') }}
                                <span class="text-xs font-normal text-[#991B1B]">cuốn</span>
                            </span>
                        </a>
                    @endif
                </div>
            </div>
        </x-admin.content-card>
    @endif

    {{-- ==================== PHẦN D. BẢNG TỒN KHO THEO PHIÊN BẢN SÁCH IN ==================== --}}
    <x-admin.content-card
        title="Tồn kho theo phiên bản sách in"
        heading-id="inventory-editions-heading"
        data-wh-table-section="stock"
    >
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                @if ($selectedBranch)
                    Đang lọc: <strong>{{ $selectedBranch->name }}</strong> ·
                @elseif ($selectedBranchId === 'unallocated')
                    Đang lọc: <strong>Tồn đầu kỳ chưa phân bổ</strong> ·
                @endif
                Hiển thị {{ $editions->firstItem() ?? 0 }} – {{ $editions->lastItem() ?? 0 }} / {{ number_format($editions->total(), 0, ',', '.') }} phiên bản
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.inventory.index')">
            @if ($lotFilters['lot_search'] !== '')
                <input type="hidden" name="lot_search" value="{{ $lotFilters['lot_search'] }}">
            @endif
            @if ($lotFilters['lot_origin'] !== '')
                <input type="hidden" name="lot_origin" value="{{ $lotFilters['lot_origin'] }}">
            @endif
            @if ($lotFilters['lot_status'] !== 'all')
                <input type="hidden" name="lot_status" value="{{ $lotFilters['lot_status'] }}">
            @endif
            @if (isset($fifoLots) && $fifoLots->currentPage() > 1)
                <input type="hidden" name="lot_page" value="{{ $fifoLots->currentPage() }}">
            @endif

            <x-admin.search-field
                id="inventory-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm phiên bản sách in"
                placeholder="Tên sách, tác giả, ISBN hoặc SKU..."
            />

            <x-admin.filter-select id="inventory-stock-status-filter" name="stock_status" label="Trạng thái tồn kho">
                @foreach ($stockStatusOptions as $value => $label)
                    <option value="{{ $value }}" @selected($filters['stock_status'] === $value)>
                        {{ $label }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="inventory-branch-filter" name="branch_id" label="Địa điểm kho">
                <option value="">Tất cả địa điểm</option>
                @foreach ($activeBranches ?? [] as $br)
                    <option value="{{ $br->id }}" @selected(is_int($selectedBranchId) && $selectedBranchId === (int) $br->id)>
                        {{ $br->name }} ({{ $br->code }})
                    </option>
                @endforeach
                @if ($canManageUnallocated && (($unallocatedUnits ?? 0) > 0 || $selectedBranchId === 'unallocated'))
                    <option value="unallocated" @selected($selectedBranchId === 'unallocated')>
                        Tồn đầu kỳ chưa phân bổ
                    </option>
                @endif
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($hasActiveFilters)
                <x-admin.button variant="secondary" size="sm" :href="$clearStockFilterUrl">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($editions->isEmpty())
            <x-admin.empty-state
                title="Không có phiên bản sách in phù hợp"
                description="{{ $hasActiveFilters ? 'Không tìm thấy phiên bản sách in nào khớp với từ khóa, địa điểm hoặc bộ lọc trạng thái tồn kho hiện tại.' : 'Chưa có phiên bản sách in nào trong danh mục sản phẩm.' }}"
            >
                <x-slot:icon>
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                        <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                        <line x1="12" y1="22.08" x2="12" y2="12"/>
                    </svg>
                </x-slot:icon>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="$clearStockFilterUrl">
                        Xem tất cả phiên bản
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng tồn kho theo phiên bản sách in">
                <table class="bs-ad-table">
                    <thead>
                        <tr>
                            <th>SÁCH &amp; PHIÊN BẢN</th>
                            <th>GIÁ BÁN (VNĐ)</th>
                            <th>TỒN KHO HIỆN TẠI</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($editions as $edition)
                            @php
                                $book = $edition->book;
                                $bookTitle = $book?->title ?? 'Tác phẩm không xác định';
                                $authorNames = $book && $book->authors->isNotEmpty()
                                    ? $book->authors->pluck('name')->implode(', ')
                                    : null;
                                $stockQty = (int) ($edition->stock_quantity ?? 0);
                                $branchQty = is_int($selectedBranchId)
                                    ? (int) ($branchEditionStockMap[$edition->id] ?? 0)
                                    : null;
                                $stockBadgeVariant = match (true) {
                                    $stockQty <= 0 => 'danger',
                                    $stockQty <= $lowStockThreshold => 'warning',
                                    default => 'success',
                                };
                                $stockBadgeLabel = match (true) {
                                    $stockQty <= 0 => 'Hết hàng (0)',
                                    $stockQty <= $lowStockThreshold => 'Sắp hết ('.number_format($stockQty, 0, ',', '.').')',
                                    default => 'Còn hàng ('.number_format($stockQty, 0, ',', '.').')',
                                };
                            @endphp
                            <tr>
                                <td>
                                    <div class="bs-ad-book-cell">
                                        @if ($book?->coverUrl())
                                            <div class="bs-ad-book-thumb">
                                                <img src="{{ $book->coverUrl() }}" alt="Ảnh bìa {{ $bookTitle }}" loading="lazy">
                                            </div>
                                        @else
                                            <div class="bs-ad-book-thumb-placeholder" aria-hidden="true">
                                                {{ mb_strtoupper(mb_substr($bookTitle, 0, 2)) }}
                                            </div>
                                        @endif

                                        <div class="bs-ad-branch-cell min-w-0">
                                            @if ($book)
                                                <a href="{{ route('admin.books.show', $book) }}" class="bs-ad-user-name hover:underline break-words">
                                                    {{ $bookTitle }}
                                                </a>
                                            @else
                                                <span class="bs-ad-user-name break-words">{{ $bookTitle }}</span>
                                            @endif

                                            <span class="bs-ad-muted-meta break-words">
                                                {{ $edition->edition_label }}
                                                · SKU: {{ $edition->sku }}
                                                @if ($edition->isbn)
                                                    · ISBN: {{ $edition->isbn }}
                                                @endif
                                            </span>

                                            @if ($authorNames)
                                                <span class="bs-ad-muted-meta break-words">
                                                    Tác giả: {{ $authorNames }}
                                                </span>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <span class="bs-ad-user-name whitespace-nowrap">{{ $edition->formattedPrice() }}</span>
                                </td>
                                <td>
                                    <div class="flex flex-col items-start gap-1">
                                        <x-admin.status-badge :variant="$stockBadgeVariant" :dot="$stockQty > 0">
                                            {{ $stockBadgeLabel }}
                                        </x-admin.status-badge>
                                        @if ($branchQty !== null && $selectedBranch)
                                            <span class="bs-ad-muted-meta">
                                                Tại {{ $selectedBranch->code }}:
                                                <strong class="text-[#1C1C1E]">{{ number_format($branchQty, 0, ',', '.') }}</strong> cuốn
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="bs-ad-td-action">
                                    <div class="bs-ad-inline-actions">
                                        <x-admin.button
                                            type="button"
                                            variant="primary"
                                            size="sm"
                                            data-inv-action="receive"
                                            data-action-url="{{ route('admin.inventory.receive', $edition) }}"
                                            data-edition-title="{{ $bookTitle }}"
                                            data-edition-label="{{ $edition->edition_label }}"
                                            data-edition-sku="{{ $edition->sku }}"
                                            data-current-stock="{{ $stockQty }}"
                                        >
                                            Nhập kho
                                        </x-admin.button>

                                        <x-admin.button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            :disabled="$stockQty <= 0"
                                            data-inv-action="issue"
                                            data-action-url="{{ route('admin.inventory.issue', $edition) }}"
                                            data-edition-title="{{ $bookTitle }}"
                                            data-edition-label="{{ $edition->edition_label }}"
                                            data-edition-sku="{{ $edition->sku }}"
                                            data-current-stock="{{ $stockQty }}"
                                        >
                                            Xuất kho
                                        </x-admin.button>

                                        <x-admin.button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            data-inv-action="adjust"
                                            data-action-url="{{ route('admin.inventory.adjust', $edition) }}"
                                            data-edition-title="{{ $bookTitle }}"
                                            data-edition-label="{{ $edition->edition_label }}"
                                            data-edition-sku="{{ $edition->sku }}"
                                            data-current-stock="{{ $stockQty }}"
                                        >
                                            Điều chỉnh
                                        </x-admin.button>

                                        <x-admin.button
                                            variant="ghost"
                                            size="sm"
                                            :href="route('admin.inventory.movements', ['edition_id' => $edition->id])"
                                        >
                                            Lịch sử
                                        </x-admin.button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$editions" />
        @endif
    </x-admin.content-card>

    {{-- ==================== PHẦN E. BẢNG LÔ TỒN KHO FIFO ==================== --}}
    <x-admin.content-card
        title="Lô tồn kho FIFO"
        heading-id="inventory-fifo-lots-heading"
        data-wh-table-section="lots"
    >
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $fifoLots->firstItem() ?? 0 }} – {{ $fifoLots->lastItem() ?? 0 }} / {{ number_format($fifoLots->total(), 0, ',', '.') }} lô
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.inventory.index')">
            @if ($selectedBranchId !== null)
                <input type="hidden" name="branch_id" value="{{ $selectedBranchId }}">
            @endif
            @if ($filters['search'] !== '')
                <input type="hidden" name="search" value="{{ $filters['search'] }}">
            @endif
            @if ($filters['stock_status'] !== 'all')
                <input type="hidden" name="stock_status" value="{{ $filters['stock_status'] }}">
            @endif
            @if ($editions->currentPage() > 1)
                <input type="hidden" name="stock_page" value="{{ $editions->currentPage() }}">
            @endif

            <x-admin.search-field
                id="inventory-lot-search"
                name="lot_search"
                :value="$lotFilters['lot_search']"
                label="Tìm kiếm lô tồn kho FIFO"
                placeholder="Mã lô, tên sách, SKU, NCC hoặc mã PO..."
            />

            <x-admin.filter-select id="inventory-lot-origin-filter" name="lot_origin" label="Nguồn gốc lô">
                <option value="">Tất cả nguồn gốc</option>
                @foreach ($lotOrigins as $origin)
                    <option value="{{ $origin->value }}" @selected($lotFilters['lot_origin'] === $origin->value)>
                        {{ $origin->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="inventory-lot-status-filter" name="lot_status" label="Trạng thái lô">
                @foreach ($lotStatusOptions as $value => $label)
                    <option value="{{ $value }}" @selected($lotFilters['lot_status'] === $value)>
                        {{ $label }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc lô</x-admin.button>

            @if ($hasLotFilters)
                <x-admin.button variant="secondary" size="sm" :href="$clearLotFilterUrl">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($fifoLots->isEmpty())
            <x-admin.empty-state
                title="Không có lô tồn kho FIFO phù hợp"
                description="{{ $hasLotFilters || $selectedBranchId !== null ? 'Không tìm thấy lô tồn kho FIFO nào khớp với điều kiện lọc hiện tại.' : 'Chưa có lô tồn kho FIFO nào được ghi nhận trong phạm vi được phép.' }}"
            >
                @if ($hasLotFilters)
                    <x-admin.button variant="secondary" size="sm" :href="$clearLotFilterUrl">
                        Xem tất cả lô FIFO
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng lô tồn kho FIFO">
                <table class="bs-ad-table">
                    <thead>
                        <tr>
                            <th>MÃ LÔ</th>
                            <th>SÁCH &amp; PHIÊN BẢN</th>
                            <th>ĐỊA ĐIỂM KHO</th>
                            <th>NGÀY NHẬP (FIFO)</th>
                            <th>SỐ LƯỢNG (BĐ / CL / GZ / KD)</th>
                            <th>GIÁ VỐN (VNĐ)</th>
                            <th>TRẠNG THÁI</th>
                            <th class="bs-ad-th-action">CHI TIẾT</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($fifoLots as $lot)
                            @php
                                $lotBookTitle = $lot->bookEdition?->book?->title ?? 'Phiên bản #'.$lot->book_edition_id;
                                $lotEditionLabel = $lot->bookEdition?->edition_label ?? '';
                                $lotSku = $lot->bookEdition?->sku ?? '';
                                $lotBookSummary = trim($lotBookTitle.($lotEditionLabel !== '' ? ' — '.$lotEditionLabel : '').($lotSku !== '' ? ' (SKU: '.$lotSku.')' : ''));
                                $lotBranchName = $lot->branch
                                    ? $lot->branch->name.' ('.$lot->branch->code.')'
                                    : 'Chưa phân bổ kho';
                                $lotOriginLabel = $lot->origin_type->label();
                                $lotAcquiredAt = \App\Support\Formatters::formatDateTime($lot->acquired_at);
                                $lotCostLabel = $lot->unit_cost_vnd === null
                                    ? 'Chưa xác định'
                                    : \App\Support\Formatters::formatVnd((int) $lot->unit_cost_vnd);
                                $lotOriginal = (int) $lot->original_quantity;
                                $lotRemaining = (int) $lot->remaining_quantity;
                                $lotReserved = (int) $lot->reserved_quantity;
                                $lotAvailable = $lot->availableQuantity();
                                $lotQuantitiesSummary = sprintf(
                                    'Ban đầu: %s · Còn lại: %s · Giữ chỗ: %s · Khả dụng: %s',
                                    number_format($lotOriginal, 0, ',', '.'),
                                    number_format($lotRemaining, 0, ',', '.'),
                                    number_format($lotReserved, 0, ',', '.'),
                                    number_format($lotAvailable, 0, ',', '.'),
                                );
                                $lotSupplierLabel = $lot->supplier
                                    ? $lot->supplier->name.' ('.$lot->supplier->code.')'
                                    : '—';
                                $lotPoCode = $lot->purchaseOrder?->po_code ?? '—';
                                $lotReceiptCode = $lot->goodsReceipt?->receipt_code ?? '—';
                                $lotSourceCode = $lot->sourceLot?->lot_code ?? '—';
                                $lotNotes = trim((string) ($lot->notes ?? '')) !== '' ? (string) $lot->notes : '—';

                                $lotBadgeVariant = match (true) {
                                    $lotRemaining <= 0 => 'neutral',
                                    $lotAvailable <= 0 && $lotReserved > 0 => 'warning',
                                    $lotReserved > 0 => 'info',
                                    default => 'success',
                                };
                                $lotBadgeLabel = match (true) {
                                    $lotRemaining <= 0 => 'Đã xuất hết',
                                    $lotAvailable <= 0 && $lotReserved > 0 => 'Đang giữ chỗ hết',
                                    $lotReserved > 0 => 'Khả dụng (có giữ chỗ)',
                                    default => 'Khả dụng',
                                };
                            @endphp
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell min-w-0">
                                        <span class="font-mono text-xs font-semibold text-[#1C1C1E] whitespace-nowrap">{{ $lot->lot_code }}</span>
                                        <span class="bs-ad-muted-meta break-words">{{ $lotOriginLabel }}</span>
                                    </div>
                                </td>
                                <td>
                                    <div class="bs-ad-branch-cell min-w-0">
                                        <span class="bs-ad-user-name break-words">{{ $lotBookTitle }}</span>
                                        <span class="bs-ad-muted-meta break-words">
                                            {{ $lotEditionLabel }}@if ($lotSku !== '') · SKU: {{ $lotSku }}@endif
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <span class="text-sm text-[#1C1C1E] break-words">{{ $lotBranchName }}</span>
                                </td>
                                <td class="whitespace-nowrap text-sm text-[#1C1C1E]">
                                    {{ $lotAcquiredAt }}
                                </td>
                                <td class="whitespace-nowrap text-sm">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span title="Ban đầu" class="text-[#6E6E73]">{{ number_format($lotOriginal, 0, ',', '.') }}</span>
                                        <span class="text-[#8E8E93]">/</span>
                                        <span title="Còn lại" class="font-medium text-[#1C1C1E]">{{ number_format($lotRemaining, 0, ',', '.') }}</span>
                                        <span class="text-[#8E8E93]">/</span>
                                        <span title="Giữ chỗ" class="{{ $lotReserved > 0 ? 'font-semibold text-[#B45309]' : 'text-[#6E6E73]' }}">{{ number_format($lotReserved, 0, ',', '.') }}</span>
                                        <span class="text-[#8E8E93]">/</span>
                                        <strong title="Khả dụng" class="{{ $lotAvailable > 0 ? 'text-[#248A3D]' : 'text-[#6E6E73]' }}">{{ number_format($lotAvailable, 0, ',', '.') }}</strong>
                                    </div>
                                </td>
                                <td class="whitespace-nowrap text-sm">
                                    @if ($lot->unit_cost_vnd === null)
                                        <span class="text-[#6E6E73]">Chưa xác định</span>
                                    @else
                                        <span class="font-medium text-[#1C1C1E]">{{ $lotCostLabel }}</span>
                                    @endif
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$lotBadgeVariant" :dot="$lotAvailable > 0">
                                        {{ $lotBadgeLabel }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="bs-ad-td-action">
                                    <x-admin.button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        data-lot-detail
                                        data-lot-code="{{ $lot->lot_code }}"
                                        data-lot-book="{{ $lotBookSummary }}"
                                        data-lot-branch="{{ $lotBranchName }}"
                                        data-lot-origin="{{ $lotOriginLabel }}"
                                        data-lot-acquired="{{ $lotAcquiredAt }}"
                                        data-lot-cost="{{ $lotCostLabel }}"
                                        data-lot-quantities="{{ $lotQuantitiesSummary }}"
                                        data-lot-supplier="{{ $lotSupplierLabel }}"
                                        data-lot-po="{{ $lotPoCode }}"
                                        data-lot-receipt="{{ $lotReceiptCode }}"
                                        data-lot-source="{{ $lotSourceCode }}"
                                        data-lot-notes="{{ $lotNotes }}"
                                    >
                                        Chi tiết
                                    </x-admin.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$fifoLots" />
        @endif
    </x-admin.content-card>

    {{-- ==================== PHẦN F. ĐỐI SOÁT TỒN ĐẦU KỲ & BIẾN ĐỘNG GẦN NHẤT ==================== --}}
    @if (isset($unallocatedLots) && $unallocatedLots->isNotEmpty() && \Illuminate\Support\Facades\Route::has('admin.inventory.reconcile-opening'))
        <x-admin.content-card title="Đối soát tồn đầu kỳ chưa phân bổ kho" heading-id="inventory-opening-reconcile-heading">
            <x-slot:headerActions>
                <span class="bs-ad-muted-meta">Giữ nguyên trạng thái chưa xác định giá vốn khi phân bổ</span>
            </x-slot:headerActions>

            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>MÃ LÔ</th>
                        <th>SÁCH &amp; PHIÊN BẢN</th>
                        <th>CHƯA PHÂN BỔ</th>
                        <th>PHÂN BỔ VÀO KHO / CHI NHÁNH</th>
                    </tr>
                </x-slot:head>

                @foreach ($unallocatedLots as $lot)
                    <tr>
                        <td class="whitespace-nowrap font-mono text-xs">{{ $lot->lot_code }}</td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="bs-ad-user-name break-words">
                                    {{ $lot->bookEdition?->book?->title ?? 'Phiên bản #'.$lot->book_edition_id }}
                                </span>
                                <span class="bs-ad-muted-meta break-words">
                                    {{ $lot->bookEdition?->edition_label }} · SKU: {{ $lot->bookEdition?->sku }}
                                </span>
                            </div>
                        </td>
                        <td class="whitespace-nowrap font-semibold text-[#D70015]">
                            {{ number_format($lot->availableQuantity(), 0, ',', '.') }} cuốn
                        </td>
                        <td>
                            <form
                                method="POST"
                                action="{{ route('admin.inventory.reconcile-opening', $lot) }}"
                                data-confirm-state
                                data-confirm-title="Phân bổ tồn kho đầu kỳ"
                                data-confirm-message="Xác nhận phân bổ lô tồn đầu kỳ {{ $lot->lot_code }} vào kho / chi nhánh đã chọn? Trạng thái chưa xác định giá vốn của lô đầu kỳ sẽ được giữ nguyên theo quy tắc FIFO."
                                data-confirm-action="Xác nhận phân bổ"
                                data-confirm-variant="primary"
                                class="flex flex-wrap items-center gap-2"
                            >
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                                <select
                                    name="target_branch_id"
                                    required
                                    aria-label="Chọn kho nhận phân bổ"
                                    class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-2.5 py-1.5 text-base text-[#1C1C1E]"
                                >
                                    @foreach ($activeBranches ?? [] as $br)
                                        <option value="{{ $br->id }}">{{ $br->name }}</option>
                                    @endforeach
                                </select>
                                <input
                                    type="number"
                                    name="quantity"
                                    min="1"
                                    max="{{ $lot->availableQuantity() }}"
                                    value="{{ $lot->availableQuantity() }}"
                                    required
                                    aria-label="Số lượng phân bổ"
                                    class="min-h-[44px] w-24 rounded-xl border border-[#E5E5EA] bg-white px-2.5 py-1.5 text-base text-[#1C1C1E]"
                                >
                                <input
                                    type="text"
                                    name="reason"
                                    value="Phân bổ tồn kho đầu kỳ sau kiểm kê thực tế"
                                    required
                                    maxlength="255"
                                    aria-label="Lý do phân bổ"
                                    class="min-h-[44px] w-48 rounded-xl border border-[#E5E5EA] bg-white px-2.5 py-1.5 text-base text-[#1C1C1E]"
                                >
                                <x-admin.button type="submit" variant="primary" size="sm">Phân bổ</x-admin.button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        </x-admin.content-card>
    @endif

    <x-admin.content-card title="Biến động kho gần nhất" heading-id="inventory-recent-movements-heading">
        <x-slot:headerActions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements')">
                Xem toàn bộ lịch sử
            </x-admin.button>
        </x-slot:headerActions>

        @if ($recentMovements->isEmpty())
            <x-admin.empty-state
                title="Chưa có biến động tồn kho nào"
                description="Mọi thao tác nhập kho, xuất kho, điều chỉnh kiểm kê hoặc trừ/hoàn kho từ đơn hàng sẽ được ghi sổ tự động tại đây."
            />
        @else
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>THỜI GIAN</th>
                        <th>SÁCH &amp; PHIÊN BẢN</th>
                        <th>LOẠI BIẾN ĐỘNG</th>
                        <th>TRƯỚC → SAU</th>
                        <th>THAY ĐỔI</th>
                        <th>NGƯỜI THỰC HIỆN &amp; LÝ DO</th>
                    </tr>
                </x-slot:head>

                @foreach ($recentMovements as $movement)
                    @php
                        $delta = (int) $movement->quantity_delta;
                        $deltaFormatted = ($delta > 0 ? '+' : '').number_format($delta, 0, ',', '.');
                        $deltaColorClass = $delta > 0
                            ? 'text-[#248A3D] font-semibold'
                            : ($delta < 0 ? 'text-[#D70015] font-semibold' : 'text-[#6E6E73] font-medium');
                    @endphp
                    <tr>
                        <td class="whitespace-nowrap">
                            <span class="text-sm text-[#1C1C1E]">
                                {{ \App\Support\Formatters::formatDateTime($movement->occurred_at) }}
                            </span>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="bs-ad-user-name break-words">
                                    {{ $movement->bookEdition?->book?->title ?? 'Phiên bản #'.$movement->book_edition_id }}
                                </span>
                                <span class="bs-ad-muted-meta break-words">
                                    {{ $movement->bookEdition?->edition_label ?? '' }}
                                    @if ($movement->bookEdition?->sku)
                                        · SKU: {{ $movement->bookEdition->sku }}
                                    @endif
                                </span>
                            </div>
                        </td>
                        <td>
                            <x-admin.status-badge :variant="$movement->movement_type->badgeVariant()">
                                {{ $movement->movement_type->label() }}
                            </x-admin.status-badge>
                        </td>
                        <td class="whitespace-nowrap text-sm text-[#1C1C1E]">
                            {{ number_format((int) $movement->stock_before, 0, ',', '.') }}
                            <span class="text-[#8E8E93]" aria-hidden="true">→</span>
                            <strong>{{ number_format((int) $movement->stock_after, 0, ',', '.') }}</strong>
                        </td>
                        <td class="whitespace-nowrap {{ $deltaColorClass }}">
                            {{ $deltaFormatted }}
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="text-sm text-[#1C1C1E] break-words">{{ $movement->reason }}</span>
                                <span class="bs-ad-muted-meta break-words">
                                    {{ $movement->actor?->name ?? 'Hệ thống' }}
                                    @if ($movement->order)
                                        · Đơn:
                                        <a href="{{ route('admin.orders.show', $movement->order) }}" class="text-[#007AFF] hover:underline">
                                            {{ $movement->order->order_code }}
                                        </a>
                                    @endif
                                </span>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        @endif
    </x-admin.content-card>
</div>

{{-- ==================== NATIVE DIALOG MODALS ==================== --}}

{{-- Modal 1: Nhập kho thủ công cho phiên bản đã chọn --}}
<dialog
    id="inventory-receive-dialog"
    aria-labelledby="inv-receive-title"
    class="m-auto w-[min(94vw,520px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <form method="POST" action="" data-inv-form="receive" class="flex flex-col">
        @csrf
        <input type="hidden" name="idempotency_key" value="" data-inv-idem>

        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-receive-title" class="text-base font-semibold text-[#1C1C1E]">Nhập kho sách in</h2>
                <p class="mt-0.5 text-sm text-[#6E6E73] break-words" data-inv-meta></p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại nhập kho"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="flex flex-col gap-4 px-5 py-4">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm">
                <span>Tồn kho hiện tại: <strong data-inv-current>0</strong> cuốn</span>
                <span class="font-semibold text-[#248A3D]" data-inv-preview>Sau nhập: 0 cuốn</span>
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-receive-qty" class="text-sm font-medium text-[#1C1C1E]">
                    Số lượng nhập thêm <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-receive-qty"
                    type="number"
                    name="quantity"
                    min="1"
                    max="100000"
                    step="1"
                    value="10"
                    required
                    data-inv-qty
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-receive-reason" class="text-sm font-medium text-[#1C1C1E]">
                    Lý do nhập kho <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-receive-reason"
                    type="text"
                    name="reason"
                    maxlength="255"
                    required
                    placeholder="Ví dụ: Nhập lô hàng mới từ nhà xuất bản..."
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-receive-notes" class="text-sm font-medium text-[#1C1C1E]">
                    Ghi chú bổ sung (tùy chọn)
                </label>
                <textarea
                    id="inv-receive-notes"
                    name="notes"
                    rows="2"
                    maxlength="500"
                    placeholder="Mã phiếu nhập, số hóa đơn hoặc ghi chú kiểm nhận..."
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                ></textarea>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="secondary" size="sm" data-inv-close>Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary" size="sm">Xác nhận nhập kho</x-admin.button>
        </div>
    </form>
</dialog>

{{-- Modal 2: Xuất kho thủ công --}}
<dialog
    id="inventory-issue-dialog"
    aria-labelledby="inv-issue-title"
    class="m-auto w-[min(94vw,520px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <form method="POST" action="" data-inv-form="issue" class="flex flex-col">
        @csrf
        <input type="hidden" name="idempotency_key" value="" data-inv-idem>

        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-issue-title" class="text-base font-semibold text-[#1C1C1E]">Xuất kho sách in</h2>
                <p class="mt-0.5 text-sm text-[#6E6E73] break-words" data-inv-meta></p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại xuất kho"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="flex flex-col gap-4 px-5 py-4">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm">
                <span>Tồn kho hiện tại: <strong data-inv-current>0</strong> cuốn</span>
                <span class="font-semibold text-[#D70015]" data-inv-preview>Sau xuất: 0 cuốn</span>
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-issue-qty" class="text-sm font-medium text-[#1C1C1E]">
                    Số lượng xuất kho <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-issue-qty"
                    type="number"
                    name="quantity"
                    min="1"
                    max="100000"
                    step="1"
                    value="1"
                    required
                    data-inv-qty
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-issue-reason" class="text-sm font-medium text-[#1C1C1E]">
                    Lý do xuất kho <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-issue-reason"
                    type="text"
                    name="reason"
                    maxlength="255"
                    required
                    placeholder="Ví dụ: Xuất sách hỏng bìa, xuất trưng bày hoặc xuất hủy..."
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-issue-notes" class="text-sm font-medium text-[#1C1C1E]">
                    Ghi chú bổ sung (tùy chọn)
                </label>
                <textarea
                    id="inv-issue-notes"
                    name="notes"
                    rows="2"
                    maxlength="500"
                    placeholder="Biên bản xuất kho hoặc thông tin đối chiếu..."
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                ></textarea>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="secondary" size="sm" data-inv-close>Hủy</x-admin.button>
            <x-admin.button type="submit" variant="danger" size="sm">Xác nhận xuất kho</x-admin.button>
        </div>
    </form>
</dialog>

{{-- Modal 3: Điều chỉnh tồn kho kiểm kê --}}
<dialog
    id="inventory-adjust-dialog"
    aria-labelledby="inv-adjust-title"
    class="m-auto w-[min(94vw,520px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <form method="POST" action="" data-inv-form="adjust" class="flex flex-col">
        @csrf
        <input type="hidden" name="idempotency_key" value="" data-inv-idem>

        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-adjust-title" class="text-base font-semibold text-[#1C1C1E]">Điều chỉnh tồn kho sau kiểm kê</h2>
                <p class="mt-0.5 text-sm text-[#6E6E73] break-words" data-inv-meta></p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại điều chỉnh tồn kho"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="flex flex-col gap-4 px-5 py-4">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm">
                <span>Tồn kho hiện tại: <strong data-inv-current>0</strong> cuốn</span>
                <span class="font-semibold text-[#007AFF]" data-inv-preview>Chênh lệch: 0</span>
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-adjust-target" class="text-sm font-medium text-[#1C1C1E]">
                    Số lượng tồn kho mục tiêu thực tế <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-adjust-target"
                    type="number"
                    name="target_quantity"
                    min="0"
                    max="1000000"
                    step="1"
                    value="0"
                    required
                    data-inv-qty
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-adjust-reason" class="text-sm font-medium text-[#1C1C1E]">
                    Lý do điều chỉnh <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-adjust-reason"
                    type="text"
                    name="reason"
                    maxlength="255"
                    required
                    placeholder="Ví dụ: Kiểm kê định kỳ cuối tháng, cập nhật theo biên bản thực tế..."
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-adjust-notes" class="text-sm font-medium text-[#1C1C1E]">
                    Ghi chú bổ sung (tùy chọn)
                </label>
                <textarea
                    id="inv-adjust-notes"
                    name="notes"
                    rows="2"
                    maxlength="500"
                    placeholder="Số biên bản kiểm kê hoặc người đối soát..."
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                ></textarea>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="secondary" size="sm" data-inv-close>Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary" size="sm">Lưu điều chỉnh</x-admin.button>
        </div>
    </form>
</dialog>

{{-- Modal 4: Nhập kho nhanh đơn lẻ từ tiêu đề trang --}}
<dialog
    id="inventory-quick-receive-dialog"
    aria-labelledby="inv-quick-receive-title"
    class="m-auto w-[min(94vw,540px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <form method="POST" action="" data-inv-form="quick-receive" class="flex flex-col">
        @csrf
        <input type="hidden" name="idempotency_key" value="" data-inv-idem>

        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-quick-receive-title" class="text-base font-semibold text-[#1C1C1E]">Nhập kho nhanh sách in</h2>
                <p class="mt-0.5 text-sm text-[#6E6E73]">
                    Chọn phiên bản sách in để tạo lô nhập kho thủ công.
                </p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại nhập kho nhanh"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="flex flex-col gap-4 px-5 py-4">
            <div class="flex flex-col gap-1.5">
                <label for="inv-quick-edition" class="text-sm font-medium text-[#1C1C1E]">
                    Phiên bản sách in <span class="text-[#D70015]">*</span>
                </label>
                <select
                    id="inv-quick-edition"
                    required
                    data-inv-quick-edition
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
                    <option value="" data-receive-url="" data-current-stock="0">-- Chọn phiên bản sách in --</option>
                    @foreach ($physicalEditionOptions as $opt)
                        <option
                            value="{{ $opt->id }}"
                            data-receive-url="{{ route('admin.inventory.receive', $opt) }}"
                            data-current-stock="{{ (int) ($opt->stock_quantity ?? 0) }}"
                        >
                            {{ $opt->book?->title ?? 'Tác phẩm #'.$opt->book_id }} — {{ $opt->edition_label }} (SKU: {{ $opt->sku }} · Tồn: {{ number_format((int) ($opt->stock_quantity ?? 0), 0, ',', '.') }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm">
                <span>Tồn kho hiện tại: <strong data-inv-current>0</strong> cuốn</span>
                <span class="font-semibold text-[#248A3D]" data-inv-preview>Sau nhập: 0 cuốn</span>
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-quick-qty" class="text-sm font-medium text-[#1C1C1E]">
                    Số lượng nhập thêm <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-quick-qty"
                    type="number"
                    name="quantity"
                    min="1"
                    max="100000"
                    step="1"
                    value="10"
                    required
                    data-inv-qty
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-quick-reason" class="text-sm font-medium text-[#1C1C1E]">
                    Lý do nhập kho <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-quick-reason"
                    type="text"
                    name="reason"
                    maxlength="255"
                    required
                    placeholder="Ví dụ: Nhập bổ sung sách bán chạy tại kho trung tâm..."
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-quick-notes" class="text-sm font-medium text-[#1C1C1E]">
                    Ghi chú bổ sung (tùy chọn)
                </label>
                <textarea
                    id="inv-quick-notes"
                    name="notes"
                    rows="2"
                    maxlength="500"
                    placeholder="Mã phiếu nhập, số hóa đơn hoặc ghi chú kiểm nhận..."
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                ></textarea>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="secondary" size="sm" data-inv-close>Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary" size="sm">Xác nhận nhập kho</x-admin.button>
        </div>
    </form>
</dialog>

{{-- Modal 5: Nhập kho hàng loạt nhiều phiên bản sách in --}}
<dialog
    id="inventory-bulk-receive-dialog"
    aria-labelledby="inv-bulk-title"
    class="m-auto w-[min(96vw,720px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <form method="POST" action="{{ route('admin.inventory.bulk-receive') }}" data-inv-bulk-form class="flex flex-col">
        @csrf
        <input type="hidden" name="idempotency_key" value="" data-inv-idem>

        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-bulk-title" class="text-base font-semibold text-[#1C1C1E]">Nhập kho hàng loạt sách in</h2>
                <p class="mt-0.5 text-sm text-[#6E6E73]">
                    Chọn nhiều phiên bản sách in để nhập kho trong cùng một giao dịch nguyên tử.
                </p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại nhập kho hàng loạt"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="flex flex-col gap-4 px-5 py-4 max-h-[70vh] overflow-y-auto">
            <div class="flex flex-col gap-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="text-sm font-medium text-[#1C1C1E]">Danh sách phiên bản cần nhập <span class="text-[#D70015]">*</span></span>
                    <x-admin.button type="button" variant="secondary" size="sm" data-inv-bulk-add>
                        + Thêm phiên bản
                    </x-admin.button>
                </div>

                <div class="flex flex-col gap-2.5" data-inv-bulk-rows></div>
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-bulk-reason" class="text-sm font-medium text-[#1C1C1E]">
                    Lý do chung cho đợt nhập kho <span class="text-[#D70015]">*</span>
                </label>
                <input
                    id="inv-bulk-reason"
                    type="text"
                    name="reason"
                    maxlength="255"
                    required
                    placeholder="Ví dụ: Nhập lô sách mới định kỳ từ nhà phân phối..."
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <div class="flex flex-col gap-1.5">
                <label for="inv-bulk-notes" class="text-sm font-medium text-[#1C1C1E]">
                    Ghi chú bổ sung (tùy chọn)
                </label>
                <textarea
                    id="inv-bulk-notes"
                    name="notes"
                    rows="2"
                    maxlength="500"
                    placeholder="Số chứng từ, mã lô hàng hoặc ghi chú nhận hàng..."
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3.5 py-2.5 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                ></textarea>
            </div>

            <div class="rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] px-4 py-3 text-sm" data-inv-bulk-summary>
                Đang chọn <strong>0</strong> phiên bản · Tổng nhập thêm: <strong class="text-[#248A3D]">+0 cuốn</strong>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="secondary" size="sm" data-inv-close>Hủy</x-admin.button>
            <x-admin.button type="submit" variant="primary" size="sm">Xác nhận nhập hàng loạt</x-admin.button>
        </div>
    </form>

    <template id="inv-bulk-row-template">
        <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-center rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] p-2.5" data-inv-bulk-row>
            <div class="sm:col-span-8 min-w-0">
                <label class="sr-only">Chọn phiên bản sách in</label>
                <select
                    name="items[__INDEX__][book_edition_id]"
                    required
                    data-inv-bulk-edition
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
                    <option value="">-- Chọn phiên bản sách in --</option>
                    @foreach ($physicalEditionOptions as $opt)
                        <option value="{{ $opt->id }}">
                            {{ $opt->book?->title ?? 'Tác phẩm #'.$opt->book_id }} — {{ $opt->edition_label }} (SKU: {{ $opt->sku }} · Tồn: {{ number_format((int) ($opt->stock_quantity ?? 0), 0, ',', '.') }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-3 min-w-0">
                <label class="sr-only">Số lượng nhập</label>
                <input
                    type="number"
                    name="items[__INDEX__][quantity]"
                    min="1"
                    max="100000"
                    step="1"
                    value="10"
                    required
                    placeholder="Số lượng"
                    data-inv-bulk-qty
                    class="min-h-[44px] w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>
            <div class="sm:col-span-1 flex justify-end">
                <button
                    type="button"
                    data-inv-bulk-remove
                    aria-label="Xóa dòng phiên bản này"
                    class="inline-flex h-11 w-11 items-center justify-center rounded-xl border border-[#E5E5EA] bg-white text-[#D70015] hover:bg-[#FFF0F0]"
                >
                    ✕
                </button>
            </div>
        </div>
    </template>
</dialog>

{{-- Modal 6: Chi tiết nguồn gốc & truy xuất lô FIFO --}}
<dialog
    id="inventory-lot-detail-dialog"
    aria-labelledby="inv-lot-detail-title"
    class="m-auto w-[min(95vw,600px)] max-w-full rounded-2xl border border-[#E5E5EA] bg-white p-0 text-[#1C1C1E] shadow-2xl backdrop:bg-black/45"
>
    <div class="flex flex-col">
        <div class="flex items-start justify-between gap-3 border-b border-[#E5E5EA] px-5 py-4">
            <div class="min-w-0">
                <h2 id="inv-lot-detail-title" class="text-base font-semibold text-[#1C1C1E]">Chi tiết lô tồn kho FIFO</h2>
                <p class="mt-0.5 font-mono text-xs text-[#6E6E73]" data-lot-field="lot_code">—</p>
            </div>
            <button
                type="button"
                data-inv-close
                aria-label="Đóng hộp thoại chi tiết lô FIFO"
                class="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl text-[#6E6E73] hover:bg-[#F5F5F7] hover:text-[#1C1C1E]"
            >
                ✕
            </button>
        </div>

        <div class="px-5 py-4 max-h-[70vh] overflow-y-auto">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                <div class="sm:col-span-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Sách &amp; Phiên bản</dt>
                    <dd class="mt-0.5 font-semibold text-[#1C1C1E] break-words" data-lot-field="book_title">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Địa điểm kho</dt>
                    <dd class="mt-0.5 font-medium text-[#1C1C1E] break-words" data-lot-field="branch">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Nguồn gốc hình thành</dt>
                    <dd class="mt-0.5 font-medium text-[#1C1C1E] break-words" data-lot-field="origin">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Thời điểm nhập (thứ tự FIFO)</dt>
                    <dd class="mt-0.5 font-medium text-[#1C1C1E]" data-lot-field="acquired_at">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Đơn giá vốn</dt>
                    <dd class="mt-0.5 font-semibold text-[#1C1C1E]" data-lot-field="unit_cost">—</dd>
                </div>

                <div class="sm:col-span-2 rounded-xl border border-[#E5E5EA] bg-[#F9F9FB] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Tình trạng số lượng</dt>
                    <dd class="mt-0.5 font-medium text-[#1C1C1E] break-words" data-lot-field="quantities">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Nhà cung cấp gốc</dt>
                    <dd class="mt-0.5 text-[#1C1C1E] break-words" data-lot-field="supplier">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Đơn đặt mua (PO)</dt>
                    <dd class="mt-0.5 font-mono text-xs text-[#1C1C1E]" data-lot-field="po">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Phiếu nhập kho</dt>
                    <dd class="mt-0.5 font-mono text-xs text-[#1C1C1E]" data-lot-field="receipt">—</dd>
                </div>

                <div class="rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Lô nguồn (điều chuyển / hoàn)</dt>
                    <dd class="mt-0.5 font-mono text-xs text-[#1C1C1E]" data-lot-field="source_lot">—</dd>
                </div>

                <div class="sm:col-span-2 rounded-xl border border-[#E5E5EA] p-3">
                    <dt class="text-xs font-medium text-[#6E6E73]">Ghi chú lô</dt>
                    <dd class="mt-0.5 text-[#1C1C1E] break-words" data-lot-field="notes">—</dd>
                </div>
            </dl>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-[#E5E5EA] bg-[#FAFAFC] px-5 py-3.5">
            <x-admin.button type="button" variant="primary" size="sm" data-inv-close>Đóng</x-admin.button>
        </div>
    </div>
</dialog>
@endsection
