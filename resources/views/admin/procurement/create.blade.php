{{--
    Lập Đơn đặt mua hàng mới về Kho trung tâm — Book_Store Liquid White
    Entry point: GET /quan-tri/thu-mua/tao-moi (`admin.procurement.create`)
--}}
@extends('layouts.admin')

@section('title', 'Lập đơn đặt mua hàng — Book_Store')
@section('header_title', 'Lập đơn đặt mua')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Lập đơn đặt mua hàng mới"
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
    </x-admin.page-header>

    <x-admin.content-card title="Thông tin đơn đặt mua" heading-id="create-po-heading">
        <form
            method="POST"
            action="{{ route('admin.procurement.store') }}"
            class="space-y-6"
            x-data="{
                rows: [{ book_edition_id: '', ordered_quantity: 10, unit_cost_vnd: 50000 }],
                addRow() { this.rows.push({ book_edition_id: '', ordered_quantity: 10, unit_cost_vnd: 50000 }); },
                removeRow(index) { if (this.rows.length > 1) this.rows.splice(index, 1); }
            }"
        >
            @csrf

            <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                <div>
                    <label for="po-supplier-id" class="block text-sm font-medium text-[#1C1C1E] mb-1">Nhà cung cấp <span class="text-red-600">*</span></label>
                    <select id="po-supplier-id" name="supplier_id" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                        <option value="">-- Chọn nhà cung cấp --</option>
                        @foreach ($suppliers as $supplier)
                            <option value="{{ $supplier->id }}" @selected((string) old('supplier_id', request('supplier_id')) === (string) $supplier->id)>
                                {{ $supplier->name }} ({{ $supplier->code }})
                            </option>
                        @endforeach
                    </select>
                    @error('supplier_id') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="po-warehouse" class="block text-sm font-medium text-[#1C1C1E] mb-1">Kho tiếp nhận (Kho trung tâm)</label>
                    <input
                        id="po-warehouse"
                        type="text"
                        readonly
                        value="{{ $centralWarehouse ? $centralWarehouse->name.' ('.$centralWarehouse->code.')' : 'Chưa cấu hình Kho trung tâm' }}"
                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-[#F5F5F7] px-3 py-2 text-base text-[#3A3A3C]"
                    >
                    @if ($centralWarehouse)
                        <input type="hidden" name="warehouse_branch_id" value="{{ $centralWarehouse->id }}">
                    @endif
                </div>

                <div>
                    <label for="po-expected-date" class="block text-sm font-medium text-[#1C1C1E] mb-1">Ngày giao dự kiến</label>
                    <input
                        id="po-expected-date"
                        name="expected_delivery_date"
                        type="date"
                        value="{{ old('expected_delivery_date') }}"
                        class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                    >
                </div>
            </div>

            <div class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h3 class="text-base font-semibold text-[#1C1C1E]">Danh sách sách in đặt mua</h3>
                    <button type="button" @click="addRow()" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">
                        + Thêm dòng sản phẩm
                    </button>
                </div>

                <template x-for="(row, index) in rows" :key="index">
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-12 rounded-2xl border border-[#E5E5EA] bg-[#FAFAFC] p-4">
                        <div class="md:col-span-6">
                            <label class="block text-xs font-medium text-[#6E6E73] mb-1">Phiên bản sách in</label>
                            <select
                                :name="`items[${index}][book_edition_id]`"
                                x-model="row.book_edition_id"
                                required
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                            >
                                <option value="">-- Chọn phiên bản sách in --</option>
                                @foreach ($printedEditions as $edition)
                                    <option value="{{ $edition->id }}">
                                        {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku ?? '—' }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="md:col-span-2">
                            <label class="block text-xs font-medium text-[#6E6E73] mb-1">Số lượng đặt</label>
                            <input
                                type="number"
                                min="1"
                                required
                                :name="`items[${index}][ordered_quantity]`"
                                x-model.number="row.ordered_quantity"
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                            >
                        </div>

                        <div class="md:col-span-3">
                            <label class="block text-xs font-medium text-[#6E6E73] mb-1">Đơn giá nhập (VNĐ)</label>
                            <input
                                type="number"
                                min="0"
                                required
                                :name="`items[${index}][unit_cost_vnd]`"
                                x-model.number="row.unit_cost_vnd"
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                            >
                        </div>

                        <div class="md:col-span-1 flex items-end">
                            <button
                                type="button"
                                @click="removeRow(index)"
                                :disabled="rows.length <= 1"
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 text-sm text-red-600 disabled:opacity-40"
                                aria-label="Xóa dòng"
                            >
                                Xóa
                            </button>
                        </div>
                    </div>
                </template>
            </div>

            <div>
                <label for="po-notes" class="block text-sm font-medium text-[#1C1C1E] mb-1">Ghi chú đơn đặt mua</label>
                <textarea
                    id="po-notes"
                    name="notes"
                    rows="2"
                    class="w-full rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                >{{ old('notes') }}</textarea>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4 pt-2 border-t border-[#E5E5EA]">
                <label class="inline-flex items-center gap-2 text-sm text-[#1C1C1E] min-h-[44px]">
                    <input type="checkbox" name="submit_immediately" value="1" class="h-4 w-4 rounded border-[#D1D1D6]">
                    <span>Gửi ngay cho nhà cung cấp sau khi lưu</span>
                </label>

                <div class="flex flex-wrap gap-3">
                    <a href="{{ route('admin.procurement.index') }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">Hủy bỏ</a>
                    <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">Tạo đơn đặt mua</button>
                </div>
            </div>
        </form>
    </x-admin.content-card>
</div>
@endsection
