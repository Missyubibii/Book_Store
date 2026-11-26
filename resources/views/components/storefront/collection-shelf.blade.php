{{--
    Thành phần Kệ Bộ sưu tập Sách tái sử dụng (Storefront Collection Shelf — Liquid White)
    - Dùng chung trên Trang chủ, Danh mục sách, Trang Tác giả, Trang Nhà xuất bản và Chi tiết tác phẩm.
    - Tái sử dụng hoàn toàn `<x-storefront.book-card>` để đảm bảo đồng nhất bìa sách 3:4 và nút yêu thích AJAX.
    - Thiết kế tích hợp trực tiếp vào nhịp trang (không bọc thẻ lồng thẻ dư thừa).
--}}
@props([
    'collection',
    'favoriteBookIds' => [],
    'compact' => false,
])

@php
    $shelfBooks = collect();

    if ($collection !== null) {
        if ($collection->relationLoaded('books') && $collection->books->isNotEmpty()) {
            $shelfBooks = $collection->books;
        } elseif ($collection->relationLoaded('visibleItems') && $collection->visibleItems->isNotEmpty()) {
            $shelfBooks = $collection->visibleItems
                ->pluck('book')
                ->filter()
                ->values();
        } elseif ($collection->relationLoaded('items') && $collection->items->isNotEmpty()) {
            $shelfBooks = $collection->items
                ->filter(static fn ($item): bool => ! (bool) ($item->is_excluded ?? false))
                ->pluck('book')
                ->filter()
                ->values();
        }
    }

    $configuredMax = (int) ($collection->max_items ?? 8);
    $displayLimit = $compact
        ? min(4, $configuredMax > 0 ? $configuredMax : 4)
        : ($configuredMax > 0 ? $configuredMax : 8);

    $shelfBooks = $shelfBooks->take($displayLimit)->values();
    $favIds = (array) $favoriteBookIds;
@endphp

@if ($collection !== null)
    <div class="bs-sf-collection-shelf {{ $compact ? 'is-compact' : '' }}">
        <div class="bs-sf-collection-shelf-head">
            <div class="bs-sf-collection-shelf-copy">
                <div class="bs-sf-collection-shelf-title-row">
                    <h2 class="bs-sf-collection-shelf-title">{{ $collection->title }}</h2>
                    <span class="bs-sf-pill bs-sf-pill-neutral">{{ $shelfBooks->count() }} tác phẩm</span>
                </div>
                @if (filled($collection->description))
                    <p class="bs-sf-collection-shelf-desc">{{ $collection->description }}</p>
                @endif
            </div>

            <a href="{{ route('storefront.collections.show', $collection->slug) }}" class="bs-sf-btn-outline bs-sf-collection-shelf-cta">
                <span>Xem bộ sưu tập</span>
                <span aria-hidden="true">→</span>
            </a>
        </div>

        @if ($shelfBooks->isNotEmpty())
            <div class="bs-sf-book-grid">
                @foreach ($shelfBooks as $book)
                    <x-storefront.book-card :book="$book" :favorite-book-ids="$favIds" />
                @endforeach
            </div>
        @else
            <div class="bs-sf-empty-card">
                <p class="bs-sf-empty-copy">
                    Bộ sưu tập hiện đang được cập nhật thêm tác phẩm mở bán.
                </p>
            </div>
        @endif
    </div>
@endif
