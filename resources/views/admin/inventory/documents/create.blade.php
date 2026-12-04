{{--
    Biểu mẫu hợp nhất lập Chứng từ kho đặc biệt (`/quan-tri/chung-tu-kho/tao-moi`)
    - Entry point: GET /quan-tri/chung-tu-kho/tao-moi (`admin.inventory-documents.create`)
    - Submit: POST /quan-tri/chung-tu-kho (`admin.inventory-documents.store`)
    - Hỗ trợ 3 loại chứng từ: Nhập kho đặc biệt, Xuất kho khác, Điều chỉnh kiểm kê.
    - Vanilla JS progressive enhancement: `resources/js/inventory-documents.js`.
--}}
@extends('layouts.admin')

@section('title', 'Lập chứng từ kho đặc biệt — Book_Store')
@section('header_title', 'Lập chứng từ kho đặc biệt')

@section('content')
@php
    $documentTypes = $documentTypes ?? \App\Enums\InventoryDocumentType::cases();
    $selectedType = old('document_type', $preselectedType ?? \App\Enums\InventoryDocumentType::ExceptionalReceipt->value);
    $selectedBranchId = old('branch_id', $preselectedBranchId !== null ? (string) $preselectedBranchId : '');
    $selectedSubtype = old('operation_subtype', '');

    $subtypeMap = [];
    foreach ($documentTypes as $typeCase) {
        $subtypeMap[$typeCase->value] = $typeCase->allowedSubtypes();
    }

    $rawOldLines = old('lines');
    if (is_array($rawOldLines) && $rawOldLines !== []) {
        $initialLines = array_values($rawOldLines);
    } else {
        $initialLines = [[
            'book_edition_id' => $preselectedEditionId !== null ? (string) $preselectedEditionId : '',
            'quantity' => 1,
            'cost_mode' => 'known',
            'unit_cost_vnd' => '',
            'cost_note' => '',
        ]];
    }

    $branchBalancesMap = $editionBranchBalances ?? [];
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Lập chứng từ kho đặc biệt"
        subtitle="Tạo phiếu nháp hoặc gửi phê duyệt theo quy trình kiểm soát hai cấp"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory.index') }}">Quản lý kho hàng</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory-documents.index') }}">Chứng từ kho</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Lập chứng từ mới</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory-documents.index')">
                Danh sách chứng từ
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <form method="POST" action="{{ route('admin.inventory-documents.store') }}" data-inv-doc-form class="flex flex-col gap-5">
        @csrf

        {{-- PHẦN 1: CHỌN LOẠI CHỨNG TỪ & THÔNG TIN CHUNG --}}
        <x-admin.content-card title="Thông tin chứng từ" heading-id="doc-create-meta-heading">
            <div class="bs-ad-card-body flex flex-col gap-5">
                <div class="bs-doc-field">
                    <span class="bs-doc-label">Loại chứng từ</span>
                    <div class="bs-doc-type-tabs" role="radiogroup" aria-label="Loại chứng từ kho">
                        @foreach ($documentTypes as $typeCase)
                            <label class="bs-doc-type-option {{ $selectedType === $typeCase->value ? 'is-active' : '' }}">
                                <input
                                    type="radio"
                                    name="document_type"
                                    value="{{ $typeCase->value }}"
                                    @checked($selectedType === $typeCase->value)
                                >
                                <span class="flex flex-col gap-0.5 min-w-0">
                                    <span class="text-sm font-semibold text-[#1D1D1F]">{{ $typeCase->label() }}</span>
                                    <span class="text-xs text-[#6E6E73]">Mã tiền tố: {{ $typeCase->codePrefix() }}</span>
                                </span>
                            </label>
                        @endforeach
                    </div>
                    @error('document_type')
                        <p class="text-sm text-[#D70015]">{{ $message }}</p>
                    @enderror
                </div>

                <div class="bs-doc-form-grid">
                    <div class="bs-doc-field">
                        <label class="bs-doc-label" for="doc-operation-subtype">Loại nghiệp vụ</label>
                        <select
                            id="doc-operation-subtype"
                            name="operation_subtype"
                            data-doc-subtype
                            class="bs-doc-select"
                            required
                        >
                            @foreach (($subtypeMap[$selectedType] ?? []) as $subVal => $subLabel)
                                <option value="{{ $subVal }}" @selected($selectedSubtype === $subVal)>
                                    {{ $subLabel }}
                                </option>
                            @endforeach
                        </select>
                        @error('operation_subtype')
                            <p class="text-sm text-[#D70015]">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="bs-doc-field">
                        <label class="bs-doc-label" for="doc-branch-id" data-doc-branch-label>Kho tiếp nhận</label>
                        <select
                            id="doc-branch-id"
                            name="branch_id"
                            data-doc-branch
                            class="bs-doc-select"
                            required
                        >
                            <option value="">-- Chọn kho áp dụng (bắt buộc) --</option>
                            @foreach (($activeBranches ?? collect()) as $branch)
                                <option value="{{ $branch->id }}" @selected((string) $selectedBranchId === (string) $branch->id)>
                                    {{ $branch->name }} ({{ $branch->code }})
                                </option>
                            @endforeach
                        </select>
                        @error('branch_id')
                            <p class="text-sm text-[#D70015]">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="bs-doc-field">
                        <label class="bs-doc-label" for="doc-origin-recipient" data-doc-origin-label>Nguồn gốc hàng hóa</label>
                        <input
                            id="doc-origin-recipient"
                            type="text"
                            name="origin_or_recipient"
                            value="{{ old('origin_or_recipient', '') }}"
                            data-doc-origin-input
                            placeholder="Nhập đơn vị tài trợ, tổ kiểm kê hoặc người tiếp nhận..."
                            class="bs-doc-input"
                        >
                        @error('origin_or_recipient')
                            <p class="text-sm text-[#D70015]">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="bs-doc-field">
                        <label class="bs-doc-label" for="doc-reference-code">Số chứng từ / biên bản</label>
                        <input
                            id="doc-reference-code"
                            type="text"
                            name="reference_code"
                            value="{{ old('reference_code', '') }}"
                            placeholder="VD: BBKK-2026-001, QD-TT-05..."
                            class="bs-doc-input"
                            required
                        >
                        @error('reference_code')
                            <p class="text-sm text-[#D70015]">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="bs-doc-field">
                        <label class="bs-doc-label" for="doc-reference-date">Ngày chứng từ (không bắt buộc)</label>
                        <input
                            id="doc-reference-date"
                            type="date"
                            name="reference_date"
                            value="{{ old('reference_date', now()->toDateString()) }}"
                            class="bs-doc-input"
                        >
                    </div>

                    <div class="bs-doc-field bs-doc-field--full">
                        <label class="bs-doc-label" for="doc-reason">Lý do</label>
                        <input
                            id="doc-reason"
                            type="text"
                            name="reason"
                            value="{{ old('reason', '') }}"
                            placeholder="Nêu rõ lý do lập chứng từ để người phê duyệt đối chiếu..."
                            class="bs-doc-input"
                            required
                        >
                        @error('reason')
                            <p class="text-sm text-[#D70015]">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="bs-doc-field bs-doc-field--full">
                        <label class="bs-doc-label" for="doc-notes">Ghi chú</label>
                        <textarea
                            id="doc-notes"
                            name="notes"
                            rows="2"
                            placeholder="Ghi chú bổ sung (nếu có)..."
                            class="bs-doc-textarea"
                        >{{ old('notes', '') }}</textarea>
                    </div>
                </div>
            </div>
        </x-admin.content-card>

        {{-- PHẦN 2: DANH SÁCH SÁCH IN --}}
        <x-admin.content-card title="Danh sách phiên bản sách in" heading-id="doc-create-lines-heading">
            <x-slot:headerActions>
                <x-admin.button type="button" variant="secondary" size="sm" data-doc-add-line>
                    + Thêm dòng sách
                </x-admin.button>
            </x-slot:headerActions>

            <div class="bs-ad-card-body flex flex-col gap-4">
                <p class="text-sm font-medium text-[#D70015]" data-doc-duplicate-warning hidden>
                    Lưu ý: Có phiên bản sách bị chọn trùng giữa các dòng. Vui lòng gộp số lượng về một dòng duy nhất.
                </p>

                <div class="bs-doc-lines-list" data-doc-lines>
                    @foreach ($initialLines as $idx => $line)
                        @php
                            $lineEditionId = (string) ($line['book_edition_id'] ?? '');
                            $lineQty = $line['quantity'] ?? 1;
                            $lineCostMode = (string) ($line['cost_mode'] ?? 'known');
                            $lineUnitCost = $line['unit_cost_vnd'] ?? '';
                            $isUnknownCost = $lineCostMode === 'unknown';
                        @endphp
                        <div class="bs-doc-line-card" data-doc-line>
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-semibold text-[#1D1D1F]" data-doc-line-number>
                                    Dòng sách #{{ $idx + 1 }}
                                </span>
                                <x-admin.button type="button" variant="ghost" size="sm" data-doc-remove-line>
                                    Xóa dòng
                                </x-admin.button>
                            </div>

                            <div class="bs-doc-line-grid">
                                <div class="bs-doc-field">
                                    <label class="bs-doc-label" for="doc-line-edition-{{ $idx }}">Phiên bản sách in</label>
                                    <select
                                        id="doc-line-edition-{{ $idx }}"
                                        name="lines[{{ $idx }}][book_edition_id]"
                                        data-doc-edition
                                        class="bs-doc-select"
                                        required
                                    >
                                        <option value="">-- Chọn phiên bản sách in --</option>
                                        @foreach (($physicalEditionOptions ?? collect()) as $edition)
                                            <option value="{{ $edition->id }}" @selected($lineEditionId === (string) $edition->id)>
                                                {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku }})
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="bs-doc-field">
                                    <label class="bs-doc-label" for="doc-line-qty-{{ $idx }}" data-doc-qty-label>Số lượng nhập</label>
                                    <input
                                        id="doc-line-qty-{{ $idx }}"
                                        type="number"
                                        name="lines[{{ $idx }}][quantity]"
                                        value="{{ $lineQty }}"
                                        min="1"
                                        step="1"
                                        data-doc-qty
                                        class="bs-doc-input"
                                        required
                                    >
                                </div>

                                <div class="bs-doc-field" data-doc-cost-section>
                                    <label class="bs-doc-label" for="doc-line-cost-{{ $idx }}">Giá vốn mỗi cuốn (VNĐ)</label>
                                    <input
                                        type="hidden"
                                        name="lines[{{ $idx }}][cost_mode]"
                                        value="{{ $isUnknownCost ? 'unknown' : 'known' }}"
                                        data-doc-cost-mode
                                    >
                                    <input
                                        id="doc-line-cost-{{ $idx }}"
                                        type="number"
                                        name="lines[{{ $idx }}][unit_cost_vnd]"
                                        value="{{ $isUnknownCost ? '' : $lineUnitCost }}"
                                        min="0"
                                        step="100"
                                        placeholder="VD: 65000 (hoặc 0 nếu tặng)"
                                        data-doc-unit-cost
                                        class="bs-doc-input"
                                        @disabled($isUnknownCost)
                                    >
                                    <label class="bs-doc-checkbox-row">
                                        <input
                                            type="checkbox"
                                            data-doc-cost-unknown
                                            @checked($isUnknownCost)
                                        >
                                        <span>Chưa xác định được giá vốn</span>
                                    </label>
                                </div>
                            </div>

                            <div class="bs-doc-balance-pill is-warning" data-doc-balance-preview>
                                Chưa chọn kho — vui lòng chọn kho cụ thể để xem tồn kho thực tế.
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="bs-doc-notice">
                    Tồn kho chưa thay đổi cho đến khi phiếu được phê duyệt và ghi sổ theo quy trình.
                </div>

                <div class="flex flex-wrap items-center justify-end gap-3">
                    <x-admin.button variant="ghost" size="md" :href="route('admin.inventory-documents.index')">
                        Hủy bỏ
                    </x-admin.button>
                    <x-admin.button type="submit" variant="secondary" size="md" name="submit_immediately" value="0">
                        Lưu phiếu nháp
                    </x-admin.button>
                    <x-admin.button type="submit" variant="primary" size="md" name="submit_immediately" value="1">
                        Gửi yêu cầu phê duyệt
                    </x-admin.button>
                </div>
            </div>
        </x-admin.content-card>
    </form>
</div>

<script type="application/json" id="inv-doc-subtypes-json">@json($subtypeMap)</script>
<script type="application/json" id="inv-doc-branch-balances-json">@json($branchBalancesMap)</script>

<template id="inv-doc-line-template">
    <div class="bs-doc-line-card" data-doc-line>
        <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-semibold text-[#1D1D1F]" data-doc-line-number>Dòng sách</span>
            <x-admin.button type="button" variant="ghost" size="sm" data-doc-remove-line>
                Xóa dòng
            </x-admin.button>
        </div>

        <div class="bs-doc-line-grid">
            <div class="bs-doc-field">
                <label class="bs-doc-label" for="doc-line-edition-__INDEX__">Phiên bản sách in</label>
                <select
                    id="doc-line-edition-__INDEX__"
                    name="lines[__INDEX__][book_edition_id]"
                    data-doc-edition
                    class="bs-doc-select"
                    required
                >
                    <option value="">-- Chọn phiên bản sách in --</option>
                    @foreach (($physicalEditionOptions ?? collect()) as $edition)
                        <option value="{{ $edition->id }}">
                            {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku }})
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="bs-doc-field">
                <label class="bs-doc-label" for="doc-line-qty-__INDEX__" data-doc-qty-label>Số lượng nhập</label>
                <input
                    id="doc-line-qty-__INDEX__"
                    type="number"
                    name="lines[__INDEX__][quantity]"
                    value="1"
                    min="1"
                    step="1"
                    data-doc-qty
                    class="bs-doc-input"
                    required
                >
            </div>

            <div class="bs-doc-field" data-doc-cost-section>
                <label class="bs-doc-label" for="doc-line-cost-__INDEX__">Giá vốn mỗi cuốn (VNĐ)</label>
                <input
                    type="hidden"
                    name="lines[__INDEX__][cost_mode]"
                    value="known"
                    data-doc-cost-mode
                >
                <input
                    id="doc-line-cost-__INDEX__"
                    type="number"
                    name="lines[__INDEX__][unit_cost_vnd]"
                    value=""
                    min="0"
                    step="100"
                    placeholder="VD: 65000 (hoặc 0 nếu tặng)"
                    data-doc-unit-cost
                    class="bs-doc-input"
                >
                <label class="bs-doc-checkbox-row">
                    <input type="checkbox" data-doc-cost-unknown>
                    <span>Chưa xác định được giá vốn</span>
                </label>
            </div>
        </div>

        <div class="bs-doc-balance-pill is-warning" data-doc-balance-preview>
            Chưa chọn kho — vui lòng chọn kho cụ thể để xem tồn kho thực tế.
        </div>
    </div>
</template>
@endsection
