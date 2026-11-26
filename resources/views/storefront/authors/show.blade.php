{{--
    Trang Khám phá Tác giả Công khai (Storefront Author Discovery)
    - Entry point: GET /tac-gia/{author:slug} (`storefront.authors.show`) -> AuthorDiscoveryController::show
    - Hiển thị thông tin xác thực của tác giả (không bịa đặt tiểu sử), bộ lọc tìm kiếm/định dạng/ngôn ngữ/sắp xếp,
      danh sách tác phẩm đã phát hành có phân trang và các bộ sưu tập công khai liên quan.
--}}
@extends('layouts.storefront')

@section('title', $author->name . ' — Tác giả | Book_Store')

@section('content')
    @php
        $hasActiveFilters = $search !== ''
            || $selectedFormat !== ''
            || $selectedLanguage !== ''
            || $selectedSort !== 'moi_nhat';
        $favIds = $favoriteBookIds ?? [];
        $collectionsList = $relatedCollections ?? collect();
    @endphp

    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <nav class="bs-sf-breadcrumb" aria-label="Đường dẫn vị trí">
                <a href="{{ route('home') }}">Trang chủ</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('storefront.books.index') }}">Danh mục sách</a>
                <span aria-hidden="true">/</span>
                <span>Tác giả</span>
                <span aria-hidden="true">/</span>
                <span>{{ $author->name }}</span>
            </nav>

            <header class="bs-sf-profile-hero" aria-labelledby="author-profile-heading">
                <div class="bs-sf-book-badges">
                    <span class="bs-sf-pill bs-sf-pill-accent">Tác giả</span>
                    @if (filled($author->nationality))
                        <span class="bs-sf-pill bs-sf-pill-neutral">{{ $author->nationality }}</span>
                    @endif
                    <span class="bs-sf-pill bs-sf-pill-info">{{ $totalPublishedBooksCount }} tác phẩm đang phát hành</span>
                </div>

                <h1 id="author-profile-heading" class="bs-sf-section-title">{{ $author->name }}</h1>

                @if (filled($author->bio))
                    <div class="bs-sf-description-body">{!! nl2br(e($author->bio)) !!}</div>
                @endif
            </header>

            {{-- Bộ lọc tác phẩm theo từ khóa, định dạng, ngôn ngữ và sắp xếp --}}
            <form method="GET" action="{{ route('storefront.authors.show', $author) }}" class="bs-sf-catalog-filter" aria-label="Bộ lọc tác phẩm của tác giả {{ $author->name }}">
                <input
                    type="search"
                    name="tu-khoa"
                    value="{{ $search }}"
                    placeholder="Tìm tên sách, ISBN hoặc SKU của {{ $author->name }}..."
                    class="bs-sf-input"
                    aria-label="Tìm kiếm tác phẩm của tác giả"
                >

                <select name="dinh_dang" class="bs-sf-select" aria-label="Lọc theo định dạng">
                    <option value="">Tất cả định dạng</option>
                    @foreach ($formatOptions as $formatOption)
                        <option value="{{ $formatOption->value }}" @selected($selectedFormat === $formatOption->value)>
                            {{ $formatOption->label() }}
                        </option>
                    @endforeach
                </select>

                <select name="ngon_ngu" class="bs-sf-select" aria-label="Lọc theo ngôn ngữ">
                    <option value="">Tất cả ngôn ngữ</option>
                    <option value="vi" @selected($selectedLanguage === 'vi')>Tiếng Việt</option>
                    <option value="en" @selected($selectedLanguage === 'en')>Tiếng Anh</option>
                    <option value="other" @selected($selectedLanguage === 'other')>Ngôn ngữ khác</option>
                </select>

                <select name="sap_xep" class="bs-sf-select" aria-label="Sắp xếp kết quả">
                    <option value="moi_nhat" @selected($selectedSort === 'moi_nhat')>Mới cập nhật</option>
                    <option value="gia_thap" @selected($selectedSort === 'gia_thap')>Giá: Thấp đến Cao</option>
                    <option value="gia_cao" @selected($selectedSort === 'gia_cao')>Giá: Cao đến Thấp</option>
                    <option value="ten_az" @selected($selectedSort === 'ten_az')>Tên sách: A – Z</option>
                </select>

                <button type="submit" class="bs-sf-btn-accent">Lọc sách</button>

                @if ($hasActiveFilters)
                    <a href="{{ route('storefront.authors.show', $author) }}" class="bs-sf-btn-outline">Xóa bộ lọc</a>
                @endif
            </form>

            @if ($books->isEmpty())
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">Chưa có tác phẩm phù hợp</h2>
                    <p class="bs-sf-empty-copy">
                        @if ($hasActiveFilters)
                            Không tìm thấy tác phẩm nào của {{ $author->name }} khớp với bộ lọc hiện tại. Bạn có thể xóa bộ lọc để xem toàn bộ tác phẩm đang phát hành.
                        @else
                            Hiện chưa có tác phẩm nào của {{ $author->name }} đang mở bán trên Book_Store.
                        @endif
                    </p>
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

            @if ($collectionsList->isNotEmpty())
                <div class="bs-sf-related-section" aria-label="Bộ sưu tập liên quan">
                    @foreach ($collectionsList as $relatedCollection)
                        <x-storefront.collection-shelf
                            :collection="$relatedCollection"
                            :favorite-book-ids="$favIds"
                            :compact="true"
                        />
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endsection
