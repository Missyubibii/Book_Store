{{--
    Hóa đơn thương mại nội bộ của Khách hàng (Storefront Customer Invoice Show)
    - Entry point: GET /hoa-don/{invoice} (`storefront.invoices.show`)
    - Chỉ chủ sở hữu đơn hàng mới được truy cập (bảo vệ qua `InvoicePolicy::view`).
--}}
@extends('layouts.storefront')

@section('title', "Hóa đơn {$invoice->invoice_number} — Book_Store")

@section('content')
@php
    $items = is_array($invoice->items_snapshot) ? $invoice->items_snapshot : [];
@endphp

<section class="bs-sf-section bs-co-page">
    <div class="bs-sf-container">
        <div class="bs-co-breadcrumb print:hidden" style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;">
            @if ($invoice->order)
                <a href="{{ route('storefront.orders.show', ['orderCode' => $invoice->order->order_code]) }}" class="bs-co-back-link">
                    ← Quay lại đơn hàng {{ $invoice->order->order_code }}
                </a>
            @else
                <a href="{{ route('storefront.orders.index') }}" class="bs-co-back-link">
                    ← Quay lại danh sách đơn hàng
                </a>
            @endif

            <button
                type="button"
                onclick="window.print()"
                class="bs-sf-btn-outline"
                style="min-height:44px;padding:0 16px;"
            >
                In hóa đơn
            </button>
        </div>

        <article class="bs-co-card" style="padding:clamp(20px, 3vw, 36px);display:flex;flex-direction:column;gap:24px;">
            <header style="display:flex;flex-wrap:wrap;justify-content:space-between;gap:16px;padding-bottom:18px;border-bottom:1px solid #E5E5EA;">
                <div style="min-width:0;">
                    <p class="bs-co-eyebrow" style="margin:0;">Book_Store</p>
                    <h1 class="bs-sf-section-title" style="margin:4px 0 0;font-size:clamp(1.25rem, 2.5vw, 1.65rem);">
                        HÓA ĐƠN THƯƠNG MẠI NỘI BỘ
                    </h1>
                    <p style="margin:6px 0 0;font-size:0.85rem;color:#636366;">
                        Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử
                    </p>
                </div>
                <div style="display:flex;flex-direction:column;gap:4px;font-size:0.9rem;color:#1C1C1E;">
                    <div><span style="color:#8E8E93;">Số hóa đơn:</span> <strong>{{ $invoice->invoice_number }}</strong></div>
                    @if ($invoice->order)
                        <div><span style="color:#8E8E93;">Mã đơn hàng:</span> <strong>{{ $invoice->order->order_code }}</strong></div>
                    @endif
                    <div><span style="color:#8E8E93;">Ngày phát hành:</span> {{ \App\Support\Formatters::formatDateTime($invoice->issued_at) }}</div>
                    <div><span style="color:#8E8E93;">Trạng thái:</span> <strong>{{ $invoice->status->label() }}</strong></div>
                </div>
            </header>

            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(min(100%, 240px), 1fr));gap:16px;">
                <div style="padding:14px 16px;border-radius:14px;background:#FAFAFC;border:1px solid #E5E5EA;min-width:0;">
                    <p style="margin:0 0 6px;font-size:0.75rem;font-weight:600;text-transform:uppercase;color:#8E8E93;">Đơn vị phát hành</p>
                    <p style="margin:0;font-weight:600;color:#1C1C1E;">Hệ thống Nhà sách Book_Store</p>
                    <p style="margin:4px 0 0;font-size:0.85rem;color:#636366;">Hệ thống bán lẻ sách in vật lý</p>
                </div>
                <div style="padding:14px 16px;border-radius:14px;background:#FAFAFC;border:1px solid #E5E5EA;min-width:0;">
                    <p style="margin:0 0 6px;font-size:0.75rem;font-weight:600;text-transform:uppercase;color:#8E8E93;">Thông tin khách hàng</p>
                    <p style="margin:0;font-weight:600;color:#1C1C1E;overflow-wrap:break-word;">{{ $invoice->customer_name_snapshot }}</p>
                    <p style="margin:4px 0 0;font-size:0.85rem;color:#636366;">SĐT: {{ $invoice->customer_phone_snapshot }}</p>
                    @if ($invoice->customer_email_snapshot)
                        <p style="margin:2px 0 0;font-size:0.85rem;color:#636366;overflow-wrap:break-word;">Email: {{ $invoice->customer_email_snapshot }}</p>
                    @endif
                    @if ($invoice->billing_address_snapshot)
                        <p style="margin:2px 0 0;font-size:0.85rem;color:#636366;overflow-wrap:break-word;">Địa chỉ: {{ $invoice->billing_address_snapshot }}</p>
                    @endif
                </div>
            </div>

            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:0.9rem;">
                    <thead>
                        <tr style="border-bottom:1px solid #E5E5EA;text-align:left;font-size:0.78rem;text-transform:uppercase;color:#8E8E93;">
                            <th style="padding:10px 8px 10px 0;">STT</th>
                            <th style="padding:10px 8px;">Sản phẩm &amp; Phiên bản</th>
                            <th style="padding:10px 8px;text-align:right;">Đơn giá</th>
                            <th style="padding:10px 8px;text-align:right;">SL</th>
                            <th style="padding:10px 0 10px 8px;text-align:right;">Thành tiền</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($items as $idx => $item)
                            <tr style="border-bottom:1px solid #F2F2F7;">
                                <td style="padding:12px 8px 12px 0;color:#8E8E93;">{{ $idx + 1 }}</td>
                                <td style="padding:12px 8px;">
                                    <div style="font-weight:600;color:#1C1C1E;overflow-wrap:break-word;">{{ $item['book_title'] ?? 'Sách' }}</div>
                                    <div style="font-size:0.8rem;color:#636366;overflow-wrap:break-word;">
                                        {{ $item['edition_label'] ?? '' }}
                                        @if (! empty($item['sku'])) · SKU: {{ $item['sku'] }} @endif
                                    </div>
                                </td>
                                <td style="padding:12px 8px;text-align:right;white-space:nowrap;">
                                    {{ \App\Support\Formatters::formatVnd((int) ($item['unit_price_vnd'] ?? 0)) }}
                                </td>
                                <td style="padding:12px 8px;text-align:right;white-space:nowrap;">
                                    {{ (int) ($item['quantity'] ?? 0) }}
                                </td>
                                <td style="padding:12px 0 12px 8px;text-align:right;font-weight:600;color:#1C1C1E;white-space:nowrap;">
                                    {{ \App\Support\Formatters::formatVnd((int) ($item['line_total_vnd'] ?? 0)) }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" style="padding:16px 0;text-align:center;color:#8E8E93;">Không có sản phẩm nào trên hóa đơn.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div style="display:flex;flex-direction:column;align-items:flex-end;gap:6px;padding-top:12px;border-top:1px solid #E5E5EA;font-size:0.92rem;">
                <div style="display:flex;justify-content:space-between;width:min(100%, 320px);color:#636366;">
                    <span>Tạm tính</span>
                    <span>{{ $invoice->formattedSubtotal() }}</span>
                </div>
                <div style="display:flex;justify-content:space-between;width:min(100%, 320px);color:#636366;">
                    <span>Phí vận chuyển</span>
                    <span>{{ (int) $invoice->shipping_fee_vnd > 0 ? $invoice->formattedShippingFee() : 'Miễn phí (0 ₫)' }}</span>
                </div>
                @if ((int) $invoice->discount_vnd > 0)
                    <div style="display:flex;justify-content:space-between;width:min(100%, 320px);color:#15803D;">
                        <span>Giảm giá</span>
                        <span>-{{ $invoice->formattedDiscount() }}</span>
                    </div>
                @endif
                <div style="display:flex;justify-content:space-between;width:min(100%, 320px);padding-top:8px;margin-top:4px;border-top:1px solid #E5E5EA;font-size:1.05rem;font-weight:700;color:#1C1C1E;">
                    <span>Tổng cộng ({{ $invoice->currency }})</span>
                    <span>{{ $invoice->formattedGrandTotal() }}</span>
                </div>
            </div>

            @if ($invoice->status === \App\Enums\InvoiceStatus::Cancelled)
                <div style="padding:14px 16px;border-radius:12px;background:#FEF2F2;border:1px solid rgba(220,38,38,0.3);color:#991B1B;font-size:0.88rem;">
                    <strong>Hóa đơn này đã bị hủy</strong>
                    @if ($invoice->cancel_reason)
                        <p style="margin:4px 0 0;">Lý do: {{ $invoice->cancel_reason }}</p>
                    @endif
                </div>
            @endif

            <footer style="padding-top:14px;border-top:1px solid #E5E5EA;font-size:0.8rem;color:#8E8E93;display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;">
                <span>Chứng từ này là <strong>Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử</strong>.</span>
                <span>Cảm ơn bạn đã mua sách tại Book_Store!</span>
            </footer>
        </article>
    </div>
</section>
@endsection
