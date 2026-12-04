{{--
    Danh sách Hóa đơn thương mại nội bộ (Admin Invoices Index)
    - Entry point: GET /quan-tri/hoa-don (`admin.invoices.index`)
    - Chứng từ thương mại nội bộ Book_Store — không phải hóa đơn thuế điện tử.
    - KPI tính trực tiếp từ DB trong phạm vi chi nhánh được phép và bộ lọc đang chọn, loại trừ hóa đơn đã hủy khỏi giá trị hợp lệ.
--}}
@extends('layouts.admin')

@section('title', 'Hóa đơn thương mại nội bộ — Book_Store')
@section('header_title', 'Hóa đơn thương mại nội bộ')

@section('content')
@php
    $hasActiveFilters = ($filters['search'] ?? '') !== ''
        || ($filters['status'] ?? '') !== ''
        || ($filters['payment_status'] ?? '') !== ''
        || ($filters['branch_id'] ?? '') !== ''
        || ($filters['date_from'] ?? '') !== ''
        || ($filters['date_to'] ?? '') !== '';
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Hóa đơn thương mại nội bộ"
        subtitle="Theo dõi, đối soát thanh toán và in ấn chuẩn A4 các hóa đơn thương mại nội bộ phát hành từ đơn hàng."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Hóa đơn</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.index')">
                Danh sách đơn hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="bs-fd-notice" role="note">
        <strong>Lưu ý chứng từ:</strong>
        Toàn bộ chứng từ tại đây là <strong>Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử</strong>.
        Trạng thái <em>Đã phát hành</em> của hóa đơn luôn tách biệt độc lập với trạng thái thanh toán của đơn hàng.
    </div>

    {{-- ==================== 2. REAL DB-BACKED KPI STRIP ==================== --}}
    <div class="bs-fd-kpi-grid" aria-label="Thống kê tổng hợp hóa đơn">
        <x-admin.kpi-card
            label="Hóa đơn đã phát hành"
            :value="number_format($kpiSummary['issued_count'], 0, ',', '.')"
            subtext="Đang còn hiệu lực"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/>
                    <path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/>
                    <path d="M12 17.5v-11"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Giá trị hóa đơn hợp lệ"
            :value="\App\Support\Formatters::formatVnd($kpiSummary['valid_total_vnd'])"
            subtext="Không tính hóa đơn đã hủy"
            variant="green"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="2" y="5" width="20" height="14" rx="2"/>
                    <line x1="2" y1="10" x2="22" y2="10"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Đã thanh toán"
            :value="\App\Support\Formatters::formatVnd($kpiSummary['paid_total_vnd'])"
            :subtext="number_format($kpiSummary['paid_count'], 0, ',', '.').' hóa đơn hợp lệ đã thu tiền'"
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
            label="Chưa thanh toán / Chờ thu COD"
            :value="\App\Support\Formatters::formatVnd($kpiSummary['unpaid_total_vnd'])"
            :subtext="number_format($kpiSummary['unpaid_count'], 0, ',', '.').' hóa đơn hợp lệ chưa thu'"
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
            label="Hóa đơn đã hủy"
            :value="number_format($kpiSummary['cancelled_count'], 0, ',', '.')"
            subtext="Lưu lịch sử đối soát, không xóa"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/>
                    <line x1="15" y1="9" x2="9" y2="15"/>
                    <line x1="9" y1="9" x2="15" y2="15"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== 3. FILTER BAR ==================== --}}
    <x-admin.content-card title="Bộ lọc hóa đơn" heading-id="invoices-filter-heading">
        <div class="bs-ad-card-body">
            <form method="GET" action="{{ route('admin.invoices.index') }}" class="bs-fd-filter-grid" role="search">
                <div class="bs-fd-field bs-fd-filter-search">
                    <label for="invoice-search" class="bs-fd-label">
                        Tìm kiếm (Số hóa đơn, mã đơn hàng, tên / SĐT khách hàng)
                    </label>
                    <input
                        id="invoice-search"
                        type="search"
                        name="search"
                        value="{{ $filters['search'] ?? '' }}"
                        placeholder="Ví dụ: INV-2026..., ORD-2026..., Nguyễn Văn A..."
                        class="bs-fd-input"
                    >
                </div>

                <div class="bs-fd-field">
                    <label for="invoice-status" class="bs-fd-label">Trạng thái hóa đơn</label>
                    <select id="invoice-status" name="status" class="bs-fd-select">
                        <option value="">Tất cả trạng thái</option>
                        @foreach ($statusOptions as $opt)
                            <option value="{{ $opt->value }}" @selected(($filters['status'] ?? '') === $opt->value)>
                                {{ $opt->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="bs-fd-field">
                    <label for="invoice-payment-status" class="bs-fd-label">Trạng thái thanh toán</label>
                    <select id="invoice-payment-status" name="payment_status" class="bs-fd-select">
                        <option value="">Tất cả thanh toán</option>
                        @foreach ($paymentStatusOptions as $payOpt)
                            <option value="{{ $payOpt->value }}" @selected(($filters['payment_status'] ?? '') === $payOpt->value)>
                                {{ $payOpt->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                @if ($authorizedBranches->count() > 1)
                    <div class="bs-fd-field">
                        <label for="invoice-branch" class="bs-fd-label">Chi nhánh / Kho phụ trách</label>
                        <select id="invoice-branch" name="branch_id" class="bs-fd-select">
                            <option value="">Tất cả chi nhánh được phép</option>
                            @foreach ($authorizedBranches as $branch)
                                <option value="{{ $branch->id }}" @selected(($filters['branch_id'] ?? '') === (string) $branch->id)>
                                    {{ $branch->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="bs-fd-field">
                    <label for="invoice-date-from" class="bs-fd-label">Phát hành từ ngày</label>
                    <input
                        id="invoice-date-from"
                        type="date"
                        name="date_from"
                        value="{{ $filters['date_from'] ?? '' }}"
                        class="bs-fd-input"
                    >
                </div>

                <div class="bs-fd-field">
                    <label for="invoice-date-to" class="bs-fd-label">Đến ngày</label>
                    <input
                        id="invoice-date-to"
                        type="date"
                        name="date_to"
                        value="{{ $filters['date_to'] ?? '' }}"
                        class="bs-fd-input"
                    >
                </div>

                <div class="bs-fd-filter-actions">
                    <x-admin.button type="submit" variant="primary" size="sm">Lọc hóa đơn</x-admin.button>
                    @if ($hasActiveFilters)
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.index')">Đặt lại</x-admin.button>
                    @endif
                </div>
            </form>
        </div>
    </x-admin.content-card>

    {{-- ==================== 4. INVOICES TABLE ==================== --}}
    <x-admin.content-card title="Danh sách hóa đơn" heading-id="invoices-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta bs-fd-tabular">
                Hiển thị {{ $invoices->firstItem() ?? 0 }} – {{ $invoices->lastItem() ?? 0 }} / {{ number_format($invoices->total(), 0, ',', '.') }} hóa đơn
            </span>
        </x-slot:headerActions>

        @if ($invoices->isEmpty())
            <div class="bs-ad-card-body">
                <x-admin.empty-state
                    title="Chưa có hóa đơn thương mại nội bộ nào"
                    description="{{ $hasActiveFilters ? 'Không tìm thấy hóa đơn nào khớp với bộ lọc hiện tại.' : 'Hóa đơn thương mại nội bộ sẽ hiển thị tại đây sau khi được phát hành từ đơn hàng.' }}"
                >
                    @if ($hasActiveFilters)
                        <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.index')">
                            Xem tất cả hóa đơn
                        </x-admin.button>
                    @endif
                </x-admin.empty-state>
            </div>
        @else
            <x-admin.data-table class="bs-wh-table-viewport">
                <x-slot:head>
                    <tr>
                        <th>SỐ HÓA ĐƠN</th>
                        <th>MÃ ĐƠN HÀNG</th>
                        <th>CHI NHÁNH / KHO</th>
                        <th>KHÁCH HÀNG</th>
                        <th>PHÁT HÀNH</th>
                        <th>TRẠNG THÁI HÓA ĐƠN</th>
                        <th>THANH TOÁN</th>
                        <th class="text-right">TỔNG TIỀN (VNĐ)</th>
                        <th class="bs-ad-th-action">HÀNH ĐỘNG</th>
                    </tr>
                </x-slot:head>

                @foreach ($invoices as $invoice)
                    @php
                        $invoiceBranch = $invoice->order?->fulfillmentBranch ?? $invoice->order?->pickupBranch;
                    @endphp
                    <tr>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <a href="{{ route('admin.invoices.show', $invoice) }}" class="bs-ad-user-name hover:underline">
                                    {{ $invoice->invoice_number }}
                                </a>
                                <span class="bs-ad-muted-meta">Hóa đơn nội bộ</span>
                            </div>
                        </td>
                        <td>
                            @if ($invoice->order)
                                <a href="{{ route('admin.orders.show', $invoice->order) }}" class="font-medium text-[#1E4D3B] hover:underline">
                                    {{ $invoice->order->order_code }}
                                </a>
                            @else
                                <span class="bs-ad-muted-meta">—</span>
                            @endif
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="text-sm text-[#1D1D1F] break-words">{{ $invoiceBranch?->name ?? 'Chưa gắn chi nhánh' }}</span>
                                @if ($invoiceBranch?->code)
                                    <span class="bs-ad-muted-meta">{{ $invoiceBranch->code }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell min-w-0">
                                <span class="bs-ad-user-name break-words">{{ $invoice->customer_name_snapshot }}</span>
                                <span class="bs-ad-muted-meta">{{ $invoice->customer_phone_snapshot }}</span>
                            </div>
                        </td>
                        <td>
                            <div class="bs-ad-branch-cell bs-fd-tabular">
                                <span class="text-xs text-[#1D1D1F]">{{ \App\Support\Formatters::formatDateTime($invoice->issued_at) }}</span>
                                <span class="bs-ad-muted-meta">{{ $invoice->issuedBy?->name ?? 'Hệ thống' }}</span>
                            </div>
                        </td>
                        <td>
                            <x-admin.status-badge :variant="$invoice->status->badgeVariant()">
                                {{ $invoice->status->label() }}
                            </x-admin.status-badge>
                        </td>
                        <td>
                            @if ($invoice->order)
                                <x-admin.status-badge :variant="$invoice->order->payment_status->badgeVariant()">
                                    {{ $invoice->order->payment_status->label() }}
                                </x-admin.status-badge>
                            @else
                                <span class="bs-ad-muted-meta">—</span>
                            @endif
                        </td>
                        <td class="text-right font-semibold text-[#1D1D1F] bs-fd-tabular whitespace-nowrap">
                            {{ $invoice->formattedGrandTotal() }}
                        </td>
                        <td class="bs-ad-td-action">
                            <div class="bs-ad-inline-actions">
                                <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.show', $invoice)">
                                    Chi tiết
                                </x-admin.button>
                                <x-admin.button variant="primary" size="sm" :href="route('admin.invoices.show', ['invoice' => $invoice, 'print' => 1])">
                                    In A4
                                </x-admin.button>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>

            @if ($invoices->hasPages())
                <div class="bs-ad-card-body">
                    {{ $invoices->links() }}
                </div>
            @endif
        @endif
    </x-admin.content-card>
</div>
@endsection
