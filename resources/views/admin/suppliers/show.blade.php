{{--
    Chi tiết Nhà cung cấp — Báo giá nhập hàng, Tài khoản đại diện & Đơn đặt mua
    - Entry point: GET /quan-tri/nha-cung-cap/{supplier} (`admin.suppliers.show`)
    - Các luồng xử lý chính:
      1. PATCH `admin.suppliers.update` -> `SupplierController::update` (cập nhật hồ sơ nhà cung cấp)
      2. POST `admin.suppliers.users.link` / DELETE `admin.suppliers.users.unlink` (gắn/gỡ tài khoản cổng NCC)
      3. POST `admin.suppliers.offers.upsert` (cập nhật báo giá & SL khai báo, tách biệt hoàn toàn với tồn kho Book_Store)
--}}
@extends('layouts.admin')

@section('title', $supplier->name.' — Nhà cung cấp — Book_Store')
@section('header_title', 'Chi tiết nhà cung cấp')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="$supplier->name"
        :subtitle="'Mã nhà cung cấp: '.$supplier->code.' · Tồn kho khai báo của nhà cung cấp tách biệt hoàn toàn với tồn kho Book_Store.'"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.suppliers.index') }}">Nhà cung cấp</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $supplier->code }}</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-admin.status-badge :variant="$supplier->status->badgeVariant()">
                {{ $supplier->status->label() }}
            </x-admin.status-badge>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.suppliers.index')">
                Danh sách nhà cung cấp
            </x-admin.button>
            @if ($supplier->status === \App\Enums\SupplierStatus::Active)
                <x-admin.button variant="primary" size="sm" :href="route('admin.procurement.create', ['supplier_id' => $supplier->id])">
                    Tạo đơn nhập hàng
                </x-admin.button>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        {{-- Cột trái: Thông tin hồ sơ & Tài khoản đại diện --}}
        <div class="xl:col-span-5 space-y-6 min-w-0">
            <x-admin.content-card title="Thông tin hồ sơ" heading-id="supplier-profile-heading">
                <div class="bs-ad-card-body">
                    <form method="POST" action="{{ route('admin.suppliers.update', $supplier) }}" class="bs-ad-form-stack" data-admin-form>
                        @csrf
                        @method('PATCH')

                        <div class="bs-ad-form-grid-2">
                            <x-admin.form-field label="Mã NCC" for="edit-code" :error="$errors->first('code')">
                                <input
                                    id="edit-code"
                                    name="code"
                                    type="text"
                                    maxlength="32"
                                    value="{{ old('code', $supplier->code) }}"
                                    class="bs-ad-input @error('code') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.form-field label="Trạng thái" for="edit-status" :error="$errors->first('status')">
                                <select id="edit-status" name="status" class="bs-ad-select @error('status') bs-ad-input-error @enderror">
                                    @foreach ($statusOptions as $option)
                                        <option value="{{ $option->value }}" @selected(old('status', $supplier->status->value) === $option->value)>
                                            {{ $option->label() }}
                                        </option>
                                    @endforeach
                                </select>
                            </x-admin.form-field>
                        </div>

                        <x-admin.form-field label="Tên nhà cung cấp" for="edit-name" :required="true" :error="$errors->first('name')">
                            <input
                                id="edit-name"
                                name="name"
                                type="text"
                                required
                                maxlength="180"
                                value="{{ old('name', $supplier->name) }}"
                                class="bs-ad-input @error('name') bs-ad-input-error @enderror"
                            >
                        </x-admin.form-field>

                        <div class="bs-ad-form-grid-2">
                            <x-admin.form-field label="Người liên hệ" for="edit-contact-name" :error="$errors->first('contact_name')">
                                <input
                                    id="edit-contact-name"
                                    name="contact_name"
                                    type="text"
                                    maxlength="120"
                                    value="{{ old('contact_name', $supplier->contact_name) }}"
                                    class="bs-ad-input @error('contact_name') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.form-field label="Số điện thoại" for="edit-contact-phone" :error="$errors->first('contact_phone')">
                                <input
                                    id="edit-contact-phone"
                                    name="contact_phone"
                                    type="text"
                                    maxlength="30"
                                    value="{{ old('contact_phone', $supplier->contact_phone) }}"
                                    class="bs-ad-input @error('contact_phone') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>
                        </div>

                        <div class="bs-ad-form-grid-2">
                            <x-admin.form-field label="Email liên hệ" for="edit-contact-email" :error="$errors->first('contact_email')">
                                <input
                                    id="edit-contact-email"
                                    name="contact_email"
                                    type="email"
                                    maxlength="255"
                                    value="{{ old('contact_email', $supplier->contact_email) }}"
                                    class="bs-ad-input @error('contact_email') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.form-field label="Mã số thuế" for="edit-tax-code" :error="$errors->first('tax_code')">
                                <input
                                    id="edit-tax-code"
                                    name="tax_code"
                                    type="text"
                                    maxlength="40"
                                    value="{{ old('tax_code', $supplier->tax_code) }}"
                                    class="bs-ad-input @error('tax_code') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>
                        </div>

                        <x-admin.form-field label="Địa chỉ" for="edit-address" :error="$errors->first('address')">
                            <input
                                id="edit-address"
                                name="address"
                                type="text"
                                maxlength="500"
                                value="{{ old('address', $supplier->address) }}"
                                class="bs-ad-input @error('address') bs-ad-input-error @enderror"
                            >
                        </x-admin.form-field>

                        <x-admin.form-field label="Ghi chú hợp tác" for="edit-notes" :error="$errors->first('notes')">
                            <textarea
                                id="edit-notes"
                                name="notes"
                                rows="2"
                                maxlength="2000"
                                class="bs-ad-textarea @error('notes') bs-ad-input-error @enderror"
                            >{{ old('notes', $supplier->notes) }}</textarea>
                        </x-admin.form-field>

                        <div class="bs-ad-form-actions">
                            <x-admin.button type="submit" variant="primary" size="sm" data-loading-text="Đang cập nhật...">
                                Cập nhật hồ sơ
                            </x-admin.button>
                        </div>
                    </form>
                </div>
            </x-admin.content-card>

            <x-admin.content-card title="Tài khoản đại diện Cổng Nhà cung cấp" heading-id="supplier-users-heading">
                <div class="bs-ad-card-body space-y-5">
                    <form method="POST" action="{{ route('admin.suppliers.users.link', $supplier) }}" class="bs-ad-form-stack" data-admin-form>
                        @csrf
                        <x-admin.form-field label="Chọn tài khoản người dùng" for="link-user-id" :required="true" :error="$errors->first('user_id')">
                            <select id="link-user-id" name="user_id" required class="bs-ad-select @error('user_id') bs-ad-input-error @enderror">
                                <option value="">-- Chọn tài khoản --</option>
                                @foreach ($availableUsers as $userOption)
                                    <option value="{{ $userOption->id }}" @selected((string) old('user_id') === (string) $userOption->id)>
                                        {{ $userOption->name }} ({{ $userOption->email }})
                                    </option>
                                @endforeach
                            </select>
                        </x-admin.form-field>

                        <x-admin.form-field label="Vai trò đại diện" for="link-role-label" :error="$errors->first('role_label')">
                            <input
                                id="link-role-label"
                                name="role_label"
                                type="text"
                                maxlength="60"
                                value="{{ old('role_label', 'representative') }}"
                                class="bs-ad-input @error('role_label') bs-ad-input-error @enderror"
                            >
                        </x-admin.form-field>

                        <div>
                            <x-admin.button type="submit" variant="secondary" size="sm" data-loading-text="Đang liên kết...">
                                Liên kết tài khoản
                            </x-admin.button>
                        </div>
                    </form>

                    <div class="pt-4 border-t border-[#E5E5EA]">
                        @if ($supplier->supplierUsers->isEmpty())
                            <p class="text-sm text-[#6E6E73]">Chưa có tài khoản đại diện nào được liên kết.</p>
                        @else
                            <ul class="divide-y divide-[#E5E5EA]">
                                @foreach ($supplier->supplierUsers as $link)
                                    <li class="py-3 flex flex-wrap items-center justify-between gap-3">
                                        <div class="min-w-0">
                                            <div class="font-medium text-[#1C1C1E] break-words">{{ $link->user?->name ?? 'Người dùng #'.$link->user_id }}</div>
                                            <div class="text-sm text-[#6E6E73] break-all">{{ $link->user?->email }} · {{ $link->role_label }}</div>
                                        </div>
                                        <div class="flex items-center gap-2 shrink-0">
                                            <x-admin.status-badge :variant="$link->is_active ? 'success' : 'neutral'">
                                                {{ $link->is_active ? 'Đang hoạt động' : 'Tạm khóa' }}
                                            </x-admin.status-badge>
                                            @if (\Illuminate\Support\Facades\Route::has('admin.suppliers.users.unlink'))
                                                <form
                                                    method="POST"
                                                    action="{{ route('admin.suppliers.users.unlink', [$supplier, $link->user_id]) }}"
                                                    data-admin-form
                                                    data-confirm-state
                                                    data-confirm-title="Xác nhận hủy liên kết tài khoản đại diện"
                                                    data-confirm-message="Tài khoản {{ $link->user?->name ?? ('Người dùng #'.$link->user_id) }} sẽ mất quyền truy cập Cổng Nhà cung cấp đối với {{ $supplier->name }}. Bạn có chắc chắn muốn hủy liên kết?"
                                                    data-confirm-action="Hủy liên kết"
                                                    data-confirm-variant="danger"
                                                >
                                                    @csrf
                                                    @method('DELETE')
                                                    <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                        Hủy liên kết
                                                    </x-admin.button>
                                                </form>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            </x-admin.content-card>
        </div>

        {{-- Cột phải: Báo giá & Đơn đặt mua gần đây --}}
        <div class="xl:col-span-7 space-y-6 min-w-0">
            <x-admin.content-card title="Báo giá & Số lượng khai báo của nhà cung cấp" heading-id="supplier-offers-heading">
                <div class="bs-ad-card-body">
                    <form method="POST" action="{{ route('admin.suppliers.offers.upsert', $supplier) }}" class="bs-ad-form-stack rounded-2xl border border-[#E5E5EA] bg-[#F5F5F7] p-4" data-admin-form>
                        @csrf
                        <x-admin.form-field label="Phiên bản sách in" for="offer-edition" :required="true" :error="$errors->first('book_edition_id')">
                            <select id="offer-edition" name="book_edition_id" required class="bs-ad-select @error('book_edition_id') bs-ad-input-error @enderror">
                                <option value="">-- Chọn phiên bản sách in --</option>
                                @foreach ($printedEditions as $edition)
                                    <option value="{{ $edition->id }}" @selected((string) old('book_edition_id') === (string) $edition->id)>
                                        {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku ?? '—' }})
                                    </option>
                                @endforeach
                            </select>
                        </x-admin.form-field>

                        <div class="bs-ad-form-grid-3">
                            <x-admin.form-field label="Đơn giá nhập báo giá (VNĐ)" for="offer-cost" :required="true" :error="$errors->first('quoted_unit_cost_vnd')">
                                <input
                                    id="offer-cost"
                                    name="quoted_unit_cost_vnd"
                                    type="number"
                                    min="0"
                                    required
                                    value="{{ old('quoted_unit_cost_vnd') }}"
                                    class="bs-ad-input @error('quoted_unit_cost_vnd') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.form-field label="SL khai báo tại NCC" for="offer-qty" :required="true" :error="$errors->first('declared_available_qty')">
                                <input
                                    id="offer-qty"
                                    name="declared_available_qty"
                                    type="number"
                                    min="0"
                                    value="{{ old('declared_available_qty', 0) }}"
                                    required
                                    class="bs-ad-input @error('declared_available_qty') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.form-field label="Thời gian giao (ngày)" for="offer-lead-time" :error="$errors->first('lead_time_days')">
                                <input
                                    id="offer-lead-time"
                                    name="lead_time_days"
                                    type="number"
                                    min="0"
                                    value="{{ old('lead_time_days') }}"
                                    class="bs-ad-input @error('lead_time_days') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>
                        </div>

                        <div class="flex justify-end">
                            <x-admin.button type="submit" variant="primary" size="sm" data-loading-text="Đang lưu...">
                                Lưu báo giá
                            </x-admin.button>
                        </div>
                    </form>
                </div>

                @if ($supplier->offers->isEmpty())
                    <div class="bs-ad-card-body pt-0">
                        <p class="text-sm text-[#6E6E73]">Nhà cung cấp chưa có báo giá nào.</p>
                    </div>
                @else
                    <div class="bs-ad-table-wrap border-t border-[#E5E5EA]">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>SÁCH / PHIÊN BẢN</th>
                                    <th>GIÁ NHẬP BÁO GIÁ</th>
                                    <th>SL KHAI BÁO NCC</th>
                                    <th>GIAO DỰ KIẾN</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($supplier->offers as $offer)
                                    <tr>
                                        <td>
                                            <div class="font-medium text-[#1C1C1E] break-words">{{ $offer->bookEdition?->book?->title ?? '—' }}</div>
                                            <div class="bs-ad-muted-meta">{{ $offer->bookEdition?->edition_label }}</div>
                                        </td>
                                        <td class="font-semibold text-[#1C1C1E] whitespace-nowrap">{{ $offer->formattedQuotedCost() }}</td>
                                        <td class="whitespace-nowrap">{{ number_format($offer->declared_available_qty, 0, ',', '.') }} cuốn</td>
                                        <td class="text-sm text-[#6E6E73] whitespace-nowrap">{{ $offer->lead_time_days !== null ? $offer->lead_time_days.' ngày' : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-admin.content-card>

            <x-admin.content-card title="Đơn đặt mua hàng gần đây" heading-id="supplier-pos-heading">
                @if ($supplier->purchaseOrders->isEmpty())
                    <div class="bs-ad-card-body">
                        <p class="text-sm text-[#6E6E73]">Chưa có đơn đặt mua nào cho nhà cung cấp này.</p>
                    </div>
                @else
                    <div class="bs-ad-table-wrap">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>MÃ PO</th>
                                    <th>KHO NHẬN</th>
                                    <th>TỔNG GIÁ TRỊ</th>
                                    <th>TRẠNG THÁI</th>
                                    <th class="bs-ad-th-action">CHI TIẾT</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($supplier->purchaseOrders as $po)
                                    <tr>
                                        <td class="font-semibold text-[#1C1C1E] whitespace-nowrap">{{ $po->po_code }}</td>
                                        <td class="text-sm text-[#3A3A3C]">{{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}</td>
                                        <td class="font-medium whitespace-nowrap">{{ $po->formattedTotal() }}</td>
                                        <td>
                                            <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                                {{ $po->status->label() }}
                                            </x-admin.status-badge>
                                        </td>
                                        <td class="bs-ad-td-action">
                                            <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.show', $po)">
                                                Xem
                                            </x-admin.button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-admin.content-card>
        </div>
    </div>
</div>
@endsection
