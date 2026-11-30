{{--
    Trang Xác nhận Đặt hàng Thành công (Order Confirmation)
    - Entry point: GET /thanh-toan/xac-nhan/{orderCode} (`storefront.checkout.confirmation`)
    - Chỉ chủ sở hữu đơn hàng được phép truy cập.
--}}
@extends('layouts.storefront')

@section('title', "Đặt hàng thành công {$order->order_code} — Book_Store")

@section('content')
    <section class="bs-sf-section bs-co-page">
        <div class="bs-sf-container bs-co-confirm-wrap">
            <div class="bs-co-success-banner" role="status">
                <div class="bs-co-success-icon" aria-hidden="true">
                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 6 9 17l-5-5"/>
                    </svg>
                </div>
                <div class="bs-co-success-copy">
                    <p class="bs-co-eyebrow">Đặt hàng thành công</p>
                    <h1 class="bs-co-confirm-title">Cảm ơn bạn đã đặt sách tại Book_Store!</h1>
                    <p class="bs-co-confirm-sub">
                        Đơn hàng <strong class="bs-co-code">{{ $order->order_code }}</strong> đã được tiếp nhận vào lúc
                        {{ \App\Support\Formatters::formatDateTime($order->placed_at ?? $order->created_at) }}.
                    </p>
                </div>
            </div>

            <div class="bs-co-confirm-grid">
                <div class="bs-co-card">
                    <h2 class="bs-co-card-title">Thông tin đơn hàng &amp; giao nhận</h2>
                    <dl class="bs-co-info-dl">
                        <div>
                            <dt>Mã đơn hàng</dt>
                            <dd class="bs-co-code">{{ $order->order_code }}</dd>
                        </div>
                        <div>
                            <dt>Trạng thái đơn hàng</dt>
                            <dd>
                                <span class="bs-co-badge {{ $order->status->badgeClass() }}">
                                    {{ $order->status->label() }}
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt>Phương thức thanh toán</dt>
                            <dd>
                                {{ $order->payment_method->label() }}
                                ·
                                <span class="bs-co-badge {{ $order->payment_status->badgeClass() }}">
                                    {{ $order->payment_status->label() }}
                                </span>
                            </dd>
                        </div>
                        <div>
                            <dt>Người nhận</dt>
                            <dd>{{ $order->recipient_name }} · {{ $order->recipient_phone }}</dd>
                        </div>
                        <div>
                            <dt>Hình thức nhận hàng</dt>
                            <dd>{{ $order->fulfillment_method->label() }}</dd>
                        </div>
                        @if ($order->fulfillment_method === \App\Enums\FulfillmentMethod::BranchPickup && $order->pickupBranch)
                            <div>
                                <dt>Chi nhánh nhận sách</dt>
                                <dd>{{ $order->pickupBranch->name }}@if ($order->pickupBranch->address) — {{ $order->pickupBranch->address }}@endif</dd>
                            </div>
                        @elseif ($order->shipping_address)
                            <div>
                                <dt>Địa chỉ giao hàng</dt>
                                <dd>{{ $order->shipping_address }}</dd>
                            </div>
                        @endif
                        @if ($order->delivery_note)
                            <div>
                                <dt>Ghi chú</dt>
                                <dd>{{ $order->delivery_note }}</dd>
                            </div>
                        @endif
                    </dl>

                    <div class="bs-co-notice-info">
                        <strong>Hướng dẫn thanh toán COD:</strong> Vui lòng chuẩn bị sẵn số tiền
                        <strong>{{ \App\Support\Formatters::formatVnd((int) $order->grand_total_vnd) }}</strong>
                        để thanh toán khi nhận hàng. Bạn có thể tự hủy đơn khi đơn còn ở trạng thái <em>Chờ xác nhận</em>.
                    </div>
                </div>

                <div class="bs-co-card">
                    <h2 class="bs-co-card-title">Sản phẩm đã đặt</h2>
                    <ul class="bs-co-summary-items">
                        @foreach ($order->items as $item)
                            <li class="bs-co-summary-item">
                                <div class="bs-co-summary-item-info">
                                    <p class="bs-co-summary-item-title">{{ $item->book_title_snapshot }}</p>
                                    <p class="bs-co-summary-item-meta">
                                        {{ $item->edition_label_snapshot }} · SKU: {{ $item->sku_snapshot }} · SL: {{ $item->quantity }}
                                    </p>
                                </div>
                                <span class="bs-co-summary-item-price">
                                    {{ \App\Support\Formatters::formatVnd((int) $item->line_total_vnd) }}
                                </span>
                            </li>
                        @endforeach
                    </ul>

                    <dl class="bs-co-totals-dl">
                        <div>
                            <dt>Tạm tính</dt>
                            <dd>{{ \App\Support\Formatters::formatVnd((int) $order->subtotal_vnd) }}</dd>
                        </div>
                        <div>
                            <dt>Phí vận chuyển</dt>
                            <dd>{{ (int) $order->shipping_fee_vnd === 0 ? 'Miễn phí (0 ₫)' : \App\Support\Formatters::formatVnd((int) $order->shipping_fee_vnd) }}</dd>
                        </div>
                        <div class="bs-co-totals-grand">
                            <dt>Tổng thanh toán</dt>
                            <dd>{{ \App\Support\Formatters::formatVnd((int) $order->grand_total_vnd) }}</dd>
                        </div>
                    </dl>
                </div>
            </div>

            <div class="bs-co-confirm-actions">
                <a href="{{ route('storefront.orders.show', ['orderCode' => $order->order_code]) }}" class="bs-co-btn-primary">
                    Xem chi tiết đơn hàng
                </a>
                <a href="{{ route('storefront.orders.index') }}" class="bs-sf-btn-outline">
                    Đơn hàng của tôi
                </a>
                <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                    Tiếp tục mua sắm
                </a>
            </div>
        </div>
    </section>
@endsection
