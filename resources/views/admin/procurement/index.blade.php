{{--
    Danh sách Đơn đặt mua hàng (PO) — Book_Store Liquid White
    - Entry point: GET /quan-tri/thu-mua (`admin.procurement.index`) -> `PurchaseOrderController::index`
    - Luồng hiển thị:
      4 thẻ KPI thực tế (`kpiSummary`) + Bảng toàn chiều rộng + Thanh lọc + Phân trang `<x-admin.pagination>`
      Nút "Tạo đơn nhập hàng" điều hướng tới `admin.procurement.create`.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý thu mua & Nhập kho — Book_Store')
@section('header_title', 'Thu mua & Nhập kho')

@section('content')
@php
    $hasActiveFilters = $filters['search'] !== '' || $filters['status'] !== '' || $filters['supplier_id'] !== '';
@endphp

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
            <x-admin.button variant="primary" size="sm" :href="route('admin.procurement.create')">
                Tạo đơn nhập hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- 4 thẻ KPI tổng hợp từ dữ liệu thực tế PurchaseOrder --}}
    <div class="bs-ad-kpi-grid" aria-label="Thống kê đơn đặt mua hàng">
        <x-admin.kpi-card
            label="Tổng đơn đặt mua"
            :value="number_format($kpiSummary['total_count'], 0, ',', '.')"
            subtext="Toàn bộ đơn PO đã khởi tạo"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                    <polyline points="14 2 14 8 20 8"/>
                    <line x1="16" y1="13" x2="8" y2="13"/>
                    <line x1="16" y1="17" x2="8" y2="17"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Chờ NCC xác nhận"
            :value="number_format($kpiSummary['pending_supplier_count'], 0, ',', '.')"
            subtext="Đơn đã gửi sang nhà cung cấp"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <circle cx="12" cy="12" r="10"/>
                    <polyline points="12 6 12 12 16 14"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Sẵn sàng / Đang nhập kho"
            :value="number_format($kpiSummary['receiving_ready_count'], 0, ',', '.')"
            subtext="NCC đã xác nhận hoặc nhận một phần"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Tổng giá trị đặt mua"
            :value="\App\Support\Formatters::formatVnd($kpiSummary['total_amount_vnd'])"
            subtext="Không bao gồm các đơn đã hủy"
            variant="green"
        >
            <x-slot:icon>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <line x1="12" y1="1" x2="12" y2="23"/>
                    <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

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

            <x-slot:actions>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.index')">
                        Đặt lại
                    </x-admin.button>
                @endif
                <x-admin.button type="submit" variant="primary" size="sm">
                    Lọc
                </x-admin.button>
            </x-slot:actions>
        </x-admin.filter-toolbar>

        @if ($purchaseOrders->isEmpty())
            <x-admin.empty-state
                title="Chưa có đơn đặt mua nào"
                :description="$hasActiveFilters
                    ? 'Không tìm thấy đơn đặt mua hàng nào khớp với tiêu chí lọc hiện tại.'
                    : 'Hãy nhấn nút Tạo đơn nhập hàng để lập đơn đặt mua sách in đầu tiên về Kho trung tâm và ghi nhận giá vốn FIFO.'"
            >
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.index')">
                        Đặt lại bộ lọc
                    </x-admin.button>
                @else
                    <x-admin.button variant="primary" size="sm" :href="route('admin.procurement.create')">
                        Tạo đơn nhập hàng
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <div class="bs-ad-table-wrap">
                <table class="bs-ad-table">
                    <thead>
                        <tr>
                            <th>MÃ PO</th>
                            <th>NHÀ CUNG CẤP</th>
                            <th>KHO TIẾP NHẬN</th>
                            <th>TỔNG GIÁ TRỊ</th>
                            <th>TRẠNG THÁI</th>
                            <th>NGÀY TẠO</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($purchaseOrders as $po)
                            <tr>
                                <td class="whitespace-nowrap">
                                    <div class="font-semibold text-[#1C1C1E]">{{ $po->po_code }}</div>
                                    <div class="bs-ad-muted-meta">
                                        {{ $po->items_count }} dòng · {{ $po->goods_receipts_count }} phiếu nhập
                                    </div>
                                </td>
                                <td class="min-w-[160px]">
                                    <div class="font-medium text-[#1C1C1E] break-words">{{ $po->supplier?->name ?? '—' }}</div>
                                    <div class="bs-ad-muted-meta">{{ $po->supplier?->code }}</div>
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
                                <td class="bs-ad-td-action">
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.show', $po)">
                                        Chi tiết
                                    </x-admin.button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$purchaseOrders" />
        @endif
    </x-admin.content-card>
</div>
@endsection
