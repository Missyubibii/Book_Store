{{--
    Giỏ hàng Phiên làm việc (Session-Based Shopping Cart)
    - Entry point: GET /gio-hang (`storefront.cart.index`)
    - Hỗ trợ chọn từng phiên bản để đặt hàng (`selected[]`), tăng/giảm số lượng, ước tính phí vận chuyển VNĐ
      và chuyển tiếp trực tiếp sang quy trình Đặt hàng (`storefront.checkout.index`).
    - Bảo toàn đầy đủ các thao tác cập nhật (`storefront.cart.update`), xóa dòng (`storefront.cart.destroy`)
      và làm trống giỏ (`storefront.cart.clear`).
--}}
@extends('layouts.storefront')

@section('title', 'Giỏ hàng của bạn — Book_Store')

@section('content')
    @php
        $lines = (array) ($cart['lines'] ?? []);
        $notices = (array) ($cart['notices'] ?? []);
        $freeThresholdVnd = (int) ($cart['free_shipping_threshold_vnd'] ?? config('bookstore.checkout.free_shipping_threshold_vnd', 300000));
        $standardShippingFeeVnd = max(0, (int) config('bookstore.checkout.standard_shipping_fee_vnd', 30000));

        $alpineCartLines = array_map(static fn (array $line): array => [
            'id' => (int) $line['edition_id'],
            'subtotal' => (int) $line['line_subtotal_vnd'],
            'quantity' => (int) $line['quantity'],
            'is_ebook' => (bool) $line['is_ebook'],
        ], $lines);
    @endphp

    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <div class="bs-sf-catalog-head bs-sf-section-head-split">
                <div>
                    <h1 class="bs-sf-section-title">Giỏ hàng của bạn</h1>
                    <p class="bs-sf-section-subtitle">
                        Chọn các phiên bản sách in và eBook muốn đặt mua. Giá bán và tồn kho luôn được xác thực trực tiếp từ hệ thống.
                    </p>
                </div>
                <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                    Tiếp tục chọn sách
                </a>
            </div>

            @if ($notices !== [])
                <div class="bs-sf-cart-notices" role="status" aria-live="polite">
                    @foreach ($notices as $notice)
                        <p class="bs-sf-cart-notice-item">{{ $notice }}</p>
                    @endforeach
                </div>
            @endif

            @if ($lines === [])
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">Giỏ hàng hiện đang trống</h2>
                    <p class="bs-sf-empty-copy">
                        Bạn chưa thêm phiên bản sách in hoặc eBook nào vào giỏ hàng. Hãy chọn một tác phẩm trong danh mục để xem các phiên bản đang mở bán.
                    </p>
                    <div class="bs-sf-empty-actions-row">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">
                            Khám phá danh mục sách
                        </a>
                    </div>
                </div>
            @else
                {{-- Biểu mẫu GET tách riêng (liên kết qua thuộc tính form="bs-cart-checkout-form") để không lồng thẻ form --}}
                <form
                    id="bs-cart-checkout-form"
                    method="GET"
                    action="{{ route('storefront.checkout.index') }}"
                    class="bs-sr-only"
                    aria-hidden="true"
                ></form>

                <div
                    class="bs-sf-cart-layout"
                    x-data='{
                        lines: @json($alpineCartLines),
                        selectedIds: @json(array_map(static fn (array $l): int => (int) $l["edition_id"], $lines)),
                        freeThreshold: {{ $freeThresholdVnd }},
                        standardFee: {{ $standardShippingFeeVnd }},
                        get allSelected() {
                            return this.lines.length > 0 && this.selectedIds.length === this.lines.length;
                        },
                        toggleAll(checked) {
                            this.selectedIds = checked ? this.lines.map(l => l.id) : [];
                        },
                        toggleLine(id, checked) {
                            if (checked && !this.selectedIds.includes(id)) {
                                this.selectedIds.push(id);
                            } else if (!checked) {
                                this.selectedIds = this.selectedIds.filter(i => i !== id);
                            }
                        },
                        get selectedLines() {
                            return this.lines.filter(l => this.selectedIds.includes(l.id));
                        },
                        get selectedCount() {
                            return this.selectedLines.length;
                        },
                        get selectedQty() {
                            return this.selectedLines.reduce((sum, l) => sum + l.quantity, 0);
                        },
                        get selectedSubtotal() {
                            return this.selectedLines.reduce((sum, l) => sum + l.subtotal, 0);
                        },
                        get hasSelectedPrinted() {
                            return this.selectedLines.some(l => !l.is_ebook);
                        },
                        get estimatedShipping() {
                            if (this.selectedLines.length === 0 || !this.hasSelectedPrinted) return 0;
                            return this.selectedSubtotal >= this.freeThreshold ? 0 : this.standardFee;
                        },
                        get estimatedGrandTotal() {
                            return this.selectedSubtotal + this.estimatedShipping;
                        },
                        formatVnd(amount) {
                            return new Intl.NumberFormat("vi-VN").format(amount) + " ₫";
                        }
                    }'
                >
                    {{-- Danh sách dòng phiên bản sách trong giỏ --}}
                    <div class="bs-sf-cart-items-col">
                        <div class="bs-co-cart-select-bar">
                            <label class="bs-co-checkbox-label">
                                <input
                                    type="checkbox"
                                    class="bs-co-checkbox"
                                    :checked="allSelected"
                                    @change="toggleAll($event.target.checked)"
                                >
                                <span>
                                    Chọn tất cả (<span x-text="selectedCount">{{ $cart['line_count'] }}</span>/{{ $cart['line_count'] }} phiên bản)
                                </span>
                            </label>
                            <span class="bs-co-cart-free-ship-hint">
                                Miễn phí giao hàng cho đơn sách in từ <strong>{{ \App\Support\Formatters::formatVnd($freeThresholdVnd) }}</strong>
                            </span>
                        </div>

                        @foreach ($lines as $line)
                            <article class="bs-sf-cart-line bs-co-cart-line-selectable" data-cart-edition-id="{{ $line['edition_id'] }}">
                                <div class="bs-co-cart-line-check">
                                    <label class="bs-co-checkbox-touch" aria-label="Chọn {{ $line['book_title'] }} ({{ $line['edition_label'] }}) để đặt hàng">
                                        <input
                                            type="checkbox"
                                            form="bs-cart-checkout-form"
                                            name="selected[]"
                                            value="{{ $line['edition_id'] }}"
                                            class="bs-co-checkbox"
                                            checked
                                            :checked="selectedIds.includes({{ (int) $line['edition_id'] }})"
                                            @change="toggleLine({{ (int) $line['edition_id'] }}, $event.target.checked)"
                                        >
                                    </label>
                                </div>

                                <a href="{{ route('storefront.books.show', $line['book_slug']) }}" class="bs-sf-cart-line-thumb">
                                    @if ($line['cover_url'])
                                        <img src="{{ $line['cover_url'] }}" alt="Ảnh bìa {{ $line['book_title'] }}" loading="lazy">
                                    @else
                                        <div class="bs-sf-cart-line-placeholder" aria-hidden="true">
                                            <span>{{ mb_strtoupper(mb_substr($line['book_title'], 0, 2)) }}</span>
                                        </div>
                                    @endif
                                </a>

                                <div class="bs-sf-cart-line-main">
                                    <div class="bs-sf-book-badges">
                                        <span class="bs-sf-pill {{ $line['is_ebook'] ? 'bs-sf-pill-success' : 'bs-sf-pill-info' }}">
                                            {{ $line['format_label'] }}
                                        </span>
                                        <span class="bs-sf-pill bs-sf-pill-neutral">{{ $line['edition_label'] }}</span>
                                    </div>

                                    <h2 class="bs-sf-cart-line-title">
                                        <a href="{{ route('storefront.books.show', $line['book_slug']) }}">
                                            {{ $line['book_title'] }}
                                        </a>
                                    </h2>

                                    <p class="bs-sf-cart-line-meta">
                                        Tác giả: {{ $line['authors_label'] }} · SKU: {{ $line['sku'] }}
                                        @if ($line['isbn'])
                                            · ISBN: {{ $line['isbn'] }}
                                        @endif
                                    </p>

                                    <p class="bs-sf-cart-line-unit-price">
                                        Đơn giá: <strong>{{ $line['formatted_unit_price'] }}</strong>
                                        @if ($line['is_ebook'])
                                            <span class="bs-sf-cart-stock-note">(Bản quyền eBook theo tài khoản — tối đa 1 bản)</span>
                                        @elseif ($line['available_stock'] !== null)
                                            <span class="bs-sf-cart-stock-note">(Tồn kho khả dụng: {{ $line['available_stock'] }} cuốn)</span>
                                        @endif
                                    </p>
                                </div>

                                <div class="bs-sf-cart-line-controls">
                                    <form
                                        method="POST"
                                        action="{{ route('storefront.cart.update', $line['edition_id']) }}"
                                        class="bs-sf-cart-qty-form"
                                        x-data="{ qty: {{ (int) $line['quantity'] }}, maxQty: {{ (int) $line['max_quantity'] }} }"
                                    >
                                        @csrf
                                        @method('PATCH')
                                        <label for="cart-qty-{{ $line['edition_id'] }}" class="bs-sr-only">
                                            Số lượng cho {{ $line['book_title'] }} ({{ $line['edition_label'] }})
                                        </label>

                                        @unless ($line['is_ebook'])
                                            <div class="bs-co-qty-stepper">
                                                <button
                                                    type="button"
                                                    class="bs-co-qty-btn"
                                                    aria-label="Giảm số lượng"
                                                    @click="qty = Math.max(1, Number(qty) - 1)"
                                                    :disabled="Number(qty) <= 1"
                                                >−</button>
                                                <input
                                                    type="number"
                                                    id="cart-qty-{{ $line['edition_id'] }}"
                                                    name="quantity"
                                                    value="{{ $line['quantity'] }}"
                                                    x-model.number="qty"
                                                    min="1"
                                                    max="{{ $line['max_quantity'] }}"
                                                    class="bs-sf-qty-input bs-co-qty-input"
                                                >
                                                <button
                                                    type="button"
                                                    class="bs-co-qty-btn"
                                                    aria-label="Tăng số lượng"
                                                    @click="qty = Math.min(maxQty, Number(qty) + 1)"
                                                    :disabled="Number(qty) >= maxQty"
                                                >+</button>
                                            </div>
                                            <button type="submit" class="bs-sf-btn-outline-inline">
                                                Cập nhật
                                            </button>
                                        @else
                                            <input
                                                type="number"
                                                id="cart-qty-{{ $line['edition_id'] }}"
                                                name="quantity"
                                                value="{{ $line['quantity'] }}"
                                                min="1"
                                                max="1"
                                                class="bs-sf-qty-input"
                                                readonly
                                            >
                                        @endunless
                                    </form>

                                    <div class="bs-sf-cart-line-subtotal-row">
                                        <span class="bs-sf-cart-line-subtotal">{{ $line['formatted_line_subtotal'] }}</span>

                                        <form method="POST" action="{{ route('storefront.cart.destroy', $line['edition_id']) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button
                                                type="submit"
                                                class="bs-sf-cart-remove-btn"
                                                aria-label="Xóa {{ $line['book_title'] }} ({{ $line['edition_label'] }}) khỏi giỏ hàng"
                                            >
                                                Xóa
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </article>
                        @endforeach

                        <div class="bs-sf-cart-footer-bar">
                            <form
                                method="POST"
                                action="{{ route('storefront.cart.clear') }}"
                                data-sf-confirm="Bạn có chắc chắn muốn làm trống toàn bộ giỏ hàng không?"
                            >
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="bs-sf-btn-outline-inline">
                                    Làm trống giỏ hàng
                                </button>
                            </form>
                        </div>
                    </div>

                    {{-- Cột tóm tắt đơn hàng --}}
                    <aside class="bs-sf-cart-summary-card" aria-label="Tóm tắt giỏ hàng">
                        <h2 class="bs-sf-cart-summary-title">Tóm tắt đơn hàng</h2>

                        <dl class="bs-sf-cart-summary-dl">
                            <div>
                                <dt>Số dòng phiên bản</dt>
                                <dd><span x-text="selectedCount">{{ $cart['line_count'] }}</span> phiên bản</dd>
                            </div>
                            <div>
                                <dt>Tổng số lượng</dt>
                                <dd><span x-text="selectedQty">{{ $cart['total_quantity'] }}</span> sản phẩm</dd>
                            </div>
                            <div>
                                <dt>Tạm tính</dt>
                                <dd x-text="formatVnd(selectedSubtotal)">{{ $cart['formatted_subtotal'] }}</dd>
                            </div>
                            <div>
                                <dt>Phí vận chuyển dự kiến</dt>
                                <dd x-text="estimatedShipping === 0 ? 'Miễn phí (0 ₫)' : formatVnd(estimatedShipping)">
                                    {{ (int) ($cart['shipping_fee_vnd'] ?? 0) === 0 ? 'Miễn phí (0 ₫)' : ($cart['formatted_shipping_fee'] ?? '0 ₫') }}
                                </dd>
                            </div>
                            <div class="bs-sf-cart-summary-total-row">
                                <dt>Tổng cộng (VNĐ)</dt>
                                <dd x-text="formatVnd(estimatedGrandTotal)">{{ $cart['formatted_total'] }}</dd>
                            </div>
                        </dl>

                        @if ($cart['has_ebook'])
                            <p class="bs-sf-cart-ebook-notice">
                                Giỏ hàng có bao gồm ấn phẩm <strong>eBook</strong>. Cần đăng nhập tài khoản độc giả và hoàn tất điều kiện thanh toán để nhận quyền đọc eBook.
                            </p>
                        @endif

                        <div class="bs-co-cart-cta-stack">
                            <button
                                type="submit"
                                form="bs-cart-checkout-form"
                                class="bs-co-btn-primary bs-co-btn-full"
                                :disabled="selectedCount === 0"
                            >
                                Tiến hành đặt hàng (<span x-text="selectedQty">{{ $cart['total_quantity'] }}</span>)
                            </button>

                            <p class="bs-co-cart-cta-note" x-show="selectedCount === 0" x-cloak>
                                Vui lòng chọn ít nhất một phiên bản sách để tiếp tục đặt hàng.
                            </p>

                            @guest
                                <p class="bs-sf-cart-module-note">
                                    Bạn sẽ cần đăng nhập tài khoản độc giả trước khi hoàn tất đơn hàng.
                                </p>
                                <a href="{{ route('login') }}" class="bs-sf-btn-outline bs-co-btn-full">
                                    Đăng nhập tài khoản độc giả
                                </a>
                            @endguest
                        </div>
                    </aside>
                </div>
            @endif
        </div>
    </section>
@endsection
