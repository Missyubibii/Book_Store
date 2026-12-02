{{--
    Chi tiết & Bản in Hóa đơn thương mại nội bộ (Admin Invoice Show)
    - Entry point: GET /quan-tri/hoa-don/{invoice} (`admin.invoices.show`)
    - Hủy hóa đơn: POST /quan-tri/hoa-don/{invoice}/huy (`admin.invoices.cancel`)
--}}
@extends('layouts.admin')

@section('title', 'Hóa đơn '.$invoice->invoice_number.' — Book_Store')
@section('header_title', 'Chi tiết hóa đơn')

@section('content')
@php
    $items = is_array($invoice->items_snapshot) ? $invoice->items_snapshot : [];
    $isIssued = $invoice->status === \App\Enums\InvoiceStatus::Issued;
@endphp

<div class="bs-ad-dashboard-canvas">
    <div class="print:hidden">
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
                <x-admin.button type="button" variant="primary" size="sm" onclick="window.print()">
                    In hóa đơn
                </x-admin.button>
                @if ($invoice->order)
                    <x-admin.button variant="secondary" size="sm" :href="route('admin.orders.show', $invoice->order)">
                        Về đơn {{ $invoice->order->order_code }}
                    </x-admin.button>
                @endif
            </x-slot:actions>
        </x-admin.page-header>
    </div>

    {{-- Khung bản in hóa đơn thương mại nội bộ --}}
    <article class="rounded-2xl border border-[#E5E5EA] bg-white p-5 sm:p-8 flex flex-col gap-6 shadow-xs">
        <header class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 border-b border-[#E5E5EA] pb-5">
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wider text-[#007AFF]">Book_Store</p>
                <h1 class="text-xl sm:text-2xl font-bold text-[#1C1C1E] mt-1">
                    HÓA ĐƠN THƯƠNG MẠI NỘI BỘ
                </h1>
                <p class="text-xs text-[#636366] mt-1">
                    Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử
                </p>
            </div>
            <div class="sm:text-right text-sm text-[#1C1C1E] flex flex-col gap-1">
                <div><span class="text-[#8E8E93]">Số hóa đơn:</span> <strong>{{ $invoice->invoice_number }}</strong></div>
                @if ($invoice->order)
                    <div><span class="text-[#8E8E93]">Mã đơn hàng:</span> <strong>{{ $invoice->order->order_code }}</strong></div>
                @endif
                <div><span class="text-[#8E8E93]">Ngày phát hành:</span> {{ \App\Support\Formatters::formatDateTime($invoice->issued_at) }}</div>
                <div><span class="text-[#8E8E93]">Trạng thái:</span> <strong>{{ $invoice->status->label() }}</strong></div>
            </div>
        </header>

        <section class="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
            <div class="p-4 rounded-xl bg-[#FAFAFC] border border-[#E5E5EA] min-w-0">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[#8E8E93] mb-2">Đơn vị bán hàng</h2>
                <p class="font-semibold text-[#1C1C1E]">Hệ thống Nhà sách Book_Store</p>
                <p class="text-[#636366] text-xs mt-1">Bán lẻ sách in vật lý đa chi nhánh</p>
                @if ($invoice->issuedBy)
                    <p class="text-[#636366] text-xs mt-1">Nhân sự phát hành: {{ $invoice->issuedBy->name }}</p>
                @endif
            </div>
            <div class="p-4 rounded-xl bg-[#FAFAFC] border border-[#E5E5EA] min-w-0">
                <h2 class="text-xs font-semibold uppercase tracking-wider text-[#8E8E93] mb-2">Thông tin khách hàng</h2>
                <p class="font-semibold text-[#1C1C1E] break-words">{{ $invoice->customer_name_snapshot }}</p>
                <p class="text-[#636366] text-xs mt-1">SĐT: {{ $invoice->customer_phone_snapshot }}</p>
                @if ($invoice->customer_email_snapshot)
                    <p class="text-[#636366] text-xs mt-0.5 break-words">Email: {{ $invoice->customer_email_snapshot }}</p>
                @endif
                @if ($invoice->billing_address_snapshot)
                    <p class="text-[#636366] text-xs mt-0.5 break-words">Địa chỉ / Nhận hàng: {{ $invoice->billing_address_snapshot }}</p>
                @endif
            </div>
        </section>

        <section class="min-w-0 overflow-x-auto">
            <table class="w-full text-sm border-collapse">
                <thead>
                    <tr class="border-b border-[#E5E5EA] text-left text-xs uppercase text-[#8E8E93]">
                        <th class="py-2.5 pr-3">STT</th>
                        <th class="py-2.5 pr-3">Sản phẩm &amp; Phiên bản</th>
                        <th class="py-2.5 pr-3 text-right">Đơn giá</th>
                        <th class="py-2.5 pr-3 text-right">SL</th>
                        <th class="py-2.5 text-right">Thành tiền</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[#F2F2F7]">
                    @forelse ($items as $idx => $item)
                        <tr>
                            <td class="py-3 pr-3 text-[#8E8E93]">{{ $idx + 1 }}</td>
                            <td class="py-3 pr-3">
                                <div class="font-medium text-[#1C1C1E] break-words">{{ $item['book_title'] ?? 'Sách' }}</div>
                                <div class="text-xs text-[#636366] break-words">
                                    {{ $item['edition_label'] ?? '' }}
                                    @if (! empty($item['sku'])) · SKU: {{ $item['sku'] }} @endif
                                    @if (! empty($item['isbn'])) · ISBN: {{ $item['isbn'] }} @endif
                                </div>
                            </td>
                            <td class="py-3 pr-3 text-right whitespace-nowrap">
                                {{ \App\Support\Formatters::formatVnd((int) ($item['unit_price_vnd'] ?? 0)) }}
                            </td>
                            <td class="py-3 pr-3 text-right whitespace-nowrap">
                                {{ (int) ($item['quantity'] ?? 0) }}
                            </td>
                            <td class="py-3 text-right font-semibold text-[#1C1C1E] whitespace-nowrap">
                                {{ \App\Support\Formatters::formatVnd((int) ($item['line_total_vnd'] ?? 0)) }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-4 text-center text-[#8E8E93]">Không có dòng sản phẩm nào trong ảnh chụp hóa đơn.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </section>

        <section class="pt-4 border-t border-[#E5E5EA] flex flex-col items-end gap-1.5 text-sm">
            <div class="flex justify-between w-full sm:w-80 text-[#636366]">
                <span>Tạm tính</span>
                <span>{{ $invoice->formattedSubtotal() }}</span>
            </div>
            <div class="flex justify-between w-full sm:w-80 text-[#636366]">
                <span>Phí vận chuyển</span>
                <span>{{ (int) $invoice->shipping_fee_vnd > 0 ? $invoice->formattedShippingFee() : 'Miễn phí (0 ₫)' }}</span>
            </div>
            @if ((int) $invoice->discount_vnd > 0)
                <div class="flex justify-between w-full sm:w-80 text-[#15803D]">
                    <span>Giảm giá</span>
                    <span>-{{ $invoice->formattedDiscount() }}</span>
                </div>
            @endif
            <div class="flex justify-between w-full sm:w-80 pt-2 mt-1 border-t border-[#E5E5EA] text-base font-bold text-[#1C1C1E]">
                <span>Tổng cộng ({{ $invoice->currency }})</span>
                <span>{{ $invoice->formattedGrandTotal() }}</span>
            </div>
        </section>

        @if ($invoice->status === \App\Enums\InvoiceStatus::Cancelled)
            <div class="p-4 rounded-xl border border-[#DC2626]/30 bg-[#FEF2F2] text-sm text-[#991B1B]">
                <p class="font-semibold">Hóa đơn này đã bị hủy</p>
                <p class="text-xs mt-1">
                    Thời điểm hủy: {{ \App\Support\Formatters::formatDateTime($invoice->cancelled_at) }}
                    @if ($invoice->cancelledBy) · Thực hiện bởi: {{ $invoice->cancelledBy->name }} @endif
                </p>
                @if ($invoice->cancel_reason)
                    <p class="text-xs mt-1 break-words">Lý do: {{ $invoice->cancel_reason }}</p>
                @endif
            </div>
        @endif

        <footer class="pt-4 border-t border-[#E5E5EA] text-xs text-[#8E8E93] flex flex-col sm:flex-row justify-between gap-2">
            <span>Chứng từ này là <strong>Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử</strong>.</span>
            <span>Book_Store · Cảm ơn quý khách đã mua sách!</span>
        </footer>
    </article>

    @if ($isIssued)
        <div class="print:hidden">
            <x-admin.content-card title="Hủy hóa đơn thương mại nội bộ" heading-id="invoice-cancel-heading">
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
                    <div class="flex-1 min-w-0">
                        <label for="invoice-cancel-reason" class="block text-xs font-medium text-[#636366] mb-1">
                            Lý do hủy hóa đơn (bắt buộc)
                        </label>
                        <input
                            id="invoice-cancel-reason"
                            type="text"
                            name="reason"
                            required
                            maxlength="500"
                            value="{{ old('reason') }}"
                            placeholder="Ví dụ: Đơn hàng bị hủy hoặc cần điều chỉnh thông tin khách hàng."
                            class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E] focus:border-[#007AFF] focus:outline-none"
                        >
                    </div>
                    <x-admin.button type="submit" variant="danger-soft" size="sm">
                        Hủy hóa đơn
                    </x-admin.button>
                </form>
            </x-admin.content-card>
        </div>
    @endif
</div>
@endsection
