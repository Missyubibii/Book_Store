{{--
    Màn hình Lập Phiếu Điều chuyển Tồn kho Nội bộ Hợp nhất
    - Entry point: GET /quan-tri/dieu-chuyen/tao-moi (`admin.transfers.create`)
    - Luồng tương tác:
      1. Chọn phương thức điều chuyển (`single` 1 chặng hoặc `two_leg` 2 chặng qua Kho trung tâm).
      2. Chọn tuyến 2 đầu kho (Kho xuất | nút đảo chiều ⇄ | Kho nhận) do `initTransferCreateForm` (`resources/js/admin.js`) điều khiển.
      3. Thêm / chỉnh sửa nhiều dòng sách in, đối chiếu tồn khả dụng tại kho xuất thực tế (`branchStockMap`).
      4. Gửi cặp trường chuẩn `source_branch_id` / `destination_branch_id` tới `admin.transfers.store` hoặc `admin.transfers.store-branch-to-branch`.
--}}
@extends('layouts.admin')

@section('title', 'Tạo phiếu điều chuyển nội bộ — Book_Store')
@section('header_title', 'Tạo phiếu điều chuyển nội bộ')

@section('content')
@php
    $isTwoLeg = $initialMode === 'two_leg';
    $isCentralSource = ! $isTwoLeg && $initialDirection === 'central_to_branch';
    $isCentralDest = ! $isTwoLeg && $initialDirection === 'branch_to_central';
    $sourceSelectInitialValue = $isTwoLeg ? $initialTwoLegSourceId : ($isCentralDest ? $initialRetailBranchId : '');
    $destSelectInitialValue = $isTwoLeg ? $initialTwoLegDestId : ($isCentralSource ? $initialRetailBranchId : '');
    $formAction = $isTwoLeg
        ? route('admin.transfers.store-branch-to-branch')
        : route('admin.transfers.store');
    $centralName = $centralWarehouse?->name ?? 'Kho Trung tâm Book_Store';
    $centralCode = $centralWarehouse?->code ?? '';
    $editionsById = collect($editionCatalog)->keyBy(static fn (array $item): string => (string) $item['id']);
    $branchesById = $retailBranches->keyBy(static fn ($branch): string => (string) $branch->id);

    $resolveBranchLabel = static function (string $id) use ($centralWarehouse, $centralName, $branchesById): string {
        if ($id === '') {
            return 'Chưa chọn';
        }
        if ($centralWarehouse !== null && $id === (string) $centralWarehouse->id) {
            return $centralName;
        }
        $found = $branchesById->get($id);

        return $found ? (string) $found->name : '#'.$id;
    };

    $initialSourceName = $resolveBranchLabel($initialEffectiveSourceId);
    $initialDestName = $resolveBranchLabel($initialEffectiveDestId);

    $formatEditionOptionLabel = static function (array $ed) use ($initialEffectiveSourceId, $branchStockMap): string {
        $base = $ed['title'].' — '.$ed['edition_label'].' (SKU: '.$ed['sku'].')';
        if ($initialEffectiveSourceId === '') {
            return $base.' — Chọn kho xuất để xem tồn';
        }
        $optAvail = (int) ($branchStockMap[(int) $initialEffectiveSourceId][(int) $ed['id']] ?? 0);

        return $optAvail > 0
            ? $base.' — Tồn khả dụng: '.number_format($optAvail, 0, ',', '.').' cuốn'
            : $base.' — Hết hàng (0 cuốn)';
    };
@endphp

<div class="bs-ad-dashboard-canvas" data-transfer-create-page>
    <x-admin.page-header
        title="Tạo phiếu điều chuyển nội bộ"
        subtitle="Luân chuyển sách in giữa Kho trung tâm và Chi nhánh bán lẻ, kiểm soát tồn khả dụng và bảo toàn giá vốn FIFO"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.transfers.index') }}">Điều chuyển nội bộ</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Tạo mới</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    @if ($centralWarehouse === null)
        <div class="bs-ad-warning-banner" role="alert">
            Hệ thống chưa có Kho trung tâm đang hoạt động. Mọi điều chuyển nội bộ đều phải đi qua Kho trung tâm, vui lòng kích hoạt Kho trung tâm trước khi lập phiếu.
        </div>
    @endif

    <x-admin.content-card title="Lập phiếu điều chuyển nội bộ" heading-id="unified-transfer-heading">
        <div class="bs-ad-card-body">
            <form
                method="POST"
                action="{{ $formAction }}"
                class="flex flex-col gap-6"
                data-transfer-form
                novalidate
            >
                @csrf

                <script type="application/json" data-transfer-config>@json($transferFormConfig)</script>

                {{-- Cặp trường ẩn chuẩn hóa duy nhất gửi lên máy chủ --}}
                <input type="hidden" name="transfer_mode" value="{{ $initialMode }}" data-transfer-mode-input>
                <input type="hidden" name="transfer_direction" value="{{ $initialDirection }}" data-transfer-direction-input>
                <input type="hidden" name="source_branch_id" value="{{ $initialEffectiveSourceId }}" data-transfer-source-input>
                <input type="hidden" name="destination_branch_id" value="{{ $initialEffectiveDestId }}" data-transfer-dest-input>

                @if ($defaultLinkedOrderId)
                    <input type="hidden" name="linked_order_id" value="{{ (int) $defaultLinkedOrderId }}">
                    <div class="bs-ad-info-banner">
                        Phiếu điều chuyển này đang được gắn với đơn hàng cần gom hàng <strong>#{{ (int) $defaultLinkedOrderId }}</strong>.
                    </div>
                @endif

                {{-- Bước 1: Chọn phương thức điều chuyển (2 lựa chọn loại trừ nhau) --}}
                <fieldset class="flex flex-col gap-3 min-w-0">
                    <legend class="text-sm font-semibold text-[#1D1D1F]">
                        1. Chọn phương thức điều chuyển <span class="text-[#D70015]">*</span>
                    </legend>

                    <div class="bs-transfer-mode-grid">
                        <label
                            class="bs-transfer-mode-card min-w-0 {{ $initialMode === 'single' ? 'is-selected' : '' }}"
                            data-transfer-mode-card="single"
                            aria-checked="{{ $initialMode === 'single' ? 'true' : 'false' }}"
                        >
                            <input
                                type="radio"
                                name="transfer_mode_choice"
                                value="single"
                                data-transfer-mode-radio
                                @checked($initialMode === 'single')
                            >
                            <span class="flex flex-col gap-1 min-w-0">
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">
                                    Điều chuyển một chặng
                                </span>
                                <span class="text-xs font-medium text-[#1E4D3B] break-words">
                                    Kho trung tâm ↔ Chi nhánh bán lẻ
                                </span>
                                <span class="text-xs text-[#6E6E73] break-words">
                                    Chuyển trực tiếp giữa {{ $centralName }} và một Chi nhánh bán lẻ đang hoạt động.
                                </span>
                            </span>
                        </label>

                        <label
                            class="bs-transfer-mode-card min-w-0 {{ $initialMode === 'two_leg' ? 'is-selected' : '' }} {{ ! $canUseTwoLeg ? 'is-disabled' : '' }}"
                            data-transfer-mode-card="two_leg"
                            aria-checked="{{ $initialMode === 'two_leg' ? 'true' : 'false' }}"
                        >
                            <input
                                type="radio"
                                name="transfer_mode_choice"
                                value="two_leg"
                                data-transfer-mode-radio
                                @checked($initialMode === 'two_leg')
                                @disabled(! $canUseTwoLeg)
                            >
                            <span class="flex flex-col gap-1 min-w-0">
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">
                                    Điều chuyển liên chi nhánh
                                </span>
                                <span class="text-xs font-medium text-[#1E4D3B] break-words">
                                    Thông qua Kho trung tâm
                                </span>
                                <span class="text-xs text-[#6E6E73] break-words">
                                    @if ($canUseTwoLeg)
                                        Tự động tạo 2 phiếu liên kết: Chi nhánh xuất → {{ $centralName }} → Chi nhánh nhận.
                                    @else
                                        Cần tối thiểu 2 chi nhánh bán lẻ đang hoạt động thuộc quyền quản lý và Kho trung tâm đang hoạt động.
                                    @endif
                                </span>
                            </span>
                        </label>
                    </div>
                </fieldset>

                {{-- Bước 2: Bộ chọn tuyến 2 điểm kho kèm nút đảo chiều hai chiều ⇄ --}}
                <div class="flex flex-col gap-4 min-w-0 border-t border-[#E5E5EA] pt-5" data-transfer-route-section>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="text-sm font-semibold text-[#1D1D1F]">
                            2. Tuyến kho xuất và kho nhận <span class="text-[#D70015]">*</span>
                        </h3>
                        <span class="text-xs text-[#6E6E73]">
                            Nhấn nút đảo chiều để hoán đổi nhanh kho xuất và kho nhận
                        </span>
                    </div>

                    <div class="bs-transfer-route-stage">
                        {{-- Thẻ trái: Kho xuất --}}
                        <div class="bs-transfer-endpoint-card" data-endpoint-card="source">
                            <div class="bs-transfer-endpoint-header">
                                <span class="bs-transfer-endpoint-label">Kho xuất</span>
                                <span
                                    class="bs-transfer-endpoint-badge {{ $isCentralSource ? '' : 'bs-hidden' }}"
                                    data-source-central-badge
                                >
                                    Kho trung tâm · Cố định
                                </span>
                                <span
                                    class="bs-transfer-endpoint-badge {{ $isCentralSource ? 'bs-hidden' : '' }}"
                                    data-source-retail-badge
                                >
                                    Chi nhánh bán lẻ
                                </span>
                            </div>

                            <div
                                class="bs-transfer-endpoint-fixed {{ $isCentralSource ? '' : 'bs-hidden' }}"
                                data-source-central
                            >
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">{{ $centralName }}</span>
                                @if ($centralCode !== '')
                                    <span class="text-xs text-[#6E6E73]">Mã kho: {{ $centralCode }}</span>
                                @endif
                            </div>

                            <div class="{{ $isCentralSource ? 'bs-hidden' : '' }}" data-source-retail>
                                <label for="transfer-source-retail" class="sr-only">Chọn chi nhánh xuất hàng</label>
                                <select
                                    id="transfer-source-retail"
                                    data-source-retail-select
                                    class="bs-ad-select"
                                >
                                    <option value="">-- Chọn chi nhánh bán lẻ xuất --</option>
                                    @foreach ($retailBranches as $branch)
                                        <option value="{{ $branch->id }}" @selected($sourceSelectInitialValue === (string) $branch->id)>
                                            {{ $branch->name }} ({{ $branch->code }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        {{-- Nút đảo chiều ⇄ nằm giữa 2 thẻ điểm kho --}}
                        <div class="bs-transfer-swap-wrap">
                            <button
                                type="button"
                                class="bs-transfer-swap-btn"
                                data-transfer-swap
                                title="Đảo chiều điều chuyển"
                                aria-label="Đảo chiều điều chuyển"
                            >
                                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M7 16l-4-4 4-4"/>
                                    <path d="M3 12h18"/>
                                    <path d="M17 8l4 4-4 4"/>
                                </svg>
                            </button>
                        </div>

                        {{-- Thẻ phải: Kho nhận --}}
                        <div class="bs-transfer-endpoint-card" data-endpoint-card="dest">
                            <div class="bs-transfer-endpoint-header">
                                <span class="bs-transfer-endpoint-label">Kho nhận</span>
                                <span
                                    class="bs-transfer-endpoint-badge {{ $isCentralDest ? '' : 'bs-hidden' }}"
                                    data-dest-central-badge
                                >
                                    Kho trung tâm · Cố định
                                </span>
                                <span
                                    class="bs-transfer-endpoint-badge {{ $isCentralDest ? 'bs-hidden' : '' }}"
                                    data-dest-retail-badge
                                >
                                    Chi nhánh bán lẻ
                                </span>
                            </div>

                            <div
                                class="bs-transfer-endpoint-fixed {{ $isCentralDest ? '' : 'bs-hidden' }}"
                                data-dest-central
                            >
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">{{ $centralName }}</span>
                                @if ($centralCode !== '')
                                    <span class="text-xs text-[#6E6E73]">Mã kho: {{ $centralCode }}</span>
                                @endif
                            </div>

                            <div class="{{ $isCentralDest ? 'bs-hidden' : '' }}" data-dest-retail>
                                <label for="transfer-dest-retail" class="sr-only">Chọn chi nhánh nhận hàng</label>
                                <select
                                    id="transfer-dest-retail"
                                    data-dest-retail-select
                                    class="bs-ad-select"
                                >
                                    <option value="">-- Chọn chi nhánh bán lẻ nhận --</option>
                                    @foreach ($retailBranches as $branch)
                                        <option value="{{ $branch->id }}" @selected($destSelectInitialValue === (string) $branch->id)>
                                            {{ $branch->name }} ({{ $branch->code }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>

                    <p
                        class="text-sm font-medium text-[#D70015] bs-hidden"
                        role="alert"
                        data-transfer-same-branch-error
                    >
                        Chi nhánh bán lẻ nhận phải khác chi nhánh bán lẻ xuất.
                    </p>

                    {{-- Xem trước tuyến điều chuyển gọn bên dưới 2 thẻ kho --}}
                    <div class="bs-transfer-route-preview flex-col items-start gap-2" aria-live="polite" data-transfer-route-preview>
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium" data-preview-prefix>{{ $isTwoLeg ? 'Tuyến 2 chặng:' : 'Tuyến 1 chặng:' }}</span>
                            <span class="bs-transfer-route-pill" data-preview-source>{{ $initialSourceName }}</span>
                            <span aria-hidden="true">→</span>
                            <span class="bs-transfer-route-pill {{ $isTwoLeg ? '' : 'bs-hidden' }}" data-preview-hub>{{ $centralName }}</span>
                            <span class="{{ $isTwoLeg ? '' : 'bs-hidden' }}" aria-hidden="true" data-preview-hub-arrow>→</span>
                            <span class="bs-transfer-route-pill" data-preview-dest>{{ $initialDestName }}</span>
                        </div>
                        <p class="text-xs text-[#1E4D3B] break-words {{ $isTwoLeg ? '' : 'bs-hidden' }}" data-preview-two-leg-note>
                            Hệ thống sẽ tự động tạo 2 phiếu điều chuyển liên kết đi qua {{ $centralName }} (Chặng 1 về Kho trung tâm và Chặng 2 giao tới chi nhánh nhận), bảo toàn nguồn gốc và giá vốn lô FIFO.
                        </p>
                    </div>

                    @error('source_branch_id')
                        <p class="text-sm text-[#D70015] break-words" role="alert">{{ $message }}</p>
                    @enderror
                    @error('destination_branch_id')
                        <p class="text-sm text-[#D70015] break-words" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Bước 3: Danh sách nhiều dòng sách in điều chuyển --}}
                <div class="flex flex-col gap-3 min-w-0 border-t border-[#E5E5EA] pt-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-sm font-semibold text-[#1D1D1F]">
                                3. Danh sách phiên bản sách in điều chuyển <span class="text-[#D70015]">*</span>
                            </h3>
                            <p class="text-xs text-[#6E6E73] mt-0.5 break-words">
                                Tồn khả dụng được tính tại kho xuất đang chọn (đã trừ phần giữ chỗ đơn hàng và hàng đang vận chuyển).
                            </p>
                        </div>

                        <x-admin.button type="button" variant="secondary" size="sm" data-transfer-add-row>
                            + Thêm dòng sách
                        </x-admin.button>
                    </div>

                    @error('items')
                        <p class="text-sm text-[#D70015] break-words" role="alert">{{ $message }}</p>
                    @enderror

                    @if ($errors->has('items.*'))
                        <div class="rounded-xl border border-[#FECACA] bg-[#FEF2F2] px-3.5 py-2.5 text-sm text-[#991B1B]" role="alert">
                            <ul class="list-disc pl-4 space-y-1">
                                @foreach ($errors->get('items.*') as $fieldErrors)
                                    @foreach ($fieldErrors as $err)
                                        <li class="break-words">{{ $err }}</li>
                                    @endforeach
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="flex flex-col gap-3" data-transfer-rows>
                        @foreach ($initialRows as $rowIndex => $row)
                            @php
                                $selectedEdId = (string) ($row['book_edition_id'] ?? '');
                                $selectedEdMeta = $selectedEdId !== '' ? $editionsById->get($selectedEdId) : null;
                                $rowQty = max(1, (int) ($row['quantity'] ?? 1));
                                $initialAvail = ($selectedEdId !== '' && $initialEffectiveSourceId !== '')
                                    ? (int) ($branchStockMap[(int) $initialEffectiveSourceId][(int) $selectedEdId] ?? 0)
                                    : null;
                            @endphp
                            <div class="bs-line-editor-row flex flex-col gap-3 min-w-0" data-transfer-row>
                                <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-start">
                                    <div class="lg:col-span-7 flex items-start gap-3 min-w-0">
                                        <div class="mt-5 shrink-0" data-row-cover>
                                            @if ($selectedEdMeta && ! empty($selectedEdMeta['cover_url']))
                                                <div class="bs-ad-book-thumb">
                                                    <img src="{{ $selectedEdMeta['cover_url'] }}" alt="{{ $selectedEdMeta['title'] }}">
                                                </div>
                                            @else
                                                <div class="bs-ad-book-thumb-placeholder" aria-hidden="true">
                                                    {{ mb_strtoupper(mb_substr($selectedEdMeta['title'] ?? 'BK', 0, 2)) }}
                                                </div>
                                            @endif
                                        </div>

                                        <div class="flex-1 flex flex-col gap-1.5 min-w-0">
                                            <label for="transfer-edition-{{ $rowIndex }}" class="text-xs font-medium text-[#6E6E73]" data-row-edition-label>
                                                Phiên bản sách in (Tên sách, phiên bản, SKU) <span class="text-[#D70015]">*</span>
                                            </label>
                                            <select
                                                id="transfer-edition-{{ $rowIndex }}"
                                                name="items[{{ $rowIndex }}][book_edition_id]"
                                                required
                                                data-row-edition
                                                class="bs-ad-select"
                                            >
                                                <option value="">-- Chọn phiên bản sách in --</option>
                                                @foreach ($editionCatalog as $ed)
                                                    <option value="{{ $ed['id'] }}" @selected($selectedEdId === (string) $ed['id'])>
                                                        {{ $formatEditionOptionLabel($ed) }}
                                                    </option>
                                                @endforeach
                                            </select>

                                            <div class="flex flex-wrap items-center gap-2 pt-0.5" data-row-stock-wrap>
                                                @if ($initialAvail !== null)
                                                    <span
                                                        class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold {{ ($initialAvail <= 0 || $rowQty > $initialAvail) ? 'bg-[#FEF2F2] text-[#B91C1C] border border-[#FECACA]' : 'bg-[#EDF6F1] text-[#1E4D3B] border border-[#C6DFD1]' }}"
                                                        data-row-stock
                                                    >
                                                        {{ number_format($initialAvail, 0, ',', '.') }} cuốn khả dụng tại kho xuất
                                                    </span>
                                                @else
                                                    <span class="text-xs text-[#6E6E73]" data-row-stock>
                                                        {{ $selectedEdId !== '' ? 'Chọn kho xuất để xem tồn khả dụng' : 'Chọn phiên bản sách để kiểm tra tồn khả dụng' }}
                                                    </span>
                                                @endif
                                            </div>
                                        </div>
                                    </div>

                                    <div class="lg:col-span-3 flex flex-col gap-1.5 min-w-0">
                                        <label for="transfer-qty-{{ $rowIndex }}" class="text-xs font-medium text-[#6E6E73]" data-row-qty-label>
                                            Số lượng điều chuyển <span class="text-[#D70015]">*</span>
                                        </label>
                                        <input
                                            type="number"
                                            id="transfer-qty-{{ $rowIndex }}"
                                            name="items[{{ $rowIndex }}][quantity]"
                                            value="{{ $rowQty }}"
                                            min="1"
                                            max="100000"
                                            step="1"
                                            required
                                            data-row-qty
                                            class="bs-ad-input"
                                        >
                                    </div>

                                    <div class="lg:col-span-2 flex flex-col justify-end lg:pt-5 min-w-0">
                                        <x-admin.button
                                            type="button"
                                            variant="danger-soft"
                                            size="sm"
                                            class="w-full"
                                            data-row-remove
                                            :disabled="count($initialRows) <= 1"
                                        >
                                            Xóa dòng
                                        </x-admin.button>
                                    </div>
                                </div>

                                <div class="flex flex-col gap-1 text-xs font-medium text-[#B91C1C] bs-hidden" role="alert" data-row-errors>
                                    <span class="bs-hidden" data-row-dup-error>
                                        Phiên bản sách này đang bị chọn trùng với dòng khác. Vui lòng gộp số lượng vào một dòng duy nhất.
                                    </span>
                                    <span class="bs-hidden" data-row-stock-error></span>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <template id="transfer-item-row-template">
                        <div class="bs-line-editor-row flex flex-col gap-3 min-w-0" data-transfer-row>
                            <div class="grid grid-cols-1 lg:grid-cols-12 gap-3 items-start">
                                <div class="lg:col-span-7 flex items-start gap-3 min-w-0">
                                    <div class="mt-5 shrink-0" data-row-cover>
                                        <div class="bs-ad-book-thumb-placeholder" aria-hidden="true">BK</div>
                                    </div>

                                    <div class="flex-1 flex flex-col gap-1.5 min-w-0">
                                        <label for="transfer-edition-__INDEX__" class="text-xs font-medium text-[#6E6E73]" data-row-edition-label>
                                            Phiên bản sách in (Tên sách, phiên bản, SKU) <span class="text-[#D70015]">*</span>
                                        </label>
                                        <select
                                            id="transfer-edition-__INDEX__"
                                            name="items[__INDEX__][book_edition_id]"
                                            required
                                            data-row-edition
                                            class="bs-ad-select"
                                        >
                                            <option value="">-- Chọn phiên bản sách in --</option>
                                            @foreach ($editionCatalog as $ed)
                                                <option value="{{ $ed['id'] }}">
                                                    {{ $formatEditionOptionLabel($ed) }}
                                                </option>
                                            @endforeach
                                        </select>

                                        <div class="flex flex-wrap items-center gap-2 pt-0.5" data-row-stock-wrap>
                                            <span class="text-xs text-[#6E6E73]" data-row-stock>
                                                Chọn phiên bản sách để kiểm tra tồn khả dụng
                                            </span>
                                        </div>
                                    </div>
                                </div>

                                <div class="lg:col-span-3 flex flex-col gap-1.5 min-w-0">
                                    <label for="transfer-qty-__INDEX__" class="text-xs font-medium text-[#6E6E73]" data-row-qty-label>
                                        Số lượng điều chuyển <span class="text-[#D70015]">*</span>
                                    </label>
                                    <input
                                        type="number"
                                        id="transfer-qty-__INDEX__"
                                        name="items[__INDEX__][quantity]"
                                        value="1"
                                        min="1"
                                        max="100000"
                                        step="1"
                                        required
                                        data-row-qty
                                        class="bs-ad-input"
                                    >
                                </div>

                                <div class="lg:col-span-2 flex flex-col justify-end lg:pt-5 min-w-0">
                                    <x-admin.button
                                        type="button"
                                        variant="danger-soft"
                                        size="sm"
                                        class="w-full"
                                        data-row-remove
                                    >
                                        Xóa dòng
                                    </x-admin.button>
                                </div>
                            </div>

                            <div class="flex flex-col gap-1 text-xs font-medium text-[#B91C1C] bs-hidden" role="alert" data-row-errors>
                                <span class="bs-hidden" data-row-dup-error>
                                    Phiên bản sách này đang bị chọn trùng với dòng khác. Vui lòng gộp số lượng vào một dòng duy nhất.
                                </span>
                                <span class="bs-hidden" data-row-stock-error></span>
                            </div>
                        </div>
                    </template>
                </div>

                {{-- Ghi chú điều chuyển --}}
                <div class="flex flex-col gap-1.5 min-w-0 border-t border-[#E5E5EA] pt-5">
                    <label for="transfer-notes" class="text-sm font-medium text-[#1C1C1E]">Ghi chú điều chuyển</label>
                    <textarea
                        id="transfer-notes"
                        name="notes"
                        rows="2"
                        maxlength="1000"
                        placeholder="Lý do điều chuyển, cân đối tồn kho hoặc hướng dẫn đóng gói..."
                        class="bs-ad-textarea"
                    >{{ old('notes') }}</textarea>
                    @error('notes')
                        <p class="text-sm text-[#D70015] break-words" role="alert">{{ $message }}</p>
                    @enderror
                </div>

                {{-- Thanh tóm tắt và nút gửi --}}
                <div class="bs-line-editor-summary">
                    <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-[#1D1D1F] min-w-0">
                        <div>
                            Đầu sách: <strong data-transfer-distinct-count>0</strong> phiên bản
                        </div>
                        <div>
                            Tổng số lượng: <strong data-transfer-total-units>1</strong> cuốn
                        </div>
                        <div class="break-words">
                            <span class="inline-flex items-center font-medium text-[#B45309]" data-transfer-validity-status>
                                Vui lòng chọn đầy đủ tuyến kho và phiên bản sách hợp lệ
                            </span>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-3">
                        <x-admin.button variant="secondary" :href="route('admin.transfers.index')">
                            Hủy bỏ
                        </x-admin.button>

                        <x-admin.button
                            type="submit"
                            variant="primary"
                            data-transfer-submit
                        >
                            <span data-transfer-submit-label>
                                {{ $isTwoLeg ? 'Tạo chuỗi 2 chặng qua Kho trung tâm' : 'Tạo phiếu điều chuyển 1 chặng' }}
                            </span>
                        </x-admin.button>
                    </div>
                </div>
            </form>
        </div>
    </x-admin.content-card>
</div>
@endsection
