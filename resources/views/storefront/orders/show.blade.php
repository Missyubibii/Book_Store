{{--
    Chi tiết Đơn hàng của Khách hàng (Customer Order Detail)
    - Entry point: GET /don-hang/{orderCode} (`storefront.orders.show`)
    - Hủy đơn tự phục vụ: POST /don-hang/{orderCode}/huy (`storefront.orders.cancel`) — chỉ mở khi trạng thái là `pending_confirmation`.
    - Hiển thị bản chụp bất biến sản phẩm (snapshots), thông tin giao nhận, thanh toán và dòng thời gian trạng thái.
--}}
@extends('layouts.storefront')

@section('title', "Đơn hàng {$order->order_code} — Book_Store")

@section('content')
    @php
        $canCustomerCancel = $order->status === \App\Enums\OrderStatus::PendingConfirmation;
        $customerInvoice = \Illuminate\Support\Facades\Schema::hasTable('invoices')
            ? $order->invoices()->where('status', \App\Enums\InvoiceStatus::Issued->value)->latest('id')->first()
            : null;
    @endphp

    <section class="bs-sf-section bs-co-page">
        <div class="bs-sf-container">
            <div class="bs-co-breadcrumb">
                <a href="{{ route('storefront.orders.index') }}" class="bs-co-back-link">
                    ← Quay lại danh sách đơn hàng
                </a>
            </div>

            <div class="bs-co-detail-head">
                <div>
                    <p class="bs-co-eyebrow">Chi tiết đơn hàng</p>
                    <h1 class="bs-sf-section-title bs-co-code">{{ $order->order_code }}</h1>
                    <p class="bs-sf-section-subtitle">
                        Đặt lúc {{ \App\Support\Formatters::formatDateTime($order->placed_at ?? $order->created_at) }}
                    </p>
                </div>
                <div class="bs-co-order-badges">
                    <span class="bs-co-badge {{ $order->status->badgeClass() }}">
                        {{ $order->status->label() }}
                    </span>
                    <span class="bs-co-badge {{ $order->payment_status->badgeClass() }}">
                        {{ $order->payment_status->label() }}
                    </span>
                </div>
            </div>

            <div class="bs-co-grid">
                {{-- Cột trái: Danh sách sản phẩm snapshot & Dòng thời gian trạng thái --}}
                <div class="bs-co-main-col">
                    <section class="bs-co-card" aria-labelledby="order-items-heading">
                        <h2 id="order-items-heading" class="bs-co-card-title">
                            Sản phẩm trong đơn ({{ $order->items->sum('quantity') }} sản phẩm)
                        </h2>

                        <ul class="bs-co-detail-items">
                            @foreach ($order->items as $item)
                                @php
                                    $formatValue = $item->format_snapshot instanceof \BackedEnum
                                        ? (string) $item->format_snapshot->value
                                        : (string) $item->format_snapshot;
                                @endphp
                                <li class="bs-co-detail-item">
                                    <div class="bs-co-detail-item-main">
                                        <div class="bs-sf-book-badges">
                                            <span class="bs-sf-pill {{ $formatValue === 'ebook' ? 'bs-sf-pill-success' : 'bs-sf-pill-info' }}">
                                                {{ $formatValue === 'ebook' ? 'eBook' : 'Sách in' }}
                                            </span>
                                            <span class="bs-sf-pill bs-sf-pill-neutral">{{ $item->edition_label_snapshot }}</span>
                                        </div>
                                        <h3 class="bs-co-detail-item-title">{{ $item->book_title_snapshot }}</h3>
                                        <p class="bs-co-detail-item-meta">
                                            SKU: {{ $item->sku_snapshot }}
                                            @if ($item->isbn_snapshot)
                                                · ISBN: {{ $item->isbn_snapshot }}
                                            @endif
                                        </p>
                                    </div>
                                    <div class="bs-co-detail-item-nums">
                                        <span class="bs-co-detail-unit">
                                            {{ \App\Support\Formatters::formatVnd((int) $item->unit_price_vnd) }} × {{ $item->quantity }}
                                        </span>
                                        <strong class="bs-co-detail-line-total">
                                            {{ \App\Support\Formatters::formatVnd((int) $item->line_total_vnd) }}
                                        </strong>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </section>

                    {{-- Dòng thời gian cập nhật đơn hàng --}}
                    <section class="bs-co-card" aria-labelledby="order-timeline-heading">
                        <h2 id="order-timeline-heading" class="bs-co-card-title">Lịch sử trạng thái đơn hàng</h2>

                        @if ($order->statusHistories->isEmpty())
                            <p class="bs-co-card-desc">Đơn hàng đang chờ cập nhật trạng thái tiếp theo.</p>
                        @else
                            <ol class="bs-co-timeline">
                                @foreach ($order->statusHistories as $history)
                                    @php
                                        $toStatusEnum = $history->to_status instanceof \App\Enums\OrderStatus
                                            ? $history->to_status
                                            : \App\Enums\OrderStatus::tryFrom((string) $history->to_status);
                                    @endphp
                                    <li class="bs-co-timeline-item">
                                        <span class="bs-co-timeline-dot" aria-hidden="true"></span>
                                        <div class="bs-co-timeline-body">
                                            <div class="bs-co-timeline-top">
                                                <strong>{{ $toStatusEnum?->label() ?? (string) ($history->to_status instanceof \BackedEnum ? $history->to_status->value : $history->to_status) }}</strong>
                                                <time class="bs-co-timeline-time">
                                                    {{ \App\Support\Formatters::formatDateTime($history->created_at) }}
                                                </time>
                                            </div>
                                            @if ($history->note)
                                                <p class="bs-co-timeline-note">{{ $history->note }}</p>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </section>
                </div>

                {{-- Cột phải: Thông tin giao nhận, thanh toán & Hủy đơn --}}
                <aside class="bs-co-summary-col">
                    <div class="bs-co-card">
                        <h2 class="bs-co-card-title">Tổng kết thanh toán</h2>
                        <dl class="bs-co-totals-dl">
                            <div>
                                <dt>Tạm tính</dt>
                                <dd>{{ \App\Support\Formatters::formatVnd((int) $order->subtotal_vnd) }}</dd>
                            </div>
                            @if ((int) $order->discount_vnd > 0)
                                <div>
                                    <dt>Giảm giá</dt>
                                    <dd>-{{ \App\Support\Formatters::formatVnd((int) $order->discount_vnd) }}</dd>
                                </div>
                            @endif
                            <div>
                                <dt>Phí vận chuyển</dt>
                                <dd>{{ (int) $order->shipping_fee_vnd === 0 ? 'Miễn phí (0 ₫)' : \App\Support\Formatters::formatVnd((int) $order->shipping_fee_vnd) }}</dd>
                            </div>
                            <div class="bs-co-totals-grand">
                                <dt>Tổng thanh toán</dt>
                                <dd>{{ \App\Support\Formatters::formatVnd((int) $order->grand_total_vnd) }}</dd>
                            </div>
                        </dl>

                        <dl class="bs-co-info-dl bs-co-info-compact">
                            <div>
                                <dt>Phương thức</dt>
                                <dd>{{ $order->payment_method->label() }}</dd>
                            </div>
                            <div>
                                <dt>Trạng thái thanh toán</dt>
                                <dd>{{ $order->payment_status->label() }}</dd>
                            </div>
                        </dl>

                        @if ($customerInvoice !== null && \Illuminate\Support\Facades\Route::has('storefront.invoices.show'))
                            <div style="margin-top:14px;padding-top:14px;border-top:1px solid #E5E5EA;">
                                <a
                                    href="{{ route('storefront.invoices.show', $customerInvoice) }}"
                                    class="bs-sf-btn-outline bs-co-btn-full"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-height:44px;text-decoration:none;"
                                >
                                    Xem / In hóa đơn ({{ $customerInvoice->invoice_number }})
                                </a>
                            </div>
                        @endif
                    </div>

                    <div class="bs-co-card">
                        <h2 class="bs-co-card-title">Thông tin giao nhận</h2>
                        <dl class="bs-co-info-dl bs-co-info-compact">
                            <div>
                                <dt>Người nhận</dt>
                                <dd>{{ $order->recipient_name }}</dd>
                            </div>
                            <div>
                                <dt>Số điện thoại</dt>
                                <dd>{{ $order->recipient_phone }}</dd>
                            </div>
                            <div>
                                <dt>Hình thức</dt>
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
                            @if ($order->cancel_reason)
                                <div>
                                    <dt>Lý do hủy đơn</dt>
                                    <dd>{{ $order->cancel_reason }}</dd>
                                </div>
                            @endif
                        </dl>
                    </div>

                    @if ($canCustomerCancel)
                        <div class="bs-co-card bs-co-cancel-card" x-data="{ openCancel: false }">
                            <h2 class="bs-co-card-title">Hủy đơn hàng</h2>
                            <p class="bs-co-card-desc">
                                Đơn hàng đang ở trạng thái <strong>Chờ xác nhận</strong>. Bạn có thể tự hủy ngay và hệ thống sẽ hoàn lại tồn kho tương ứng.
                            </p>

                            <button
                                type="button"
                                class="bs-co-btn-danger-outline bs-co-btn-full"
                                x-show="!openCancel"
                                @click="openCancel = true"
                            >
                                Yêu cầu hủy đơn hàng
                            </button>

                            <form
                                method="POST"
                                action="{{ route('storefront.orders.cancel', ['orderCode' => $order->order_code]) }}"
                                class="bs-co-cancel-form"
                                x-show="openCancel"
                                x-cloak
                            >
                                @csrf
                                <div class="bs-co-field">
                                    <label for="cancel_reason" class="bs-co-label">Lý do hủy (không bắt buộc)</label>
                                    <textarea
                                        id="cancel_reason"
                                        name="cancel_reason"
                                        rows="2"
                                        maxlength="500"
                                        class="bs-co-textarea"
                                        placeholder="Ví dụ: Muốn thay đổi địa chỉ nhận hàng hoặc chọn thêm sách..."
                                    >{{ old('cancel_reason') }}</textarea>
                                </div>
                                <div class="bs-co-cancel-actions">
                                    <button type="submit" class="bs-co-btn-danger">
                                        Xác nhận hủy đơn
                                    </button>
                                    <button type="button" class="bs-sf-btn-outline" @click="openCancel = false">
                                        Giữ lại đơn hàng
                                    </button>
                                </div>
                            </form>
                        </div>
                    @endif
                </aside>
            </div>
        </div>
    </section>
@endsection
