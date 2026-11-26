{{--
    Trang Chi tiết Bộ sưu tập Sách Công khai (Storefront Collection Discovery — Liquid White)
    - Entry point: GET /bo-suu-tap/{slug} (`storefront.collections.show`) -> CollectionDiscoveryController::show
    - Chỉ hiển thị bộ sưu tập ở trạng thái `published` và các tác phẩm hợp lệ (đã phát hành, có phiên bản đang mở bán,
      không bị loại trừ), sắp xếp ưu tiên tác phẩm ghim và thứ tự tuyển chọn.
--}}
@extends('layouts.storefront')

@section('title', $collection->title . ' — Bộ sưu tập sách | Book_Store')

@section('content')
    @php
        $favIds = $favoriteBookIds ?? [];
    @endphp

    <section class="bs-sf-section bs-sf-collection-page">
        <div class="bs-sf-container">
            <nav class="bs-sf-breadcrumb" aria-label="Đường dẫn vị trí">
                <a href="{{ route('home') }}">Trang chủ</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('storefront.books.index') }}">Danh mục sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $collection->title }}</span>
            </nav>

            <header class="bs-sf-collection-hero" aria-labelledby="collection-profile-heading">
                <div class="bs-sf-collection-hero-main">
                    <h1 id="collection-profile-heading" class="bs-sf-collection-hero-title">{{ $collection->title }}</h1>
                    @if (filled($collection->description))
                        <div class="bs-sf-collection-hero-desc">{!! nl2br(e($collection->description)) !!}</div>
                    @endif
                </div>

                <div class="bs-sf-collection-hero-meta" aria-label="Thông tin bộ sưu tập">
                    <span class="bs-sf-pill bs-sf-pill-accent">{{ $consumerSourceLabel }}</span>
                    <span class="bs-sf-pill bs-sf-pill-neutral">{{ number_format($books->total(), 0, ',', '.') }} tác phẩm</span>
                    <a href="{{ route('storefront.books.index') }}" class="bs-sf-text-link">Xem toàn bộ danh mục</a>
                </div>
            </header>

            @if ($books->isEmpty())
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">Bộ sưu tập đang được cập nhật</h2>
                    <p class="bs-sf-empty-copy">
                        Hiện chưa có tác phẩm nào đang mở bán trong bộ sưu tập này. Bạn có thể khám phá thêm các đầu sách khác trong danh mục Book_Store.
                    </p>
                    <div class="bs-sf-empty-actions-row">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">Khám phá danh mục sách</a>
                    </div>
                </div>
            @else
                <div class="bs-sf-book-grid">
                    @foreach ($books as $book)
                        <x-storefront.book-card :book="$book" :favorite-book-ids="$favIds" />
                    @endforeach
                </div>

                @if ($books->hasPages())
                    <div class="bs-sf-pagination">
                        {{ $books->links() }}
                    </div>
                @endif
            @endif
        </div>
    </section>
@endsection
