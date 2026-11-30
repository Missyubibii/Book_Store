{{--
    Sổ cái Lịch sử biến động tồn kho sách in
    - Entry point: GET /quan-tri/kho-hang/lich-su (`admin.inventory.movements`)
    - Hỗ trợ lọc theo phiên bản (`edition_id`), loại biến động (`movement_type`) và từ khóa (`search`).
--}}
@extends('layouts.admin')

@section('title', 'Lịch sử biến động kho — Book_Store')
@section('header_title', 'Lịch sử biến động kho')

@section('content')
@php
    $hasActiveFilters = $filters['search'] !== ''
        || $filters['movement_type'] !== ''
        || $filters['edition_id'] !== null;
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Lịch sử biến động kho"
        subtitle="Sổ cái kiểm toán mọi lần nhập kho, xuất kho, điều chỉnh kiểm kê và trừ/hoàn kho từ đơn hàng."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory.index') }}">Quản lý kho hàng</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Lịch sử biến động kho</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index')">
                Quay lại quản lý kho
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. MOVEMENT LEDGER CARD ==================== --}}
    <x-admin.content-card title="Sổ cái biến động tồn kho" heading-id="inventory-movements-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $movements->firstItem() ?? 0 }} – {{ $movements->lastItem() ?? 0 }} / {{ number_format($movements->total(), 0, ',', '.') }} bản ghi
            </span>
        </x-slot:headerActions>

        @if ($selectedEdition)
            <div class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[#D1E3FF] bg-[#F2F7FF] px-4 py-2.5 text-sm text-[#1C1C1E]">
                <span class="break-words">
                    Đang lọc theo phiên bản:
                    <strong>{{ $selectedEdition->book?->title ?? 'Tác phẩm #'.$selectedEdition->book_id }}</strong>
                    — {{ $selectedEdition->edition_label }} (SKU: {{ $selectedEdition->sku }})
                </span>
                <a
                    href="{{ route('admin.inventory.movements', array_filter(['search' => $filters['search'], 'movement_type' => $filters['movement_type']])) }}"
                    class="text-sm font-medium text-[#007AFF] hover:underline whitespace-nowrap"
                >
                    Bỏ lọc phiên bản
                </a>
            </div>
        @endif

        <x-admin.filter-toolbar :action="route('admin.inventory.movements')">
            @if ($filters['edition_id'] !== null)
                <input type="hidden" name="edition_id" value="{{ $filters['edition_id'] }}">
            @endif

            <x-admin.search-field
                id="movements-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm lịch sử biến động"
                placeholder="Tên sách, SKU hoặc lý do biến động..."
            />

            <x-admin.filter-select id="movements-type-filter" name="movement_type" label="Loại biến động">
                <option value="">Tất cả loại biến động</option>
                @foreach ($movementTypes as $typeOption)
                    <option
                        value="{{ $typeOption->value }}"
                        @selected($filters['movement_type'] === $typeOption->value)
                    >
                        {{ $typeOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($hasActiveFilters)
                <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements')">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($movements->isEmpty())
            <x-admin.empty-state
                title="Chưa có bản ghi biến động tồn kho"
                description="{{ $hasActiveFilters ? 'Không tìm thấy bản ghi biến động nào khớp với bộ lọc hiện tại.' : 'Chưa có phát sinh nhập, xuất, điều chỉnh hoặc đơn hàng nào tác động đến tồn kho.' }}"
            >
                <x-slot:icon>
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"/>
                        <polyline points="12 6 12 12 16 14"/>
                    </svg>
                </x-slot:icon>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements')">
                        Xem tất cả biến động
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>THỜI GIAN</th>
                        <th>SÁCH &amp; PHIÊN BẢN</th>
                        <th>LOẠI BIẾN ĐỘNG</th>
                        <th>TRƯỚC</th>
                        <th>THAY ĐỔI</th>
                        <th>SAU</th>
                        <th>NGƯỜI THỰC HIỆN</th>
                        <th>LÝ DO</th>
                        <th>ĐƠN HÀNG LIÊN QUAN</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($movements as $movement)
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
                                    @if ($movement->bookEdition?->book)
                                        <a href="{{ route('admin.books.show', $movement->bookEdition->book) }}" class="bs-ad-user-name hover:underline break-words">
                                            {{ $movement->bookEdition->book->title }}
                                        </a>
                                    @else
                                        <span class="bs-ad-user-name break-words">
                                            Phiên bản #{{ $movement->book_edition_id }}
                                        </span>
                                    @endif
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
                            </td>
                            <td class="whitespace-nowrap {{ $deltaColorClass }}">
                                {{ $deltaFormatted }}
                            </td>
                            <td class="whitespace-nowrap text-sm font-semibold text-[#1C1C1E]">
                                {{ number_format((int) $movement->stock_after, 0, ',', '.') }}
                            </td>
                            <td>
                                <span class="text-sm text-[#1C1C1E]">
                                    {{ $movement->actor?->name ?? 'Hệ thống' }}
                                </span>
                            </td>
                            <td>
                                <span class="text-sm text-[#1C1C1E] break-words">
                                    {{ $movement->reason }}
                                </span>
                            </td>
                            <td class="whitespace-nowrap">
                                @if ($movement->order_id && $movement->order)
                                    <a
                                        href="{{ route('admin.orders.show', $movement->order) }}"
                                        class="text-sm font-medium text-[#007AFF] hover:underline"
                                    >
                                        {{ $movement->order->order_code }}
                                    </a>
                                @else
                                    <span class="bs-ad-muted-meta">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            <x-admin.pagination :paginator="$movements" />
        @endif
    </x-admin.content-card>
</div>
@endsection
