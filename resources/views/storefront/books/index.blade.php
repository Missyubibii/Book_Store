{{--
    Danh mục Sách Công khai cho Độc giả (Storefront Public Catalog — Module 3)
    - Entry point: GET /sach (`storefront.books.index`)
    - Chỉ hiển thị tác phẩm đã phát hành (`published`) có ít nhất một phiên bản đang mở bán (`active`).
    - Hỗ trợ tìm kiếm (tiêu đề Việt/Anh, tác giả, ISBN, SKU), lọc thể loại cha/con, định dạng, ngôn ngữ, khoảng giá VNĐ và sắp xếp.
--}}
@extends('layouts.storefront')

@section('title', 'Danh mục sách — Book_Store')

@section('content')
    @php
        $hasActiveFilters = $search !== ''
            || $selectedCategorySlug !== ''
            || $selectedFormat !== ''
            || ($selectedLanguage ?? '') !== ''
            || ($minPrice ?? null) !== null
            || ($maxPrice ?? null) !== null
            || ($selectedSort ?? 'moi_nhat') !== 'moi_nhat';
        $favIds = $favoriteBookIds ?? [];
    @endphp

    <section class="bs-sf-section">
        <div class="bs-sf-container">
            <div class="bs-sf-catalog-head">
                <div>
                    <h1 class="bs-sf-section-title">Danh mục sách Book_Store</h1>
                    <p class="bs-sf-section-subtitle">
                        Khám phá các đầu sách in và eBook chính hãng với thông tin biên mục rõ ràng và giá niêm yết VNĐ.
                    </p>
                </div>
            </div>

            {{-- Dải điều hướng nhanh theo thể loại cha/con --}}
            @if (isset($parentCategories) && $parentCategories->isNotEmpty())
                <nav class="bs-sf-category-pill-bar" aria-label="Điều hướng nhanh theo thể loại">
                    <a
                        href="{{ route('storefront.books.index', array_filter(['search' => $search, 'dinh_dang' => $selectedFormat, 'ngon_ngu' => $selectedLanguage ?? ''])) }}"
                        class="bs-sf-cat-pill {{ $selectedCategorySlug === '' ? 'is-active' : '' }}"
                    >
                        Tất cả thể loại
                    </a>
                    @foreach ($parentCategories as $parentCat)
                        <a
                            href="{{ route('storefront.books.index', array_filter(['the_loai' => $parentCat->slug, 'search' => $search, 'dinh_dang' => $selectedFormat, 'ngon_ngu' => $selectedLanguage ?? ''])) }}"
                            class="bs-sf-cat-pill {{ $selectedCategorySlug === $parentCat->slug ? 'is-active' : '' }}"
                        >
                            {{ $parentCat->name }}
                        </a>
                    @endforeach
                </nav>
            @endif

            {{-- Biểu mẫu tìm kiếm, lọc và sắp xếp toàn diện --}}
            <form method="GET" action="{{ route('storefront.books.index') }}" class="bs-sf-catalog-filter" aria-label="Bộ lọc danh mục sách">
                <input
                    type="search"
                    name="search"
                    value="{{ $search }}"
                    placeholder="Tìm tên sách, tác giả, ISBN hoặc SKU..."
                    class="bs-sf-input"
                    aria-label="Tìm kiếm sách"
                >

                <select name="the_loai" class="bs-sf-select" aria-label="Lọc theo thể loại">
                    <option value="">Tất cả thể loại</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->slug }}" @selected($selectedCategorySlug === $category->slug)>
                            {{ $category->parent ? $category->parent->name.' › '.$category->name : $category->name }}
                        </option>
                    @endforeach
                </select>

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
                    <option value="vi" @selected(($selectedLanguage ?? '') === 'vi')>Tiếng Việt</option>
                    <option value="en" @selected(($selectedLanguage ?? '') === 'en')>Tiếng Anh</option>
                    <option value="other" @selected(($selectedLanguage ?? '') === 'other')>Ngôn ngữ khác</option>
                </select>

                <input
                    type="number"
                    name="gia_tu"
                    min="0"
                    step="1000"
                    value="{{ $minPrice }}"
                    placeholder="Giá từ (₫)"
                    class="bs-sf-input bs-sf-input-price"
                    aria-label="Giá tối thiểu (VNĐ)"
                >

                <input
                    type="number"
                    name="gia_den"
                    min="0"
                    step="1000"
                    value="{{ $maxPrice }}"
                    placeholder="Giá đến (₫)"
                    class="bs-sf-input bs-sf-input-price"
                    aria-label="Giá tối đa (VNĐ)"
                >

                <select name="sap_xep" class="bs-sf-select" aria-label="Sắp xếp kết quả">
                    <option value="moi_nhat" @selected(($selectedSort ?? 'moi_nhat') === 'moi_nhat')>Mới cập nhật</option>
                    <option value="gia_thap" @selected(($selectedSort ?? '') === 'gia_thap')>Giá: Thấp đến Cao</option>
                    <option value="gia_cao" @selected(($selectedSort ?? '') === 'gia_cao')>Giá: Cao đến Thấp</option>
                    <option value="ten_az" @selected(($selectedSort ?? '') === 'ten_az')>Tên sách: A – Z</option>
                    <option value="nam_xb" @selected(($selectedSort ?? '') === 'nam_xb')>Năm xuất bản mới</option>
                </select>

                <button type="submit" class="bs-sf-btn-accent">Lọc sách</button>

                @if ($hasActiveFilters)
                    <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">Xóa bộ lọc</a>
                @endif
            </form>

            @if ($books->isEmpty())
                <div class="bs-sf-empty-card">
                    <h2 class="bs-sf-empty-title">Chưa có đầu sách phù hợp</h2>
                    <p class="bs-sf-empty-copy">
                        Hiện chưa có tác phẩm nào khớp với bộ lọc bạn chọn. Bạn có thể xóa bộ lọc hoặc quay lại sau khi danh mục được cập nhật.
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
        </div>
    </section>
@endsection
