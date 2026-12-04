{{--
    Màn hình Quản lý kho hàng & Lô FIFO (`/quan-tri/kho-hang`)
    - Entry point: GET /quan-tri/kho-hang (`admin.inventory.index`)
    - Điều hướng nghiệp vụ chuẩn: Đặt mua hàng (`admin.procurement.create`), Tiếp nhận hàng (`#inbound-receiving-section`),
      Điều chuyển kho (`admin.transfers.create`), Chứng từ kho có phê duyệt (`admin.inventory-documents.*`).
    - Sổ cái đầy đủ: GET /quan-tri/kho-hang/lich-su (`admin.inventory.movements`).
    - Tương tác menu thao tác, hộp thoại chi tiết lô FIFO và phân trang từng phần: `resources/js/admin.js`, `resources/js/inventory-documents.js`.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý kho hàng — Book_Store')
@section('header_title', 'Quản lý kho hàng')

@section('content')
@php
    $lowStockThreshold = (int) ($metrics['low_stock_threshold'] ?? \App\Services\Inventory\OrderInventoryService::LOW_STOCK_THRESHOLD);
    $selectedBranchId = $selectedBranchId ?? null;
    $branchEditionStockMap = $branchEditionStockMap ?? [];
    $lotFilters = $lotFilters ?? ['lot_search' => '', 'lot_origin' => '', 'lot_status' => 'all', 'lot_sort' => 'fifo_asc'];
    $lotOrigins = $lotOrigins ?? \App\Enums\InventoryLotOrigin::cases();
    $reservedUnits = (int) ($reservedUnits ?? 0);
    $canManageUnallocated = (bool) ($canManageUnallocated ?? false);
    $currentSort = (string) ($filters['sort'] ?? 'updated_desc');
    $currentLotSort = (string) ($lotFilters['lot_sort'] ?? 'fifo_asc');

    $hasActiveFilters = $filters['search'] !== '' || $filters['stock_status'] !== 'all' || $selectedBranchId !== null || $currentSort !== 'updated_desc';
    $hasLotFilters = $lotFilters['lot_search'] !== '' || $lotFilters['lot_origin'] !== '' || $lotFilters['lot_status'] !== 'all' || $currentLotSort !== 'fifo_asc';

    $stockStatusOptions = [
        'all' => 'Tất cả trạng thái',
        'in_stock' => 'Còn hàng',
        'low_stock' => 'Sắp hết hàng',
        'out_of_stock' => 'Hết hàng',
    ];

    $stockSortOptions = [
        'updated_desc' => 'Mới cập nhật gần nhất',
        'stock_desc' => 'Tồn kho giảm dần',
        'stock_asc' => 'Tồn kho tăng dần',
        'title_asc' => 'Tên sách A → Z',
    ];

    $lotStatusOptions = [
        'all' => 'Tất cả trạng thái lô',
        'available' => 'Còn khả dụng',
        'reserved' => 'Đang giữ chỗ',
        'active' => 'Còn tồn kho',
        'depleted' => 'Đã xuất hết',
    ];

    $lotSortOptions = [
        'fifo_asc' => 'Thứ tự xuất FIFO (cũ nhất trước)',
        'newest' => 'Mới nhập gần nhất',
    ];

    $selectedBranch = is_int($selectedBranchId)
        ? ($activeBranches ?? collect())->firstWhere('id', $selectedBranchId)
        : null;

    $totalScopedLocationUnits = array_sum(array_map(
        static fn (array $row): int => (int) ($row['available_qty'] ?? 0),
        $branchStockSummary ?? [],
    )) + (int) ($unallocatedUnits ?? 0);

    $buildLocationUrl = static function (int|string|null $targetBranchId) use ($filters, $lotFilters, $currentSort, $currentLotSort): string {
        $params = array_filter([
            'branch_id' => $targetBranchId,
            'search' => $filters['search'] !== '' ? $filters['search'] : null,
            'stock_status' => $filters['stock_status'] !== 'all' ? $filters['stock_status'] : null,
            'sort' => $currentSort !== 'updated_desc' ? $currentSort : null,
            'lot_search' => $lotFilters['lot_search'] !== '' ? $lotFilters['lot_search'] : null,
            'lot_origin' => $lotFilters['lot_origin'] !== '' ? $lotFilters['lot_origin'] : null,
            'lot_status' => $lotFilters['lot_status'] !== 'all' ? $lotFilters['lot_status'] : null,
            'lot_sort' => $currentLotSort !== 'fifo_asc' ? $currentLotSort : null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        return route('admin.inventory.index', $params);
    };

    $clearStockFilterUrl = route('admin.inventory.index', array_filter([
        'lot_search' => $lotFilters['lot_search'] !== '' ? $lotFilters['lot_search'] : null,
        'lot_origin' => $lotFilters['lot_origin'] !== '' ? $lotFilters['lot_origin'] : null,
        'lot_status' => $lotFilters['lot_status'] !== 'all' ? $lotFilters['lot_status'] : null,
        'lot_sort' => $currentLotSort !== 'fifo_asc' ? $currentLotSort : null,
        'lot_page' => isset($fifoLots) && $fifoLots->currentPage() > 1 ? $fifoLots->currentPage() : null,
    ], static fn ($value): bool => $value !== null && $value !== ''));

    $clearLotFilterUrl = route('admin.inventory.index', array_filter([
        'branch_id' => $selectedBranchId,
        'search' => $filters['search'] !== '' ? $filters['search'] : null,
        'stock_status' => $filters['stock_status'] !== 'all' ? $filters['stock_status'] : null,
        'sort' => $currentSort !== 'updated_desc' ? $currentSort : null,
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
            @if (\Illuminate\Support\Facades\Route::has('admin.procurement.create') && auth()->user()?->can('manage', \App\Models\Supplier::class))
                <x-admin.button variant="primary" size="sm" :href="route('admin.procurement.create')">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 5v14"/>
                        <path d="M5 12h14"/>
                    </svg>
                    <span>Đặt mua hàng</span>
                </x-admin.button>
            @endif

            <x-admin.button variant="secondary" size="sm" href="#inbound-receiving-section">
                <span>Tiếp nhận hàng</span>
            </x-admin.button>

            @if (\Illuminate\Support\Facades\Route::has('admin.transfers.create'))
                <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.create')">
                    <span>Điều chuyển kho</span>
                </x-admin.button>
            @endif

            <div class="bs-inv-dropdown" data-inv-dropdown>
                <x-admin.button
                    type="button"
                    variant="secondary"
                    size="sm"
                    data-inv-dropdown-trigger
                    aria-haspopup="menu"
                    aria-expanded="false"
                >
                    <span>Nghiệp vụ khác ▾</span>
                </x-admin.button>

                <div class="bs-inv-dropdown-menu" role="menu" data-inv-dropdown-menu hidden>
                    @if (\Illuminate\Support\Facades\Route::has('admin.inventory-documents.create'))
                        <a
                            class="bs-inv-dropdown-item"
                            role="menuitem"
                            href="{{ route('admin.inventory-documents.create', ['type' => 'exceptional_receipt']) }}"
                        >
                            Lập phiếu nhập kho đặc biệt
                        </a>
                        <a
                            class="bs-inv-dropdown-item"
                            role="menuitem"
                            href="{{ route('admin.inventory-documents.create', ['type' => 'exceptional_issue']) }}"
                        >
                            Lập phiếu xuất kho khác
                        </a>
                        <a
                            class="bs-inv-dropdown-item"
                            role="menuitem"
                            href="{{ route('admin.inventory-documents.create', ['type' => 'inventory_count']) }}"
                        >
                            Lập phiếu kiểm kê
                        </a>
                        <div class="bs-inv-dropdown-divider" role="separator"></div>
                    @endif
                    @if (\Illuminate\Support\Facades\Route::has('admin.inventory-documents.index'))
                        <a
                            class="bs-inv-dropdown-item"
                            role="menuitem"
                            href="{{ route('admin.inventory-documents.index') }}"
                        >
                            Xem chứng từ kho
                        </a>
                    @endif
                    <a
                        class="bs-inv-dropdown-item"
                        role="menuitem"
                        href="{{ route('admin.inventory.movements') }}"
                    >
                        Lịch sử biến động kho
                    </a>
                </div>
            </div>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== PHẦN B. 4 THẺ KPI TỔNG QUAN ==================== --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng tồn khả dụng"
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
            label="Đang điều chuyển"
            :value="number_format((int) ($inTransitUnits ?? 0), 0, ',', '.')"
            subtext="Hàng đang luân chuyển nội bộ"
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

        <x-admin.kpi-card
            label="Chứng từ chờ xử lý"
            :value="number_format((int) ($pendingDocumentsCount ?? 0), 0, ',', '.')"
            subtext="Phiếu chờ phê duyệt hoặc chờ ghi sổ"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="16" y1="13" x2="8" y2="13"/>
                    <line x1="16" y1="17" x2="8" y2="17"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== PHẦN B2. HÀNG HÓA CHỜ TIẾP NHẬN ==================== --}}
    <x-admin.content-card title="Hàng hóa chờ tiếp nhận" heading-id="inbound-receiving-heading" id="inbound-receiving-section">
        <div class="bs-ad-card-body">
            <div class="bs-inv-inbound-grid">
                <div class="bs-inv-inbound-item">
                    <div class="bs-inv-inbound-meta">
                        <span class="bs-inv-inbound-title">Nhà cung cấp</span>
                        <span class="bs-inv-inbound-count">{{ number_format((int) ($pendingInboundPoCount ?? 0), 0, ',', '.') }} phiếu</span>
                        <span class="bs-inv-inbound-sub">Đơn đặt mua đã xác nhận, chờ tiếp nhận vào Kho trung tâm</span>
                    </div>
                    @if (\Illuminate\Support\Facades\Route::has('admin.procurement.index'))
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="route('admin.procurement.index', ['status' => 'supplier_confirmed'])"
                        >
                            Xem đơn nhập
                        </x-admin.button>
                    @endif
                </div>

                <div class="bs-inv-inbound-item">
                    <div class="bs-inv-inbound-meta">
                        <span class="bs-inv-inbound-title">Điều chuyển nội bộ</span>
                        <span class="bs-inv-inbound-count">{{ number_format((int) ($pendingInboundTransferCount ?? 0), 0, ',', '.') }} phiếu</span>
                        <span class="bs-inv-inbound-sub">Phiếu điều chuyển đang vận chuyển, chờ kho đích xác nhận nhận hàng</span>
                    </div>
                    @if (\Illuminate\Support\Facades\Route::has('admin.transfers.index'))
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="route('admin.transfers.index', ['status' => 'in_transit'])"
                        >
                            Xem phiếu
                        </x-admin.button>
                    @endif
                </div>
            </div>
        </div>
    </x-admin.content-card>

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
            @if ($currentLotSort !== 'fifo_asc')
                <input type="hidden" name="lot_sort" value="{{ $currentLotSort }}">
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

            <x-admin.filter-select id="inventory-sort-filter" name="sort" label="Sắp xếp">
                @foreach ($stockSortOptions as $value => $label)
                    <option value="{{ $value }}" @selected($currentSort === $value)>
                        {{ $label }}
                    </option>
                @endforeach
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
                                    ? (int) ($edition->scoped_available_qty ?? ($branchEditionStockMap[$edition->id] ?? 0))
                                    : null;
                                $displayQty = $branchQty !== null ? $branchQty : $stockQty;
                                $stockBadgeVariant = match (true) {
                                    $displayQty <= 0 => 'danger',
                                    $displayQty <= $lowStockThreshold => 'warning',
                                    default => 'success',
                                };
                                $stockBadgeLabel = match (true) {
                                    $displayQty <= 0 => 'Hết hàng (0)',
                                    $displayQty <= $lowStockThreshold => 'Sắp hết ('.number_format($displayQty, 0, ',', '.').')',
                                    default => 'Còn hàng ('.number_format($displayQty, 0, ',', '.').')',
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
                                        <x-admin.status-badge :variant="$stockBadgeVariant" :dot="$displayQty > 0">
                                            {{ $stockBadgeLabel }}
                                        </x-admin.status-badge>
                                        @if ($branchQty !== null && $selectedBranch)
                                            <span class="bs-ad-muted-meta">
                                                Tại {{ $selectedBranch->code }}:
                                                <strong class="text-[#1C1C1E]">{{ number_format($branchQty, 0, ',', '.') }}</strong> cuốn
                                                · Toàn hệ thống: {{ number_format($stockQty, 0, ',', '.') }}
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="bs-ad-td-action">
                                    @php
                                        $rowBranchParam = is_int($selectedBranchId) ? $selectedBranchId : null;
                                    @endphp
                                    <div class="bs-inv-dropdown" data-inv-dropdown>
                                        <x-admin.button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            data-inv-dropdown-trigger
                                            aria-haspopup="menu"
                                            aria-expanded="false"
                                        >
                                            <span>Thao tác ▾</span>
                                        </x-admin.button>

                                        <div class="bs-inv-dropdown-menu" role="menu" data-inv-dropdown-menu hidden>
                                            @if (\Illuminate\Support\Facades\Route::has('admin.procurement.create') && auth()->user()?->can('manage', \App\Models\Supplier::class))
                                                <a
                                                    class="bs-inv-dropdown-item"
                                                    role="menuitem"
                                                    href="{{ route('admin.procurement.create', ['edition_id' => $edition->id]) }}"
                                                >
                                                    Đặt mua từ NCC
                                                </a>
                                            @endif
                                            @if (\Illuminate\Support\Facades\Route::has('admin.transfers.create'))
                                                <a
                                                    class="bs-inv-dropdown-item"
                                                    role="menuitem"
                                                    href="{{ route('admin.transfers.create', array_filter(['source_branch_id' => $rowBranchParam, 'edition_id' => $edition->id])) }}"
                                                >
                                                    Điều chuyển sách
                                                </a>
                                            @endif
                                            @if (\Illuminate\Support\Facades\Route::has('admin.inventory-documents.create'))
                                                <a
                                                    class="bs-inv-dropdown-item"
                                                    role="menuitem"
                                                    href="{{ route('admin.inventory-documents.create', array_filter(['type' => 'exceptional_receipt', 'branch_id' => $rowBranchParam, 'edition_id' => $edition->id])) }}"
                                                >
                                                    Lập phiếu nhập kho đặc biệt
                                                </a>
                                                <a
                                                    class="bs-inv-dropdown-item"
                                                    role="menuitem"
                                                    href="{{ route('admin.inventory-documents.create', array_filter(['type' => 'exceptional_issue', 'branch_id' => $rowBranchParam, 'edition_id' => $edition->id])) }}"
                                                >
                                                    Lập phiếu xuất kho khác
                                                </a>
                                                <a
                                                    class="bs-inv-dropdown-item"
                                                    role="menuitem"
                                                    href="{{ route('admin.inventory-documents.create', array_filter(['type' => 'inventory_count', 'branch_id' => $rowBranchParam, 'edition_id' => $edition->id])) }}"
                                                >
                                                    Kiểm kê sách
                                                </a>
                                            @endif
                                            <div class="bs-inv-dropdown-divider" role="separator"></div>
                                            <a
                                                class="bs-inv-dropdown-item"
                                                role="menuitem"
                                                href="{{ route('admin.inventory.index', array_filter(['branch_id' => $selectedBranchId, 'lot_search' => $edition->sku])) }}#inventory-fifo-lots-heading"
                                            >
                                                Xem lô FIFO
                                            </a>
                                            <a
                                                class="bs-inv-dropdown-item"
                                                role="menuitem"
                                                href="{{ route('admin.inventory.movements', ['edition_id' => $edition->id]) }}"
                                            >
                                                Lịch sử biến động
                                            </a>
                                        </div>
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
            @if ($currentSort !== 'updated_desc')
                <input type="hidden" name="sort" value="{{ $currentSort }}">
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

            <x-admin.filter-select id="inventory-lot-sort-filter" name="lot_sort" label="Sắp xếp lô">
                @foreach ($lotSortOptions as $value => $label)
                    <option value="{{ $value }}" @selected($currentLotSort === $value)>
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

{{-- ==================== NATIVE DIALOG MODAL (CHI TIẾT LÔ FIFO) ==================== --}}\r\n\r\n{{-- Modal 6: Chi tiết nguồn gốc & truy xuất lô FIFO --}}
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
