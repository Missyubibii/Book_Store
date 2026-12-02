{{--
    Quản lý Nhà cung cấp — Book_Store Liquid White
    - Entry point: GET /quan-tri/nha-cung-cap (`admin.suppliers.index`) hoặc GET /quan-tri/nha-cung-cap/tao-moi (`admin.suppliers.create`)
    - Luồng xử lý:
      Nhấn "Thêm nhà cung cấp" (`[data-ui-modal-open="create-supplier-modal"]`) -> `initUiModals` mở `<x-admin.modal id="create-supplier-modal">`
      -> POST `admin.suppliers.store` -> `SupplierController::store` (`SupplierRequest` -> `SupplierService::createSupplier`)
      -> Tự mở lại modal kèm `old()` và lỗi inline khi validation thất bại.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý nhà cung cấp — Book_Store')
@section('header_title', 'Nhà cung cấp')

@section('content')
@php
    $hasActiveFilters = $filters['search'] !== '' || $filters['status'] !== '';
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Quản lý nhà cung cấp"
        subtitle="Quản lý đối tác cung ứng sách in, liên kết tài khoản đại diện và theo dõi báo giá nhập hàng độc lập với giá bán lẻ."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Nhà cung cấp</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-admin.button type="button" variant="primary" size="sm" data-ui-modal-open="create-supplier-modal">
                Thêm nhà cung cấp
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.content-card title="Danh sách nhà cung cấp" heading-id="suppliers-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                {{ number_format($suppliers->total(), 0, ',', '.') }} nhà cung cấp
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.suppliers.index')">
            <x-admin.search-field
                id="suppliers-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm nhà cung cấp"
                placeholder="Mã, tên nhà cung cấp, người liên hệ, email..."
            />

            <x-admin.filter-select id="suppliers-status" name="status" label="Trạng thái">
                <option value="">Tất cả trạng thái</option>
                @foreach ($statusOptions as $option)
                    <option value="{{ $option->value }}" @selected($filters['status'] === $option->value)>
                        {{ $option->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-slot:actions>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.suppliers.index')">
                        Đặt lại
                    </x-admin.button>
                @endif
                <x-admin.button type="submit" variant="primary" size="sm">
                    Lọc
                </x-admin.button>
            </x-slot:actions>
        </x-admin.filter-toolbar>

        @if ($suppliers->isEmpty())
            <x-admin.empty-state
                title="Chưa có nhà cung cấp nào"
                :description="$hasActiveFilters
                    ? 'Không tìm thấy nhà cung cấp nào phù hợp với điều kiện lọc hiện tại.'
                    : 'Nhấn nút Thêm nhà cung cấp để tạo hồ sơ đối tác mới, bắt đầu quản lý báo giá và lập đơn đặt mua hàng.'"
            >
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.suppliers.index')">
                        Đặt lại bộ lọc
                    </x-admin.button>
                @else
                    <x-admin.button type="button" variant="primary" size="sm" data-ui-modal-open="create-supplier-modal">
                        Thêm nhà cung cấp
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <div class="bs-ad-table-wrap">
                <table class="bs-ad-table">
                    <thead>
                        <tr>
                            <th>MÃ / TÊN NHÀ CUNG CẤP</th>
                            <th>LIÊN HỆ</th>
                            <th>TRẠNG THÁI</th>
                            <th>BÁO GIÁ / ĐƠN MUA</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($suppliers as $supplier)
                            <tr>
                                <td class="min-w-[180px]">
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name break-words">{{ $supplier->name }}</span>
                                        <span class="bs-ad-branch-code-tag">{{ $supplier->code }}</span>
                                    </div>
                                </td>
                                <td class="min-w-[160px] text-sm text-[#3A3A3C]">
                                    <div class="font-medium text-[#1D1D1F] break-words">{{ $supplier->contact_name ?? '—' }}</div>
                                    <div class="bs-ad-muted-meta break-all">{{ $supplier->contact_email ?? $supplier->contact_phone ?? '—' }}</div>
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$supplier->status->badgeVariant()">
                                        {{ $supplier->status->label() }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="text-sm text-[#3A3A3C]">
                                    <div>{{ number_format((int) $supplier->offers_count, 0, ',', '.') }} báo giá</div>
                                    <div class="bs-ad-muted-meta">
                                        {{ number_format((int) $supplier->purchase_orders_count, 0, ',', '.') }} đơn mua · {{ number_format((int) $supplier->supplier_users_count, 0, ',', '.') }} tài khoản
                                    </div>
                                </td>
                                <td class="bs-ad-td-action">
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.suppliers.show', $supplier)">
                                        Chi tiết
                                    </x-admin.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$suppliers" />
        @endif
    </x-admin.content-card>

    {{-- Modal tạo mới Nhà cung cấp: tự động mở khi truy cập route /tao-moi hoặc khi validation lỗi --}}
    <x-admin.modal
        id="create-supplier-modal"
        title="Thêm nhà cung cấp mới"
        size="lg"
        :open="(bool) ($showCreateForm || $errors->any())"
    >
        <form
            method="POST"
            action="{{ route('admin.suppliers.store') }}"
            class="bs-ad-form-stack"
            data-admin-form
            novalidate
        >
            @csrf

            <div class="bs-ad-form-grid-2">
                <x-admin.form-field
                    label="Mã nhà cung cấp (tùy chọn)"
                    for="supplier-code"
                    :error="$errors->first('code')"
                    help="Để trống để hệ thống tự sinh mã tự động."
                >
                    <input
                        id="supplier-code"
                        name="code"
                        type="text"
                        maxlength="32"
                        value="{{ old('code') }}"
                        placeholder="VD: SUP-NXBTRE"
                        class="bs-ad-input @error('code') bs-ad-input-error @enderror"
                        @error('code') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Tên nhà cung cấp"
                    for="supplier-name"
                    :required="true"
                    :error="$errors->first('name')"
                >
                    <input
                        id="supplier-name"
                        name="name"
                        type="text"
                        required
                        maxlength="180"
                        value="{{ old('name') }}"
                        placeholder="VD: Công ty Phát hành Sách Minh Long"
                        class="bs-ad-input @error('name') bs-ad-input-error @enderror"
                        @error('name') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>
            </div>

            <div class="bs-ad-form-grid-2">
                <x-admin.form-field
                    label="Người liên hệ"
                    for="supplier-contact-name"
                    :error="$errors->first('contact_name')"
                >
                    <input
                        id="supplier-contact-name"
                        name="contact_name"
                        type="text"
                        maxlength="120"
                        value="{{ old('contact_name') }}"
                        placeholder="Họ tên người phụ trách"
                        class="bs-ad-input @error('contact_name') bs-ad-input-error @enderror"
                        @error('contact_name') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Số điện thoại"
                    for="supplier-contact-phone"
                    :error="$errors->first('contact_phone')"
                >
                    <input
                        id="supplier-contact-phone"
                        name="contact_phone"
                        type="text"
                        maxlength="30"
                        value="{{ old('contact_phone') }}"
                        placeholder="VD: 0901234567"
                        class="bs-ad-input @error('contact_phone') bs-ad-input-error @enderror"
                        @error('contact_phone') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>
            </div>

            <div class="bs-ad-form-grid-2">
                <x-admin.form-field
                    label="Email liên hệ"
                    for="supplier-contact-email"
                    :error="$errors->first('contact_email')"
                >
                    <input
                        id="supplier-contact-email"
                        name="contact_email"
                        type="email"
                        maxlength="255"
                        value="{{ old('contact_email') }}"
                        placeholder="contact@nhacungcap.vn"
                        class="bs-ad-input @error('contact_email') bs-ad-input-error @enderror"
                        @error('contact_email') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Mã số thuế"
                    for="supplier-tax-code"
                    :error="$errors->first('tax_code')"
                >
                    <input
                        id="supplier-tax-code"
                        name="tax_code"
                        type="text"
                        maxlength="40"
                        value="{{ old('tax_code') }}"
                        placeholder="Mã số thuế doanh nghiệp"
                        class="bs-ad-input @error('tax_code') bs-ad-input-error @enderror"
                        @error('tax_code') aria-invalid="true" @enderror
                    >
                </x-admin.form-field>
            </div>

            <x-admin.form-field
                label="Địa chỉ"
                for="supplier-address"
                :error="$errors->first('address')"
            >
                <input
                    id="supplier-address"
                    name="address"
                    type="text"
                    maxlength="500"
                    value="{{ old('address') }}"
                    placeholder="Địa chỉ trụ sở hoặc kho xuất của nhà cung cấp"
                    class="bs-ad-input @error('address') bs-ad-input-error @enderror"
                    @error('address') aria-invalid="true" @enderror
                >
            </x-admin.form-field>

            <x-admin.form-field
                label="Ghi chú hợp tác"
                for="supplier-notes"
                :error="$errors->first('notes')"
            >
                <textarea
                    id="supplier-notes"
                    name="notes"
                    rows="3"
                    maxlength="2000"
                    placeholder="Điều khoản giao nhận, chiết khấu hoặc ghi chú nội bộ..."
                    class="bs-ad-textarea @error('notes') bs-ad-input-error @enderror"
                    @error('notes') aria-invalid="true" @enderror
                >{{ old('notes') }}</textarea>
            </x-admin.form-field>

            <div class="bs-ad-form-actions justify-end">
                <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-close>
                    Hủy bỏ
                </x-admin.button>
                <x-admin.button type="submit" variant="primary" size="sm" data-loading-text="Đang lưu...">
                    Lưu nhà cung cấp
                </x-admin.button>
            </div>
        </form>
    </x-admin.modal>
</div>
@endsection
