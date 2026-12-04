{{--
    Màn hình Lập Phiếu Điều chuyển Tồn kho Nội bộ Hợp nhất kèm Lưới Tồn kho Tìm kiếm được
    - Entry point: GET /quan-tri/dieu-chuyen/tao-moi (`admin.transfers.create`)
    - API Lưới tồn kho: GET /quan-tri/dieu-chuyen/ton-kho (`admin.transfers.inventory-grid`)
    - Luồng tương tác 4 phần (do `initTransferInventoryGrid` trong `resources/js/transfer-grid-branch.js` điều khiển):
      1. Tuyến điều chuyển (1 chặng / 2 chặng qua Kho trung tâm, 2 thẻ đầu kho + nút đảo chiều ⇄).
      2. So sánh tồn kho và chọn sách (Lưới thẻ 12/trang mặc định + Bảng gọn 7/trang, tìm kiếm, lọc, gợi ý bổ sung).
      3. Danh sách sách đã chọn (bảo toàn qua tìm kiếm/lọc/phân trang, tái kiểm tra tồn khi đổi kho xuất).
      4. Rà soát và xác nhận lập phiếu (ghi chú + gửi cặp `items[i][book_edition_id]` & `items[i][quantity]`).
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
    $initialSelectedItems = $initialSelectedItems ?? [];
    $initialTotalUnits = array_reduce(
        $initialSelectedItems,
        static fn (int $carry, array $row): int => $carry + max(0, (int) ($row['quantity'] ?? 0)),
        0,
    );
    $ssrGridItems = $initialGridData['items'] ?? [];
    $ssrGridMeta = $initialGridData['meta'] ?? ['page' => 1, 'last_page' => 1, 'total' => 0, 'per_page' => 12];
@endphp

<div class="bs-ad-dashboard-canvas" data-transfer-create-page>
    <x-admin.page-header
        title="Tạo phiếu điều chuyển nội bộ"
        subtitle="Luân chuyển sách in giữa Kho trung tâm và Chi nhánh bán lẻ, so sánh tồn kho hai đầu và bảo toàn giá vốn FIFO"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                @if (auth()->user() && app(\App\Services\Authorization\AuthorizationService::class)->isEffectiveSuperAdmin(auth()->user()))
                    <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                    <span aria-hidden="true">/</span>
                @endif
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
                data-bs-transfer-bound="1"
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

                {{-- ==================== PHẦN 1. TUYẾN ĐIỀU CHUYỂN ==================== --}}
                <fieldset class="flex flex-col gap-3 min-w-0">
                    <legend class="text-sm font-semibold text-[#1D1D1F]">
                        1. Chọn phương thức và tuyến điều chuyển <span class="text-[#D70015]">*</span>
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

                <div class="flex flex-col gap-4 min-w-0" data-transfer-route-section>
                    <div class="bs-transfer-route-stage">
                        <div class="bs-transfer-endpoint-card" data-endpoint-card="source">
                            <div class="bs-transfer-endpoint-header">
                                <span class="bs-transfer-endpoint-label">Kho xuất</span>
                                <span class="bs-transfer-endpoint-badge {{ $isCentralSource ? '' : 'bs-hidden' }}" data-source-central-badge>
                                    Kho trung tâm · Cố định
                                </span>
                                <span class="bs-transfer-endpoint-badge {{ $isCentralSource ? 'bs-hidden' : '' }}" data-source-retail-badge>
                                    Chi nhánh bán lẻ
                                </span>
                            </div>

                            <div class="bs-transfer-endpoint-fixed {{ $isCentralSource ? '' : 'bs-hidden' }}" data-source-central>
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">{{ $centralName }}</span>
                                @if ($centralCode !== '')
                                    <span class="text-xs text-[#6E6E73]">Mã kho: {{ $centralCode }}</span>
                                @endif
                            </div>

                            <div class="{{ $isCentralSource ? 'bs-hidden' : '' }}" data-source-retail>
                                <label for="transfer-source-retail" class="sr-only">Chọn chi nhánh xuất hàng</label>
                                <select id="transfer-source-retail" data-source-retail-select class="bs-ad-select">
                                    <option value="">-- Chọn chi nhánh bán lẻ xuất --</option>
                                    @foreach ($retailBranches as $branch)
                                        <option value="{{ $branch->id }}" @selected($sourceSelectInitialValue === (string) $branch->id)>
                                            {{ $branch->name }} ({{ $branch->code }})
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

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

                        <div class="bs-transfer-endpoint-card" data-endpoint-card="dest">
                            <div class="bs-transfer-endpoint-header">
                                <span class="bs-transfer-endpoint-label">Kho nhận</span>
                                <span class="bs-transfer-endpoint-badge {{ $isCentralDest ? '' : 'bs-hidden' }}" data-dest-central-badge>
                                    Kho trung tâm · Cố định
                                </span>
                                <span class="bs-transfer-endpoint-badge {{ $isCentralDest ? 'bs-hidden' : '' }}" data-dest-retail-badge>
                                    Chi nhánh bán lẻ
                                </span>
                            </div>

                            <div class="bs-transfer-endpoint-fixed {{ $isCentralDest ? '' : 'bs-hidden' }}" data-dest-central>
                                <span class="text-sm font-semibold text-[#1D1D1F] break-words">{{ $centralName }}</span>
                                @if ($centralCode !== '')
                                    <span class="text-xs text-[#6E6E73]">Mã kho: {{ $centralCode }}</span>
                                @endif
                            </div>

                            <div class="{{ $isCentralDest ? 'bs-hidden' : '' }}" data-dest-retail>
                                <label for="transfer-dest-retail" class="sr-only">Chọn chi nhánh nhận hàng</label>
                                <select id="transfer-dest-retail" data-dest-retail-select class="bs-ad-select">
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

                    <p class="text-sm font-medium text-[#D70015] bs-hidden" role="alert" data-transfer-same-branch-error>
                        Chi nhánh bán lẻ nhận phải khác chi nhánh bán lẻ xuất.
                    </p>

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

                {{-- ==================== PHẦN 2. SO SÁNH TỒN KHO VÀ CHỌN SÁCH ==================== --}}
                <div class="flex flex-col gap-3 min-w-0 border-t border-[#E5E5EA] pt-5" data-transfer-grid-section>
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-sm font-semibold text-[#1D1D1F]">
                                2. So sánh tồn kho và chọn sách điều chuyển <span class="text-[#D70015]">*</span>
                            </h3>
                            <p class="text-xs text-[#6E6E73] mt-0.5 break-words">
                                Đối chiếu tồn khả dụng tại kho xuất, tồn kho nhận, hàng đang nhập về và gợi ý bổ sung tự động.
                            </p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2">
                            <x-admin.button type="button" variant="secondary" size="sm" data-tg-apply-suggestions>
                                Chọn theo gợi ý bổ sung
                            </x-admin.button>

                            <div class="bs-tg-view-toggle" role="group" aria-label="Chế độ hiển thị danh sách tồn kho">
                                <button type="button" class="bs-tg-view-btn is-active" data-tg-view-btn="grid" aria-pressed="true">
                                    Lưới
                                </button>
                                <button type="button" class="bs-tg-view-btn" data-tg-view-btn="table" aria-pressed="false">
                                    Bảng gọn
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="bs-tg-toolbar">
                        <div class="bs-tg-toolbar-row">
                            <div class="bs-tg-field bs-tg-field-search">
                                <label for="tg-search" class="bs-tg-label">Tìm kiếm sách (có dấu hoặc không dấu)</label>
                                <input
                                    id="tg-search"
                                    type="search"
                                    class="bs-tg-input"
                                    data-tg-search
                                    placeholder="Tên sách, tác giả, ISBN, SKU, phiên bản..."
                                    autocomplete="off"
                                >
                            </div>

                            <div class="bs-tg-field">
                                <label for="tg-filter" class="bs-tg-label">Tình trạng tại kho nhận</label>
                                <select id="tg-filter" class="bs-tg-select" data-tg-filter>
                                    <option value="all">Tất cả phiên bản</option>
                                    <option value="out_of_stock">Hết hàng (0 cuốn)</option>
                                    <option value="low_stock">Sắp hết hàng</option>
                                    <option value="in_stock">Còn hàng đủ</option>
                                    <option value="can_replenish">Có thể bổ sung ngay</option>
                                </select>
                            </div>

                            <div class="bs-tg-field">
                                <label for="tg-category" class="bs-tg-label">Danh mục</label>
                                <select id="tg-category" class="bs-tg-select" data-tg-category>
                                    <option value="">Tất cả danh mục</option>
                                    @foreach ($categories ?? [] as $cat)
                                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="bs-tg-field">
                                <label for="tg-sort" class="bs-tg-label">Sắp xếp</label>
                                <select id="tg-sort" class="bs-tg-select" data-tg-sort>
                                    <option value="dest_asc">Tồn kho nhận tăng dần</option>
                                    <option value="dest_desc">Tồn kho nhận giảm dần</option>
                                    <option value="source_desc">Tồn kho xuất giảm dần</option>
                                    <option value="source_asc">Tồn kho xuất tăng dần</option>
                                    <option value="shortage_desc">Thiếu hụt nhiều nhất</option>
                                    <option value="title_asc">Tên sách A → Z</option>
                                    <option value="title_desc">Tên sách Z → A</option>
                                </select>
                            </div>

                            <div class="bs-tg-field bs-tg-field-num">
                                <label for="tg-threshold" class="bs-tg-label">Ngưỡng sắp hết</label>
                                <input id="tg-threshold" type="number" min="1" max="1000" value="5" class="bs-tg-input" data-tg-threshold>
                            </div>

                            <div class="bs-tg-field bs-tg-field-num">
                                <label for="tg-target" class="bs-tg-label">Mục tiêu tồn kho</label>
                                <input id="tg-target" type="number" min="1" max="10000" value="10" class="bs-tg-input" data-tg-target>
                            </div>
                        </div>

                        <div class="bs-tg-meta-bar">
                            <span data-tg-status aria-live="polite">
                                Đang hiển thị {{ number_format((int) ($ssrGridMeta['total'] ?? 0), 0, ',', '.') }} phiên bản sách in.
                            </span>
                            <span>
                                Công thức gợi ý: min(Tồn kho xuất, max(0, Mục tiêu − Tồn kho nhận − Hàng đang nhập về))
                            </span>
                        </div>
                    </div>

                    <div data-tg-container>
                        @if (empty($ssrGridItems))
                            <div class="p-6 rounded-xl border border-[#E5E5EA] bg-white text-center text-sm text-[#6E6E73]">
                                Chưa có phiên bản sách in nào trong danh mục.
                            </div>
                        @else
                            <div class="bs-tg-grid">
                                @foreach ($ssrGridItems as $item)
                                    <article class="bs-tg-card">
                                        <div class="bs-tg-card-head">
                                            <div class="bs-tg-cover">
                                                @if (! empty($item['cover_url']))
                                                    <img src="{{ $item['cover_url'] }}" alt="Ảnh bìa {{ $item['title'] }}" loading="lazy">
                                                @else
                                                    <span aria-hidden="true">{{ mb_strtoupper(mb_substr($item['title'], 0, 2)) }}</span>
                                                @endif
                                            </div>
                                            <div class="bs-tg-info">
                                                <h4 class="bs-tg-title">{{ $item['title'] }}</h4>
                                                <span class="bs-tg-sub">{{ $item['edition_label'] }} · SKU: {{ $item['sku'] }}</span>
                                                <span class="bs-tg-badge {{ $item['dest_status'] === 'out_of_stock' ? 'bs-tg-badge-out' : ($item['dest_status'] === 'low_stock' ? 'bs-tg-badge-low' : 'bs-tg-badge-ok') }}">
                                                    {{ $item['dest_status_label'] }} ({{ number_format((int) $item['dest_available'], 0, ',', '.') }} cuốn)
                                                </span>
                                            </div>
                                        </div>
                                        <div class="bs-tg-metrics">
                                            <div class="bs-tg-metric">
                                                <span class="bs-tg-metric-label">Kho xuất khả dụng</span>
                                                <span class="bs-tg-metric-value text-[#1E4D3B]">
                                                    Tồn khả dụng: {{ number_format((int) $item['source_available'], 0, ',', '.') }} cuốn
                                                </span>
                                            </div>
                                            <div class="bs-tg-metric">
                                                <span class="bs-tg-metric-label">Đang nhập về</span>
                                                <span class="bs-tg-metric-value">{{ number_format((int) $item['committed_incoming'], 0, ',', '.') }} cuốn</span>
                                            </div>
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    <div class="bs-tg-pagination" data-tg-pagination></div>
                </div>

                {{-- ==================== PHẦN 3. DANH SÁCH SÁCH ĐÃ CHỌN ==================== --}}
                <div class="flex flex-col gap-3 min-w-0 border-t border-[#E5E5EA] pt-5">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="min-w-0">
                            <h3 class="text-sm font-semibold text-[#1D1D1F]">
                                3. Danh sách sách đã chọn điều chuyển <span class="text-[#D70015]">*</span>
                            </h3>
                            <p class="text-xs text-[#6E6E73] mt-0.5 break-words">
                                Danh sách được giữ nguyên khi tìm kiếm, lọc hoặc chuyển trang. Chọn từ lưới trên để thêm dòng sách.
                            </p>
                        </div>

                        <x-admin.button type="button" variant="danger-soft" size="sm" data-tg-clear-all :disabled="empty($initialSelectedItems)">
                            Xóa tất cả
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

                    <div class="bs-tg-selected-panel" data-tg-selected-list>
                        @if (empty($initialSelectedItems))
                            <p class="text-sm text-[#6E6E73]">
                                Chưa có phiên bản sách nào được chọn. Hãy chọn từ lưới tồn kho ở trên để thêm dòng sách điều chuyển.
                            </p>
                        @endif
                    </div>

                    <div data-tg-selected-inputs>
                        @foreach ($initialSelectedItems as $idx => $selItem)
                            <input type="hidden" name="items[{{ $idx }}][book_edition_id]" value="{{ (int) $selItem['book_edition_id'] }}">
                            <input type="hidden" name="items[{{ $idx }}][quantity]" value="{{ (int) $selItem['quantity'] }}">
                        @endforeach
                    </div>

                    @if (empty($initialSelectedItems))
                        <noscript>
                            <div class="p-3 rounded-xl border border-[#E5E5EA] bg-[#F5F5F7] flex flex-col gap-2">
                                <span class="text-xs font-medium text-[#6E6E73]">Chế độ không có JavaScript — Thêm dòng sách thủ công:</span>
                                <select name="items[0][book_edition_id]" class="bs-ad-select">
                                    <option value="">-- Chọn phiên bản sách in --</option>
                                    @foreach ($editionCatalog as $ed)
                                        <option value="{{ $ed['id'] }}">{{ $ed['title'] }} — {{ $ed['edition_label'] }} (SKU: {{ $ed['sku'] }})</option>
                                    @endforeach
                                </select>
                                <input type="number" name="items[0][quantity]" value="1" min="1" max="100000" class="bs-ad-input">
                            </div>
                        </noscript>
                    @endif
                </div>

                {{-- ==================== PHẦN 4. RÀ SOÁT VÀ XÁC NHẬN LẬP PHIẾU ==================== --}}
                <div class="flex flex-col gap-3 min-w-0 border-t border-[#E5E5EA] pt-5">
                    <h3 class="text-sm font-semibold text-[#1D1D1F]">
                        4. Rà soát và xác nhận lập phiếu
                    </h3>

                    <div class="flex flex-col gap-1.5 min-w-0">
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

                    <div class="bs-line-editor-summary">
                        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm text-[#1D1D1F] min-w-0">
                            <div>
                                Đầu sách đã chọn: <strong data-transfer-distinct-count>{{ count($initialSelectedItems) }}</strong> phiên bản
                            </div>
                            <div>
                                Tổng số lượng: <strong data-transfer-total-units>{{ $initialTotalUnits }}</strong> cuốn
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

                            <x-admin.button type="submit" variant="primary" data-transfer-submit>
                                <span data-transfer-submit-label>
                                    {{ $isTwoLeg ? 'Tạo chuỗi 2 chặng qua Kho trung tâm' : 'Tạo phiếu điều chuyển 1 chặng' }}
                                </span>
                            </x-admin.button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </x-admin.content-card>
</div>
@endsection
