{{--
    Chi tiết Nhà cung cấp — Báo giá nhập hàng, Tài khoản đại diện & Đơn đặt mua
    Entry point: GET /quan-tri/nha-cung-cap/{supplier} (`admin.suppliers.show`)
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
            @if ($supplier->status === \App\Enums\SupplierStatus::Active)
                <a href="{{ route('admin.procurement.create', ['supplier_id' => $supplier->id]) }}" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                    Lập đơn đặt mua (PO)
                </a>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        {{-- Cột trái: Thông tin & Tài khoản liên kết --}}
        <div class="xl:col-span-5 space-y-6 min-w-0">
            <x-admin.content-card title="Thông tin hồ sơ" heading-id="supplier-profile-heading">
                <form method="POST" action="{{ route('admin.suppliers.update', $supplier) }}" class="space-y-4">
                    @csrf
                    @method('PATCH')

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="edit-code" class="block text-sm font-medium text-[#1C1C1E] mb-1">Mã NCC</label>
                            <input id="edit-code" name="code" type="text" value="{{ old('code', $supplier->code) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                        </div>
                        <div>
                            <label for="edit-status" class="block text-sm font-medium text-[#1C1C1E] mb-1">Trạng thái</label>
                            <select id="edit-status" name="status" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                                @foreach ($statusOptions as $option)
                                    <option value="{{ $option->value }}" @selected(old('status', $supplier->status->value) === $option->value)>
                                        {{ $option->label() }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div>
                        <label for="edit-name" class="block text-sm font-medium text-[#1C1C1E] mb-1">Tên nhà cung cấp</label>
                        <input id="edit-name" name="name" type="text" required value="{{ old('name', $supplier->name) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label for="edit-contact-name" class="block text-sm font-medium text-[#1C1C1E] mb-1">Người liên hệ</label>
                            <input id="edit-contact-name" name="contact_name" type="text" value="{{ old('contact_name', $supplier->contact_name) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                        </div>
                        <div>
                            <label for="edit-contact-phone" class="block text-sm font-medium text-[#1C1C1E] mb-1">Số điện thoại</label>
                            <input id="edit-contact-phone" name="contact_phone" type="text" value="{{ old('contact_phone', $supplier->contact_phone) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                        </div>
                    </div>

                    <div>
                        <label for="edit-contact-email" class="block text-sm font-medium text-[#1C1C1E] mb-1">Email liên hệ</label>
                        <input id="edit-contact-email" name="contact_email" type="email" value="{{ old('contact_email', $supplier->contact_email) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>

                    <div>
                        <label for="edit-address" class="block text-sm font-medium text-[#1C1C1E] mb-1">Địa chỉ</label>
                        <input id="edit-address" name="address" type="text" value="{{ old('address', $supplier->address) }}" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>

                    <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                        Cập nhật hồ sơ
                    </button>
                </form>
            </x-admin.content-card>

            <x-admin.content-card title="Tài khoản đại diện Cổng Nhà cung cấp" heading-id="supplier-users-heading">
                <form method="POST" action="{{ route('admin.suppliers.users.link', $supplier) }}" class="space-y-3 mb-4">
                    @csrf
                    <div>
                        <label for="link-user-id" class="block text-sm font-medium text-[#1C1C1E] mb-1">Chọn tài khoản người dùng</label>
                        <select id="link-user-id" name="user_id" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                            <option value="">-- Chọn tài khoản --</option>
                            @foreach ($availableUsers as $userOption)
                                <option value="{{ $userOption->id }}">{{ $userOption->name }} ({{ $userOption->email }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="link-role-label" class="block text-sm font-medium text-[#1C1C1E] mb-1">Vai trò đại diện</label>
                        <input id="link-role-label" name="role_label" type="text" value="representative" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                    <button type="submit" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">
                        Liên kết tài khoản
                    </button>
                </form>

                @if ($supplier->supplierUsers->isEmpty())
                    <p class="text-sm text-[#6E6E73]">Chưa có tài khoản đại diện nào được liên kết.</p>
                @else
                    <ul class="divide-y divide-[#E5E5EA]">
                        @foreach ($supplier->supplierUsers as $link)
                            <li class="py-2.5 flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="font-medium text-[#1C1C1E] break-words">{{ $link->user?->name ?? 'Người dùng #'.$link->user_id }}</div>
                                    <div class="text-sm text-[#6E6E73] break-all">{{ $link->user?->email }} · {{ $link->role_label }}</div>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <x-admin.status-badge :variant="$link->is_active ? 'success' : 'neutral'">
                                        {{ $link->is_active ? 'Đang hoạt động' : 'Tạm khóa' }}
                                    </x-admin.status-badge>
                                    @if (\Illuminate\Support\Facades\Route::has('admin.suppliers.users.unlink'))
                                        <form method="POST" action="{{ route('admin.suppliers.users.unlink', [$supplier, $link->user_id]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px] text-xs text-[#D70015]">
                                                Hủy liên kết
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-admin.content-card>
        </div>

        {{-- Cột phải: Báo giá & Đơn đặt mua gần đây --}}
        <div class="xl:col-span-7 space-y-6 min-w-0">
            <x-admin.content-card title="Báo giá & Số lượng khai báo của nhà cung cấp" heading-id="supplier-offers-heading">
                <form method="POST" action="{{ route('admin.suppliers.offers.upsert', $supplier) }}" class="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-5 p-4 rounded-2xl bg-[#F5F5F7]">
                    @csrf
                    <div class="sm:col-span-2">
                        <label for="offer-edition" class="block text-sm font-medium text-[#1C1C1E] mb-1">Phiên bản sách in</label>
                        <select id="offer-edition" name="book_edition_id" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                            <option value="">-- Chọn phiên bản sách in --</option>
                            @foreach ($printedEditions as $edition)
                                <option value="{{ $edition->id }}">
                                    {{ $edition->book?->title ?? 'Sách' }} — {{ $edition->edition_label }} (SKU: {{ $edition->sku ?? '—' }})
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="offer-cost" class="block text-sm font-medium text-[#1C1C1E] mb-1">Đơn giá nhập báo giá (VNĐ)</label>
                        <input id="offer-cost" name="quoted_unit_cost_vnd" type="number" min="0" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                    <div>
                        <label for="offer-qty" class="block text-sm font-medium text-[#1C1C1E] mb-1">SL khai báo tại NCC</label>
                        <input id="offer-qty" name="declared_available_qty" type="number" min="0" value="0" required class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                    <div>
                        <label for="offer-lead-time" class="block text-sm font-medium text-[#1C1C1E] mb-1">Thời gian giao (ngày)</label>
                        <input id="offer-lead-time" name="lead_time_days" type="number" min="0" class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base">
                    </div>
                    <div class="flex items-end">
                        <button type="submit" class="bs-ad-btn bs-ad-btn-primary w-full min-h-[44px]">Lưu báo giá</button>
                    </div>
                </form>

                @if ($supplier->offers->isEmpty())
                    <p class="text-sm text-[#6E6E73]">Nhà cung cấp chưa có báo giá nào.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="bs-ad-table w-full text-left">
                            <thead>
                                <tr>
                                    <th>Sách / Phiên bản</th>
                                    <th>Giá nhập báo giá</th>
                                    <th>SL khai báo NCC</th>
                                    <th>Giao dự kiến</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($supplier->offers as $offer)
                                    <tr>
                                        <td>
                                            <div class="font-medium text-[#1C1C1E] break-words">{{ $offer->bookEdition?->book?->title ?? '—' }}</div>
                                            <div class="text-sm text-[#6E6E73]">{{ $offer->bookEdition?->edition_label }}</div>
                                        </td>
                                        <td class="font-semibold text-[#1C1C1E]">{{ $offer->formattedQuotedCost() }}</td>
                                        <td>{{ number_format($offer->declared_available_qty, 0, ',', '.') }} cuốn</td>
                                        <td class="text-sm text-[#6E6E73]">{{ $offer->lead_time_days !== null ? $offer->lead_time_days.' ngày' : '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </x-admin.content-card>

            <x-admin.content-card title="Đơn đặt mua hàng gần đây" heading-id="supplier-pos-heading">
                @if ($supplier->purchaseOrders->isEmpty())
                    <p class="text-sm text-[#6E6E73]">Chưa có đơn đặt mua nào cho nhà cung cấp này.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="bs-ad-table w-full text-left">
                            <thead>
                                <tr>
                                    <th>Mã PO</th>
                                    <th>Kho nhận</th>
                                    <th>Tổng giá trị</th>
                                    <th>Trạng thái</th>
                                    <th class="text-right">Chi tiết</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($supplier->purchaseOrders as $po)
                                    <tr>
                                        <td class="font-semibold text-[#1C1C1E]">{{ $po->po_code }}</td>
                                        <td class="text-sm text-[#3A3A3C]">{{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}</td>
                                        <td class="font-medium">{{ $po->formattedTotal() }}</td>
                                        <td>
                                            <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                                {{ $po->status->label() }}
                                            </x-admin.status-badge>
                                        </td>
                                        <td class="text-right">
                                            <a href="{{ route('admin.procurement.show', $po) }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">Xem</a>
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
