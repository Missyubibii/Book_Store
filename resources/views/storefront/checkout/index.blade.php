{{--
    Trang Đặt hàng (Authenticated Customer Checkout — Book_Store Liquid White)
    - Entry point: GET /thanh-toan (`storefront.checkout.index`)
    - Submit: POST /thanh-toan (`storefront.checkout.store`) -> CheckoutRequest -> CheckoutController::store -> OrderService::placeOrder
    - Bảo toàn bất biến:
      - Không tin giá bán từ trình duyệt; toàn bộ tổng tiền và phí vận chuyển được tính lại bằng số nguyên VNĐ trên máy chủ.
      - Sử dụng `idempotency_key` + khóa nút gửi để chống bấm đúp tạo đơn trùng.
      - Minh bạch phương thức thanh toán: hiện chỉ hỗ trợ Thanh toán khi nhận hàng (COD).
--}}
@extends('layouts.storefront')

@section('title', 'Đặt hàng & Thanh toán — Book_Store')

@section('content')
    @php
        $lines = (array) ($selection['lines'] ?? []);
        $initialMethod = (string) old('fulfillment_method', $selection['fulfillment_method'] ?? 'standard_delivery');
        $subtotalVnd = (int) ($selection['subtotal_vnd'] ?? 0);
        $hasPrinted = (bool) ($selection['has_printed'] ?? false);
        $hasEbook = (bool) ($selection['has_ebook'] ?? false);
    @endphp

    <section class="bs-sf-section bs-co-page">
        <div class="bs-sf-container">
            <div class="bs-co-breadcrumb">
                <a href="{{ route('storefront.cart.index') }}" class="bs-co-back-link">
                    ← Quay lại giỏ hàng
                </a>
            </div>

            <div class="bs-co-page-head">
                <h1 class="bs-sf-section-title">Đặt hàng</h1>
                <p class="bs-sf-section-subtitle">
                    Xác nhận thông tin người nhận, hình thức nhận sách và phương thức thanh toán trước khi gửi đơn hàng.
                </p>
            </div>

            <form
                method="POST"
                action="{{ route('storefront.checkout.store') }}"
                class="bs-co-grid"
                x-data="{
                    fulfillmentMethod: '{{ $initialMethod }}',
                    subtotal: {{ $subtotalVnd }},
                    hasPrinted: {{ $hasPrinted ? 'true' : 'false' }},
                    standardFee: {{ (int) $standardShippingFeeVnd }},
                    freeThreshold: {{ (int) $freeShippingThresholdVnd }},
                    submitting: false,
                    get shippingFee() {
                        if (this.fulfillmentMethod === 'branch_pickup' || !this.hasPrinted) return 0;
                        return this.subtotal >= this.freeThreshold ? 0 : this.standardFee;
                    },
                    get grandTotal() {
                        return this.subtotal + this.shippingFee;
                    },
                    formatVnd(amount) {
                        return new Intl.NumberFormat('vi-VN').format(amount) + ' ₫';
                    }
                }"
                @submit="if (submitting) { $event.preventDefault(); return; } submitting = true;"
                novalidate
            >
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <input type="hidden" name="payment_method" value="cod">

                @foreach ($selection['selected_edition_ids'] as $selectedId)
                    <input type="hidden" name="selected_edition_ids[]" value="{{ $selectedId }}">
                @endforeach

                {{-- Cột trái: Thông tin nhận hàng & thanh toán --}}
                <div class="bs-co-main-col">
                    {{-- 1. Thông tin người nhận --}}
                    <section class="bs-co-card" aria-labelledby="checkout-recipient-heading">
                        <div class="bs-co-card-head">
                            <span class="bs-co-step-num" aria-hidden="true">1</span>
                            <div>
                                <h2 id="checkout-recipient-heading" class="bs-co-card-title">Thông tin người nhận</h2>
                                <p class="bs-co-card-desc">Tài khoản đặt hàng: <strong>{{ $customerEmail }}</strong></p>
                            </div>
                        </div>

                        <div class="bs-co-field-grid">
                            <div class="bs-co-field">
                                <label for="recipient_name" class="bs-co-label">
                                    Họ và tên người nhận <span class="bs-co-req" aria-hidden="true">*</span>
                                </label>
                                <input
                                    id="recipient_name"
                                    type="text"
                                    name="recipient_name"
                                    value="{{ old('recipient_name', $customerName) }}"
                                    required
                                    maxlength="120"
                                    autocomplete="name"
                                    class="bs-co-input @error('recipient_name') is-invalid @enderror"
                                    placeholder="Nguyễn Văn An"
                                >
                                @error('recipient_name')
                                    <p class="bs-co-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>

                            <div class="bs-co-field">
                                <label for="recipient_phone" class="bs-co-label">
                                    Số điện thoại liên hệ <span class="bs-co-req" aria-hidden="true">*</span>
                                </label>
                                <input
                                    id="recipient_phone"
                                    type="tel"
                                    name="recipient_phone"
                                    value="{{ old('recipient_phone') }}"
                                    required
                                    autocomplete="tel"
                                    class="bs-co-input @error('recipient_phone') is-invalid @enderror"
                                    placeholder="0912345678"
                                >
                                @error('recipient_phone')
                                    <p class="bs-co-error" role="alert">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </section>

                    {{-- 2. Hình thức nhận hàng --}}
                    <section class="bs-co-card" aria-labelledby="checkout-fulfillment-heading">
                        <div class="bs-co-card-head">
                            <span class="bs-co-step-num" aria-hidden="true">2</span>
                            <div>
                                <h2 id="checkout-fulfillment-heading" class="bs-co-card-title">Hình thức nhận hàng</h2>
                                <p class="bs-co-card-desc">Chọn giao hàng tận nơi hoặc nhận trực tiếp tại chi nhánh Book_Store.</p>
                            </div>
                        </div>

                        <div class="bs-co-option-grid" role="radiogroup" aria-label="Hình thức nhận hàng">
                            <label
                                class="bs-co-option-card"
                                :class="{ 'is-selected': fulfillmentMethod === 'standard_delivery' }"
                            >
                                <input
                                    type="radio"
                                    name="fulfillment_method"
                                    value="standard_delivery"
                                    x-model="fulfillmentMethod"
                                    class="bs-co-radio"
                                    @checked($initialMethod === 'standard_delivery')
                                >
                                <span class="bs-co-option-body">
                                    <span class="bs-co-option-title">Giao hàng tiêu chuẩn</span>
                                    <span class="bs-co-option-meta">
                                        @if (! $hasPrinted || $subtotalVnd >= $freeShippingThresholdVnd)
                                            Miễn phí giao hàng (0 ₫)
                                        @else
                                            Phí {{ \App\Support\Formatters::formatVnd($standardShippingFeeVnd) }} · Miễn phí từ {{ \App\Support\Formatters::formatVnd($freeShippingThresholdVnd) }}
                                        @endif
                                    </span>
                                </span>
                            </label>

                            <label
                                class="bs-co-option-card"
                                :class="{ 'is-selected': fulfillmentMethod === 'branch_pickup' }"
                            >
                                <input
                                    type="radio"
                                    name="fulfillment_method"
                                    value="branch_pickup"
                                    x-model="fulfillmentMethod"
                                    class="bs-co-radio"
                                    @checked($initialMethod === 'branch_pickup')
                                >
                                <span class="bs-co-option-body">
                                    <span class="bs-co-option-title">Nhận tại chi nhánh Book_Store</span>
                                    <span class="bs-co-option-meta">Miễn phí vận chuyển (0 ₫) · Kiểm tra sách trực tiếp tại quầy</span>
                                </span>
                            </label>
                        </div>
                        @error('fulfillment_method')
                            <p class="bs-co-error" role="alert">{{ $message }}</p>
                        @enderror

                        {{-- Địa chỉ giao hàng (khi chọn Giao hàng tiêu chuẩn) --}}
                        <div class="bs-co-field bs-co-conditional" x-show="fulfillmentMethod === 'standard_delivery'">
                            <label for="shipping_address" class="bs-co-label">
                                Địa chỉ giao hàng chi tiết <span class="bs-co-req" aria-hidden="true">*</span>
                            </label>
                            <textarea
                                id="shipping_address"
                                name="shipping_address"
                                rows="3"
                                maxlength="500"
                                class="bs-co-textarea @error('shipping_address') is-invalid @enderror"
                                placeholder="Số nhà, tên đường, phường/xã, quận/huyện, tỉnh/thành phố"
                            >{{ old('shipping_address') }}</textarea>
                            @error('shipping_address')
                                <p class="bs-co-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        {{-- Chọn chi nhánh nhận hàng (khi chọn Nhận tại chi nhánh) --}}
                        <div class="bs-co-field bs-co-conditional" x-show="fulfillmentMethod === 'branch_pickup'" x-cloak>
                            <label for="pickup_branch_id" class="bs-co-label">
                                Chọn chi nhánh Book_Store nhận sách <span class="bs-co-req" aria-hidden="true">*</span>
                            </label>
                            @if ($retailBranches->isEmpty())
                                <p class="bs-co-notice-warn">
                                    Hiện chưa có chi nhánh bán lẻ đang mở nhận tại quầy. Vui lòng chọn hình thức Giao hàng tiêu chuẩn.
                                </p>
                            @else
                                <select
                                    id="pickup_branch_id"
                                    name="pickup_branch_id"
                                    class="bs-co-select @error('pickup_branch_id') is-invalid @enderror"
                                >
                                    <option value="">-- Chọn chi nhánh nhận sách --</option>
                                    @foreach ($retailBranches as $branch)
                                        <option
                                            value="{{ $branch->id }}"
                                            @selected((int) old('pickup_branch_id') === (int) $branch->id)
                                        >
                                            {{ $branch->name }}@if ($branch->address) — {{ $branch->address }}@endif
                                        </option>
                                    @endforeach
                                </select>
                            @endif
                            @error('pickup_branch_id')
                                <p class="bs-co-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>

                        <div class="bs-co-field bs-co-conditional">
                            <label for="delivery_note" class="bs-co-label">
                                Ghi chú giao hàng (không bắt buộc)
                            </label>
                            <textarea
                                id="delivery_note"
                                name="delivery_note"
                                rows="2"
                                maxlength="500"
                                class="bs-co-textarea @error('delivery_note') is-invalid @enderror"
                                placeholder="Ví dụ: Gọi trước khi giao 15 phút, giao giờ hành chính..."
                            >{{ old('delivery_note') }}</textarea>
                            @error('delivery_note')
                                <p class="bs-co-error" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    </section>

                    {{-- 3. Phương thức thanh toán --}}
                    <section class="bs-co-card" aria-labelledby="checkout-payment-heading">
                        <div class="bs-co-card-head">
                            <span class="bs-co-step-num" aria-hidden="true">3</span>
                            <div>
                                <h2 id="checkout-payment-heading" class="bs-co-card-title">Phương thức thanh toán</h2>
                                <p class="bs-co-card-desc">Thông tin thanh toán minh bạch và không phát sinh phụ phí ẩn.</p>
                            </div>
                        </div>

                        <div class="bs-co-payment-box is-selected">
                            <div class="bs-co-payment-head">
                                <span class="bs-co-payment-dot" aria-hidden="true"></span>
                                <strong>Thanh toán khi nhận hàng (COD)</strong>
                                <span class="bs-co-badge bs-co-badge--accent">Đang áp dụng</span>
                            </div>
                            <p class="bs-co-payment-copy">
                                Bạn thanh toán bằng tiền mặt trực tiếp cho nhân viên giao hàng hoặc tại quầy chi nhánh khi nhận sách. Cổng thanh toán trực tuyến sẽ được bổ sung ở giai đoạn tiếp theo.
                            </p>
                        </div>

                        @if ($hasEbook)
                            <div class="bs-co-notice-info">
                                <strong>Lưu ý về ấn phẩm eBook:</strong> Với đơn hàng thanh toán COD, quyền đọc eBook bản quyền chỉ được kích hoạt cho tài khoản của bạn sau khi Book_Store xác nhận đã thu đủ tiền đơn hàng.
                            </div>
                        @endif
                    </section>
                </div>

                {{-- Cột phải: Tóm tắt đơn hàng cố định --}}
                <aside class="bs-co-summary-col" aria-label="Tóm tắt đơn hàng đặt mua">
                    <div class="bs-co-summary-card">
                        <h2 class="bs-co-summary-title">
                            Đơn hàng của bạn ({{ $selection['total_quantity'] }} sản phẩm)
                        </h2>

                        <ul class="bs-co-summary-items">
                            @foreach ($lines as $line)
                                <li class="bs-co-summary-item">
                                    <div class="bs-co-summary-item-info">
                                        <p class="bs-co-summary-item-title">{{ $line['book_title'] }}</p>
                                        <p class="bs-co-summary-item-meta">
                                            {{ $line['edition_label'] }} · {{ $line['format_label'] }} · SL: {{ $line['quantity'] }}
                                        </p>
                                    </div>
                                    <span class="bs-co-summary-item-price">{{ $line['formatted_line_subtotal'] }}</span>
                                </li>
                            @endforeach
                        </ul>

                        <dl class="bs-co-totals-dl">
                            <div>
                                <dt>Tạm tính</dt>
                                <dd>{{ $selection['formatted_subtotal'] }}</dd>
                            </div>
                            <div>
                                <dt>Phí vận chuyển</dt>
                                <dd x-text="shippingFee === 0 ? 'Miễn phí (0 ₫)' : formatVnd(shippingFee)">
                                    {{ (int) $selection['shipping_fee_vnd'] === 0 ? 'Miễn phí (0 ₫)' : $selection['formatted_shipping_fee'] }}
                                </dd>
                            </div>
                            <div class="bs-co-totals-grand">
                                <dt>Tổng thanh toán</dt>
                                <dd x-text="formatVnd(grandTotal)">{{ $selection['formatted_grand_total'] }}</dd>
                            </div>
                        </dl>

                        <button
                            type="submit"
                            class="bs-co-btn-primary bs-co-btn-full"
                            :disabled="submitting"
                            :aria-busy="submitting.toString()"
                        >
                            <span x-show="!submitting">Xác nhận đặt hàng</span>
                            <span x-show="submitting" x-cloak>Đang xử lý đơn hàng...</span>
                        </button>

                        <p class="bs-co-summary-footnote">
                            Bằng việc xác nhận đặt hàng, đơn hàng của bạn sẽ được ghi nhận ngay và giữ tồn kho sách in tương ứng.
                        </p>
                    </div>
                </aside>
            </form>
        </div>
    </section>
@endsection
