{{--
    Màn hình Quản lý kho hàng (Tồn kho toàn hệ thống theo từng phiên bản sách in)
    - Entry point: GET /quan-tri/kho-hang (`admin.inventory.index`)
    - Thao tác nhanh: Nhập kho (`admin.inventory.receive`), Xuất kho (`admin.inventory.issue`),
      Điều chỉnh kiểm kê (`admin.inventory.adjust`), Nhập kho hàng loạt (`admin.inventory.bulk-receive`).
    - Sổ cái đầy đủ: GET /quan-tri/kho-hang/lich-su (`admin.inventory.movements`).
--}}
@extends('layouts.admin')

@section('title', 'Quản lý kho hàng — Book_Store')
@section('header_title', 'Quản lý kho hàng')

@section('content')
@php
    $lowStockThreshold = (int) ($metrics['low_stock_threshold'] ?? \App\Services\Inventory\OrderInventoryService::LOW_STOCK_THRESHOLD);
    $hasActiveFilters = $filters['search'] !== '' || $filters['stock_status'] !== 'all';
    $stockStatusOptions = [
        'all' => 'Tất cả trạng thái',
        'in_stock' => 'Còn hàng',
        'low_stock' => 'Sắp hết hàng',
        'out_of_stock' => 'Hết hàng',
    ];
@endphp

<div class="bs-ad-dashboard-canvas" data-inventory-page>
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Quản lý kho hàng"
        subtitle="Tồn kho toàn hệ thống theo từng phiên bản sách in"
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
                data-inv-open-bulk
                :disabled="$physicalEditionOptions->isEmpty()"
            >
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 5v14"/>
                    <path d="M5 12h14"/>
                </svg>
                <span>Nhập kho hàng loạt</span>
            </x-admin.button>

            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <polyline points="12 6 12 12 16 14"/>
                </svg>
                <span>Lịch sử biến động kho</span>
            </x-admin.button>

            @if (\Illuminate\Support\Facades\Route::has('admin.transfers.index'))
                <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                    <span>Điều chuyển nội bộ</span>
                </x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. 4 COMPACT KPI CARDS ==================== --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng phiên bản sách in"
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
            label="Tổng số cuốn khả dụng"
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
            label="Phiên bản hết hàng"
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
    </div>

    {{-- ==================== 2B. PHÂN BỔ KHO TRUNG TÂM / CHI NHÁNH / ĐANG VẬN CHUYỂN ==================== --}}
    @if (! empty($branchStockSummary) || ($inTransitUnits ?? 0) > 0 || ($unallocatedUnits ?? 0) > 0)
        <x-admin.content-card title="Phân bổ tồn kho theo địa điểm &amp; Lô FIFO" heading-id="inventory-location-breakdown-heading">
            <x-slot:headerActions>
                @if (\Illuminate\Support\Facades\Route::has('admin.transfers.create'))
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.create')">
                        + Tạo phiếu điều chuyển
                    </x-admin.button>
                @endif
            </x-slot:headerActions>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                @foreach ($branchStockSummary ?? [] as $row)
                    @php
                        $br = $row['branch'];
                    @endphp
                    <div class="rounded-xl border border-[#E5E5EA] bg-[#FAFAFC] p-3.5 min-w-0">
                        <div class="text-xs font-medium text-[#6E6E73] break-words">
                            {{ $br->isCentralWarehouse() ? 'Kho trung tâm' : 'Chi nhánh bán lẻ' }} · {{ $br->code }}
                        </div>
                        <div class="mt-1 text-sm font-semibold text-[#1C1C1E] break-words">{{ $br->name }}</div>
                        <div class="mt-1.5 text-lg font-bold text-[#007AFF]">
                            {{ number_format((int) $row['available_qty'], 0, ',', '.') }} <span class="text-xs font-normal text-[#6E6E73]">cuốn khả dụng</span>
                        </div>
                    </div>
                @endforeach

                <div class="rounded-xl border border-[#E5E5EA] bg-[#FFFBEB] p-3.5 min-w-0">
                    <div class="text-xs font-medium text-[#92400E]">Đang luân chuyển nội bộ</div>
                    <div class="mt-1 text-sm font-semibold text-[#1C1C1E]">Hàng đang vận chuyển</div>
                    <div class="mt-1.5 text-lg font-bold text-[#B45309]">
                        {{ number_format((int) ($inTransitUnits ?? 0), 0, ',', '.') }} <span class="text-xs font-normal text-[#92400E]">cuốn</span>
                    </div>
                </div>

                @if (($unallocatedUnits ?? 0) > 0)
                    <div class="rounded-xl border border-[#E5E5EA] bg-[#FEF2F2] p-3.5 min-w-0">
                        <div class="text-xs font-medium text-[#991B1B]">Cần phân bổ địa điểm</div>
                        <div class="mt-1 text-sm font-semibold text-[#1C1C1E]">Tồn đầu kỳ chưa gán kho</div>
                        <div class="mt-1.5 text-lg font-bold text-[#D70015]">
                            {{ number_format((int) ($unallocatedUnits ?? 0), 0, ',', '.') }} <span class="text-xs font-normal text-[#991B1B]">cuốn</span>
                        </div>
                    </div>
                @endif
            </div>

            @if (isset($unallocatedLots) && $unallocatedLots->isNotEmpty() && \Illuminate\Support\Facades\Route::has('admin.inventory.reconcile-opening'))
                <div class="mt-4 border-t border-[#E5E5EA] pt-4">
                    <h3 class="mb-3 text-sm font-semibold text-[#1C1C1E]">
                        Phân bổ lô tồn đầu kỳ chưa gán kho (giữ nguyên trạng thái chưa xác định giá vốn)
                    </h3>
                    <x-admin.data-table>
                        <thead>
                            <tr>
                                <th>MÃ LÔ</th>
                                <th>SÁCH &amp; PHIÊN BẢN</th>
                                <th>CHƯA PHÂN BỔ</th>
                                <th>PHÂN BỔ VÀO KHO / CHI NHÁNH</th>
                            </tr>
                        </thead>
                        <tbody>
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
                                        <form method="POST" action="{{ route('admin.inventory.reconcile-opening', $lot) }}" class="flex flex-wrap items-center gap-2">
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
                        </tbody>
                    </x-admin.data-table>
                </div>
            @endif
        </x-admin.content-card>
    @endif

    {{-- ==================== 3. PHYSICAL EDITIONS INVENTORY TABLE ==================== --}}
    <x-admin.content-card title="Tồn kho theo phiên bản sách in" heading-id="inventory-editions-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $editions->firstItem() ?? 0 }} – {{ $editions->lastItem() ?? 0 }} / {{ number_format($editions->total(), 0, ',', '.') }} phiên bản
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.inventory.index')">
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

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($hasActiveFilters)
                <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index')">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($editions->isEmpty())
            <x-admin.empty-state
                title="Không có phiên bản sách in phù hợp"
                description="{{ $hasActiveFilters ? 'Không tìm thấy phiên bản sách in nào khớp với từ khóa hoặc bộ lọc trạng thái tồn kho hiện tại.' : 'Chưa có phiên bản sách in nào trong danh mục sản phẩm.' }}"
            >
                <x-slot:icon>
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                        <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                        <line x1="12" y1="22.08" x2="12" y2="12"/>
                    </svg>
                </x-slot:icon>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index')">
                        Xem tất cả phiên bản
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <x-admin.data-table>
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
                                <x-admin.status-badge :variant="$stockBadgeVariant" :dot="$stockQty > 0">
                                    {{ $stockBadgeLabel }}
                                </x-admin.status-badge>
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
            </x-admin.data-table>

            <x-admin.pagination :paginator="$editions" />
        @endif
    </x-admin.content-card>

    {{-- ==================== 4. RECENT 10 MOVEMENTS PREVIEW ==================== --}}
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
                <thead>
                    <tr>
                        <th>THỜI GIAN</th>
                        <th>SÁCH &amp; PHIÊN BẢN</th>
                        <th>LOẠI BIẾN ĐỘNG</th>
                        <th>TRƯỚC → SAU</th>
                        <th>THAY ĐỔI</th>
                        <th>NGƯỜI THỰC HIỆN &amp; LÝ DO</th>
                    </tr>
                </thead>
                <tbody>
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
                </tbody>
            </x-admin.data-table>
        @endif
    </x-admin.content-card>
</div>

{{-- ==================== 5. NATIVE DIALOG MODALS ==================== --}}

{{-- Modal 1: Nhập kho thủ công --}}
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

{{-- Modal 4: Nhập kho hàng loạt nhiều phiên bản sách in --}}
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
                    placeholder="Ví dụ: Nhập lô sách mới định kỳ tháng 11 từ nhà phân phối..."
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

            {{-- Tóm tắt rà soát trước khi gửi --}}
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

<script>
    /**
     * Điều khiển các hộp thoại Nhập kho, Xuất kho, Điều chỉnh kiểm kê và Nhập kho hàng loạt.
     * - Sinh mã idempotency_key (UUID) mới mỗi lần mở hộp thoại để chống gửi trùng.
     * - Cập nhật xem trước tồn kho Trước -> Sau theo thời gian thực.
     */
    (function () {
        const root = document.querySelector('[data-inventory-page]');
        if (!root) return;

        const formatInt = (n) => new Intl.NumberFormat('vi-VN').format(Number(n) || 0);
        const makeUuid = () => {
            if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                return window.crypto.randomUUID();
            }
            return 'inv-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10);
        };

        const dialogs = {
            receive: document.getElementById('inventory-receive-dialog'),
            issue: document.getElementById('inventory-issue-dialog'),
            adjust: document.getElementById('inventory-adjust-dialog'),
            bulk: document.getElementById('inventory-bulk-receive-dialog'),
        };

        const updateSinglePreview = (type, dialog, currentStock) => {
            const qtyInput = dialog.querySelector('[data-inv-qty]');
            const previewEl = dialog.querySelector('[data-inv-preview]');
            if (!qtyInput || !previewEl) return;

            const val = parseInt(qtyInput.value, 10);
            if (Number.isNaN(val)) {
                previewEl.textContent = 'Nhập số hợp lệ';
                return;
            }

            if (type === 'receive') {
                const after = currentStock + Math.max(0, val);
                previewEl.textContent = `Sau nhập: ${formatInt(currentStock)} → ${formatInt(after)} cuốn (+${formatInt(Math.max(0, val))})`;
            } else if (type === 'issue') {
                const after = currentStock - Math.max(0, val);
                if (after < 0) {
                    previewEl.textContent = `Vượt tồn kho hiện có (${formatInt(currentStock)} cuốn)`;
                } else {
                    previewEl.textContent = `Sau xuất: ${formatInt(currentStock)} → ${formatInt(after)} cuốn (-${formatInt(Math.max(0, val))})`;
                }
            } else if (type === 'adjust') {
                const delta = val - currentStock;
                const sign = delta > 0 ? '+' : '';
                previewEl.textContent = `Sau điều chỉnh: ${formatInt(currentStock)} → ${formatInt(val)} cuốn (${sign}${formatInt(delta)})`;
            }
        };

        document.querySelectorAll('[data-inv-action]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const type = btn.getAttribute('data-inv-action');
                const dialog = dialogs[type];
                if (!dialog) return;

                const form = dialog.querySelector('form');
                const currentStock = parseInt(btn.getAttribute('data-current-stock') || '0', 10);
                const title = btn.getAttribute('data-edition-title') || '';
                const label = btn.getAttribute('data-edition-label') || '';
                const sku = btn.getAttribute('data-edition-sku') || '';

                form.action = btn.getAttribute('data-action-url') || '';
                form.reset();

                const idemInput = form.querySelector('[data-inv-idem]');
                if (idemInput) idemInput.value = makeUuid();

                const metaEl = dialog.querySelector('[data-inv-meta]');
                if (metaEl) metaEl.textContent = `${title} — ${label} (SKU: ${sku})`;

                const currentEl = dialog.querySelector('[data-inv-current]');
                if (currentEl) currentEl.textContent = formatInt(currentStock);

                const qtyInput = dialog.querySelector('[data-inv-qty]');
                if (qtyInput) {
                    if (type === 'adjust') {
                        qtyInput.value = String(currentStock);
                    } else if (type === 'issue') {
                        qtyInput.max = String(Math.max(1, currentStock));
                        qtyInput.value = '1';
                    } else {
                        qtyInput.value = '10';
                    }
                    qtyInput.oninput = () => updateSinglePreview(type, dialog, currentStock);
                }

                updateSinglePreview(type, dialog, currentStock);
                dialog.showModal();
            });
        });

        // Bulk receive modal
        const bulkDialog = dialogs.bulk;
        const bulkOpenBtn = document.querySelector('[data-inv-open-bulk]');
        const bulkRowsContainer = bulkDialog ? bulkDialog.querySelector('[data-inv-bulk-rows]') : null;
        const bulkRowTemplate = document.getElementById('inv-bulk-row-template');
        const bulkAddBtn = bulkDialog ? bulkDialog.querySelector('[data-inv-bulk-add]') : null;
        const bulkSummary = bulkDialog ? bulkDialog.querySelector('[data-inv-bulk-summary]') : null;
        let bulkRowCounter = 0;

        const updateBulkSummary = () => {
            if (!bulkRowsContainer || !bulkSummary) return;
            const rows = Array.from(bulkRowsContainer.querySelectorAll('[data-inv-bulk-row]'));
            let validCount = 0;
            let totalQty = 0;
            const seen = new Set();
            let hasDuplicate = false;

            rows.forEach((row) => {
                const ed = row.querySelector('[data-inv-bulk-edition]')?.value || '';
                const qty = parseInt(row.querySelector('[data-inv-bulk-qty]')?.value || '0', 10);
                if (ed !== '') {
                    if (seen.has(ed)) hasDuplicate = true;
                    seen.add(ed);
                    validCount += 1;
                    if (!Number.isNaN(qty) && qty > 0) totalQty += qty;
                }
            });

            const dupNotice = hasDuplicate
                ? ' · <span class="text-[#D70015] font-medium">Lưu ý: Có phiên bản bị chọn trùng dòng.</span>'
                : '';
            bulkSummary.innerHTML = `Đang chọn <strong>${formatInt(validCount)}</strong> phiên bản · Tổng nhập thêm: <strong class="text-[#248A3D]">+${formatInt(totalQty)} cuốn</strong>${dupNotice}`;
        };

        const addBulkRow = () => {
            if (!bulkRowsContainer || !bulkRowTemplate) return;
            const html = bulkRowTemplate.innerHTML.replace(/__INDEX__/g, String(bulkRowCounter++));
            const wrapper = document.createElement('div');
            wrapper.innerHTML = html.trim();
            const row = wrapper.firstElementChild;
            if (!row) return;

            row.querySelector('[data-inv-bulk-edition]')?.addEventListener('change', updateBulkSummary);
            row.querySelector('[data-inv-bulk-qty]')?.addEventListener('input', updateBulkSummary);
            row.querySelector('[data-inv-bulk-remove]')?.addEventListener('click', () => {
                if (bulkRowsContainer.querySelectorAll('[data-inv-bulk-row]').length > 1) {
                    row.remove();
                    updateBulkSummary();
                }
            });

            bulkRowsContainer.appendChild(row);
            updateBulkSummary();
        };

        if (bulkOpenBtn && bulkDialog) {
            bulkOpenBtn.addEventListener('click', () => {
                const form = bulkDialog.querySelector('form');
                if (form) form.reset();
                const idemInput = bulkDialog.querySelector('[data-inv-idem]');
                if (idemInput) idemInput.value = makeUuid();
                if (bulkRowsContainer) {
                    bulkRowsContainer.innerHTML = '';
                    bulkRowCounter = 0;
                    addBulkRow();
                }
                bulkDialog.showModal();
            });
        }

        if (bulkAddBtn) {
            bulkAddBtn.addEventListener('click', addBulkRow);
        }

        // Close buttons & backdrop click
        Object.values(dialogs).forEach((dialog) => {
            if (!dialog) return;
            dialog.querySelectorAll('[data-inv-close]').forEach((closeBtn) => {
                closeBtn.addEventListener('click', () => dialog.close());
            });
            dialog.addEventListener('click', (event) => {
                if (event.target === dialog) dialog.close();
            });
        });
    })();
</script>
@endsection
