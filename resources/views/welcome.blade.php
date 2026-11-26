{{--
    Trang chủ Công khai Hiệu sách Book_Store (iOS 27 Inspired Editorial Homepage — Liquid White)
    - Entry point: GET / (route 'home') -> HomeController::__invoke -> View 'welcome'
    - Phong cách: "Book_Store — Liquid White" (Nền trắng #FFFFFF, bề mặt #F5F5F7, chữ đậm #1D1D1F, nhấn xanh rừng #1E4D3B)
    - Quy tắc thiết kế & dữ liệu:
      + Trải nghiệm hiệu sách biên tập hiện đại cả khi có sách đã phát hành lẫn khi danh mục công khai đang trống.
      + Tuyệt đối không bịa đặt sản phẩm, giá bán, giảm giá, tồn kho hay đánh giá; không phơi bày thuật ngữ nội bộ hệ thống.
--}}
@extends('layouts.storefront')

@section('title', 'Book_Store — Không gian Sách in & Ấn phẩm Số')

@section('content')
    @php
        $initialQuery = trim((string) request()->query('tu-khoa', ''));
        $hasPublishedBooks = ($publishedBooksCount ?? 0) > 0;
        $featuredList = $featuredBooks ?? collect();
        $recentList = $recentBooks ?? collect();
        $showcaseList = $heroShowcaseBooks ?? collect();
        $parentCatList = $parentCategories ?? collect();
        $categoryList = $activeCategories ?? collect();
        $tagList = $curatedTags ?? collect();
        $searchList = $searchResults ?? collect();
        $collectionShelves = $homepageCollections ?? collect();
        $favIds = $favoriteBookIds ?? [];
        $viCount = (int) ($vietnameseBooksCount ?? 0);
        $enCount = (int) ($englishBooksCount ?? 0);

        $defaultEditorialThemes = [
            ['name' => 'Tiểu thuyết', 'slug' => 'tieu-thuyet'],
            ['name' => 'Truyện ngắn', 'slug' => 'truyen-ngan'],
            ['name' => 'Quản trị & Lãnh đạo', 'slug' => 'quan-tri-kinh-doanh'],
            ['name' => 'Tài chính cá nhân', 'slug' => 'tai-chinh-dau-tu'],
            ['name' => 'Lập trình & Phần mềm', 'slug' => 'lap-trinh-phan-mem'],
            ['name' => 'Trí tuệ nhân tạo', 'slug' => 'tri-tue-nhan-tao-du-lieu'],
            ['name' => 'Tâm lý học', 'slug' => 'tam-ly-hoc-ung-dung'],
            ['name' => 'Kỹ năng sống', 'slug' => 'ky-nang-song-phat-trien-ban-than'],
            ['name' => 'Văn học thiếu nhi', 'slug' => 'van-hoc-thieu-nhi'],
            ['name' => 'Kinh điển thế giới', 'slug' => 'tac-pham-kinh-dien'],
        ];
    @endphp

    {{-- ==================== A. EDITORIAL HERO & INTEGRATED SEARCH ==================== --}}
    <section class="bs-sf-hero" aria-labelledby="storefront-hero-title">
        <div class="bs-sf-container bs-sf-hero-grid">
            <div class="bs-sf-hero-main">
                <h1 id="storefront-hero-title" class="bs-sf-hero-title">
                    Hiệu sách Book_Store — Không gian Sách in &amp; Ấn phẩm Số
                </h1>

                <p class="bs-sf-hero-lead">
                    Khám phá các tác phẩm văn học, kinh tế, công nghệ, tâm lý và thiếu nhi bằng tiếng Việt cùng ấn phẩm tiếng Anh nguyên bản — phục vụ đồng thời bản in giấy truyền thống và eBook bản quyền gắn với tài khoản độc giả.
                </p>

                {{-- Thanh tìm kiếm trung tâm (Command Search Bar) --}}
                <div id="tim-kiem-sach" class="bs-sf-search-block">
                    <form
                        method="GET"
                        action="{{ route('home') }}#tim-kiem-sach"
                        class="bs-sf-search-form"
                        role="search"
                        aria-label="Tìm kiếm ấn phẩm tại Book_Store"
                        data-storefront-search
                        data-initial-query="{{ $initialQuery }}"
                    >
                        <label for="sf-book-search" class="bs-sr-only">Tìm kiếm tên sách, tác giả, ISBN hoặc định dạng</label>
                        <div class="bs-sf-search-input-wrap">
                            <span class="bs-sf-search-icon" aria-hidden="true">
                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.85" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <circle cx="11" cy="11" r="8"/>
                                    <path d="m21 21-4.3-4.3"/>
                                </svg>
                            </span>
                            <input
                                id="sf-book-search"
                                name="tu-khoa"
                                type="search"
                                class="bs-sf-search-input"
                                value="{{ $initialQuery }}"
                                placeholder="Tìm tên sách, tác giả, ISBN hoặc ấn phẩm eBook..."
                                autocomplete="off"
                            >
                        </div>
                        <button type="submit" class="bs-sf-btn-accent bs-sf-search-submit">
                            Tìm sách
                        </button>
                    </form>

                    {{-- Gợi ý điều hướng nhanh ngay dưới thanh tìm kiếm --}}
                    <div class="bs-sf-quick-links-bar" aria-label="Lối tắt khám phá nhanh">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-quick-chip">Tất cả ấn phẩm</a>
                        <a href="{{ route('storefront.books.index', ['dinh_dang' => 'printed']) }}" class="bs-sf-quick-chip">Sách in</a>
                        <a href="{{ route('storefront.books.index', ['dinh_dang' => 'ebook']) }}" class="bs-sf-quick-chip">eBook bản quyền</a>
                        <a href="{{ route('storefront.books.index', ['ngon_ngu' => 'vi']) }}" class="bs-sf-quick-chip">Sách Tiếng Việt</a>
                        <a href="{{ route('storefront.books.index', ['ngon_ngu' => 'en']) }}" class="bs-sf-quick-chip">Sách Tiếng Anh</a>
                    </div>

                    <div
                        class="bs-sf-search-status {{ $initialQuery !== '' ? '' : 'bs-hidden' }}"
                        data-search-feedback
                        aria-live="polite"
                    >
                        <p class="bs-sf-status-text" data-search-message>
                            @if ($initialQuery !== '')
                                @if (! $hasPublishedBooks)
                                    Chưa có kết quả cho từ khóa "{{ $initialQuery }}" vì danh mục ấn phẩm đang được chuẩn bị và chưa mở bán đầu sách.
                                @elseif ($searchList->isEmpty())
                                    Không tìm thấy tác phẩm đã phát hành nào khớp với từ khóa "{{ $initialQuery }}".
                                @else
                                    Tìm thấy {{ $searchList->count() }} tác phẩm đã phát hành khớp với từ khóa "{{ $initialQuery }}".
                                @endif
                            @endif
                        </p>
                    </div>
                </div>

                {{-- Điều hướng hành động chính & Trạng thái độc giả --}}
                @auth
                    <div class="bs-sf-reader-banner" role="region" aria-label="Trạng thái độc giả đang đăng nhập">
                        <div class="bs-sf-reader-copy">
                            <p class="bs-sf-reader-greeting">
                                Xin chào, <strong>{{ $currentUser->name }}</strong>
                            </p>
                            <p class="bs-sf-reader-email">
                                <span>{{ $currentUser->email }}</span>
                            </p>
                        </div>

                        <div class="bs-sf-reader-actions">
                            <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent-sm">
                                Mở danh mục sách
                            </a>
                            @if ($needsEmailVerification)
                                <a href="{{ route('verification.notice') }}" class="bs-sf-btn-outline-sm">
                                    Xác thực địa chỉ email
                                </a>
                            @else
                                <a href="{{ route('storefront.wishlist.index') }}" class="bs-sf-btn-outline-sm">
                                    Tủ sách yêu thích
                                </a>
                            @endif
                            <form method="POST" action="{{ route('logout') }}" data-auth-form>
                                @csrf
                                <button type="submit" class="bs-sf-btn-outline-sm" data-loading-text="Đang đăng xuất...">
                                    <span data-submit-label>Đăng xuất tài khoản</span>
                                </button>
                            </form>
                        </div>
                    </div>
                @else
                    <div class="bs-sf-hero-cta-row">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">
                            Khám phá danh mục sách
                        </a>
                        <a href="{{ route('register') }}" class="bs-sf-btn-outline">
                            Mở tài khoản độc giả
                        </a>
                        <a href="{{ route('login') }}" class="bs-sf-text-link">
                            Đăng nhập tài khoản
                        </a>
                    </div>
                @endauth
            </div>

            {{-- Cột phải Hero: Trưng bày bìa sách thật (khi đã có sách phát hành) HOẶC Bố cục Ấn bản Biên tập (khi danh mục đang trống) --}}
            <aside class="bs-sf-hero-showcase" aria-label="Không gian trưng bày ấn phẩm tiêu điểm">
                @if ($hasPublishedBooks && $showcaseList->isNotEmpty())
                    <div class="bs-sf-showcase-head">
                        <h2 class="bs-sf-showcase-heading">Ấn phẩm tiêu điểm</h2>
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-showcase-more">Xem tất cả</a>
                    </div>

                    <div class="bs-sf-showcase-stack">
                        @foreach ($showcaseList as $spotBook)
                            @php
                                $spotPrice = $spotBook->lowestActivePriceVnd();
                                $spotAuthors = $spotBook->authors->isNotEmpty()
                                    ? $spotBook->authors->pluck('name')->implode(', ')
                                    : 'Book_Store';
                            @endphp
                            <a href="{{ route('storefront.books.show', $spotBook) }}" class="bs-sf-showcase-card">
                                <div class="bs-sf-showcase-cover">
                                    @if ($spotBook->coverUrl())
                                        <img src="{{ $spotBook->coverUrl() }}" alt="Ảnh bìa {{ $spotBook->title }}" loading="lazy">
                                    @else
                                        <div class="bs-sf-showcase-monogram" aria-hidden="true">
                                            {{ mb_strtoupper(mb_substr($spotBook->title, 0, 2)) }}
                                        </div>
                                    @endif
                                </div>
                                <div class="bs-sf-showcase-meta">
                                    <h3 class="bs-sf-showcase-title">{{ $spotBook->title }}</h3>
                                    <p class="bs-sf-showcase-author">{{ $spotAuthors }}</p>
                                    @if ($spotPrice !== null)
                                        <span class="bs-sf-showcase-price">{{ \App\Support\Formatters::formatVnd($spotPrice) }}</span>
                                    @endif
                                </div>
                            </a>
                        @endforeach
                    </div>
                @else
                    {{-- Bố cục Tập sách Biên tập Trang nhã (Editorial Folio Composition — không bịa sản phẩm hay giá bán) --}}
                    <div class="bs-sf-folio-stage">
                        <div class="bs-sf-folio-header">
                            <h2 class="bs-sf-showcase-heading">Tủ sách Biên tập Book_Store</h2>
                            <p class="bs-sf-folio-subcopy">
                                Chọn chuyên mục để duyệt sách in truyền thống và ấn phẩm eBook kèm bản đọc thử PDF.
                            </p>
                        </div>

                        <div class="bs-sf-folio-volumes">
                            <a href="{{ route('storefront.books.index', ['the_loai' => 'van-hoc']) }}" class="bs-sf-folio-card is-primary-folio">
                                <span class="bs-sf-folio-spine" aria-hidden="true"></span>
                                <div class="bs-sf-folio-content">
                                    <h3 class="bs-sf-folio-title">Văn học &amp; Tiểu thuyết</h3>
                                    <p class="bs-sf-folio-desc">Tác phẩm văn học Việt Nam hiện đại, truyện ngắn và văn học kinh điển thế giới.</p>
                                </div>
                                <span class="bs-sf-folio-arrow" aria-hidden="true">→</span>
                            </a>

                            <a href="{{ route('storefront.books.index', ['the_loai' => 'kinh-te']) }}" class="bs-sf-folio-card">
                                <span class="bs-sf-folio-spine" aria-hidden="true"></span>
                                <div class="bs-sf-folio-content">
                                    <h3 class="bs-sf-folio-title">Kinh tế &amp; Công nghệ</h3>
                                    <p class="bs-sf-folio-desc">Quản trị, tài chính cá nhân, kỹ thuật phần mềm và trí tuệ nhân tạo.</p>
                                </div>
                                <span class="bs-sf-folio-arrow" aria-hidden="true">→</span>
                            </a>

                            <a href="{{ route('storefront.books.index', ['ngon_ngu' => 'en']) }}" class="bs-sf-folio-card">
                                <span class="bs-sf-folio-spine" aria-hidden="true"></span>
                                <div class="bs-sf-folio-content">
                                    <h3 class="bs-sf-folio-title">Ấn phẩm Tiếng Anh &amp; eBook</h3>
                                    <p class="bs-sf-folio-desc">Giữ nguyên nhan đề gốc tiếng Anh, hỗ trợ bản đọc thử PDF trực tuyến.</p>
                                </div>
                                <span class="bs-sf-folio-arrow" aria-hidden="true">→</span>
                            </a>
                        </div>
                    </div>
                @endif
            </aside>
        </div>
    </section>

    {{-- ==================== B. EXPLORE BY CATEGORY (BENTO TAXONOMY) ==================== --}}
    <section id="kham-pha-the-loai" class="bs-sf-section bs-sf-section-tinted" aria-labelledby="explore-category-heading">
        <div class="bs-sf-container">
            <div class="bs-sf-section-head bs-sf-section-head-split">
                <div>
                    <h2 id="explore-category-heading" class="bs-sf-section-title">Khám phá theo chuyên mục</h2>
                    <p class="bs-sf-section-subtitle">
                        Duyệt nhanh các nhóm chủ đề chính và nhánh thể loại chuyên sâu trong danh mục Book_Store.
                    </p>
                </div>
                <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                    Mở bộ lọc danh mục
                </a>
            </div>

            @if ($parentCatList->isNotEmpty())
                <div class="bs-sf-category-bento">
                    @foreach ($parentCatList as $parentCat)
                        <article class="bs-sf-bento-tile">
                            <div class="bs-sf-bento-top">
                                <h3 class="bs-sf-bento-title">
                                    <a href="{{ route('storefront.books.index', ['the_loai' => $parentCat->slug]) }}">
                                        {{ $parentCat->name }}
                                    </a>
                                </h3>
                                @if ((int) ($parentCat->published_books_count ?? 0) > 0)
                                    <span class="bs-sf-bento-count">{{ (int) $parentCat->published_books_count }} tác phẩm</span>
                                @endif
                            </div>

                            @if ($parentCat->description)
                                <p class="bs-sf-bento-desc">{{ $parentCat->description }}</p>
                            @endif

                            @if ($parentCat->relationLoaded('children') && $parentCat->children->isNotEmpty())
                                <div class="bs-sf-bento-children">
                                    @foreach ($parentCat->children->take(4) as $childCat)
                                        <a
                                            href="{{ route('storefront.books.index', ['the_loai' => $childCat->slug]) }}"
                                            class="bs-sf-bento-child-chip"
                                        >
                                            {{ $childCat->name }}
                                        </a>
                                    @endforeach
                                </div>
                            @endif

                            <div class="bs-sf-bento-footer">
                                <a href="{{ route('storefront.books.index', ['the_loai' => $parentCat->slug]) }}" class="bs-sf-bento-link">
                                    Duyệt chuyên mục {{ $parentCat->name }} →
                                </a>
                            </div>
                        </article>
                    @endforeach
                </div>
            @elseif ($categoryList->isNotEmpty())
                <div class="bs-sf-category-chip-grid">
                    @foreach ($categoryList as $cat)
                        <a href="{{ route('storefront.books.index', ['the_loai' => $cat->slug]) }}" class="bs-sf-category-chip">
                            <span class="bs-sf-category-chip-name">{{ $cat->name }}</span>
                            @if ((int) ($cat->published_books_count ?? 0) > 0)
                                <span class="bs-sf-category-chip-count">{{ (int) $cat->published_books_count }} sách</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @else
                <div class="bs-sf-category-chip-grid">
                    <a href="{{ route('storefront.books.index', ['the_loai' => 'van-hoc']) }}" class="bs-sf-category-chip">
                        <span class="bs-sf-category-chip-name">Văn học &amp; Tiểu thuyết</span>
                    </a>
                    <a href="{{ route('storefront.books.index', ['the_loai' => 'kinh-te']) }}" class="bs-sf-category-chip">
                        <span class="bs-sf-category-chip-name">Kinh tế &amp; Quản trị</span>
                    </a>
                    <a href="{{ route('storefront.books.index', ['the_loai' => 'cong-nghe-thong-tin']) }}" class="bs-sf-category-chip">
                        <span class="bs-sf-category-chip-name">Công nghệ thông tin</span>
                    </a>
                    <a href="{{ route('storefront.books.index', ['the_loai' => 'tam-ly-ky-nang-song']) }}" class="bs-sf-category-chip">
                        <span class="bs-sf-category-chip-name">Tâm lý &amp; Kỹ năng sống</span>
                    </a>
                    <a href="{{ route('storefront.books.index', ['the_loai' => 'thieu-nhi']) }}" class="bs-sf-category-chip">
                        <span class="bs-sf-category-chip-name">Sách Thiếu nhi</span>
                    </a>
                </div>
            @endif
        </div>
    </section>

    {{-- ==================== C & D. FEATURED & NEWLY PUBLISHED BOOKS ==================== --}}
    <section id="khong-gian-kham-pha" class="bs-sf-section" aria-labelledby="discovery-heading">
        <div class="bs-sf-container">
            <div class="bs-sf-section-head bs-sf-section-head-split">
                <div>
                    <h2 id="discovery-heading" class="bs-sf-section-title">Khám phá ấn phẩm tại Book_Store</h2>
                    <p class="bs-sf-section-subtitle">
                        Tuyển chọn các tác phẩm sách in và eBook bản quyền với thông tin biên mục xác thực và bản đọc thử PDF công khai.
                    </p>
                </div>
                @if ($hasPublishedBooks)
                    <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                        Xem toàn bộ ({{ number_format($publishedBooksCount, 0, ',', '.') }} tác phẩm)
                    </a>
                @endif
            </div>

            @if ($initialQuery !== '' && $searchList->isNotEmpty())
                <div class="bs-sf-home-subsection">
                    <div class="bs-sf-subsection-head">
                        <h3 class="bs-sf-subsection-title">Kết quả tìm kiếm cho "{{ $initialQuery }}"</h3>
                        <a href="{{ route('storefront.books.index', ['search' => $initialQuery]) }}" class="bs-sf-text-link">
                            Mở bộ lọc chi tiết
                        </a>
                    </div>
                    <div class="bs-sf-book-grid">
                        @foreach ($searchList as $book)
                            <x-storefront.book-card :book="$book" :favorite-book-ids="$favIds" />
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($hasPublishedBooks)
                @if ($featuredList->isNotEmpty())
                    <div class="bs-sf-home-subsection">
                        <div class="bs-sf-subsection-head">
                            <h3 class="bs-sf-subsection-title">Tác phẩm nổi bật</h3>
                        </div>
                        <div class="bs-sf-book-grid">
                            @foreach ($featuredList as $book)
                                <x-storefront.book-card :book="$book" :favorite-book-ids="$favIds" />
                            @endforeach
                        </div>
                    </div>
                @endif

                <div class="bs-sf-home-subsection">
                    <div class="bs-sf-subsection-head">
                        <h3 class="bs-sf-subsection-title">Ấn phẩm mới phát hành</h3>
                        <a href="{{ route('storefront.books.index', ['sap_xep' => 'moi_nhat']) }}" class="bs-sf-text-link">
                            Xem tất cả sách mới
                        </a>
                    </div>
                    <div class="bs-sf-book-grid">
                        @foreach ($recentList as $book)
                            <x-storefront.book-card :book="$book" :favorite-book-ids="$favIds" />
                        @endforeach
                    </div>
                </div>
            @else
                {{-- Trạng thái biên tập gọn gàng khi chưa có tác phẩm chuyển sang trạng thái Đang phát hành --}}
                <div class="bs-sf-curated-notice" role="status">
                    <div class="bs-sf-curated-notice-main">
                        <h3 class="bs-sf-empty-title">Kệ sách trưng bày hiện đang trống</h3>
                        <p class="bs-sf-empty-desc">
                            Các tác phẩm trong kho đang ở bước biên tập bản nháp trước khi mở bán chính thức. Bạn có thể duyệt trước cấu trúc chuyên mục, tìm kiếm theo chủ đề hoặc mở tài khoản độc giả để lưu tủ sách yêu thích.
                        </p>
                    </div>
                    <div class="bs-sf-curated-notice-actions">
                        <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-accent">
                            Mở trang danh mục sách
                        </a>
                        @guest
                            <a href="{{ route('register') }}" class="bs-sf-btn-outline">
                                Mở tài khoản độc giả
                            </a>
                        @endguest
                    </div>
                </div>
            @endif
        </div>
    </section>

    {{-- ==================== C2. CURATED BOOK COLLECTIONS (PUBLISHED FOR HOMEPAGE) ==================== --}}
    @if ($collectionShelves->isNotEmpty())
        <section id="bo-suu-tap-tuyen-chon" class="bs-sf-section bs-sf-section-collections" aria-label="Bộ sưu tập sách tuyển chọn">
            <div class="bs-sf-container">
                @foreach ($collectionShelves as $collectionShelf)
                    <x-storefront.collection-shelf
                        :collection="$collectionShelf"
                        :favorite-book-ids="$favIds"
                    />
                @endforeach
            </div>
        </section>
    @endif

    {{-- ==================== E & F. DISCOVER BY INTERESTS & BILINGUAL COLLECTIONS ==================== --}}
    <section id="chu-de-doc" class="bs-sf-section bs-sf-section-tinted" aria-labelledby="interests-heading">
        <div class="bs-sf-container">
            <div class="bs-sf-section-head">
                <h2 id="interests-heading" class="bs-sf-section-title">Chủ đề đọc &amp; Ngôn ngữ nguyên bản</h2>
                <p class="bs-sf-section-subtitle">
                    Tìm nhanh theo từ khóa chủ đề yêu thích hoặc chọn tủ sách theo ngôn ngữ xuất bản.
                </p>
            </div>

            {{-- Dải thẻ chủ đề đọc (Curated Reading Interests) --}}
            <div class="bs-sf-interest-cloud" aria-label="Danh sách thẻ chủ đề đọc">
                @if ($tagList->isNotEmpty())
                    @foreach ($tagList as $tag)
                        <a
                            href="{{ route('storefront.books.index', ['search' => $tag->name]) }}"
                            class="bs-sf-interest-pill"
                        >
                            #{{ $tag->name }}
                        </a>
                    @endforeach
                @else
                    @foreach ($defaultEditorialThemes as $theme)
                        <a
                            href="{{ route('storefront.books.index', ['the_loai' => $theme['slug']]) }}"
                            class="bs-sf-interest-pill"
                        >
                            #{{ $theme['name'] }}
                        </a>
                    @endforeach
                @endif
            </div>

            {{-- Hai phân khu ngôn ngữ: Sách Tiếng Việt & Ấn phẩm Tiếng Anh nguyên bản --}}
            <div id="ngon-ngu-doc" class="bs-sf-language-split">
                <article class="bs-sf-lang-panel">
                    <div class="bs-sf-lang-panel-body">
                        <h3 class="bs-sf-lang-panel-title">Tủ sách Tiếng Việt</h3>
                        <p class="bs-sf-lang-panel-desc">
                            Sáng tác văn học Việt Nam, sách nghiên cứu, kinh tế, kỹ năng và các bản dịch tiếng Việt được chuẩn hóa biên mục.
                        </p>
                    </div>
                    <div class="bs-sf-lang-panel-footer">
                        @if ($viCount > 0)
                            <span class="bs-sf-lang-count">{{ $viCount }} tác phẩm đang mở bán</span>
                        @endif
                        <a href="{{ route('storefront.books.index', ['ngon_ngu' => 'vi']) }}" class="bs-sf-btn-outline">
                            Duyệt sách Tiếng Việt
                        </a>
                    </div>
                </article>

                <article class="bs-sf-lang-panel">
                    <div class="bs-sf-lang-panel-body">
                        <h3 class="bs-sf-lang-panel-title">Ấn phẩm Tiếng Anh Nguyên bản</h3>
                        <p class="bs-sf-lang-panel-desc">
                            Bảo toàn nguyên vẹn nhan đề và mô tả tiếng Anh gốc cho các đầu sách công nghệ phần mềm, kinh doanh và văn học kinh điển quốc tế.
                        </p>
                    </div>
                    <div class="bs-sf-lang-panel-footer">
                        @if ($enCount > 0)
                            <span class="bs-sf-lang-count">{{ $enCount }} tác phẩm đang mở bán</span>
                        @endif
                        <a href="{{ route('storefront.books.index', ['ngon_ngu' => 'en']) }}" class="bs-sf-btn-outline">
                            Duyệt sách Tiếng Anh
                        </a>
                    </div>
                </article>
            </div>
        </div>
    </section>

    {{-- ==================== G. FORMAT DISCOVERY & READER VALUE PROPOSITION ==================== --}}
    <section id="danh-muc-sach" class="bs-sf-section" aria-labelledby="categories-heading" data-category-preview>
        <div class="bs-sf-container">
            <div class="bs-sf-section-head bs-sf-section-head-split">
                <div>
                    <h2 id="categories-heading" class="bs-sf-section-title">Danh mục sách theo định dạng</h2>
                    <p class="bs-sf-section-subtitle">
                        Chọn định dạng ấn phẩm phù hợp với thói quen đọc sách của bạn.
                    </p>
                </div>

                <div class="bs-sf-tabs" role="tablist" aria-label="Bộ lọc xem trước định dạng sách">
                    <button
                        type="button"
                        role="tab"
                        class="bs-sf-tab is-active"
                        data-category-tab="all"
                        aria-selected="true"
                    >
                        Tất cả định dạng
                    </button>
                    <button
                        type="button"
                        role="tab"
                        class="bs-sf-tab"
                        data-category-tab="print"
                        aria-selected="false"
                    >
                        Sách in
                    </button>
                    <button
                        type="button"
                        role="tab"
                        class="bs-sf-tab"
                        data-category-tab="ebook"
                        aria-selected="false"
                    >
                        eBook bản quyền
                    </button>
                </div>
            </div>

            <div class="bs-sf-preview-strip" role="tabpanel" aria-live="polite">
                <div class="bs-sf-preview-row" data-category-panel="all">
                    <div class="bs-sf-preview-main">
                        <h3 class="bs-sf-preview-title">Trải nghiệm đọc kết hợp Sách in &amp; eBook</h3>
                        <p class="bs-sf-preview-copy">
                            Mỗi tác phẩm tại Book_Store hỗ trợ tra cứu theo mã ISBN, xem trước bản đọc thử PDF công khai và lựa chọn phiên bản bìa mềm, bìa cứng hoặc eBook ngay trên cùng một trang chi tiết.
                        </p>
                    </div>
                    <a href="{{ route('storefront.books.index') }}" class="bs-sf-btn-outline">
                        Xem tất cả định dạng
                    </a>
                </div>

                <div class="bs-sf-preview-row bs-hidden" data-category-panel="print">
                    <div class="bs-sf-preview-main">
                        <h3 class="bs-sf-preview-title">Sách in chính hãng theo tồn kho thực tế</h3>
                        <p class="bs-sf-preview-copy">
                            Hiển thị minh bạch số lượng cuốn khả dụng của từng phiên bản bìa mềm hoặc bìa cứng, tự động kiểm tra tồn kho thực tế khi thêm vào giỏ hàng.
                        </p>
                    </div>
                    <a href="{{ route('storefront.books.index', ['dinh_dang' => 'printed']) }}" class="bs-sf-btn-outline">
                        Lọc sách in
                    </a>
                </div>

                <div class="bs-sf-preview-row bs-hidden" data-category-panel="ebook">
                    <div class="bs-sf-preview-main">
                        <h3 class="bs-sf-preview-title">eBook bản quyền gắn với tài khoản độc giả</h3>
                        <p class="bs-sf-preview-copy">
                            Ấn phẩm số được bảo vệ bản quyền riêng tư, hỗ trợ tải bản giới thiệu PDF đọc thử miễn phí và giới hạn tối đa 1 bản quyền trên mỗi đơn hàng.
                        </p>
                    </div>
                    <a href="{{ route('storefront.books.index', ['dinh_dang' => 'ebook']) }}" class="bs-sf-btn-outline">
                        Lọc ấn phẩm eBook
                    </a>
                </div>
            </div>
        </div>
    </section>
@endsection
