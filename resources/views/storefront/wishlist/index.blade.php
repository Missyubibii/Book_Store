{{--
    Tủ sách Yêu thích của Độc giả (Customer Wishlist / Favorites — Module 3)
    - Entry point: GET /yeu-thich (`storefront.wishlist.index`)
    - Chỉ hiển thị các tác phẩm đã phát hành (`published`) có phiên bản đang bán (`active`).
--}}
@extends('layouts.storefront')

@section('title', 'Tủ sách yêu thích — Book_Store')

@section('content')
    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <div class="bs-sf-catalog-head bs-sf-section-head-split">
                <div>
                    <h1 class="bs-sf-section-title">Tủ sách yêu thích của bạn</h1>
                    <p class="bs-sf-section-subtitle">
                        Lưu trữ những tác phẩm sách in và eBook bạn quan tâm để dễ dàng tra cứu và chọn mua.
                    </p>
                </div>
                <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                    Khám phá thêm sách
                </a>
            </div>

            @if ($books->isEmpty())
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">Tủ sách yêu thích hiện đang trống</h2>
                    <p class="bs-sf-empty-copy">
                        Bạn chưa lưu tác phẩm nào vào danh sách yêu thích. Hãy khám phá danh mục sách và nhấn biểu tượng trái tim để lưu lại những cuốn sách yêu thích.
                    </p>
                    <div class="bs-sf-empty-actions-row">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">
                            Xem danh mục sách
                        </a>
                    </div>
                </div>
            @else
                <div class="bs-sf-book-grid">
                    @foreach ($books as $book)
                        <x-storefront.book-card :book="$book" :favorite-book-ids="$favoriteBookIds" />
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endsection
