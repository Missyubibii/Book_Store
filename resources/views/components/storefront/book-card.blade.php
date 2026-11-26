@props([
    'book',
    'favoriteBookIds' => [],
])

@php
    $lowestPrice = $book->lowestActivePriceVnd();
    $activeEditions = $book->relationLoaded('activeEditions') ? $book->activeEditions : $book->activeEditions()->get();
    $hasPrinted = $activeEditions->contains(static fn ($e): bool => $e->isPrinted());
    $hasEbook = $activeEditions->contains(static fn ($e): bool => $e->isEbook());
    $inStockPrinted = $activeEditions->contains(static fn ($e): bool => $e->isPrinted() && (int) $e->stock_quantity > 0);
    $isFavorited = in_array((int) $book->id, array_map('intval', (array) $favoriteBookIds), true);
    $primaryCategory = $book->relationLoaded('categories') ? $book->categories->first() : null;
@endphp

<article class="bs-sf-book-card">
    <div class="bs-sf-book-card-media">
        <a href="{{ route('storefront.books.show', $book) }}" class="bs-sf-book-cover-link" aria-label="Xem chi tiết {{ $book->title }}">
            @if ($book->coverUrl())
                <img
                    src="{{ $book->coverUrl() }}"
                    alt="Ảnh bìa {{ $book->title }}"
                    class="bs-sf-book-cover-img"
                    loading="lazy"
                >
            @else
                <div class="bs-sf-book-cover-placeholder" aria-hidden="true">
                    <span class="bs-sf-book-cover-monogram">{{ mb_strtoupper(mb_substr($book->title, 0, 2)) }}</span>
                    <span class="bs-sf-book-cover-caption">Book_Store</span>
                </div>
            @endif
        </a>

        @auth
            <form
                method="POST"
                action="{{ $isFavorited ? route('storefront.wishlist.destroy', $book, false) : route('storefront.wishlist.store', $book, false) }}"
                class="bs-sf-card-fav-form"
                data-sf-wishlist-form
                data-book-id="{{ $book->id }}"
                data-book-title="{{ $book->title }}"
                data-favorited="{{ $isFavorited ? 'true' : 'false' }}"
                data-store-url="{{ route('storefront.wishlist.store', $book, false) }}"
                data-destroy-url="{{ route('storefront.wishlist.destroy', $book, false) }}"
            >
                @csrf
                @if ($isFavorited)
                    @method('DELETE')
                @endif
                <button
                    type="submit"
                    class="bs-sf-card-fav-btn {{ $isFavorited ? 'is-favorited' : '' }}"
                    aria-pressed="{{ $isFavorited ? 'true' : 'false' }}"
                    aria-label="{{ $isFavorited ? 'Bỏ '.$book->title.' khỏi yêu thích' : 'Lưu '.$book->title.' vào yêu thích' }}"
                    title="{{ $isFavorited ? 'Đã lưu yêu thích (nhấn để bỏ)' : 'Lưu vào tủ sách yêu thích' }}"
                    data-sf-wishlist-btn
                >
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="{{ $isFavorited ? 'currentColor' : 'none' }}" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" data-sf-wishlist-icon>
                        <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>
                    </svg>
                </button>
            </form>
        @endauth
    </div>

    <div class="bs-sf-book-card-body">
        <div class="bs-sf-book-badges">
            @if ($book->is_featured)
                <span class="bs-sf-pill bs-sf-pill-accent">Tuyển chọn</span>
            @endif
            @if ($hasPrinted)
                <span class="bs-sf-pill bs-sf-pill-info">Sách in</span>
            @endif
            @if ($hasEbook)
                <span class="bs-sf-pill bs-sf-pill-success">eBook</span>
            @endif
            @if ($primaryCategory)
                <span class="bs-sf-pill bs-sf-pill-neutral">{{ $primaryCategory->name }}</span>
            @endif
        </div>

        <h3 class="bs-sf-book-title" title="{{ $book->title }}">
            <a href="{{ route('storefront.books.show', $book) }}">{{ $book->title }}</a>
        </h3>

        <p class="bs-sf-book-author">
            {{ $book->authors->isNotEmpty() ? $book->authors->pluck('name')->implode(', ') : 'Book_Store' }}
        </p>

        <div class="bs-sf-book-footer">
            <div class="bs-sf-book-price-block">
                @if ($lowestPrice !== null)
                    <span class="bs-sf-book-price">{{ \App\Support\Formatters::formatVnd($lowestPrice) }}</span>
                @endif
                <span class="bs-sf-book-stock-hint">
                    @if ($hasEbook && ! $hasPrinted)
                        Bản số eBook
                    @elseif ($inStockPrinted)
                        Còn sách in
                    @elseif ($hasEbook)
                        Còn bản eBook
                    @else
                        Tạm hết sách in
                    @endif
                </span>
            </div>

            <a href="{{ route('storefront.books.show', $book) }}" class="bs-sf-btn-card-detail">
                Chi tiết
            </a>
        </div>
    </div>
</article>
