{{--
    Chi tiết & Bản in chuẩn A4 Hóa đơn thương mại nội bộ (Admin Invoice Show)
    - Entry point: GET /quan-tri/hoa-don/{invoice} (`admin.invoices.show`)
    - Hủy hóa đơn: POST /quan-tri/hoa-don/{invoice}/huy (`admin.invoices.cancel`)
    - Hiển thị hoàn toàn từ dữ liệu ảnh chụp lịch sử bất biến (`invoices.*` và `items_snapshot`).
--}}
@extends('layouts.admin')

@section('title', 'Hóa đơn '.$invoice->invoice_number.' — Book_Store')
@section('header_title', 'Chi tiết hóa đơn')

@section('content')
@php
    $items = is_array($invoice->items_snapshot) ? $invoice->items_snapshot : [];
    $isIssued = $invoice->status === \App\Enums\InvoiceStatus::Issued;
    $branch = $invoice->order?->fulfillmentBranch ?? $invoice->order?->pickupBranch;
    $latestPayment = $invoice->order?->latestPayment;
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. ACTION BAR (HIDDEN IN PRINT) ==================== --}}
    <div class="bs-no-print">
        <x-admin.page-header
            :title="'Hóa đơn '.$invoice->invoice_number"
            :subtitle="'Phát hành lúc '.\App\Support\Formatters::formatDateTime($invoice->issued_at)"
        >
            <x-slot:breadcrumb>
                <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                    <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                    <span aria-hidden="true">/</span>
                    <a href="{{ route('admin.invoices.index') }}">Hóa đơn</a>
                    <span aria-hidden="true">/</span>
                    <span aria-current="page">{{ $invoice->invoice_number }}</span>
                </nav>
            </x-slot:breadcrumb>

            <x-slot:actions>
                <x-admin.status-badge :variant="$invoice->status->badgeVariant()">
                    {{ $invoice->status->label() }}
                </x-admin.status-badge>
                <x-admin.button type="button" variant="primary" size="sm" data-invoice-print>
                    In hóa đơn (A4)
                </x-admin.button>
                @if ($invoice->order)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.show', $invoice->order)">
                        Xem đơn {{ $invoice->order->order_code }}
                    </x-admin.button>
                @endif
                <x-admin.button variant="secondary" size="sm" :href="route('admin.invoices.index')">
                    Quay lại danh sách
                </x-admin.button>
            </x-slot:actions>
        </x-admin.page-header>
    </div>

    {{-- ==================== 2. PRINTABLE A4 INTERNAL COMMERCIAL DOCUMENT ==================== --}}
    <article
        class="bs-fd-invoice-sheet"
        data-invoice-document
        data-auto-print="{{ ! empty($autoPrint) ? 'true' : 'false' }}"
        aria-label="Hóa đơn thương mại nội bộ {{ $invoice->invoice_number }}"
    >
        <header class="bs-fd-invoice-header">
            <div class="min-w-0">
                <p class="bs-fd-invoice-brand">Hệ thống Nhà sách Book_Store</p>
                <h1 class="bs-fd-invoice-title">HÓA ĐƠN THƯƠNG MẠI NỘI BỘ</h1>
                <p class="bs-fd-invoice-subtitle">
                    Chứng từ giao dịch nội bộ Book_Store — không phải hóa đơn thuế điện tử
                </p>
            </div>

            <div class="bs-fd-invoice-meta bs-fd-tabular">
                <div><span class="text-[#6E6E73]">Số hóa đơn:</span> <strong>{{ $invoice->invoice_number }}</strong></div>
                @if ($invoice->order)
                    <div><span class="text-[#6E6E73]">Mã đơn hàng:</span> <strong>{{ $invoice->order->order_code }}</strong></div>
                @endif
                <div><span class="text-[#6E6E73]">Ngày phát hành:</span> {{ \App\Support\Formatters::formatDateTime($invoice->issued_at) }}</div>
                <div><span class="text-[#6E6E73]">Trạng thái hóa đơn:</span> <strong>{{ $invoice->status->label() }}</strong></div>
            </div>
        </header>

        @if ($invoice->status === \App\Enums\InvoiceStatus::Cancelled)
            <div class="bs-fd-notice bs-fd-notice-danger" role="alert">
                <p class="font-semibold">HÓA ĐƠN NÀY ĐÃ BỊ HỦY — CHỈ DÙNG ĐỂ ĐỐI SOÁT LỊCH SỬ</p>
                <p class="text-xs mt-1">
                    Thời điểm hủy: {{ \App\Support\Formatters::formatDateTime($invoice->cancelled_at) }}
                    @if ($invoice->cancelledBy) · Thực hiện bởi: {{ $invoice->cancelledBy->name }} @endif
                </p>
                @if ($invoice->cancel_reason)
                    <p class="text-xs mt-1 break-words">Lý do hủy: {{ $invoice->cancel_reason }}</p>
                @endif
            </div>
        @endif

        <section class="bs-fd-invoice-parties" aria-label="Thông tin đơn vị phát hành và khách hàng">
            <div class="bs-fd-invoice-party-box">
                <h2 class="bs-fd-meta-tile-label">Đơn vị phát hành</h2>
                <p class="font-semibold text-[#1D1D1F]">Hệ thống Nhà sách Book_Store</p>
                @if ($branch)
                    <p class="text-xs text-[#48484A] mt-1 break-words">
                        Chi nhánh / Kho: <strong>{{ $branch->name }}</strong> ({{ $branch->code }})
                    </p>
                    @if ($branch->address)
                        <p class="text-xs text-[#6E6E73] mt-0.5 break-words">Địa chỉ: {{ $branch->address }}</p>
                    @endif
                    @if ($branch->phone)
                        <p class="text-xs text-[#6E6E73] mt-0.5">Điện thoại: {{ $branch->phone }}</p>
                    @endif
                @endif
                <p class="text-xs text-[#6E6E73] mt-1">
                    Người phát hành: {{ $invoice->issuedBy?->name ?? 'Hệ thống tự động' }}
                </p>
            </div>

            <div class="bs-fd-invoice-party-box">
                <h2 class="bs-fd-meta-tile-label">Thông tin khách hàng (ảnh chụp)</h2>
                <p class="font-semibold text-[#1D1D1F] break-words">{{ $invoice->customer_name_snapshot }}</p>
                <p class="text-xs text-[#48484A] mt-1">Số điện thoại: {{ $invoice->customer_phone_snapshot }}</p>
                @if ($invoice->customer_email_snapshot)
                    <p class="text-xs text-[#6E6E73] mt-0.5 break-words">Email: {{ $invoice->customer_email_snapshot }}</p>
                @endif
                @if ($invoice->billing_address_snapshot)
                    <p class="text-xs text-[#6E6E73] mt-0.5 break-words">Địa chỉ / Nhận hàng: {{ $invoice->billing_address_snapshot }}</p>
                @endif
            </div>
        </section>

        {{-- Bảng dòng sản phẩm từ ảnh chụp `items_snapshot` (bất biến theo lịch sử) --}}
        <section class="bs-fd-invoice-table-wrap" aria-label="Chi tiết sản phẩm trên hóa đơn">
            <table class="bs-fd-invoice-table">
                <thead>
                    <tr>
                        <th>STT</th>
                        <th>SẢN PHẨM &amp; PHIÊN BẢN</th>
                        <th class="is-num">ĐƠN GIÁ</th>
                        <th class="is-num">SL</th>
                        <th class="is-num">THÀNH TIỀN</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($items as $idx => $item)
                        <tr>
                            <td class="bs-fd-tabular text-[#6E6E73]">{{ $idx + 1 }}</td>
                            <td>
                                <div class="font-medium text-[#1D1D1F] break-words">{{ $item['book_title'] ?? 'Sách' }}</div>
                                <div class="text-xs text-[#6E6E73] break-words">
                                    {{ $item['edition_label'] ?? '' }}
                                    @if (! empty($item['sku'])) · SKU: {{ $item['sku'] }} @endif
                                    @if (! empty($item['isbn'])) · ISBN: {{ $item['isbn'] }} @endif
                                </div>
                            </td>
                            <td class="is-num">
                                {{ \App\Support\Formatters::formatVnd((int) ($item['unit_price_vnd'] ?? 0)) }}
                            </td>
                            <td class="is-num">
                                {{ (int) ($item['quantity'] ?? 0) }}
                            </td>
                            <td class="is-num font-semibold">
                                {{ \App\Support\Formatters::formatVnd((int) ($item['line_total_vnd'] ?? 0)) }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-[#6E6E73] py-4">
                                Không có dòng sản phẩm nào trong ảnh chụp hóa đơn.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        {{-- Thông tin thanh toán & Tổng cộng --}}
        <section class="bs-fd-invoice-summary-row" aria-label="Thông tin thanh toán và tổng cộng">
            <div class="bs-fd-invoice-party-box">
                <h2 class="bs-fd-meta-tile-label">Thông tin thanh toán đơn hàng</h2>
                @if ($invoice->order)
                    <p class="text-sm text-[#1D1D1F]">
                        Phương thức: <strong>{{ $invoice->order->payment_method->label() }}</strong>
                    </p>
                    <p class="text-sm text-[#1D1D1F] mt-1">
                        Trạng thái thanh toán: <strong>{{ $invoice->order->payment_status->label() }}</strong>
                    </p>
                    @if ($latestPayment && $latestPayment->confirmed_at)
                        <p class="text-xs text-[#6E6E73] mt-1">
                            Xác nhận thu: {{ $latestPayment->formattedPaidAmount() }} lúc {{ \App\Support\Formatters::formatDateTime($latestPayment->confirmed_at) }}
                            @if ($latestPayment->confirmedBy) ({{ $latestPayment->confirmedBy->name }}) @endif
                        </p>
                    @endif
                @else
                    <p class="text-xs text-[#6E6E73]">Không có thông tin đơn hàng liên kết.</p>
                @endif
                @if ($invoice->notes)
                    <p class="text-xs text-[#6E6E73] mt-2 break-words">Ghi chú: {{ $invoice->notes }}</p>
                @endif
            </div>

            <div class="bs-fd-invoice-totals">
                <div class="bs-fd-invoice-total-line">
                    <span>Tạm tính</span>
                    <span>{{ $invoice->formattedSubtotal() }}</span>
                </div>
                <div class="bs-fd-invoice-total-line">
                    <span>Phí vận chuyển</span>
                    <span>{{ (int) $invoice->shipping_fee_vnd > 0 ? $invoice->formattedShippingFee() : 'Miễn phí (0 ₫)' }}</span>
                </div>
                @if ((int) $invoice->discount_vnd > 0)
                    <div class="bs-fd-invoice-total-line text-[#157F3B]">
                        <span>Giảm giá</span>
                        <span>-{{ $invoice->formattedDiscount() }}</span>
                    </div>
                @endif
                <div class="bs-fd-invoice-total-grand">
                    <span>Tổng cộng ({{ $invoice->currency }})</span>
                    <span>{{ $invoice->formattedGrandTotal() }}</span>
                </div>
            </div>
        </section>

        <footer class="bs-fd-invoice-footer">
            <span>Chứng từ này là <strong>Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử</strong>.</span>
            <span>Book_Store · Cảm ơn quý khách đã tin chọn!</span>
        </footer>
    </article>

    {{-- ==================== 3. CANCEL INVOICE FORM (HIDDEN IN PRINT) ==================== --}}
    @if ($isIssued)
        <div class="bs-no-print">
            <x-admin.content-card title="Hủy hóa đơn thương mại nội bộ" heading-id="invoice-cancel-heading">
                <div class="bs-ad-card-body">
                    <form
                        method="POST"
                        action="{{ route('admin.invoices.cancel', $invoice) }}"
                        data-confirm-state
                        data-confirm-title="Hủy hóa đơn thương mại nội bộ"
                        data-confirm-message="Xác nhận hủy hóa đơn {{ $invoice->invoice_number }}? Bản ghi vẫn được lưu trong lịch sử với trạng thái Đã hủy và không thể khôi phục."
                        data-confirm-action="Xác nhận hủy hóa đơn"
                        data-confirm-variant="danger"
                        class="flex flex-col sm:flex-row gap-3 items-stretch sm:items-end"
                    >
                        @csrf
                        <div class="bs-fd-field flex-1">
                            <label for="invoice-cancel-reason" class="bs-fd-label">
                                Lý do hủy hóa đơn (bắt buộc)
                            </label>
                            <input
                                id="invoice-cancel-reason"
                                type="text"
                                name="reason"
                                required
                                maxlength="500"
                                value="{{ old('reason') }}"
                                placeholder="Ví dụ: Đơn hàng bị hủy hoặc cần điều chỉnh thông tin đối soát."
                                class="bs-fd-input"
                            >
                        </div>
                        <x-admin.button type="submit" variant="danger-soft" size="md">
                            Hủy hóa đơn
                        </x-admin.button>
                    </form>
                </div>
            </x-admin.content-card>
        </div>
    @endif
</div>
@endsection
