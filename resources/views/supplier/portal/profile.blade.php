{{--
    Cổng Nhà cung cấp — Hồ sơ nhà cung cấp (`supplier.portal.profile`)
    Entry point: GET /nha-cung-cap/ho-so -> SupplierPortalController::profile
    Hiển thị thông tin đối tác nhà cung cấp ở chế độ chỉ đọc và danh sách tài khoản đại diện được ủy quyền.
--}}
@extends('layouts.supplier')

@section('title', 'Hồ sơ nhà cung cấp — '.$supplier->name.' — Cổng Nhà cung cấp')

@section('content')
<div class="bs-sp-stack">
    <section class="bs-sp-page-head">
        <div class="min-w-0">
            <div class="bs-sp-title-row">
                <h1 class="bs-sp-page-title">Hồ sơ nhà cung cấp</h1>
                <x-admin.status-badge :variant="$supplier->status->badgeVariant()" :dot="true">
                    {{ $supplier->status->label() }}
                </x-admin.status-badge>
            </div>
            <p class="bs-sp-page-subtitle">
                Thông tin đối tác được quản lý tập trung bởi Book_Store. Nếu cần cập nhật thông tin pháp lý hoặc nhân sự đại diện, vui lòng liên hệ bộ phận Thu mua.
            </p>
        </div>
    </section>

    {{-- Thông tin hồ sơ đối tác (chỉ đọc) --}}
    <section class="bs-sp-card">
        <div class="bs-sp-card-header">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Thông tin doanh nghiệp &amp; liên hệ</h2>
                <p class="bs-sp-card-desc">Dữ liệu định danh đối tác cung ứng đang hoạt động trên hệ thống.</p>
            </div>
        </div>

        <dl class="bs-sp-dl-grid">
            <div>
                <dt>Tên nhà cung cấp</dt>
                <dd class="font-semibold text-[#1D1D1F]">{{ $supplier->name }}</dd>
            </div>
            <div>
                <dt>Mã nhà cung cấp</dt>
                <dd class="font-mono font-semibold">{{ $supplier->code }}</dd>
            </div>
            <div>
                <dt>Trạng thái hợp tác</dt>
                <dd>
                    <x-admin.status-badge :variant="$supplier->status->badgeVariant()" :dot="true">
                        {{ $supplier->status->label() }}
                    </x-admin.status-badge>
                </dd>
            </div>
            <div>
                <dt>Mã số thuế</dt>
                <dd class="font-mono">{{ $supplier->tax_code ?: 'Chưa cập nhật' }}</dd>
            </div>
            <div>
                <dt>Người liên hệ chính</dt>
                <dd>{{ $supplier->contact_name ?: 'Chưa cập nhật' }}</dd>
            </div>
            <div>
                <dt>Email liên hệ</dt>
                <dd>{{ $supplier->contact_email ?: 'Chưa cập nhật' }}</dd>
            </div>
            <div>
                <dt>Số điện thoại</dt>
                <dd>{{ $supplier->contact_phone ?: 'Chưa cập nhật' }}</dd>
            </div>
            <div>
                <dt>Địa chỉ trụ sở / kho xuất</dt>
                <dd>{{ $supplier->address ?: 'Chưa cập nhật' }}</dd>
            </div>
        </dl>
    </section>

    {{-- Danh sách tài khoản đại diện được ủy quyền --}}
    <section class="bs-sp-card">
        <div class="bs-sp-card-header">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Tài khoản đại diện được ủy quyền ({{ $supplier->supplierUsers->count() }})</h2>
                <p class="bs-sp-card-desc">Các tài khoản có quyền đăng nhập Cổng nhà cung cấp cho {{ $supplier->name }}.</p>
            </div>
        </div>

        @if ($supplier->supplierUsers->isEmpty())
            <div class="bs-sp-empty bs-sp-empty-compact">
                <p class="bs-sp-empty-desc">Chưa có tài khoản đại diện nào được liệt kê.</p>
            </div>
        @else
            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Họ và tên</th>
                            <th>Email tài khoản</th>
                            <th>Vai trò đại diện</th>
                            <th>Trạng thái ủy quyền</th>
                            <th>Ngày gán</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($supplier->supplierUsers as $link)
                            <tr>
                                <td class="font-medium text-[#1D1D1F]">
                                    {{ $link->user?->name ?? 'Tài khoản #'.$link->user_id }}
                                    @if ((int) $link->user_id === (int) auth()->id())
                                        <span class="bs-sp-self-tag">Bạn</span>
                                    @endif
                                </td>
                                <td class="bs-sp-cell-sub">{{ $link->user?->email ?? '—' }}</td>
                                <td>{{ \App\Services\Suppliers\SupplierService::formatSupplierRoleLabel($link->role_label) }}</td>
                                <td>
                                    <x-admin.status-badge :variant="$link->is_active ? 'success' : 'neutral'" :dot="true">
                                        {{ $link->is_active ? 'Đang hoạt động' : 'Tạm ngưng' }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="whitespace-nowrap bs-sp-cell-sub">
                                    {{ ($link->assigned_at ?? $link->created_at)?->format('d/m/Y') ?? '—' }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
