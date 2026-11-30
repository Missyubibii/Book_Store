{{--
    Chi tiết Tác phẩm Sách Công khai (Storefront Book Detail — Module 3)
    - Entry point: GET /sach/{book:slug} (`storefront.books.show`)
    - Hiển thị thư viện ảnh tương tác (Vanilla JS), thông tin biên mục, các phiên bản Sách in & eBook đang bán (giá VNĐ),
      trạng thái tồn kho trung thực, nút Thêm vào giỏ hàng, nút Yêu thích và liên kết đọc thử công khai (PDF).
    - Không bao giờ hiển thị hoặc rò rỉ đường dẫn tệp nội dung đầy đủ eBook (`full_content_path`) hay dữ liệu chẩn đoán AI.
--}}
@extends('layouts.storefront')

@section('title', $book->title . ' — Book_Store')

@section('content')
    @php
        $galleryList = ($book->relationLoaded('images') && $book->images->isNotEmpty())
            ? $book->images->map(fn ($img) => ['url' => $img->url(), 'alt' => $img->alt_text ?? $book->title])->values()->all()
            : ($book->coverUrl() ? [['url' => $book->coverUrl(), 'alt' => 'Ảnh bìa '.$book->title]] : []);
        $totalGalleryCount = count($galleryList);
        $visibleThumbs = array_slice($galleryList, 0, 4);
        $hiddenGalleryCount = max(0, $totalGalleryCount - 4);
        $initialCover = $galleryList[0]['url'] ?? null;
        $initialAlt = $galleryList[0]['alt'] ?? ('Ảnh bìa '.$book->title);
        $favIds = $favoriteBookIds ?? [];
        $favorited = (bool) ($isFavorited ?? false);
        $langLabel = match ($book->language_code) {
            'vi' => 'Tiếng Việt',
            'en' => 'Tiếng Anh',
            default => 'Ngôn ngữ khác',
        };
    @endphp

    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <nav class="bs-sf-breadcrumb" aria-label="Đường dẫn vị trí">
                <a href="{{ route('home') }}">Trang chủ</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('storefront.books.index') }}">Danh mục sách</a>
                <span aria-hidden="true">/</span>
                <span>{{ $book->title }}</span>
            </nav>

            <div class="bs-sf-book-detail-layout">
                {{-- Cột trái: Ảnh bìa chính (contain) + Dải tối đa 4 ảnh thu nhỏ một hàng + Ô +N mở Lightbox --}}
                <div class="bs-sf-book-detail-media" data-sf-gallery data-sf-active-index="0">
                    <div class="bs-sf-book-detail-stage">
                        @if ($initialCover)
                            <button
                                type="button"
                                class="bs-sf-book-detail-cover-btn"
                                data-sf-main-cover-trigger
                                data-sf-lightbox-open="0"
                                aria-label="Phóng to thư viện ảnh {{ $book->title }}"
                            >
                                <img
                                    src="{{ $initialCover }}"
                                    alt="{{ $initialAlt }}"
                                    class="bs-sf-book-detail-cover"
                                    data-sf-main-cover
                                >
                            </button>
                        @else
                            <div class="bs-sf-book-detail-placeholder" aria-hidden="true">
                                <span>{{ mb_strtoupper(mb_substr($book->title, 0, 2)) }}</span>
                            </div>
                        @endif
                    </div>

                    @if ($totalGalleryCount > 1)
                        <div class="bs-sf-book-gallery-strip" role="list" aria-label="Thư viện ảnh sản phẩm">
                            @foreach ($visibleThumbs as $idx => $galleryImg)
                                <button
                                    type="button"
                                    class="bs-sf-book-gallery-btn"
                                    aria-pressed="{{ $idx === 0 ? 'true' : 'false' }}"
                                    data-sf-thumb-index="{{ $idx }}"
                                    data-sf-thumb-url="{{ $galleryImg['url'] }}"
                                    data-sf-thumb-alt="{{ $galleryImg['alt'] }}"
                                    aria-label="Xem ảnh {{ $idx + 1 }} của {{ $book->title }}"
                                >
                                    <img
                                        src="{{ $galleryImg['url'] }}"
                                        alt="{{ $galleryImg['alt'] }}"
                                        class="bs-sf-book-gallery-thumb"
                                        loading="lazy"
                                    >
                                </button>
                            @endforeach

                            @if ($hiddenGalleryCount > 0)
                                <button
                                    type="button"
                                    class="bs-sf-book-gallery-more"
                                    data-sf-lightbox-open="4"
                                    aria-label="Xem thêm {{ $hiddenGalleryCount }} hình ảnh khác (+{{ $hiddenGalleryCount }})"
                                    title="Xem toàn bộ {{ $totalGalleryCount }} hình ảnh sản phẩm"
                                >
                                    <span class="bs-sf-book-gallery-more-count">+{{ $hiddenGalleryCount }}</span>
                                    <span class="bs-sf-book-gallery-more-label">Xem thêm</span>
                                </button>
                            @endif
                        </div>
                    @endif
                </div>

                @if ($totalGalleryCount > 0)
                    {{-- Hộp thoại Lightbox xem toàn bộ hình ảnh sản phẩm (Hỗ trợ bàn phím Escape / ArrowLeft / ArrowRight & cảm ứng) --}}
                    <div
                        id="sf-book-lightbox"
                        class="bs-sf-lightbox bs-hidden"
                        role="dialog"
                        aria-modal="true"
                        aria-hidden="true"
                        aria-label="Thư viện hình ảnh {{ $book->title }}"
                        data-sf-lightbox
                        data-gallery-items='@json($galleryList)'
                    >
                        <div class="bs-sf-lightbox-backdrop" data-sf-lightbox-close aria-hidden="true"></div>
                        <div class="bs-sf-lightbox-dialog">
                            <div class="bs-sf-lightbox-header">
                                <div class="bs-sf-lightbox-meta">
                                    <strong class="bs-sf-lightbox-title">{{ $book->title }}</strong>
                                    <span class="bs-sf-lightbox-counter" data-sf-lightbox-counter>1 / {{ $totalGalleryCount }}</span>
                                </div>
                                <button
                                    type="button"
                                    class="bs-sf-lightbox-close"
                                    data-sf-lightbox-close
                                    aria-label="Đóng thư viện ảnh"
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="M18 6 6 18"/><path d="m6 6 12 12"/>
                                    </svg>
                                </button>
                            </div>

                            <div class="bs-sf-lightbox-stage">
                                @if ($totalGalleryCount > 1)
                                    <button
                                        type="button"
                                        class="bs-sf-lightbox-nav is-prev"
                                        data-sf-lightbox-prev
                                        aria-label="Ảnh trước"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="m15 18-6-6 6-6"/>
                                        </svg>
                                    </button>
                                @endif

                                <div class="bs-sf-lightbox-figure">
                                    <img
                                        src="{{ $initialCover }}"
                                        alt="{{ $initialAlt }}"
                                        class="bs-sf-lightbox-img"
                                        data-sf-lightbox-img
                                    >
                                </div>

                                @if ($totalGalleryCount > 1)
                                    <button
                                        type="button"
                                        class="bs-sf-lightbox-nav is-next"
                                        data-sf-lightbox-next
                                        aria-label="Ảnh tiếp theo"
                                    >
                                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="m9 18 6-6-6-6"/>
                                        </svg>
                                    </button>
                                @endif
                            </div>

                            @if ($totalGalleryCount > 1)
                                <div class="bs-sf-lightbox-thumbs" role="list" aria-label="Danh sách toàn bộ hình ảnh">
                                    @foreach ($galleryList as $idx => $galleryImg)
                                        <button
                                            type="button"
                                            class="bs-sf-lightbox-thumb-btn"
                                            data-sf-lightbox-thumb="{{ $idx }}"
                                            aria-pressed="{{ $idx === 0 ? 'true' : 'false' }}"
                                            aria-label="Chọn ảnh {{ $idx + 1 }} / {{ $totalGalleryCount }}"
                                        >
                                            <img
                                                src="{{ $galleryImg['url'] }}"
                                                alt="{{ $galleryImg['alt'] }}"
                                                class="bs-sf-lightbox-thumb-img"
                                                loading="lazy"
                                            >
                                        </button>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                {{-- Cột phải: Thông tin tác phẩm, Yêu thích & Danh sách phiên bản mua hàng --}}
                <div class="bs-sf-book-detail-info">
                    <div class="bs-sf-detail-top-bar">
                        <div class="bs-sf-book-badges">
                            @foreach ($book->categories as $category)
                                <a href="{{ route('storefront.books.index', ['the_loai' => $category->slug]) }}" class="bs-sf-pill bs-sf-pill-neutral">
                                    {{ $category->name }}
                                </a>
                            @endforeach
                            @if ($book->relationLoaded('tags'))
                                @foreach ($book->tags as $tag)
                                    <span class="bs-sf-pill bs-sf-pill-info">#{{ $tag->name }}</span>
                                @endforeach
                            @endif
                        </div>

                        @auth
                            <form
                                method="POST"
                                action="{{ $favorited ? route('storefront.wishlist.destroy', $book, false) : route('storefront.wishlist.store', $book, false) }}"
                                data-sf-wishlist-form
                                data-book-id="{{ $book->id }}"
                                data-book-title="{{ $book->title }}"
                                data-favorited="{{ $favorited ? 'true' : 'false' }}"
                                data-store-url="{{ route('storefront.wishlist.store', $book, false) }}"
                                data-destroy-url="{{ route('storefront.wishlist.destroy', $book, false) }}"
                            >
                                @csrf
                                @if ($favorited)
                                    @method('DELETE')
                                @endif
                                <button
                                    type="submit"
                                    class="bs-sf-fav-toggle-btn {{ $favorited ? 'is-favorited' : '' }}"
                                    aria-pressed="{{ $favorited ? 'true' : 'false' }}"
                                    aria-label="{{ $favorited ? 'Bỏ '.$book->title.' khỏi yêu thích' : 'Lưu '.$book->title.' vào yêu thích' }}"
                                    data-sf-wishlist-btn
                                >
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="{{ $favorited ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" data-sf-wishlist-icon>
                                        <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
                                    </svg>
                                    <span data-sf-wishlist-label>{{ $favorited ? 'Đã lưu yêu thích' : 'Lưu yêu thích' }}</span>
                                </button>
                            </form>
                        @else
                            <a href="{{ route('login') }}" class="bs-sf-fav-toggle-btn">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
                                </svg>
                                <span>Lưu yêu thích</span>
                            </a>
                        @endauth
                    </div>

                    <h1 class="bs-sf-detail-title">{{ $book->title }}</h1>
                    @if ($book->subtitle)
                        <p class="bs-sf-detail-subtitle">{{ $book->subtitle }}</p>
                    @endif

                    <dl class="bs-sf-meta-list">
                        <div>
                            <dt>Tác giả</dt>
                            <dd>
                                @if ($book->authors->isNotEmpty())
                                    @foreach ($book->authors as $author)
                                        <a href="{{ route('storefront.authors.show', $author) }}" class="bs-sf-meta-link">{{ $author->name }}</a>@if (! $loop->last), @endif
                                    @endforeach
                                @else
                                    Đang cập nhật
                                @endif
                            </dd>
                        </div>
                        <div>
                            <dt>Nhà xuất bản</dt>
                            <dd>
                                @if ($book->publisher)
                                    <a href="{{ route('storefront.publishers.show', $book->publisher) }}" class="bs-sf-meta-link">{{ $book->publisher->name }}</a>
                                @else
                                    Đang cập nhật
                                @endif
                            </dd>
                        </div>
                        @if ($book->publication_year)
                            <div>
                                <dt>Năm xuất bản</dt>
                                <dd>{{ $book->publication_year }}</dd>
                            </div>
                        @endif
                        <div>
                            <dt>Ngôn ngữ</dt>
                            <dd>{{ $langLabel }}</dd>
                        </div>
                    </dl>

                    @if (isset($bookCollections) && $bookCollections->isNotEmpty())
                        <div class="bs-sf-book-collections-bar" aria-label="Bộ sưu tập chứa tác phẩm này">
                            <span class="bs-sf-book-collections-label">Xuất hiện trong bộ sưu tập:</span>
                            @foreach ($bookCollections as $collectionItem)
                                <a
                                    href="{{ route('storefront.collections.show', $collectionItem->slug) }}"
                                    class="bs-sf-collection-pill-link"
                                >
                                    {{ $collectionItem->title }}
                                </a>
                            @endforeach
                        </div>
                    @endif

                    @if ($book->summary)
                        <p class="bs-sf-detail-summary">{{ $book->summary }}</p>
                    @endif

                    <h2 class="bs-sf-editions-heading">Chọn phiên bản &amp; Đặt mua</h2>
                    <div class="bs-sf-editions-list">
                        @foreach ($book->activeEditions as $edition)
                            @php
                                $isPrinted = $edition->isPrinted();
                                $stockQty = (int) $edition->stock_quantity;
                                $canPurchase = $isPrinted && $stockQty > 0;
                                $maxOrderQty = $isPrinted ? max(1, min(99, $stockQty)) : 1;
                            @endphp
                            <div class="bs-sf-edition-item" data-edition-id="{{ $edition->id }}">
                                <div class="bs-sf-edition-main">
                                    <div class="bs-sf-book-badges">
                                        <span class="bs-sf-pill {{ $edition->isEbook() ? 'bs-sf-pill-success' : 'bs-sf-pill-info' }}">
                                            {{ $edition->format->label() }}
                                        </span>
                                        <strong>{{ $edition->edition_label }}</strong>
                                        @if ($isPrinted)
                                            @if ($stockQty > 0)
                                                <span class="bs-sf-stock-pill is-in-stock">Còn hàng ({{ $stockQty }} cuốn)</span>
                                            @else
                                                <span class="bs-sf-stock-pill is-out-of-stock">Tạm hết hàng (0 cuốn)</span>
                                            @endif
                                        @else
                                            <span class="bs-sf-stock-pill is-out-of-stock">Tạm hoãn mở bán eBook · Hiện chỉ hỗ trợ đặt mua sách in vật lý</span>
                                        @endif
                                    </div>

                                    <p class="bs-sf-edition-specs">
                                        SKU: {{ $edition->sku }}
                                        @if ($edition->isbn)
                                            · ISBN: {{ $edition->isbn }}
                                        @endif
                                        @if ($edition->page_count)
                                            · {{ $edition->page_count }} trang
                                        @endif
                                        @if ($isPrinted && $edition->cover_type)
                                            · {{ $edition->cover_type }}
                                        @endif
                                        @if ($edition->isEbook() && $edition->ebook_file_format)
                                            · Định dạng {{ $edition->ebook_file_format }}
                                        @endif
                                    </p>
                                </div>

                                <div class="bs-sf-edition-price-col">
                                    <div class="bs-sf-edition-price-wrap">
                                        <span class="bs-sf-book-price">{{ $edition->formattedPrice() }}</span>
                                        @if ($edition->formattedCompareAtPrice())
                                            <span class="bs-sf-compare-price">{{ $edition->formattedCompareAtPrice() }}</span>
                                        @endif
                                    </div>

                                    <div class="bs-sf-edition-actions">
                                        @if ($edition->previewUrl())
                                            <a href="{{ $edition->previewUrl() }}" target="_blank" rel="noopener" class="bs-sf-btn-outline-inline">
                                                Đọc thử (PDF)
                                            </a>
                                        @endif

                                        @if ($canPurchase)
                                            <form method="POST" action="{{ route('storefront.cart.store') }}" class="bs-sf-add-cart-form">
                                                @csrf
                                                <input type="hidden" name="book_edition_id" value="{{ $edition->id }}">
                                                @if ($isPrinted)
                                                    <label for="qty-edition-{{ $edition->id }}" class="bs-sr-only">Số lượng</label>
                                                    <input
                                                        type="number"
                                                        id="qty-edition-{{ $edition->id }}"
                                                        name="quantity"
                                                        value="1"
                                                        min="1"
                                                        max="{{ $maxOrderQty }}"
                                                        class="bs-sf-qty-input"
                                                        aria-label="Số lượng cho {{ $edition->edition_label }}"
                                                    >
                                                @else
                                                    <input type="hidden" name="quantity" value="1">
                                                @endif
                                                <button type="submit" class="bs-sf-btn-accent-inline">
                                                    Thêm vào giỏ
                                                </button>
                                            </form>
                                        @elseif ($edition->isEbook())
                                            <button type="button" class="bs-sf-btn-disabled-inline" disabled aria-disabled="true" title="Hiện chỉ hỗ trợ đặt mua sách in vật lý">
                                                Tạm hoãn mở bán eBook
                                            </button>
                                        @else
                                            <button type="button" class="bs-sf-btn-disabled-inline" disabled aria-disabled="true">
                                                Tạm hết hàng
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>

            @if ($book->description)
                <div class="bs-sf-description-card">
                    <h2 class="bs-sf-editions-heading">Giới thiệu tác phẩm</h2>
                    <div class="bs-sf-description-body">{!! nl2br(e($book->description)) !!}</div>
                </div>
            @endif

            @if (isset($relatedBooks) && $relatedBooks->isNotEmpty())
                <div class="bs-sf-related-section">
                    <h2 class="bs-sf-editions-heading">Sách liên quan cùng danh mục</h2>
                    <div class="bs-sf-book-grid">
                        @foreach ($relatedBooks as $related)
                            <x-storefront.book-card :book="$related" :favorite-book-ids="$favIds" />
                        @endforeach
                    </div>
                </div>
            @endif
        </div>
    </section>
@endsection
