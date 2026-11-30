{{--
    Danh sách Đơn hàng của tôi (Customer Order History)
    - Entry point: GET /don-hang (`storefront.orders.index`)
    - Chỉ hiển thị đơn hàng của tài khoản độc giả hiện tại, hỗ trợ lọc theo trạng thái và phân trang.
--}}
@extends('layouts.storefront')

@section('title', 'Đơn hàng của tôi — Book_Store')

@section('content')
    <section class="bs-sf-section bs-co-page">
        <div class="bs-sf-container">
            <div class="bs-sf-catalog-head bs-sf-section-head-split">
                <div>
                    <h1 class="bs-sf-section-title">Đơn hàng của tôi</h1>
                    <p class="bs-sf-section-subtitle">
                        Theo dõi trạng thái xử lý, thanh toán COD và lịch sử các đơn hàng bạn đã đặt tại Book_Store.
                    </p>
                </div>
                <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                    Tiếp tục chọn sách
                </a>
            </div>

            {{-- Bộ lọc trạng thái đơn hàng --}}
            <nav class="bs-co-filter-bar" aria-label="Lọc đơn hàng theo trạng thái">
                <a
                    href="{{ route('storefront.orders.index') }}"
                    class="bs-co-filter-pill {{ $activeStatus === null ? 'is-active' : '' }}"
                    @if ($activeStatus === null) aria-current="page" @endif
                >
                    Tất cả
                </a>
                @foreach ($statusOptions as $statusOption)
                    <a
                        href="{{ route('storefront.orders.index', ['status' => $statusOption->value]) }}"
                        class="bs-co-filter-pill {{ $activeStatus === $statusOption ? 'is-active' : '' }}"
                        @if ($activeStatus === $statusOption) aria-current="page" @endif
                    >
                        {{ $statusOption->label() }}
                    </a>
                @endforeach
            </nav>

            @if ($orders->isEmpty())
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">
                        {{ $activeStatus ? 'Chưa có đơn hàng nào ở trạng thái này' : 'Bạn chưa có đơn hàng nào' }}
                    </h2>
                    <p class="bs-sf-empty-copy">
                        {{ $activeStatus
                            ? 'Hãy thử chọn trạng thái khác hoặc xem toàn bộ lịch sử đơn hàng của bạn.'
                            : 'Khám phá danh mục sách in và eBook tại Book_Store để tạo đơn hàng đầu tiên.' }}
                    </p>
                    <div class="bs-sf-empty-actions-row">
                        @if ($activeStatus)
                            <a href="{{ route('storefront.orders.index') }}" class="bs-sf-btn-outline">
                                Xem tất cả đơn hàng
                            </a>
                        @endif
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">
                            Khám phá danh mục sách
                        </a>
                    </div>
                </div>
            @else
                <div class="bs-co-order-list">
                    @foreach ($orders as $order)
                        <article class="bs-co-order-card">
                            <div class="bs-co-order-card-head">
                                <div class="bs-co-order-card-id">
                                    <a href="{{ route('storefront.orders.show', ['orderCode' => $order->order_code]) }}" class="bs-co-order-code-link">
                                        {{ $order->order_code }}
                                    </a>
                                    <span class="bs-co-order-date">
                                        Đặt lúc {{ \App\Support\Formatters::formatDateTime($order->placed_at ?? $order->created_at) }}
                                    </span>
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

                            <div class="bs-co-order-card-body">
                                <div class="bs-co-order-preview">
                                    @foreach ($order->items->take(2) as $item)
                                        <p class="bs-co-order-preview-line">
                                            <strong>{{ $item->book_title_snapshot }}</strong>
                                            <span>({{ $item->edition_label_snapshot }} × {{ $item->quantity }})</span>
                                        </p>
                                    @endforeach
                                    @if ($order->items->count() > 2)
                                        <p class="bs-co-order-preview-more">
                                            + {{ $order->items->count() - 2 }} phiên bản sách khác
                                        </p>
                                    @endif
                                </div>

                                <div class="bs-co-order-card-foot">
                                    <div class="bs-co-order-total-box">
                                        <span class="bs-co-order-total-label">Tổng thanh toán ({{ $order->payment_method->label() }})</span>
                                        <strong class="bs-co-order-total-val">
                                            {{ \App\Support\Formatters::formatVnd((int) $order->grand_total_vnd) }}
                                        </strong>
                                    </div>
                                    <a
                                        href="{{ route('storefront.orders.show', ['orderCode' => $order->order_code]) }}"
                                        class="bs-sf-btn-outline"
                                    >
                                        Xem chi tiết
                                    </a>
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>

                @if ($orders->hasPages())
                    <div class="bs-co-pagination">
                        {{ $orders->links() }}
                    </div>
                @endif
            @endif
        </div>
    </section>
@endsection
