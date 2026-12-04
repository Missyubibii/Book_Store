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
                data-po-comparison-url="{{ route('admin.procurement.supplier-comparison') }}"
                data-po-quick-supplier-url="{{ route('admin.procurement.quick-supplier') }}"
        data-po-quick-offer-url="{{ route('admin.procurement.quick-offer') }}"
                novalidate
            >
                @csrf
                <script type="application/json" data-po-offers-map>@json($supplierOffersMap ?? [])</script>

                <div class="bs-pp-inline-notice bs-hidden" role="status" aria-live="polite" data-po-pricing-notice></div>

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field
                        label="Nhà cung cấp"
                        for="po-supplier-id"
                        :required="true"
                        :error="$errors->first('supplier_id')"
                    >
                        <div class="bs-pp-supplier-row">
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
                            <x-admin.button
                                type="button"
                                variant="secondary"
                                size="sm"
                                class="bs-pp-quick-add-btn"
                                data-po-quick-supplier-open
                            >
                                + Thêm nhà cung cấp
                            </x-admin.button>
                        </div>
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
                                <div class="bs-pp-row-toolbar">
                                    <span class="bs-pp-quote-status" data-po-row-quote-status>
                                        Chọn phiên bản sách để đối chiếu hoặc so sánh báo giá giữa các nhà cung cấp.
                                    </span>
                                    <x-admin.button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        class="bs-pp-compare-trigger"
                                        data-po-compare-btn
                                    >
                                        So sánh giá cung ứng
                                    </x-admin.button>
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
                            <div class="bs-pp-row-toolbar">
                                <span class="bs-pp-quote-status" data-po-row-quote-status>
                                    Chọn phiên bản sách để đối chiếu hoặc so sánh báo giá giữa các nhà cung cấp.
                                </span>
                                <x-admin.button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    class="bs-pp-compare-trigger"
                                    data-po-compare-btn
                                >
                                    So sánh giá cung ứng
                                </x-admin.button>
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

    {{-- 1. Hộp thoại dùng chung So sánh báo giá Nhà cung cấp (Top-3 tăng tiến) --}}
    <x-admin.modal
        id="po-supplier-comparison-modal"
        title="So sánh giá cung ứng nhà cung cấp"
        size="lg"
    >
        <div class="bs-pp-compare-header">
            <div class="min-w-0">
                <h3 class="bs-pp-compare-edition-title" data-compare-edition-title>Đang tải phiên bản sách...</h3>
                <div class="bs-pp-compare-meta" data-compare-meta></div>
            </div>
            @can('manage', \App\Models\Supplier::class)
                <x-admin.button type="button" variant="secondary" size="sm" data-compare-open-quick-offer>
                    + Ghi nhận báo giá
                </x-admin.button>
            @endcan
        </div>

        @can('manage', \App\Models\Supplier::class)
            <div class="bs-hidden border border-[#E5E5EA] rounded-xl p-3.5 bg-[#F5F5F7] mb-3" data-compare-quick-offer-panel>
                <div class="text-sm font-semibold text-[#1D1D1F] mb-2">Ghi nhận báo giá nhà cung cấp (Quản trị viên nhập)</div>
                <div class="bs-pp-inline-notice bs-pp-inline-notice-danger bs-hidden mb-2" data-qo-error></div>
                <form class="bs-ad-form-stack" data-compare-quick-offer-form novalidate>
                    <x-admin.form-field label="Nhà cung cấp" for="qo-supplier-id" :required="true">
                        <select id="qo-supplier-id" name="supplier_id" class="bs-ad-select" required>
                            <option value="">-- Chọn nhà cung cấp --</option>
                            @foreach ($suppliers as $sup)
                                <option value="{{ $sup->id }}">{{ $sup->name }} ({{ $sup->code }})</option>
                            @endforeach
                        </select>
                    </x-admin.form-field>
                    @include('admin.suppliers.partials.offer-fields', [
                        'idPrefix' => 'qo',
                        'useOldValues' => false,
                        'showErrors' => false,
                    ])
                    <div class="bs-ad-inline-actions">
                        <x-admin.button type="submit" variant="primary" size="sm" data-qo-submit>
                            Lưu báo giá &amp; cập nhật bảng so sánh
                        </x-admin.button>
                        <x-admin.button type="button" variant="secondary" size="sm" data-qo-cancel>
                            Đóng
                        </x-admin.button>
                    </div>
                </form>
            </div>
        @endcan

        <div class="bs-pp-selected-banner bs-hidden" data-compare-selected-banner></div>

        <p class="bs-ad-muted-meta" data-compare-status>Chọn một dòng sản phẩm để xem bảng xếp hạng báo giá.</p>

        <div class="bs-pp-compare-list" data-compare-list></div>

        <div class="bs-pp-compare-footer">
            <span class="bs-pp-compare-count" data-compare-count></span>
            <div class="bs-pp-compare-pager">
                <x-admin.button type="button" variant="secondary" size="sm" class="bs-hidden" data-compare-collapse>
                    Thu gọn
                </x-admin.button>
                <x-admin.button type="button" variant="secondary" size="sm" class="bs-hidden" data-compare-load-more>
                    Xem thêm
                </x-admin.button>
                <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-close>
                    Đóng
                </x-admin.button>
            </div>
        </div>
    </x-admin.modal>

    {{-- 2. Hộp thoại xác nhận đổi Nhà cung cấp cho toàn bộ PO (Bất biến 1 PO = 1 NCC) --}}
    <x-admin.modal
        id="po-supplier-switch-modal"
        title="Xác nhận đổi nhà cung cấp cho toàn bộ đơn đặt mua"
        size="md"
    >
        <p class="text-sm text-[#3A3A3C] leading-relaxed" data-switch-message>
            Một đơn đặt mua chỉ áp dụng cho duy nhất một nhà cung cấp. Việc chuyển đổi sẽ áp dụng cho toàn bộ đơn đặt mua hiện tại.
        </p>

        <x-slot:footer>
            <x-admin.button type="button" variant="secondary" size="sm" data-switch-cancel>
                Giữ nguyên nhà cung cấp cũ
            </x-admin.button>
            <x-admin.button type="button" variant="primary" size="sm" data-switch-confirm>
                Xác nhận đổi nhà cung cấp
            </x-admin.button>
        </x-slot:footer>
    </x-admin.modal>

    {{-- 3. Hộp thoại Tạo nhanh Nhà cung cấp mới (không làm mất dòng PO đang nhập) --}}
    <x-admin.modal
        id="po-quick-supplier-modal"
        title="Thêm nhanh nhà cung cấp mới"
        size="lg"
    >
        <form class="bs-ad-form-stack" data-quick-supplier-form novalidate>
            <p class="bs-ad-help">
                Nhà cung cấp mới sẽ được tạo ở trạng thái Đang hoạt động, ghi nhận nhật ký kiểm toán và tự động chọn cho đơn đặt mua này (không tự tạo tài khoản đăng nhập Cổng nhà cung cấp).
            </p>

            <div class="bs-pp-inline-notice bs-pp-inline-notice-danger bs-hidden" role="alert" data-qs-general-error></div>

            <div class="bs-ad-form-grid-2">
                <x-admin.form-field label="Tên nhà cung cấp" for="qs-supplier-name" :required="true">
                    <input
                        id="qs-supplier-name"
                        name="name"
                        type="text"
                        maxlength="180"
                        required
                        placeholder="Ví dụ: Công ty Phát hành Sách Minh Long"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="name"></p>
                </x-admin.form-field>

                <x-admin.form-field label="Mã nhà cung cấp (Để trống tự sinh)" for="qs-supplier-code">
                    <input
                        id="qs-supplier-code"
                        name="code"
                        type="text"
                        maxlength="32"
                        placeholder="Ví dụ: NCC-MINHLONG"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="code"></p>
                </x-admin.form-field>
            </div>

            <div class="bs-ad-form-grid-3">
                <x-admin.form-field label="Người liên hệ" for="qs-contact-name">
                    <input
                        id="qs-contact-name"
                        name="contact_name"
                        type="text"
                        maxlength="120"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="contact_name"></p>
                </x-admin.form-field>

                <x-admin.form-field label="Số điện thoại" for="qs-contact-phone">
                    <input
                        id="qs-contact-phone"
                        name="contact_phone"
                        type="text"
                        maxlength="30"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="contact_phone"></p>
                </x-admin.form-field>

                <x-admin.form-field label="Email liên hệ" for="qs-contact-email">
                    <input
                        id="qs-contact-email"
                        name="contact_email"
                        type="email"
                        maxlength="255"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="contact_email"></p>
                </x-admin.form-field>
            </div>

            <div class="bs-ad-form-grid-2">
                <x-admin.form-field label="Mã số thuế" for="qs-tax-code">
                    <input
                        id="qs-tax-code"
                        name="tax_code"
                        type="text"
                        maxlength="40"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="tax_code"></p>
                </x-admin.form-field>

                <x-admin.form-field label="Địa chỉ" for="qs-address">
                    <input
                        id="qs-address"
                        name="address"
                        type="text"
                        maxlength="500"
                        class="bs-ad-input"
                    >
                    <p class="bs-ad-field-error bs-hidden" data-qs-error="address"></p>
                </x-admin.form-field>
            </div>

            <x-admin.form-field label="Ghi chú nội bộ" for="qs-notes">
                <textarea
                    id="qs-notes"
                    name="notes"
                    rows="2"
                    maxlength="2000"
                    class="bs-ad-textarea"
                ></textarea>
                <p class="bs-ad-field-error bs-hidden" data-qs-error="notes"></p>
            </x-admin.form-field>

            <div class="bs-ad-form-footer-bar">
                <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-close>
                    Hủy bỏ
                </x-admin.button>
                <x-admin.button type="submit" variant="primary" size="sm" data-quick-supplier-submit>
                    Lưu và chọn nhà cung cấp
                </x-admin.button>
            </div>
        </form>
    </x-admin.modal>
</div>
@endsection
