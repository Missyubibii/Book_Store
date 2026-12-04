{{--
    Danh sách Vận đơn giao hàng vật lý (Admin Shipments Index)
    - Entry point: GET /quan-tri/van-don (`admin.shipments.index`)
    - KPI loại trừ lẫn nhau theo trạng thái vận đơn hiện tại trong phạm vi chi nhánh được phép.
    - Hỗ trợ tab trạng thái, tìm kiếm, lọc khoảng ngày, lọc chi nhánh và thao tác bàn giao / xác nhận giao.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý vận đơn — Book_Store')
@section('header_title', 'Quản lý vận đơn')

@section('content')
@php
    $hasActiveFilters = ($filters['search'] ?? '') !== ''
        || ($filters['status'] ?? '') !== ''
        || ($filters['branch_id'] ?? '') !== ''
        || ($filters['date_from'] ?? '') !== ''
        || ($filters['date_to'] ?? '') !== '';

    $tabBaseParams = array_filter([
        'search' => $filters['search'] ?? '',
        'branch_id' => $filters['branch_id'] ?? '',
        'date_from' => $filters['date_from'] ?? '',
        'date_to' => $filters['date_to'] ?? '',
    ], static fn (string $v): bool => $v !== '');
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Quản lý vận đơn giao hàng"
        subtitle="Theo dõi bàn giao vận chuyển, xác nhận giao hàng và kiểm soát tiếp nhận hoàn kho theo phạm vi chi nhánh."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Vận đơn</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                Danh sách đơn hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. MUTUALLY EXCLUSIVE KPI CARDS ==================== --}}
    <div class="bs-fd-kpi-grid" aria-label="Thống kê trạng thái vận đơn hiện tại">
        <x-admin.kpi-card
            label="Chờ chuẩn bị / xuất giao"
            :value="number_format($kpiSummary['preparing_count'], 0, ',', '.')"
            :subtext="'Tổng trong phạm vi: '.number_format($kpiSummary['total_count'], 0, ',', '.').' vận đơn'"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                    <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                    <line x1="12" y1="22.08" x2="12" y2="12"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Đang vận chuyển"
            :value="number_format($kpiSummary['in_transit_count'], 0, ',', '.')"
            :subtext="'Đã bàn giao: '.number_format($kpiSummary['dispatched_count'], 0, ',', '.').' · Đang giao: '.number_format($kpiSummary['moving_count'], 0, ',', '.')"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="1" y="3" width="15" height="13"/>
                    <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/>
                    <circle cx="5.5" cy="18.5" r="2.5"/>
                    <circle cx="18.5" cy="18.5" r="2.5"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Đã giao thành công"
            :value="number_format($kpiSummary['delivered_count'], 0, ',', '.')"
            subtext="Thanh toán COD đối soát riêng"
            variant="green"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Giao thất bại cần xử lý"
            :value="number_format($kpiSummary['failed_count'], 0, ',', '.')"
            subtext="Chưa hoàn tồn cho đến khi nhận hoàn"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="12" y1="8" x2="12" y2="12"/>
                    <line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Hoàn trả về kho"
            :value="number_format($kpiSummary['return_count'], 0, ',', '.')"
            :subtext="'Đang hoàn: '.number_format($kpiSummary['return_in_transit_count'], 0, ',', '.').' · Đã hoàn kho: '.number_format($kpiSummary['returned_count'], 0, ',', '.')"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <polyline points="9 14 4 9 9 4"/>
                    <path d="M20 20v-7a4 4 0 0 0-4-4H4"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== 3. STATUS TABS & FILTER BAR ==================== --}}
    <x-admin.content-card title="Bộ lọc vận đơn" heading-id="shipments-filter-heading">
        <div class="bs-ad-card-body bs-fd-stack">
            <nav class="bs-fd-status-tabs" aria-label="Lọc nhanh theo trạng thái vận đơn">
                <a
                    href="{{ route('admin.shipments.index', $tabBaseParams) }}"
                    class="bs-fd-status-tab {{ ($filters['status'] ?? '') === '' ? 'is-active' : '' }}"
                    @if (($filters['status'] ?? '') === '') aria-current="page" @endif
                >
                    <span>Tất cả</span>
                    <span class="bs-fd-status-tab-count">{{ number_format($kpiSummary['total_count'], 0, ',', '.') }}</span>
                </a>
                @foreach ($statusOptions as $opt)
                    <a
                        href="{{ route('admin.shipments.index', array_merge($tabBaseParams, ['status' => $opt->value])) }}"
                        class="bs-fd-status-tab {{ ($filters['status'] ?? '') === $opt->value ? 'is-active' : '' }}"
                        @if (($filters['status'] ?? '') === $opt->value) aria-current="page" @endif
                    >
                        <span>{{ $opt->label() }}</span>
                        <span class="bs-fd-status-tab-count">{{ number_format($statusCounts[$opt->value] ?? 0, 0, ',', '.') }}</span>
                    </a>
                @endforeach
            </nav>

            <form method="GET" action="{{ route('admin.shipments.index') }}" class="bs-fd-filter-grid" role="search">
                @if (($filters['status'] ?? '') !== '')
                    <input type="hidden" name="status" value="{{ $filters['status'] }}">
                @endif

                <div class="bs-fd-field bs-fd-filter-search">
                    <label for="shipment-search" class="bs-fd-label">
                        Tìm kiếm (Mã vận đơn, mã đơn hàng, mã theo dõi, người nhận / SĐT)
                    </label>
                    <input
                        id="shipment-search"
                        type="search"
                        name="search"
                        value="{{ $filters['search'] ?? '' }}"
                        placeholder="Ví dụ: SHP-2026..., ORD-2026..., GHN..., 0909..."
                        class="bs-fd-input"
                    >
                </div>

                @if ($authorizedBranches->count() > 1)
                    <div class="bs-fd-field">
                        <label for="shipment-branch" class="bs-fd-label">Kho / Chi nhánh xuất</label>
                        <select id="shipment-branch" name="branch_id" class="bs-fd-select">
                            <option value="">Tất cả kho được phép</option>
                            @foreach ($authorizedBranches as $branch)
                                <option value="{{ $branch->id }}" @selected(($filters['branch_id'] ?? '') === (string) $branch->id)>
                                    {{ $branch->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="bs-fd-field">
                    <label for="shipment-date-from" class="bs-fd-label">Tạo từ ngày</label>
                    <input
                        id="shipment-date-from"
                        type="date"
                        name="date_from"
                        value="{{ $filters['date_from'] ?? '' }}"
                        class="bs-fd-input"
                    >
                </div>

                <div class="bs-fd-field">
                    <label for="shipment-date-to" class="bs-fd-label">Đến ngày</label>
                    <input
                        id="shipment-date-to"
                        type="date"
                        name="date_to"
                        value="{{ $filters['date_to'] ?? '' }}"
                        class="bs-fd-input"
                    >
                </div>

                <div class="bs-fd-filter-actions">
                    <x-admin.button type="submit" variant="primary" size="sm">Lọc vận đơn</x-admin.button>
                    @if ($hasActiveFilters)
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.shipments.index')">Đặt lại</x-admin.button>
                    @endif
                </div>
            </form>
        </div>
    </x-admin.content-card>

    {{-- ==================== 4. SHIPMENTS TABLE ==================== --}}
    <x-admin.content-card title="Danh sách vận đơn" heading-id="shipments-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta bs-fd-tabular">
                Hiển thị {{ $shipments->firstItem() ?? 0 }} – {{ $shipments->lastItem() ?? 0 }} / {{ number_format($shipments->total(), 0, ',', '.') }} vận đơn
            </span>
        </x-slot:headerActions>

        @if ($shipments->isEmpty())
            <div class="bs-ad-card-body">
                <x-admin.empty-state
                    title="Chưa có vận đơn nào"
                    description="{{ $hasActiveFilters ? 'Không tìm thấy vận đơn nào khớp với điều kiện lọc hiện tại.' : 'Các vận đơn giao hàng vật lý được khởi tạo từ đơn hàng sẽ hiển thị tại đây.' }}"
                >
                    @if ($hasActiveFilters)
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.shipments.index')">
                            Xem tất cả vận đơn
                        </x-admin.button>
                    @endif
                </x-admin.empty-state>
            </div>
        @else
            <x-admin.data-table class="bs-wh-table-viewport">
                <x-slot:head>
                    <tr>
                        <th>MÃ VẬN ĐƠN</th>
                        <th>MÃ ĐƠN HÀNG</th>
                        <th>KHO / CHI NHÁNH XUẤT</th>
                        <th>NGƯỜI NHẬN &amp; SĐT</th>
                        <th>TRẠNG THÁI VẬN ĐƠN</th>
                        <th>COD / THANH TOÁN</th>
                        <th>THỜI GIAN</th>
                        <th class="bs-ad-th-action">HÀNH ĐỘNG</th>
                    </tr>
                </x-slot:head>

                @foreach ($shipments as $shipment)
                    <tr>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <a href="{{ route('admin.shipments.show', $shipment) }}" class="bs-ad-user-name hover:underline">
                                    {{ $shipment->shipment_code }}
                                </a>
                                <span class="bs-ad-muted-meta break-words">
                                    {{ $shipment->carrier_name ?? 'Chưa cập nhật ĐVVC' }}
                                    @if ($shipment->tracking_number)
                                        · {{ $shipment->tracking_number }}
                                    @endif
                                </span>
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                @if ($shipment->order)
                                    <a href="{{ route('admin.orders.show', $shipment->order) }}" class="font-medium text-[#1E4D3B] hover:underline">
                                        {{ $shipment->order->order_code }}
                                    </a>
                                    <span class="bs-ad-muted-meta">{{ $shipment->order->status->label() }}</span>
                                @else
                                    <span class="bs-ad-muted-meta">—</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="text-sm text-[#1D1D1F] break-words">{{ $shipment->branch?->name ?? 'Chưa gắn kho xuất' }}</span>
                                @if ($shipment->branch?->code)
                                    <span class="bs-ad-muted-meta">{{ $shipment->branch->code }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="bs-ad-user-name break-words">{{ $shipment->recipient_name_snapshot }}</span>
                                <span class="bs-ad-muted-meta">{{ $shipment->recipient_phone_snapshot }}</span>
                            </div>
                        </td>
                        <td>
                            <x-admin.status-badge :variant="$shipment->status->badgeVariant()">
                                {{ $shipment->status->label() }}
                            </x-admin.status-badge>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="font-semibold text-[#1D1D1F] bs-fd-tabular whitespace-nowrap">
                                    {{ $shipment->formattedCodAmount() }}
                                </span>
                                @if ($shipment->order)
                                    <x-admin.status-badge :variant="$shipment->order->payment_status->badgeVariant()">
                                        {{ $shipment->order->payment_status->label() }}
                                    </x-admin.status-badge>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell bs-fd-tabular">
                                <span class="text-xs text-[#1D1D1F]">Tạo: {{ \App\Support\Formatters::formatDateTime($shipment->created_at) }}</span>
                                <span class="bs-ad-muted-meta">Cập nhật: {{ \App\Support\Formatters::formatDateTime($shipment->updated_at) }}</span>
                            </div>
                        </td>
                        <td class="bs-ad-td-action">
                            <div class="bs-ad-inline-actions">
                                <x-admin.button variant="secondary" size="sm" :href="route('admin.shipments.show', $shipment)">
                                    Chi tiết
                                </x-admin.button>

                                @if ($shipment->status === \App\Enums\ShipmentStatus::Preparing)
                                    <form
                                        method="POST"
                                        action="{{ route('admin.shipments.dispatch', $shipment) }}"
                                        data-confirm-state
                                        data-confirm-title="Xác nhận xuất giao vận đơn"
                                        data-confirm-message="Xác nhận bàn giao vận đơn {{ $shipment->shipment_code }} cho đơn vị vận chuyển? Trạng thái vận đơn sẽ chuyển sang Đã bàn giao vận chuyển."
                                        data-confirm-action="Xác nhận xuất giao"
                                        data-confirm-variant="primary"
                                    >
                                        @csrf
                                        <x-admin.button type="submit" variant="primary" size="sm">Xuất giao</x-admin.button>
                                    </form>
                                @elseif (in_array($shipment->status, [\App\Enums\ShipmentStatus::Dispatched, \App\Enums\ShipmentStatus::InTransit], true))
                                    <form
                                        method="POST"
                                        action="{{ route('admin.shipments.deliver', $shipment) }}"
                                        data-confirm-state
                                        data-confirm-title="Xác nhận đã giao vận đơn"
                                        data-confirm-message="Xác nhận vận đơn {{ $shipment->shipment_code }} đã giao thành công đến người nhận? Lưu ý: thao tác này không tự động đánh dấu đơn hàng đã thanh toán COD."
                                        data-confirm-action="Xác nhận đã giao"
                                        data-confirm-variant="primary"
                                    >
                                        @csrf
                                        <x-admin.button type="submit" variant="primary" size="sm">Đã giao</x-admin.button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>

            @if ($shipments->hasPages())
                <div class="bs-ad-card-body">
                    {{ $shipments->links() }}
                </div>
            @endif
        @endif
    </x-admin.content-card>
</div>
@endsection
