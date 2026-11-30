{{--
    Danh sách Quản trị Đơn hàng & Thanh toán COD
    - Entry point: GET /quan-tri/don-hang (`admin.orders.index`)
    - Hỗ trợ lọc theo mã đơn/người nhận/SĐT/email, trạng thái đơn hàng, trạng thái thanh toán và khoảng ngày đặt.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý đơn hàng — Book_Store')
@section('header_title', 'Quản lý đơn hàng')

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Quản lý đơn hàng"
        subtitle="Theo dõi vòng đời đơn hàng, xác nhận thu tiền mặt COD và đối soát doanh thu thực tế."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Quản lý đơn hàng</span>
            </nav>
        </x-slot:breadcrumb>
    </x-admin.page-header>

    {{-- ==================== 2. COMMERCIAL KPI SUMMARY CARDS ==================== --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng đơn hàng"
            :value="number_format($summary['total_orders'], 0, ',', '.')"
            :subtext="'Chờ xác nhận: '.number_format($summary['pending_orders'], 0, ',', '.').' · Đang giao: '.number_format($summary['shipping_orders'], 0, ',', '.')"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
                    <line x1="3" y1="6" x2="21" y2="6"/>
                    <path d="M16 10a4 4 0 0 1-8 0"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Chờ xác nhận"
            :value="number_format($summary['pending_orders'], 0, ',', '.')"
            :subtext="'Đã xác nhận: '.number_format($summary['confirmed_orders'], 0, ',', '.').' · Chuẩn bị: '.number_format($summary['processing_orders'], 0, ',', '.')"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <polyline points="12 6 12 12 16 14"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Doanh thu đã thu"
            :value="\App\Support\Formatters::formatVnd($summary['collected_revenue_vnd'])"
            :subtext="'Hoàn tất: '.number_format($summary['completed_orders'], 0, ',', '.').' đơn'"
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
            label="COD chờ thu hộ"
            :value="\App\Support\Formatters::formatVnd($summary['unpaid_cod_value_vnd'])"
            :subtext="'Tổng giá trị đơn: '.\App\Support\Formatters::formatVnd($summary['gross_order_value_vnd'])"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="2" y="5" width="20" height="14" rx="2"/>
                    <line x1="2" y1="10" x2="22" y2="10"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== 3. CONTENT CARD + FILTER TOOLBAR + TABLE ==================== --}}
    @php
        $hasActiveFilters = $filters['search'] !== ''
            || $filters['status'] !== ''
            || $filters['payment_status'] !== ''
            || $filters['date_from'] !== ''
            || $filters['date_to'] !== '';
    @endphp

    <x-admin.content-card title="Danh sách đơn hàng" heading-id="orders-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $orders->firstItem() ?? 0 }} – {{ $orders->lastItem() ?? 0 }} / {{ number_format($orders->total(), 0, ',', '.') }} đơn hàng
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.orders.index')">
            <x-admin.search-field
                id="orders-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm đơn hàng"
                placeholder="Mã đơn, tên người nhận, SĐT hoặc email..."
            />

            <x-admin.filter-select id="orders-status-filter" name="status" label="Trạng thái đơn hàng">
                <option value="">Tất cả trạng thái đơn</option>
                @foreach ($statusOptions as $statusOption)
                    <option
                        value="{{ $statusOption->value }}"
                        @selected($filters['status'] === $statusOption->value)
                    >
                        {{ $statusOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="orders-payment-status-filter" name="payment_status" label="Trạng thái thanh toán">
                <option value="">Tất cả thanh toán</option>
                @foreach ($paymentStatusOptions as $paymentOption)
                    <option
                        value="{{ $paymentOption->value }}"
                        @selected($filters['payment_status'] === $paymentOption->value)
                    >
                        {{ $paymentOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <div class="flex flex-wrap items-center gap-2 min-w-0">
                <label for="orders-date-from" class="sr-only">Từ ngày</label>
                <input
                    id="orders-date-from"
                    type="date"
                    name="date_from"
                    value="{{ $filters['date_from'] }}"
                    aria-label="Đặt từ ngày"
                    class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
                <label for="orders-date-to" class="sr-only">Đến ngày</label>
                <input
                    id="orders-date-to"
                    type="date"
                    name="date_to"
                    value="{{ $filters['date_to'] }}"
                    aria-label="Đặt đến ngày"
                    class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                >
            </div>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($hasActiveFilters)
                <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($orders->isEmpty())
            <x-admin.empty-state
                title="Chưa có đơn hàng nào"
                description="{{ $hasActiveFilters ? 'Không tìm thấy đơn hàng nào phù hợp với bộ lọc hiện tại.' : 'Các đơn hàng mới từ cửa hàng trực tuyến sẽ hiển thị tại đây.' }}"
            >
                <x-slot:icon>
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/>
                        <line x1="3" y1="6" x2="21" y2="6"/>
                        <path d="M16 10a4 4 0 0 1-8 0"/>
                    </svg>
                </x-slot:icon>
                @if ($hasActiveFilters)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                        Xem tất cả đơn hàng
                    </x-admin.button>
                @endif
            </x-admin.empty-state>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>MÃ ĐƠN &amp; NGÀY ĐẶT</th>
                        <th>KHÁCH HÀNG &amp; NGƯỜI NHẬN</th>
                        <th>HÌNH THỨC NHẬN</th>
                        <th>TỔNG TIỀN (VNĐ)</th>
                        <th>TRẠNG THÁI ĐƠN</th>
                        <th>THANH TOÁN</th>
                        <th class="bs-ad-th-action">THAO TÁC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($orders as $order)
                        <tr>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <a href="{{ route('admin.orders.show', $order) }}" class="bs-ad-user-name hover:underline">
                                        {{ $order->order_code }}
                                    </a>
                                    <span class="bs-ad-muted-meta">
                                        {{ \App\Support\Formatters::formatDateTime($order->placed_at ?? $order->created_at) }}
                                        · {{ $order->items_count }} sản phẩm
                                    </span>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <span class="bs-ad-user-name">{{ $order->recipient_name }}</span>
                                    <span class="bs-ad-muted-meta">
                                        {{ $order->recipient_phone }}
                                        @if ($order->user?->email)
                                            · {{ $order->user->email }}
                                        @endif
                                    </span>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <span class="text-sm text-[#1C1C1E]">{{ $order->fulfillment_method->label() }}</span>
                                    @if ($order->pickup_branch_name_snapshot)
                                        <span class="bs-ad-muted-meta">{{ $order->pickup_branch_name_snapshot }}</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-branch-cell">
                                    <span class="bs-ad-user-name">{{ $order->formattedGrandTotal() }}</span>
                                    <span class="bs-ad-muted-meta">{{ $order->payment_method->label() }}</span>
                                </div>
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$order->status->badgeVariant()" :dot="$order->status === \App\Enums\OrderStatus::Completed">
                                    {{ $order->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td>
                                <span class="bs-ad-status-badge {{ $order->payment_status->badgeClass() }}">
                                    {{ $order->payment_status->label() }}
                                </span>
                            </td>
                            <td class="bs-ad-td-action">
                                <div class="bs-ad-inline-actions">
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.show', $order)">
                                        Chi tiết
                                    </x-admin.button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            <x-admin.pagination :paginator="$orders" />
        @endif
    </x-admin.content-card>
</div>
@endsection
