{{--
    Lập Đơn đặt mua hàng mới về Kho trung tâm — Book_Store Liquid White
    - Entry point: GET /quan-tri/thu-mua/tao-moi (`admin.procurement.create`) -> `PurchaseOrderController::create`
    - Luồng tương tác Vanilla JS:
      `initPurchaseOrderCreateForm` (`resources/js/admin.js`) gắn trên `form[data-po-form]`, bảo toàn các dòng sách
      từ `old('items')` được render sẵn từ server, hỗ trợ thêm/xóa dòng (`#po-item-row-template`), tính tạm tính từng dòng
      và tổng cộng VNĐ theo thời gian thực, cảnh báo trùng phiên bản, và gửi POST `admin.procurement.store` -> `PurchaseOrderController::store`.
--}}
@extends('layouts.admin')

@section('title', 'Tạo đơn nhập hàng — Book_Store')
@section('header_title', 'Tạo đơn nhập hàng')

@section('content')
@php
    $fallbackRows = [['book_edition_id' => '', 'ordered_quantity' => 10, 'unit_cost_vnd' => 50000]];
    $editorInitialRows = isset($initialRows) && is_array($initialRows) && $initialRows !== [] ? $initialRows : $fallbackRows;

    $initialRowCount = count($editorInitialRows);
    $initialTotalUnits = 0;
    $initialGrandTotal = 0;
    foreach ($editorInitialRows as $initRow) {
        $qtyVal = max(0, (int) ($initRow['ordered_quantity'] ?? 0));
        $costVal = max(0, (int) ($initRow['unit_cost_vnd'] ?? 0));
        $initialTotalUnits += $qtyVal;
        $initialGrandTotal += $qtyVal * $costVal;
    }

    $itemLineErrors = [];
    foreach ($errors->getMessages() as $fieldKey => $messages) {
        if (preg_match('/^items\.(\d+)\.(.+)$/', (string) $fieldKey, $matches)) {
            $lineNumber = ((int) $matches[1]) + 1;
            foreach ($messages as $message) {
                $itemLineErrors[] = "Dòng {$lineNumber}: {$message}";
            }
        }
    }
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Tạo đơn nhập hàng mới"
        subtitle="Mọi đơn đặt mua sách in đều nhập trực tiếp về Kho trung tâm trước khi phân bổ tới các chi nhánh bán lẻ."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.procurement.index') }}">Thu mua & Nhập kho</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Tạo mới</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.content-card title="Thông tin đơn đặt mua" heading-id="create-po-heading">
        <div class="bs-ad-card-body">
            <form
                method="POST"
                action="{{ route('admin.procurement.store') }}"
                class="bs-ad-form-stack"
                data-po-form
                novalidate
            >
                @csrf

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field
                        label="Nhà cung cấp"
                        for="po-supplier-id"
                        :required="true"
                        :error="$errors->first('supplier_id')"
                    >
                        <select
                            id="po-supplier-id"
                            name="supplier_id"
                            required
                            class="bs-ad-select @error('supplier_id') bs-ad-input-error @enderror"
                            @error('supplier_id') aria-invalid="true" @enderror
                        >
                            <option value="">-- Chọn nhà cung cấp --</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->id }}" @selected((string) old('supplier_id', request('supplier_id')) === (string) $supplier->id)>
                                    {{ $supplier->name }} ({{ $supplier->code }})
                                </option>
                            @endforeach
                        </select>
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Kho tiếp nhận (Kho trung tâm)"
                        for="po-warehouse"
                        :error="$errors->first('warehouse_branch_id')"
                    >
                        <input
                            id="po-warehouse"
                            type="text"
                            readonly
                            value="{{ $centralWarehouse ? $centralWarehouse->name.' ('.$centralWarehouse->code.')' : 'Chưa cấu hình Kho trung tâm' }}"
                            class="bs-ad-input bg-[#F5F5F7] text-[#3A3A3C]"
                        >
                        @if ($centralWarehouse)
                            <input type="hidden" name="warehouse_branch_id" value="{{ $centralWarehouse->id }}">
                        @endif
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Ngày giao dự kiến"
                        for="po-expected-date"
                        :error="$errors->first('expected_delivery_date')"
                    >
                        <input
                            id="po-expected-date"
                            name="expected_delivery_date"
                            type="date"
                            value="{{ old('expected_delivery_date') }}"
                            class="bs-ad-input @error('expected_delivery_date') bs-ad-input-error @enderror"
                            @error('expected_delivery_date') aria-invalid="true" @enderror
                        >
                    </x-admin.form-field>
                </div>

                {{-- Trình biên tập dòng sách in đặt mua --}}
                <div class="bs-ad-form-stack pt-2">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="text-base font-semibold text-[#1C1C1E]">Danh sách sách in đặt mua</h3>
                            <p class="bs-ad-help">Chọn từng phiên bản sách in, số lượng đặt và đơn giá nhập thực tế (VNĐ).</p>
                        </div>
                        <x-admin.button type="button" variant="secondary" size="sm" data-po-add-row>
                            + Thêm dòng sản phẩm
                        </x-admin.button>
                    </div>

                    @if ($errors->has('items') || $itemLineErrors !== [])
                        <div class="rounded-xl border border-[#FFD6D6] bg-[#FFF5F5] px-4 py-3 text-sm text-[#D70015] space-y-1" role="alert">
                            @error('items')
                                <p class="font-medium">{{ $message }}</p>
                            @enderror
                            @foreach ($itemLineErrors as $lineError)
                                <p>{{ $lineError }}</p>
                            @endforeach
                        </div>
                    @endif

                    <div class="space-y-3" data-po-rows>
                        @foreach ($editorInitialRows as $rowIndex => $row)
                            @php
                                $selectedEdId = (string) ($row['book_edition_id'] ?? '');
                                $rowQty = max(1, (int) ($row['ordered_quantity'] ?? 10));
                                $rowCost = max(0, (int) ($row['unit_cost_vnd'] ?? 50000));
                                $rowLineTotal = $rowQty * $rowCost;
                            @endphp
                            <div class="bs-line-editor-row" data-po-row>
                                <div class="grid grid-cols-1 gap-3 md:grid-cols-12 items-start">
                                    <div class="md:col-span-5 min-w-0">
                                        <label for="po-item-edition-{{ $rowIndex }}" class="bs-ad-label block mb-1" data-po-edition-label>
                                            Phiên bản sách in <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                        </label>
                                        <select
                                            id="po-item-edition-{{ $rowIndex }}"
                                            name="items[{{ $rowIndex }}][book_edition_id]"
                                            required
                                            data-po-edition
                                            class="bs-ad-select"
                                        >
                                            <option value="">-- Chọn phiên bản sách in --</option>
                                            @foreach ($printedEditions as $edition)
                                                <option value="{{ $edition->id }}" @selected($selectedEdId === (string) $edition->id)>
                                                    {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku ?? '—' }})
                                                </option>
                                            @endforeach
                                        </select>
                                        <p class="bs-ad-field-error mt-1 bs-hidden" data-po-dup-error>
                                            Phiên bản sách này đang bị trùng ở dòng khác.
                                        </p>
                                    </div>

                                    <div class="md:col-span-2 min-w-0">
                                        <label for="po-item-qty-{{ $rowIndex }}" class="bs-ad-label block mb-1" data-po-qty-label>
                                            Số lượng đặt <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                        </label>
                                        <input
                                            id="po-item-qty-{{ $rowIndex }}"
                                            type="number"
                                            min="1"
                                            max="100000"
                                            required
                                            name="items[{{ $rowIndex }}][ordered_quantity]"
                                            value="{{ $rowQty }}"
                                            data-po-qty
                                            class="bs-ad-input"
                                        >
                                    </div>

                                    <div class="md:col-span-2 min-w-0">
                                        <label for="po-item-cost-{{ $rowIndex }}" class="bs-ad-label block mb-1" data-po-cost-label>
                                            Đơn giá nhập (VNĐ) <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                        </label>
                                        <input
                                            id="po-item-cost-{{ $rowIndex }}"
                                            type="number"
                                            min="0"
                                            max="1000000000"
                                            required
                                            name="items[{{ $rowIndex }}][unit_cost_vnd]"
                                            value="{{ $rowCost }}"
                                            data-po-cost
                                            class="bs-ad-input"
                                        >
                                    </div>

                                    <div class="md:col-span-2 min-w-0">
                                        <span class="bs-ad-label block mb-1">Thành tiền tạm tính</span>
                                        <div class="bs-ad-readonly-box font-semibold text-[#1C1C1E]" data-po-line-total>
                                            {{ number_format($rowLineTotal, 0, ',', '.') }} ₫
                                        </div>
                                    </div>

                                    <div class="md:col-span-1 min-w-0 flex md:pt-6">
                                        <x-admin.button
                                            type="button"
                                            variant="danger-soft"
                                            size="sm"
                                            class="w-full"
                                            data-po-remove
                                            :disabled="count($editorInitialRows) <= 1"
                                            aria-label="Xóa dòng sản phẩm"
                                        >
                                            Xóa
                                        </x-admin.button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>

                    <template id="po-item-row-template">
                        <div class="bs-line-editor-row" data-po-row>
                            <div class="grid grid-cols-1 gap-3 md:grid-cols-12 items-start">
                                <div class="md:col-span-5 min-w-0">
                                    <label for="po-item-edition-__INDEX__" class="bs-ad-label block mb-1" data-po-edition-label>
                                        Phiên bản sách in <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                    </label>
                                    <select
                                        id="po-item-edition-__INDEX__"
                                        name="items[__INDEX__][book_edition_id]"
                                        required
                                        data-po-edition
                                        class="bs-ad-select"
                                    >
                                        <option value="">-- Chọn phiên bản sách in --</option>
                                        @foreach ($printedEditions as $edition)
                                            <option value="{{ $edition->id }}">
                                                {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku ?? '—' }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <p class="bs-ad-field-error mt-1 bs-hidden" data-po-dup-error>
                                        Phiên bản sách này đang bị trùng ở dòng khác.
                                    </p>
                                </div>

                                <div class="md:col-span-2 min-w-0">
                                    <label for="po-item-qty-__INDEX__" class="bs-ad-label block mb-1" data-po-qty-label>
                                        Số lượng đặt <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                    </label>
                                    <input
                                        id="po-item-qty-__INDEX__"
                                        type="number"
                                        min="1"
                                        max="100000"
                                        required
                                        name="items[__INDEX__][ordered_quantity]"
                                        value="10"
                                        data-po-qty
                                        class="bs-ad-input"
                                    >
                                </div>

                                <div class="md:col-span-2 min-w-0">
                                    <label for="po-item-cost-__INDEX__" class="bs-ad-label block mb-1" data-po-cost-label>
                                        Đơn giá nhập (VNĐ) <span class="bs-ad-required-mark" aria-hidden="true">*</span>
                                    </label>
                                    <input
                                        id="po-item-cost-__INDEX__"
                                        type="number"
                                        min="0"
                                        max="1000000000"
                                        required
                                        name="items[__INDEX__][unit_cost_vnd]"
                                        value="50000"
                                        data-po-cost
                                        class="bs-ad-input"
                                    >
                                </div>

                                <div class="md:col-span-2 min-w-0">
                                    <span class="bs-ad-label block mb-1">Thành tiền tạm tính</span>
                                    <div class="bs-ad-readonly-box font-semibold text-[#1C1C1E]" data-po-line-total>
                                        500.000 ₫
                                    </div>
                                </div>

                                <div class="md:col-span-1 min-w-0 flex md:pt-6">
                                    <x-admin.button
                                        type="button"
                                        variant="danger-soft"
                                        size="sm"
                                        class="w-full"
                                        data-po-remove
                                        aria-label="Xóa dòng sản phẩm"
                                    >
                                        Xóa
                                    </x-admin.button>
                                </div>
                            </div>
                        </div>
                    </template>

                    {{-- Thanh tổng cộng tham khảo --}}
                    <div class="bs-line-editor-summary">
                        <div class="flex flex-wrap items-center gap-4 text-sm text-[#3A3A3C]">
                            <span>Tổng số dòng: <strong class="text-[#1C1C1E]" data-po-row-count>{{ number_format($initialRowCount, 0, ',', '.') }}</strong></span>
                            <span>Tổng số lượng đặt: <strong class="text-[#1C1C1E]" data-po-total-units>{{ number_format($initialTotalUnits, 0, ',', '.') }} cuốn</strong></span>
                            <span>Tổng tiền tạm tính: <strong class="text-base text-[#1E4D3B]" data-po-grand-total>{{ number_format($initialGrandTotal, 0, ',', '.') }} ₫</strong></span>
                        </div>
                        <p class="bs-ad-help">
                            Tổng tiền chỉ mang tính tham khảo trên trình duyệt; máy chủ sẽ kiểm tra và tính lại chính xác theo từng dòng khi lưu đơn.
                        </p>
                    </div>
                </div>

                <x-admin.form-field
                    label="Ghi chú đơn đặt mua"
                    for="po-notes"
                    :error="$errors->first('notes')"
                >
                    <textarea
                        id="po-notes"
                        name="notes"
                        rows="2"
                        maxlength="1000"
                        placeholder="Ghi chú giao nhận, đóng gói hoặc yêu cầu kiểm kê với nhà cung cấp..."
                        class="bs-ad-textarea @error('notes') bs-ad-input-error @enderror"
                        @error('notes') aria-invalid="true" @enderror
                    >{{ old('notes') }}</textarea>
                </x-admin.form-field>

                <div class="flex flex-wrap items-center justify-between gap-4 pt-3 border-t border-[#E5E5EA]">
                    <label class="bs-ad-checkbox-line">
                        <input
                            type="checkbox"
                            name="submit_immediately"
                            value="1"
                            @checked((bool) old('submit_immediately', false))
                            class="h-4 w-4 rounded border-[#D1D1D6]"
                        >
                        <span>Gửi ngay cho nhà cung cấp sau khi lưu</span>
                    </label>

                    <div class="flex flex-wrap gap-3">
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.index')">
                            Hủy bỏ
                        </x-admin.button>
                        <x-admin.button type="submit" variant="primary" size="sm" data-po-submit>
                            Tạo đơn nhập hàng
                        </x-admin.button>
                    </div>
                </div>
            </form>
        </div>
    </x-admin.content-card>
</div>
@endsection
