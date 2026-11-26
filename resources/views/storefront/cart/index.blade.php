{{--
    Giỏ hàng Phiên làm việc (Session-Based Shopping Cart — Module 3)
    - Entry point: GET /gio-hang (`storefront.cart.index`)
    - Định danh từng dòng theo `BookEdition` (`edition_id`), tái xác thực giá bán nguyên VNĐ và tồn kho thực tế từ máy chủ.
    - Ranh giới Module 3: chuẩn bị dữ liệu giỏ hàng hoàn chỉnh cho Module 4 (Đặt hàng & Thanh toán) mà chưa mở sớm luồng checkout.
--}}
@extends('layouts.storefront')

@section('title', 'Giỏ hàng của bạn — Book_Store')

@section('content')
    @php
        $lines = (array) ($cart['lines'] ?? []);
        $notices = (array) ($cart['notices'] ?? []);
    @endphp

    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <div class="bs-sf-catalog-head bs-sf-section-head-split">
                <div>
                    <h1 class="bs-sf-section-title">Giỏ hàng của bạn</h1>
                    <p class="bs-sf-section-subtitle">
                        Kiểm tra các phiên bản sách in và eBook đã chọn với giá bán niêm yết VNĐ được xác thực từ hệ thống.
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
                <div class="bs-sf-cart-layout">
                    {{-- Danh sách dòng phiên bản sách trong giỏ --}}
                    <div class="bs-sf-cart-items-col">
                        @foreach ($lines as $line)
                            <article class="bs-sf-cart-line" data-cart-edition-id="{{ $line['edition_id'] }}">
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
                                    >
                                        @csrf
                                        @method('PATCH')
                                        <label for="cart-qty-{{ $line['edition_id'] }}" class="bs-sr-only">
                                            Số lượng cho {{ $line['book_title'] }} ({{ $line['edition_label'] }})
                                        </label>
                                        <input
                                            type="number"
                                            id="cart-qty-{{ $line['edition_id'] }}"
                                            name="quantity"
                                            value="{{ $line['quantity'] }}"
                                            min="1"
                                            max="{{ $line['max_quantity'] }}"
                                            class="bs-sf-qty-input"
                                            @if ($line['is_ebook']) readonly @endif
                                        >
                                        @unless ($line['is_ebook'])
                                            <button type="submit" class="bs-sf-btn-outline-inline">
                                                Cập nhật
                                            </button>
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
                                <dd>{{ $cart['line_count'] }} phiên bản</dd>
                            </div>
                            <div>
                                <dt>Tổng số lượng</dt>
                                <dd>{{ $cart['total_quantity'] }} sản phẩm</dd>
                            </div>
                            <div>
                                <dt>Tạm tính</dt>
                                <dd>{{ $cart['formatted_subtotal'] }}</dd>
                            </div>
                            <div class="bs-sf-cart-summary-total-row">
                                <dt>Tổng cộng (VNĐ)</dt>
                                <dd>{{ $cart['formatted_total'] }}</dd>
                            </div>
                        </dl>

                        @if ($cart['has_ebook'])
                            <p class="bs-sf-cart-ebook-notice">
                                Giỏ hàng có bao gồm ấn phẩm <strong>eBook</strong>. Cần đăng nhập tài khoản độc giả và hoàn tất điều kiện thanh toán để nhận quyền đọc eBook.
                            </p>
                        @endif

                        <p class="bs-sf-cart-module-note">
                            Giỏ hàng đã được xác thực tồn kho và giá niêm yết. Quy trình đặt hàng và thanh toán sẽ được kích hoạt trong phân hệ Đơn hàng &amp; Thanh toán (Module 4).
                        </p>

                        @guest
                            <a href="{{ route('login') }}" class="bs-sf-btn-accent-sm">
                                Đăng nhập tài khoản độc giả
                            </a>
                        @endguest
                    </aside>
                </div>
            @endif
        </div>
    </section>
@endsection
