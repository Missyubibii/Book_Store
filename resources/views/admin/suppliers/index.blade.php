{{--
    Quản lý Nhà cung cấp — Book_Store Liquid White
    Entry point: GET /quan-tri/nha-cung-cap (`admin.suppliers.index`)
--}}
@extends('layouts.admin')

@section('title', 'Quản lý nhà cung cấp — Book_Store')
@section('header_title', 'Nhà cung cấp')

@section('content')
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
            <a href="#create-supplier-card" class="bs-ad-btn bs-ad-btn-primary">
                Thêm nhà cung cấp
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        <div class="xl:col-span-8 min-w-0">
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

                    <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">Lọc</button>
                    @if ($filters['search'] !== '' || $filters['status'] !== '')
                        <a href="{{ route('admin.suppliers.index') }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">Đặt lại</a>
                    @endif
                </x-admin.filter-toolbar>

                @if ($suppliers->isEmpty())
                    <x-admin.empty-state
                        title="Chưa có nhà cung cấp nào"
                        description="Tạo hồ sơ nhà cung cấp ở biểu mẫu bên cạnh để bắt đầu quản lý báo giá và lập đơn đặt mua hàng."
                    />
                @else
                    <div class="overflow-x-auto">
                        <table class="bs-ad-table w-full text-left">
                            <thead>
                                <tr>
                                    <th>Mã / Tên nhà cung cấp</th>
                                    <th>Liên hệ</th>
                                    <th>Trạng thái</th>
                                    <th>Báo giá / PO</th>
                                    <th class="text-right">Thao tác</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($suppliers as $supplier)
                                    <tr>
                                        <td class="min-w-[180px]">
                                            <div class="font-semibold text-[#1C1C1E] break-words">{{ $supplier->name }}</div>
                                            <div class="text-sm text-[#6E6E73]">{{ $supplier->code }}</div>
                                        </td>
                                        <td class="min-w-[160px] text-sm text-[#3A3A3C]">
                                            <div>{{ $supplier->contact_name ?? '—' }}</div>
                                            <div class="text-[#6E6E73] break-all">{{ $supplier->contact_email ?? $supplier->contact_phone ?? '—' }}</div>
                                        </td>
                                        <td>
                                            <x-admin.status-badge :variant="$supplier->status->badgeVariant()">
                                                {{ $supplier->status->label() }}
                                            </x-admin.status-badge>
                                        </td>
                                        <td class="text-sm text-[#3A3A3C]">
                                            <div>{{ $supplier->offers_count }} báo giá</div>
                                            <div class="text-[#6E6E73]">{{ $supplier->purchase_orders_count }} đơn mua · {{ $supplier->supplier_users_count }} tài khoản</div>
                                        </td>
                                        <td class="text-right">
                                            <a href="{{ route('admin.suppliers.show', $supplier) }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">
                                                Chi tiết
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="mt-4">
                        {{ $suppliers->links() }}
                    </div>
                @endif
            </x-admin.content-card>
        </div>

        <div class="xl:col-span-4 min-w-0" id="create-supplier-card">
            <x-admin.content-card title="Thêm nhà cung cấp mới" heading-id="create-supplier-heading">
                <form method="POST" action="{{ route('admin.suppliers.store') }}" class="space-y-4">
                    @csrf

                    <div>
                        <label for="supplier-code" class="block text-sm font-medium text-[#1C1C1E] mb-1">Mã nhà cung cấp (tùy chọn)</label>
                        <input
                            id="supplier-code"
                            name="code"
                            type="text"
                            value="{{ old('code') }}"
                            placeholder="Tự sinh nếu để trống (VD: SUP-NXBTRE)"
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                        @error('code') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="supplier-name" class="block text-sm font-medium text-[#1C1C1E] mb-1">Tên nhà cung cấp <span class="text-red-600">*</span></label>
                        <input
                            id="supplier-name"
                            name="name"
                            type="text"
                            required
                            value="{{ old('name') }}"
                            placeholder="VD: Công ty Phát hành Sách Minh Long"
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                        @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="supplier-contact-name" class="block text-sm font-medium text-[#1C1C1E] mb-1">Người liên hệ</label>
                            <input
                                id="supplier-contact-name"
                                name="contact_name"
                                type="text"
                                value="{{ old('contact_name') }}"
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                            >
                        </div>
                        <div>
                            <label for="supplier-contact-phone" class="block text-sm font-medium text-[#1C1C1E] mb-1">Số điện thoại</label>
                            <input
                                id="supplier-contact-phone"
                                name="contact_phone"
                                type="text"
                                value="{{ old('contact_phone') }}"
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                            >
                        </div>
                    </div>

                    <div>
                        <label for="supplier-contact-email" class="block text-sm font-medium text-[#1C1C1E] mb-1">Email liên hệ</label>
                        <input
                            id="supplier-contact-email"
                            name="contact_email"
                            type="email"
                            value="{{ old('contact_email') }}"
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                        @error('contact_email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label for="supplier-tax-code" class="block text-sm font-medium text-[#1C1C1E] mb-1">Mã số thuế</label>
                        <input
                            id="supplier-tax-code"
                            name="tax_code"
                            type="text"
                            value="{{ old('tax_code') }}"
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                    </div>

                    <div>
                        <label for="supplier-address" class="block text-sm font-medium text-[#1C1C1E] mb-1">Địa chỉ</label>
                        <input
                            id="supplier-address"
                            name="address"
                            type="text"
                            value="{{ old('address') }}"
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                    </div>

                    <button type="submit" class="bs-ad-btn bs-ad-btn-primary w-full min-h-[44px]">
                        Lưu nhà cung cấp
                    </button>
                </form>
            </x-admin.content-card>
        </div>
    </div>
</div>
@endsection
