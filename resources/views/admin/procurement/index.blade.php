{{--
    Danh sách Đơn đặt mua hàng (PO) — Book_Store Liquid White
    Entry point: GET /quan-tri/thu-mua (`admin.procurement.index`)
--}}
@extends('layouts.admin')

@section('title', 'Quản lý thu mua & Nhập kho — Book_Store')
@section('header_title', 'Thu mua & Nhập kho')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Đơn đặt mua hàng (PO)"
        subtitle="Quản lý vòng đời đặt mua sách in từ nhà cung cấp về Kho trung tâm và tạo lô tồn kho FIFO theo giá vốn thực tế."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Thu mua & Nhập kho</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <a href="{{ route('admin.procurement.create') }}" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                Lập đơn đặt mua mới
            </a>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.content-card title="Danh sách đơn đặt mua hàng" heading-id="po-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                {{ number_format($purchaseOrders->total(), 0, ',', '.') }} đơn đặt mua
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.procurement.index')">
            <x-admin.search-field
                id="po-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm đơn đặt mua"
                placeholder="Mã PO, tên hoặc mã nhà cung cấp..."
            />

            <x-admin.filter-select id="po-supplier" name="supplier_id" label="Nhà cung cấp">
                <option value="">Tất cả nhà cung cấp</option>
                @foreach ($suppliers as $supplierOption)
                    <option value="{{ $supplierOption->id }}" @selected((string) $filters['supplier_id'] === (string) $supplierOption->id)>
                        {{ $supplierOption->name }} ({{ $supplierOption->code }})
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="po-status" name="status" label="Trạng thái">
                <option value="">Tất cả trạng thái</option>
                @foreach ($statusOptions as $option)
                    <option value="{{ $option->value }}" @selected($filters['status'] === $option->value)>
                        {{ $option->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">Lọc</button>
            @if ($filters['search'] !== '' || $filters['status'] !== '' || $filters['supplier_id'] !== '')
                <a href="{{ route('admin.procurement.index') }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">Đặt lại</a>
            @endif
        </x-admin.filter-toolbar>

        @if ($purchaseOrders->isEmpty())
            <x-admin.empty-state
                title="Chưa có đơn đặt mua nào"
                description="Hãy tạo đơn đặt mua hàng đầu tiên để nhập sách in về Kho trung tâm và ghi nhận giá vốn FIFO."
            />
        @else
            <div class="overflow-x-auto">
                <table class="bs-ad-table w-full text-left">
                    <thead>
                        <tr>
                            <th>Mã PO</th>
                            <th>Nhà cung cấp</th>
                            <th>Kho tiếp nhận</th>
                            <th>Tổng giá trị</th>
                            <th>Trạng thái</th>
                            <th>Ngày tạo</th>
                            <th class="text-right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($purchaseOrders as $po)
                            <tr>
                                <td class="font-semibold text-[#1C1C1E]">
                                    <div>{{ $po->po_code }}</div>
                                    <div class="text-xs font-normal text-[#6E6E73]">
                                        {{ $po->items_count }} dòng · {{ $po->goods_receipts_count }} phiếu nhập
                                    </div>
                                </td>
                                <td class="min-w-[160px]">
                                    <div class="font-medium text-[#1C1C1E] break-words">{{ $po->supplier?->name ?? '—' }}</div>
                                    <div class="text-xs text-[#6E6E73]">{{ $po->supplier?->code }}</div>
                                </td>
                                <td class="text-sm text-[#3A3A3C]">
                                    {{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}
                                </td>
                                <td class="font-semibold text-[#1C1C1E] whitespace-nowrap">
                                    {{ $po->formattedTotal() }}
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                        {{ $po->status->label() }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="text-sm text-[#6E6E73] whitespace-nowrap">
                                    {{ \App\Support\Formatters::formatDateTime($po->created_at) }}
                                </td>
                                <td class="text-right">
                                    <a href="{{ route('admin.procurement.show', $po) }}" class="bs-ad-btn bs-ad-btn-secondary min-h-[44px]">
                                        Chi tiết
                                    </a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="mt-4">
                {{ $purchaseOrders->links() }}
            </div>
        @endif
    </x-admin.content-card>
</div>
@endsection
