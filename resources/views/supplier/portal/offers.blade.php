{{--
    Cổng Nhà cung cấp — Quản lý Báo giá & Tồn khai báo (`supplier.portal.offers`)
    Entry point: GET /nha-cung-cap/bao-gia -> SupplierPortalController::offers
    Form submission: POST /nha-cung-cap/bao-gia -> SupplierPortalController::updateOffer
    Sử dụng `<x-admin.modal id="supplier-offer-modal">` điều khiển bằng Vanilla JS (`resources/js/supplier-portal.js`)
    cho cả thao tác Thêm báo giá và Chỉnh sửa báo giá, không dùng Alpine directives.
--}}
@extends('layouts.supplier')

@section('title', 'Báo giá — '.$supplier->name.' — Cổng Nhà cung cấp')

@section('content')
@php
    $hasOfferErrors = $errors->hasAny([
        'book_edition_id',
        'supplier_sku',
        'quoted_unit_cost_vnd',
        'declared_available_qty',
        'lead_time_days',
        'is_active',
        'notes',
    ]);
@endphp

<div class="bs-sp-stack">
    <section class="bs-sp-page-head">
        <div class="min-w-0">
            <h1 class="bs-sp-page-title">Báo giá cung ứng</h1>
            <p class="bs-sp-page-subtitle">
                Khai báo đơn giá nhập và số lượng sẵn có tại <strong>{{ $supplier->name }}</strong>.
                Cập nhật báo giá chỉ phục vụ lập đơn đặt mua mới, không làm thay đổi giá bán lẻ, tồn kho Book_Store hay đơn giá các PO đã lập.
            </p>
        </div>

        <div class="bs-sp-head-actions">
            <x-admin.button
                type="button"
                variant="primary"
                data-sp-offer-add
            >
                Thêm báo giá
            </x-admin.button>
        </div>
    </section>

    {{-- Bộ lọc tìm kiếm & trạng thái báo giá --}}
    <section class="bs-sp-card">
        <form method="GET" action="{{ route('supplier.portal.offers') }}" class="bs-sp-filter-grid bs-sp-filter-grid-compact">
            <div class="bs-sp-field">
                <label for="offer-filter-search" class="bs-sp-label">Tìm sách, phiên bản, SKU hoặc ISBN</label>
                <input
                    id="offer-filter-search"
                    type="search"
                    name="search"
                    value="{{ $filters['search'] }}"
                    placeholder="Nhập tên sách, SKU, ISBN hoặc mã NCC..."
                    class="bs-sp-input"
                >
            </div>

            <div class="bs-sp-field">
                <label for="offer-filter-status" class="bs-sp-label">Trạng thái báo giá</label>
                <select id="offer-filter-status" name="status" class="bs-sp-input">
                    <option value="">Tất cả trạng thái</option>
                    <option value="active" @selected($filters['status'] === 'active')>Đang áp dụng</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Tạm ngừng</option>
                </select>
            </div>

            <div class="bs-sp-filter-actions">
                <x-admin.button type="submit" variant="primary">Lọc báo giá</x-admin.button>
                @if ($filters['search'] !== '' || $filters['status'] !== '')
                    <x-admin.button :href="route('supplier.portal.offers')" variant="secondary">Xóa bộ lọc</x-admin.button>
                @endif
            </div>
        </form>
    </section>

    {{-- Bảng báo giá toàn chiều rộng --}}
    <section class="bs-sp-card">
        @if ($offers->isEmpty())
            <div class="bs-sp-empty">
                <p class="bs-sp-empty-title">Chưa có báo giá nào phù hợp</p>
                <p class="bs-sp-empty-desc">
                    Nhấn "Thêm báo giá" để khai báo đơn giá cung ứng và số lượng sẵn có cho các phiên bản sách in.
                </p>
                <div class="mt-4">
                    <x-admin.button type="button" variant="primary" data-sp-offer-add>
                        Thêm báo giá đầu tiên
                    </x-admin.button>
                </div>
            </div>
        @else
            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Ấn phẩm</th>
                            <th>SKU / ISBN</th>
                            <th class="text-right">Đơn giá cung ứng</th>
                            <th class="text-right">SL sẵn có khai báo</th>
                            <th class="text-right">Chuẩn bị hàng</th>
                            <th>Cập nhật gần nhất</th>
                            <th>Trạng thái</th>
                            <th class="text-right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($offers as $offer)
                            @php
                                $edition = $offer->bookEdition;
                                $book = $edition?->book;
                                $coverUrl = $book?->coverUrl();
                            @endphp
                            <tr>
                                <td>
                                    <div class="bs-sp-book-cell">
                                        @if ($coverUrl)
                                            <img src="{{ $coverUrl }}" alt="" class="bs-sp-book-thumb" loading="lazy">
                                        @else
                                            <span class="bs-sp-book-thumb bs-sp-book-thumb-empty" aria-hidden="true">Sách</span>
                                        @endif
                                        <div class="min-w-0">
                                            <div class="bs-sp-item-title">{{ $book?->title ?? 'Tác phẩm' }}</div>
                                            <div class="bs-sp-cell-sub">
                                                {{ $edition?->edition_label ?? '—' }}
                                                @if ($offer->supplier_sku)
                                                    · Mã NCC: <span class="font-mono">{{ $offer->supplier_sku }}</span>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div class="font-mono text-xs text-[#1D1D1F]">{{ $edition?->sku ?: '—' }}</div>
                                    @if ($edition?->isbn)
                                        <div class="bs-sp-cell-sub font-mono">ISBN: {{ $edition->isbn }}</div>
                                    @endif
                                </td>
                                <td class="text-right whitespace-nowrap font-semibold text-[#1D1D1F]">
                                    {{ $offer->formattedQuotedCost() }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    {{ number_format($offer->declared_available_qty, 0, ',', '.') }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    @if ($offer->lead_time_days !== null)
                                        {{ number_format($offer->lead_time_days, 0, ',', '.') }} ngày
                                    @else
                                        <span class="bs-sp-cell-sub">—</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap bs-sp-cell-sub">
                                    {{ ($offer->last_quoted_at ?? $offer->updated_at)?->format('d/m/Y H:i') ?? '—' }}
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$offer->is_active ? 'success' : 'neutral'" :dot="true">
                                        {{ $offer->is_active ? 'Đang áp dụng' : 'Tạm ngừng' }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="text-right">
                                    <x-admin.button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        data-sp-offer-edit
                                        data-edition-id="{{ $offer->book_edition_id }}"
                                        data-supplier-sku="{{ $offer->supplier_sku ?? '' }}"
                                        data-quoted-cost="{{ (int) $offer->quoted_unit_cost_vnd }}"
                                        data-declared-qty="{{ (int) $offer->declared_available_qty }}"
                                        data-lead-time="{{ $offer->lead_time_days !== null ? (int) $offer->lead_time_days : '' }}"
                                        data-is-active="{{ $offer->is_active ? '1' : '0' }}"
                                        data-notes="{{ $offer->notes ?? '' }}"
                                    >
                                        Chỉnh sửa
                                    </x-admin.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$offers" />
        @endif
    </section>
</div>

{{-- Hộp thoại Thêm / Chỉnh sửa báo giá (Vanilla JS prefill, không dùng Alpine) --}}
<x-admin.modal
    id="supplier-offer-modal"
    title="Thêm báo giá cung ứng"
    size="lg"
    :open="$hasOfferErrors"
>
    <form
        id="sp-offer-form"
        method="POST"
        action="{{ route('supplier.portal.offers.update') }}"
        class="bs-sp-modal-form"
        data-sp-offer-form
        data-sp-modal-auto-open="{{ $hasOfferErrors ? 'true' : 'false' }}"
    >
        @csrf
        <input type="hidden" name="redirect_to" value="offers">

        <div class="bs-sp-field">
            <label for="sp-offer-edition-search" class="bs-sp-label">Tìm nhanh phiên bản sách in</label>
            <input
                id="sp-offer-edition-search"
                type="search"
                placeholder="Gõ tên sách, phiên bản, SKU hoặc ISBN để lọc danh sách bên dưới..."
                class="bs-sp-input"
                autocomplete="off"
                data-sp-edition-search
            >
        </div>

        <div class="bs-sp-field">
            <label for="sp-offer-edition-select" class="bs-sp-label">
                Phiên bản sách in <span class="text-[#D92D20]">*</span>
            </label>
            <select
                id="sp-offer-edition-select"
                name="book_edition_id"
                required
                class="bs-sp-input"
                data-sp-edition-select
                @error('book_edition_id') aria-invalid="true" @enderror
            >
                <option value="">-- Chọn phiên bản sách in --</option>
                @foreach ($printedEditions as $edition)
                    @php
                        $searchBlob = mb_strtolower(trim(implode(' ', array_filter([
                            $edition->book?->title,
                            $edition->edition_label,
                            $edition->sku,
                            $edition->isbn,
                        ]))));
                    @endphp
                    <option
                        value="{{ $edition->id }}"
                        data-search="{{ $searchBlob }}"
                        @selected((string) old('book_edition_id') === (string) $edition->id)
                    >
                        {{ $edition->book?->title ?? 'Tác phẩm' }} — {{ $edition->edition_label }}
                        @if ($edition->sku)
                            ({{ $edition->sku }})
                        @endif
                    </option>
                @endforeach
            </select>
            @error('book_edition_id')
                <p class="bs-sp-error-text">{{ $message }}</p>
            @enderror
        </div>

        <div class="bs-sp-form-grid-2">
            <div class="bs-sp-field">
                <label for="sp-offer-cost" class="bs-sp-label">
                    Đơn giá cung ứng (VNĐ) <span class="text-[#D92D20]">*</span>
                </label>
                <input
                    id="sp-offer-cost"
                    name="quoted_unit_cost_vnd"
                    type="number"
                    min="0"
                    step="1"
                    required
                    value="{{ old('quoted_unit_cost_vnd') }}"
                    placeholder="Ví dụ: 85000"
                    class="bs-sp-input"
                    @error('quoted_unit_cost_vnd') aria-invalid="true" @enderror
                >
                @error('quoted_unit_cost_vnd')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>

            <div class="bs-sp-field">
                <label for="sp-offer-qty" class="bs-sp-label">
                    Số lượng sẵn có khai báo <span class="text-[#D92D20]">*</span>
                </label>
                <input
                    id="sp-offer-qty"
                    name="declared_available_qty"
                    type="number"
                    min="0"
                    step="1"
                    required
                    value="{{ old('declared_available_qty') }}"
                    placeholder="Ví dụ: 150"
                    class="bs-sp-input"
                    @error('declared_available_qty') aria-invalid="true" @enderror
                >
                @error('declared_available_qty')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="bs-sp-form-grid-2">
            <div class="bs-sp-field">
                <label for="sp-offer-lead-time" class="bs-sp-label">
                    Thời gian chuẩn bị hàng (số ngày)
                </label>
                <div class="bs-sp-input-unit-wrap">
                    <input
                        id="sp-offer-lead-time"
                        name="lead_time_days"
                        type="number"
                        min="0"
                        max="365"
                        step="1"
                        value="{{ old('lead_time_days') }}"
                        placeholder="Ví dụ: 3"
                        class="bs-sp-input bs-sp-input-with-unit"
                        @error('lead_time_days') aria-invalid="true" @enderror
                    >
                    <span class="bs-sp-input-unit" aria-hidden="true">ngày</span>
                </div>
                @error('lead_time_days')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>

            <div class="bs-sp-field">
                <label for="sp-offer-supplier-sku" class="bs-sp-label">Mã nội bộ nhà cung cấp (tùy chọn)</label>
                <input
                    id="sp-offer-supplier-sku"
                    name="supplier_sku"
                    type="text"
                    maxlength="100"
                    value="{{ old('supplier_sku') }}"
                    placeholder="Ví dụ: NCC-SKU-001"
                    class="bs-sp-input"
                >
                @error('supplier_sku')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>
        </div>

        <div class="bs-sp-field">
            <label for="sp-offer-active" class="bs-sp-label">Trạng thái áp dụng</label>
            <select id="sp-offer-active" name="is_active" class="bs-sp-input">
                <option value="1" @selected(old('is_active', '1') == '1')>Đang áp dụng</option>
                <option value="0" @selected(old('is_active') === '0')>Tạm ngừng</option>
            </select>
        </div>

        <div class="bs-sp-field">
            <label for="sp-offer-notes" class="bs-sp-label">Ghi chú báo giá (tùy chọn)</label>
            <textarea
                id="sp-offer-notes"
                name="notes"
                rows="2"
                maxlength="500"
                placeholder="Điều kiện đóng gói, mức chiết khấu theo lô hoặc lưu ý giao hàng..."
                class="bs-sp-input bs-sp-textarea"
            >{{ old('notes') }}</textarea>
            @error('notes')
                <p class="bs-sp-error-text">{{ $message }}</p>
            @enderror
        </div>

        <p class="bs-sp-helper-note">
            Lưu ý nghiệp vụ: Số lượng khai báo chỉ giúp Book_Store lập kế hoạch thu mua, không làm tăng tồn kho bán lẻ và không ghi đè giá bán lẻ hay giá các đơn đặt mua đã phát hành.
        </p>

        <div class="bs-sp-modal-actions">
            <x-admin.button type="button" variant="secondary" data-ui-modal-close>
                Hủy bỏ
            </x-admin.button>
            <x-admin.button type="submit" variant="primary" data-sp-offer-submit>
                Lưu báo giá
            </x-admin.button>
        </div>
    </form>
</x-admin.modal>
@endsection
