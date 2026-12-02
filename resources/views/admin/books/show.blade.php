{{--
    Chi tiết Tác phẩm Sách & Quản lý Thư viện Ảnh / Phiên bản (Liquid White)
    - Entry point: GET /quan-tri/sach/{book} (`admin.books.show`)
    - Bố cục cân đối: Trái (35%) Thư viện ảnh tương tác kéo-thả & Lightbox; Phải (65%) Thông tin cốt lõi, Giá bán, Phiên bản; Dưới: Mô tả & Thông số thu gọn.
    - Biểu mẫu Thêm / Sửa phiên bản ẩn mặc định trong `<x-admin.modal id="book-edition-modal">`, tự mở lại khi có lỗi xác thực.
--}}
@extends('layouts.admin')

@section('title', $book->title . ' — Chi tiết sách — Book_Store')
@section('header_title', 'Chi tiết sách')

@php
    $canUpdateBook = auth()->user()?->can('update', $book) ?? false;
    $canDeleteBook = auth()->user()?->can('delete', $book) ?? false;

    // Chuẩn bị dữ liệu thư viện ảnh cho Alpine `adminBookGallery`
    $galleryPayload = [];
    if ($book->relationLoaded('images') && $book->images->isNotEmpty()) {
        foreach ($book->images as $img) {
            $galleryPayload[] = [
                'id' => $img->id,
                'url' => $img->url(),
                'alt' => $img->alt_text ?: $book->title,
                'role' => $img->role,
                'is_cover' => $img->role === 'cover' || ($book->cover_path !== null && $book->cover_path === $img->image_path),
                'width' => $img->width,
                'height' => $img->height,
                'delete_url' => route('admin.books.images.destroy', [$book, $img], false),
                'primary_url' => route('admin.books.images.primary', [$book, $img], false),
            ];
        }
    } elseif ($book->coverUrl()) {
        $galleryPayload[] = [
            'id' => 0,
            'url' => $book->coverUrl(),
            'alt' => 'Ảnh bìa ' . $book->title,
            'role' => 'cover',
            'is_cover' => true,
            'width' => null,
            'height' => null,
            'delete_url' => null,
            'primary_url' => null,
        ];
    }

    $primaryEdition = $book->editions->first();
    $lowestPrice = $book->editions->min('price_vnd');
    $totalPrintedStock = (int) $book->editions
        ->filter(fn ($e) => $e->isPrinted())
        ->sum(fn ($e) => (int) ($e->stock_quantity ?? 0));
    $hasPrintedEdition = $book->editions->contains(fn ($e) => $e->isPrinted());
    $previewEdition = $book->editions->first(fn ($e) => $e->previewUrl() !== null);
    $isIntroSheetPdf = $previewEdition !== null
        && (
            str_contains((string) $previewEdition->preview_file_path, 'gioi-thieu-sach')
            || str_contains((string) $previewEdition->preview_file_path, 'intro-')
            || (($book->import_metadata['preview_type'] ?? null) === 'original_book_introduction_pdf')
        );

    $editionErrorFields = [
        'format', 'edition_label', 'sku', 'isbn', 'price_vnd', 'compare_at_price_vnd',
        'page_count', 'weight_grams', 'dimensions', 'cover_type', 'ebook_file_format',
        'preview_file', 'full_content_file', 'status',
    ];
    $hasEditionValidationErrors = $errors->hasAny($editionErrorFields) && ! $errors->has('status')
        || ($errors->hasAny(['format', 'edition_label', 'sku', 'price_vnd']));
    $editionModalOpen = $editingEdition !== null || $hasEditionValidationErrors;
@endphp

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. COMPACT PAGE HEADER ==================== --}}
    <x-admin.page-header
        :title="$book->title"
        :subtitle="$book->subtitle ?: 'Hồ sơ sản phẩm, thư viện hình ảnh và phiên bản bán hàng.'"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $book->title }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            @if ($book->status === \App\Enums\BookStatus::Published)
                <x-admin.button variant="secondary" :href="route('storefront.books.show', $book)" target="_blank">
                    Xem trên cửa hàng
                </x-admin.button>
            @endif
            @if ($canUpdateBook)
                <x-admin.button variant="primary" :href="route('admin.books.edit', $book)">
                    Chỉnh sửa sách
                </x-admin.button>
                <x-admin.button type="button" variant="secondary" data-ui-modal-open="book-edition-modal">
                    Thêm phiên bản
                </x-admin.button>
            @endif
            @if ($canDeleteBook)
                <form
                    method="POST"
                    action="{{ route('admin.books.destroy', $book) }}"
                    data-confirm-state
                    data-confirm-title="Xóa tác phẩm sách"
                    data-confirm-message="Bạn có chắc chắn muốn xóa tác phẩm {{ $book->title }} cùng toàn bộ phiên bản, ảnh và bản đọc thử? Thao tác không thể hoàn tác."
                    data-confirm-action="Xác nhận xóa sách"
                    data-confirm-variant="danger"
                    data-admin-form
                >
                    @csrf
                    @method('DELETE')
                    <x-admin.button type="submit" variant="danger-soft">
                        Xóa sách
                    </x-admin.button>
                </form>
            @endif
            <x-admin.button variant="secondary" :href="route('admin.books.index')">
                Danh sách sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. BALANCED PRODUCT HERO (35% GALLERY / 65% SUMMARY) ==================== --}}
    @php
        $initialActiveImage = $galleryPayload[0] ?? null;
        $canManageGallery = $canUpdateBook && \Illuminate\Support\Facades\Schema::hasTable('book_images');
        $visibleInitialThumbs = count($galleryPayload) > 5 ? array_slice($galleryPayload, 0, 4) : $galleryPayload;
        $initialOverflowCount = count($galleryPayload) > 5 ? (count($galleryPayload) - 4) : 0;
        $galleryConfig = [
            'images' => $galleryPayload,
            'uploadUrl' => route('admin.books.images.store', $book, false),
            'csrfToken' => csrf_token(),
            'bookTitle' => $book->title,
            'canManage' => $canManageGallery,
        ];
    @endphp
    <div class="bs-bd-hero">
        {{-- CỘT TRÁI (35%): Thư viện ảnh tương tác (Server-rendered HTML + Vanilla JS progressive enhancement) --}}
        <section
            class="bs-bd-card bs-bd-gallery"
            aria-label="Thư viện hình ảnh sản phẩm"
            data-bd-gallery
        >
            <script type="application/json" data-bd-gallery-data>{!! json_encode($galleryConfig, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>

            {{-- Form tải ảnh dự phòng (hoạt động cả khi không có JS; input dùng .bs-sr-only thay vì display:none để mọi trình duyệt mở file picker ổn định) --}}
            @if ($canManageGallery)
                <form
                    method="POST"
                    action="{{ route('admin.books.images.store', $book, false) }}"
                    enctype="multipart/form-data"
                    class="bs-sr-only"
                    data-bd-upload-form
                >
                    @csrf
                    <input
                        id="bd-gallery-file-input"
                        type="file"
                        name="images[]"
                        data-bd-file-input
                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                        multiple
                    >
                </form>
            @endif

            {{-- Khung hiển thị ảnh chính (tỉ lệ bìa sách 3:4, hiển thị ngay từ server HTML không cần Alpine) --}}
            <div class="bs-bd-stage" data-bd-stage>
                @if ($initialActiveImage)
                    <button
                        type="button"
                        class="bs-bd-stage-btn"
                        data-bd-open-lightbox
                        aria-label="Phóng to hình ảnh sản phẩm"
                    >
                        <img
                            src="{{ $initialActiveImage['url'] }}"
                            alt="{{ $initialActiveImage['alt'] ?: $book->title }}"
                            class="bs-bd-stage-img"
                            data-bd-main-img
                        >
                    </button>

                    @if ($initialActiveImage['is_cover'])
                        <span class="bs-bd-cover-pill">Ảnh bìa</span>
                    @endif

                    @if (count($galleryPayload) > 1)
                        <button type="button" class="bs-bd-nav-btn bs-bd-nav-prev" data-bd-prev aria-label="Ảnh trước">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="15 18 9 12 15 6"/>
                            </svg>
                        </button>
                        <button type="button" class="bs-bd-nav-btn bs-bd-nav-next" data-bd-next aria-label="Ảnh tiếp theo">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="9 18 15 12 9 6"/>
                            </svg>
                        </button>
                    @endif
                @else
                    <div class="bs-bd-stage-empty">
                        <span class="bs-bd-stage-empty-icon" aria-hidden="true">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                                <circle cx="8.5" cy="8.5" r="1.5"/>
                                <polyline points="21 15 16 10 5 21"/>
                            </svg>
                        </span>
                        <p class="bs-bd-stage-empty-title">Chưa có hình ảnh sản phẩm</p>
                        <p class="bs-bd-stage-empty-hint">Kéo thả ảnh từ máy tính vào đây hoặc bấm "+ Thêm ảnh" bên dưới (JPG, PNG, WebP).</p>
                        @if ($canManageGallery)
                            <label for="bd-gallery-file-input" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm" role="button" tabindex="0" data-bd-upload-label>
                                + Thêm ảnh bìa
                            </label>
                        @endif
                    </div>
                @endif

                <div class="bs-bd-drop-overlay bs-hidden" data-bd-drop-overlay>
                    <span>Thả hình ảnh vào đây để tải lên</span>
                </div>
            </div>

            {{-- Thanh thao tác nhanh dưới ảnh chính --}}
            <div class="bs-bd-stage-bar{{ $initialActiveImage ? '' : ' bs-hidden' }}" data-bd-stage-bar>
                @if ($initialActiveImage)
                    <span class="bs-bd-stage-counter">Ảnh 1 / {{ count($galleryPayload) }}</span>
                    <div class="bs-bd-stage-actions">
                        <button type="button" class="bs-ad-link" data-bd-open-lightbox>Phóng to</button>
                    </div>
                @endif
            </div>

            {{-- Dải ảnh thu nhỏ ngang + nút xóa nhanh góc trên phải + nút "+ Thêm ảnh" --}}
            <div class="bs-bd-thumbs" role="list" aria-label="Danh sách ảnh thu nhỏ" data-bd-thumbs>
                @foreach ($visibleInitialThumbs as $thumbIdx => $thumbImg)
                    <div class="bs-bd-thumb-wrap" role="listitem">
                        <button
                            type="button"
                            class="bs-bd-thumb-btn{{ $thumbIdx === 0 ? ' is-active' : '' }}"
                            data-bd-select-index="{{ $thumbIdx }}"
                            aria-label="Xem ảnh {{ $thumbIdx + 1 }}"
                            aria-pressed="{{ $thumbIdx === 0 ? 'true' : 'false' }}"
                        >
                            <img src="{{ $thumbImg['url'] }}" alt="{{ $thumbImg['alt'] ?: $book->title }}" class="bs-bd-thumb-img" loading="lazy">
                        </button>

                        @if ($canManageGallery && ! empty($thumbImg['delete_url']))
                            <button
                                type="button"
                                class="bs-bd-thumb-del"
                                data-bd-delete-id="{{ $thumbImg['id'] }}"
                                aria-label="Xóa hình ảnh này"
                                title="Xóa hình ảnh"
                            >
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="18" y1="6" x2="6" y2="18"/>
                                    <line x1="6" y1="6" x2="18" y2="18"/>
                                </svg>
                            </button>
                        @endif
                    </div>
                @endforeach

                @if ($initialOverflowCount > 0)
                    <button type="button" class="bs-bd-thumb-more" data-bd-show-all aria-label="Hiển thị thêm {{ $initialOverflowCount }} hình ảnh">
                        <span>+{{ $initialOverflowCount }}</span>
                        <span>ảnh nữa</span>
                    </button>
                @endif

                @if ($canManageGallery)
                    <label for="bd-gallery-file-input" class="bs-bd-thumb-add" role="button" tabindex="0" data-bd-upload-label aria-label="Thêm ảnh mới vào thư viện sản phẩm">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="12" y1="5" x2="12" y2="19"/>
                            <line x1="5" y1="12" x2="19" y2="12"/>
                        </svg>
                        <span data-bd-upload-label-text>+ Thêm ảnh</span>
                    </label>
                @endif
            </div>

            {{-- Thông báo Toast tiếng Việt ngay trong gallery --}}
            <div class="bs-bd-toast bs-hidden" role="status" aria-live="polite" data-bd-toast></div>

            {{-- Lightbox xem toàn màn hình --}}
            <div
                class="bs-bd-lightbox bs-hidden"
                role="dialog"
                aria-modal="true"
                aria-hidden="true"
                aria-label="Xem ảnh sản phẩm kích thước lớn"
                data-bd-lightbox
            >
                <div class="bs-bd-lightbox-panel">
                    <img src="{{ $initialActiveImage['url'] ?? '' }}" alt="{{ $book->title }}" class="bs-bd-lightbox-img" data-bd-lightbox-img>
                    <div class="bs-bd-lightbox-footer">
                        <span class="bs-bd-stage-counter" data-bd-lightbox-counter></span>
                        <div class="bs-bd-stage-actions">
                            <button type="button" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm bs-hidden" data-bd-lightbox-prev>Trước</button>
                            <button type="button" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm bs-hidden" data-bd-lightbox-next>Tiếp</button>
                            <button type="button" class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm bs-hidden" data-bd-lightbox-primary>Đặt làm ảnh bìa</button>
                            <button type="button" class="bs-ui-btn bs-ui-btn-primary bs-ui-btn-sm" data-bd-lightbox-close>Đóng</button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- CỘT PHẢI (65%): Thông tin cốt lõi, Giá bán, Trạng thái & Phiên bản --}}
        <div class="bs-bd-summary-stack">
            <section class="bs-bd-card bs-bd-summary-stack" aria-labelledby="book-core-info-heading">
                <div class="bs-bd-title-row">
                    <div>
                        <h2 id="book-core-info-heading" class="bs-bd-title">{{ $book->title }}</h2>
                        @if ($book->subtitle)
                            <p class="bs-bd-subtitle">{{ $book->subtitle }}</p>
                        @endif
                    </div>
                    <x-admin.status-badge
                        :variant="$book->status->badgeVariant()"
                        :dot="$book->status === \App\Enums\BookStatus::Published"
                    >
                        {{ $book->status->label() }}
                    </x-admin.status-badge>
                </div>

                {{-- Giá bán nổi bật & Tình trạng tồn kho --}}
                <div class="bs-bd-price-strip">
                    <div>
                        @if ($lowestPrice !== null)
                            <span class="bs-bd-price-main">{{ \App\Support\Formatters::formatVnd((int) $lowestPrice) }}</span>
                            @if ($primaryEdition && $primaryEdition->formattedCompareAtPrice())
                                <span class="bs-bd-price-compare">{{ $primaryEdition->formattedCompareAtPrice() }}</span>
                            @endif
                        @else
                            <span class="bs-ad-muted-meta">Chưa thiết lập giá bán (cần thêm phiên bản)</span>
                        @endif
                    </div>
                    <div>
                        @if ($hasPrintedEdition)
                            <span class="bs-ad-muted-meta">
                                Tồn kho sách in: <strong>{{ $totalPrintedStock }}</strong> {{ $totalPrintedStock === 0 ? '(Chưa nhập kho)' : 'cuốn' }}
                            </span>
                        @elseif ($book->editions->isNotEmpty())
                            <span class="bs-ad-muted-meta">Phát hành kỹ thuật số (eBook)</span>
                        @endif
                    </div>
                </div>

                {{-- Lưới thông tin cốt lõi --}}
                <div class="bs-bd-meta-grid">
                    <div class="bs-bd-meta-cell">
                        <span class="bs-bd-meta-label">Tác giả</span>
                        <span class="bs-bd-meta-value">
                            {{ $book->authors->isNotEmpty() ? $book->authors->pluck('name')->implode(', ') : 'Chưa cập nhật' }}
                        </span>
                    </div>

                    <div class="bs-bd-meta-cell">
                        <span class="bs-bd-meta-label">Nhà xuất bản</span>
                        <span class="bs-bd-meta-value">{{ $book->publisher?->name ?? 'Chưa cập nhật' }}</span>
                    </div>

                    <div class="bs-bd-meta-cell">
                        <span class="bs-bd-meta-label">Danh mục</span>
                        <div class="bs-bd-chip-list">
                            @forelse ($book->categories as $category)
                                <span class="bs-bd-chip">{{ $category->name }}</span>
                            @empty
                                <span class="bs-ad-muted-meta">Chưa phân loại</span>
                            @endforelse
                        </div>
                    </div>

                    @if ($book->relationLoaded('tags') && $book->tags->isNotEmpty())
                        <div class="bs-bd-meta-cell">
                            <span class="bs-bd-meta-label">Thẻ mô tả</span>
                            <div class="bs-bd-chip-list">
                                @foreach ($book->tags->take(6) as $tag)
                                    <span class="bs-bd-chip">#{{ $tag->name }}</span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Thanh hành động nhanh: Đổi trạng thái phát hành & Xem PDF đọc thử / giới thiệu --}}
                <div class="bs-bd-status-bar">
                    @if ($canUpdateBook)
                        <form
                            method="POST"
                            action="{{ route('admin.books.status.update', $book) }}"
                            class="bs-bd-status-form"
                            data-confirm-state
                            data-confirm-title="Cập nhật trạng thái phát hành sách"
                            data-confirm-message="Xác nhận cập nhật trạng thái phát hành cho tác phẩm {{ $book->title }}? Thay đổi sẽ ảnh hưởng trực tiếp tới khả năng hiển thị trên cửa hàng và được ghi nhận vào nhật ký kiểm toán."
                            data-confirm-action="Cập nhật trạng thái"
                            data-confirm-variant="primary"
                            data-admin-form
                        >
                            @csrf
                            @method('PATCH')
                            <label for="book-status-select" class="bs-sr-only">Trạng thái phát hành</label>
                            <select
                                id="book-status-select"
                                name="status"
                                class="bs-ad-select @error('status') bs-ad-input-error @enderror"
                            >
                                @foreach ($statusOptions as $statusOption)
                                    <option
                                        value="{{ $statusOption->value }}"
                                        @selected($book->status === $statusOption)
                                    >
                                        {{ $statusOption->label() }}
                                    </option>
                                @endforeach
                            </select>
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Cập nhật trạng thái
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($previewEdition)
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="$previewEdition->previewUrl()"
                            target="_blank"
                            rel="noopener"
                        >
                            {{ $isIntroSheetPdf ? 'Xem bản giới thiệu sách' : 'Xem bản đọc thử' }}
                        </x-admin.button>
                    @endif
                </div>
            </section>

            {{-- ==================== 3. QUẢN LÝ PHIÊN BẢN GỌN (THẺ KHI 1-2, BẢNG KHI >= 3) ==================== --}}
            <section class="bs-bd-card" aria-labelledby="book-editions-heading">
                <div class="bs-bd-editions-header">
                    <div>
                        <h2 id="book-editions-heading" class="bs-bd-section-title">
                            Phiên bản bán hàng ({{ $book->editions->count() }})
                        </h2>
                    </div>
                    @if ($canUpdateBook)
                        <x-admin.button type="button" variant="secondary" size="sm" data-ui-modal-open="book-edition-modal">
                            Thêm phiên bản
                        </x-admin.button>
                    @endif
                </div>

                @if ($book->editions->isEmpty())
                    <x-admin.empty-state
                        title="Chưa có phiên bản bán hàng"
                        description="Thêm ít nhất một phiên bản Sách in hoặc eBook đang bán trước khi phát hành tác phẩm."
                    />
                @elseif ($book->editions->count() <= 2)
                    <div class="bs-bd-edition-cards">
                        @foreach ($book->editions as $edition)
                            <article class="bs-bd-edition-card">
                                <div class="bs-bd-edition-card-top">
                                    <div>
                                        <span class="bs-ad-user-name">{{ $edition->edition_label }}</span>
                                        <div class="bs-ad-muted-meta">SKU: {{ $edition->sku }}</div>
                                    </div>
                                    <x-admin.status-badge :variant="$edition->status === \App\Enums\EditionStatus::Active ? 'success' : 'neutral'">
                                        {{ $edition->status->label() }}
                                    </x-admin.status-badge>
                                </div>

                                <div class="bs-bd-meta-grid">
                                    <div class="bs-bd-meta-cell">
                                        <span class="bs-bd-meta-label">Định dạng</span>
                                        <span class="bs-bd-meta-value">{{ $edition->format->label() }}</span>
                                    </div>
                                    <div class="bs-bd-meta-cell">
                                        <span class="bs-bd-meta-label">Giá bán</span>
                                        <span class="bs-bd-meta-value">{{ $edition->formattedPrice() }}</span>
                                    </div>
                                    @if ($edition->isbn)
                                        <div class="bs-bd-meta-cell">
                                            <span class="bs-bd-meta-label">ISBN</span>
                                            <span class="bs-bd-meta-value">{{ $edition->isbn }}</span>
                                        </div>
                                    @endif
                                    @if ($edition->isPrinted())
                                        <div class="bs-bd-meta-cell">
                                            <span class="bs-bd-meta-label">Tồn kho</span>
                                            <span class="bs-bd-meta-value">{{ (int) ($edition->stock_quantity ?? 0) }}</span>
                                        </div>
                                    @endif
                                </div>

                                <div class="bs-bd-edition-card-footer">
                                    <div>
                                        @if ($edition->previewUrl())
                                            <a href="{{ $edition->previewUrl() }}" target="_blank" rel="noopener" class="bs-ad-link">
                                                {{ str_contains((string) $edition->preview_file_path, 'gioi-thieu-sach') || str_contains((string) $edition->preview_file_path, 'intro-') ? 'Xem bản giới thiệu sách' : 'Xem bản đọc thử' }}
                                            </a>
                                        @endif
                                    </div>
                                    @if ($canUpdateBook)
                                        <div class="bs-ad-inline-actions">
                                            @if ($edition->isPrinted())
                                                <x-admin.button
                                                    variant="secondary"
                                                    size="sm"
                                                    :href="route('admin.inventory.index', ['search' => $edition->sku])"
                                                >
                                                    Nhập kho
                                                </x-admin.button>
                                                <x-admin.button
                                                    variant="secondary"
                                                    size="sm"
                                                    :href="route('admin.inventory.movements', ['edition_id' => $edition->id])"
                                                >
                                                    Lịch sử kho
                                                </x-admin.button>
                                            @endif
                                            <x-admin.button
                                                variant="secondary"
                                                size="sm"
                                                :href="route('admin.books.show', ['book' => $book, 'edit_edition' => $edition->id])"
                                            >
                                                Sửa
                                            </x-admin.button>
                                            <form
                                                method="POST"
                                                action="{{ route('admin.books.editions.destroy', [$book, $edition]) }}"
                                                data-confirm-state
                                                data-confirm-title="Xóa phiên bản bán hàng"
                                                data-confirm-message="Bạn có chắc chắn muốn xóa phiên bản {{ $edition->edition_label }} (SKU: {{ $edition->sku }})? Thao tác không thể hoàn tác."
                                                data-confirm-action="Xác nhận xóa"
                                                data-confirm-variant="danger"
                                                data-admin-form
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                    Xóa
                                                </x-admin.button>
                                            </form>
                                        </div>
                                    @endif
                                </div>
                            </article>
                        @endforeach
                    </div>
                @else
                    <x-admin.bounded-scroll max-height="md" label="Danh sách phiên bản bán hàng của tác phẩm">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>PHIÊN BẢN &amp; SKU</th>
                                    <th>ĐỊNH DẠNG</th>
                                    <th>GIÁ BÁN</th>
                                    <th>TỒN KHO &amp; TRẠNG THÁI</th>
                                    <th class="bs-ad-th-action">THAO TÁC</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($book->editions as $edition)
                                    <tr>
                                        <td>
                                            <div class="bs-ad-branch-cell">
                                                <span class="bs-ad-user-name">{{ $edition->edition_label }}</span>
                                                <span class="bs-ad-muted-meta">{{ $edition->sku }}{{ $edition->isbn ? ' · ISBN: ' . $edition->isbn : '' }}</span>
                                            </div>
                                        </td>
                                        <td>{{ $edition->format->label() }}</td>
                                        <td>
                                            <span class="bs-ad-user-name">{{ $edition->formattedPrice() }}</span>
                                        </td>
                                        <td>
                                            <div class="bs-ad-branch-cell">
                                                <x-admin.status-badge :variant="$edition->status === \App\Enums\EditionStatus::Active ? 'success' : 'neutral'">
                                                    {{ $edition->status->label() }}
                                                </x-admin.status-badge>
                                                @if ($edition->isPrinted())
                                                    <span class="bs-ad-muted-meta">Tồn kho: {{ (int) ($edition->stock_quantity ?? 0) }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="bs-ad-td-action">
                                            @if ($canUpdateBook)
                                                <div class="bs-ad-inline-actions">
                                                    @if ($edition->isPrinted())
                                                        <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index', ['search' => $edition->sku])">
                                                            Nhập kho
                                                        </x-admin.button>
                                                        <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.movements', ['edition_id' => $edition->id])">
                                                            Lịch sử kho
                                                        </x-admin.button>
                                                    @endif
                                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.books.show', ['book' => $book, 'edit_edition' => $edition->id])">
                                                        Sửa
                                                    </x-admin.button>
                                                    <form
                                                        method="POST"
                                                        action="{{ route('admin.books.editions.destroy', [$book, $edition]) }}"
                                                        data-confirm-state
                                                        data-confirm-title="Xóa phiên bản bán hàng"
                                                        data-confirm-message="Bạn có chắc chắn muốn xóa phiên bản {{ $edition->edition_label }} (SKU: {{ $edition->sku }})? Thao tác không thể hoàn tác."
                                                        data-confirm-action="Xác nhận xóa"
                                                        data-confirm-variant="danger"
                                                        data-admin-form
                                                    >
                                                        @csrf
                                                        @method('DELETE')
                                                        <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                            Xóa
                                                        </x-admin.button>
                                                    </form>
                                                </div>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-admin.bounded-scroll>
                @endif
            </section>
        </div>
    </div>

    {{-- ==================== 4. CÁC KHỐI NỘI DUNG & THÔNG SỐ THU GỌN CÓ ĐIỀU KIỆN ==================== --}}
    @php
        $extraSpecs = [];
        if ($book->slug) {
            $extraSpecs[] = ['label' => 'Đường dẫn (Slug)', 'value' => $book->slug];
        }
        if ($primaryEdition?->cover_type) {
            $extraSpecs[] = ['label' => 'Loại bìa', 'value' => $primaryEdition->cover_type];
        }
        if ($primaryEdition?->dimensions) {
            $extraSpecs[] = ['label' => 'Kích thước', 'value' => $primaryEdition->dimensions];
        }
        if ($primaryEdition?->weight_grams) {
            $extraSpecs[] = ['label' => 'Khối lượng', 'value' => $primaryEdition->weight_grams . 'g'];
        }
        if ($book->updated_at) {
            $extraSpecs[] = ['label' => 'Cập nhật lần cuối', 'value' => \App\Support\Formatters::formatDateTime($book->updated_at)];
        }
        if ($book->updater) {
            $extraSpecs[] = ['label' => 'Người cập nhật', 'value' => $book->updater->name];
        }
    @endphp
    <div class="bs-bd-lower-grid">
        @if ($book->summary || $book->description)
            <section
                class="bs-bd-card"
                aria-labelledby="book-desc-heading"
                data-bd-collapsible="text"
            >
                <div class="bs-bd-collapsible-head">
                    <h2 id="book-desc-heading" class="bs-bd-section-title">Giới thiệu &amp; Mô tả tác phẩm</h2>
                    @if ($book->description)
                        {{-- Ẩn mặc định; Vanilla JS chỉ hiển thị khi nội dung thực sự tràn quá 3 dòng trên khung nhìn hiện tại --}}
                        <button
                            type="button"
                            class="bs-bd-toggle-btn bs-hidden"
                            data-bd-collapsible-toggle
                            data-label-open="Xem thêm"
                            data-label-close="Thu gọn"
                            aria-expanded="false"
                        >
                            <span data-bd-collapsible-label>Xem thêm</span>
                            <svg class="bs-bd-chevron" data-bd-collapsible-chevron viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <polyline points="6 9 12 15 18 9"/>
                            </svg>
                        </button>
                    @endif
                </div>

                @if ($book->summary)
                    <p class="bs-bd-prose"><strong>Tóm tắt:</strong> {{ $book->summary }}</p>
                @endif

                @if ($book->description)
                    <div class="bs-bd-prose bs-bd-prose-clamped" data-bd-collapsible-clamped>
                        {!! nl2br(e($book->description)) !!}
                    </div>
                @endif
            </section>
        @endif

        <section
            class="bs-bd-card"
            aria-labelledby="book-specs-heading"
            @if ($extraSpecs !== []) data-bd-collapsible="specs" @endif
        >
            <div class="bs-bd-collapsible-head">
                <div>
                    <h2 id="book-specs-heading" class="bs-bd-section-title">Thông số xuất bản &amp; Biên mục</h2>
                    <span class="bs-ad-muted-meta">
                        Năm XB: {{ $book->publication_year ?? '—' }} · Ngôn ngữ: {{ strtoupper($book->language_code) }}{{ $primaryEdition?->page_count ? ' · ' . $primaryEdition->page_count . ' trang' : '' }}
                    </span>
                </div>
                @if ($extraSpecs !== [])
                    <button
                        type="button"
                        class="bs-bd-toggle-btn"
                        data-bd-collapsible-toggle
                        data-label-open="Chi tiết"
                        data-label-close="Thu gọn"
                        aria-expanded="false"
                    >
                        <span data-bd-collapsible-label>Chi tiết</span>
                        <svg class="bs-bd-chevron" data-bd-collapsible-chevron viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="6 9 12 15 18 9"/>
                        </svg>
                    </button>
                @endif
            </div>

            @if ($extraSpecs !== [])
                <div class="bs-bd-spec-grid bs-hidden" data-bd-collapsible-body>
                    @foreach ($extraSpecs as $specItem)
                        <div class="bs-bd-meta-cell">
                            <span class="bs-bd-meta-label">{{ $specItem['label'] }}</span>
                            <span class="bs-bd-meta-value">{{ $specItem['value'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </section>
    </div>

    {{-- ==================== 5. MODAL THÊM / SỬA PHIÊN BẢN (ẨN MẶC ĐỊNH) ==================== --}}
    @if ($canUpdateBook)
        <x-admin.modal
            id="book-edition-modal"
            :title="$editingEdition ? 'Chỉnh sửa phiên bản: ' . $editingEdition->edition_label : 'Thêm phiên bản bán hàng'"
            :open="$editionModalOpen"
            size="lg"
        >
            <form
                method="POST"
                action="{{ $editingEdition ? route('admin.books.editions.update', [$book, $editingEdition]) : route('admin.books.editions.store', $book) }}"
                enctype="multipart/form-data"
                class="bs-ad-form-stack"
                data-admin-form
                novalidate
            >
                @csrf
                @if ($editingEdition)
                    @method('PATCH')
                @endif

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field label="Định dạng" for="edition-format" :required="true" :error="$errors->first('format')">
                        <select id="edition-format" name="format" class="bs-ad-select @error('format') bs-ad-input-error @enderror" required>
                            @foreach ($formatOptions as $formatOption)
                                <option
                                    value="{{ $formatOption->value }}"
                                    @selected(old('format', $editingEdition?->format?->value ?? 'printed') === $formatOption->value)
                                >
                                    {{ $formatOption->label() }}
                                </option>
                            @endforeach
                        </select>
                    </x-admin.form-field>

                    <x-admin.form-field label="Tên phiên bản" for="edition-label" :required="true" :error="$errors->first('edition_label')">
                        <input
                            type="text"
                            id="edition-label"
                            name="edition_label"
                            class="bs-ad-input @error('edition_label') bs-ad-input-error @enderror"
                            value="{{ old('edition_label', $editingEdition?->edition_label) }}"
                            placeholder="Ví dụ: Bìa mềm tiêu chuẩn / eBook PDF"
                            required
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Trạng thái kinh doanh" for="edition-status" :required="true" :error="$errors->first('status')">
                        <select id="edition-status" name="status" class="bs-ad-select @error('status') bs-ad-input-error @enderror" required>
                            @foreach ($editionStatusOptions as $edStatusOption)
                                <option
                                    value="{{ $edStatusOption->value }}"
                                    @selected(old('status', $editingEdition?->status?->value ?? 'active') === $edStatusOption->value)
                                >
                                    {{ $edStatusOption->label() }}
                                </option>
                            @endforeach
                        </select>
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field
                        label="Mã SKU (Để trống để tự động sinh)"
                        for="edition-sku"
                        :error="$errors->first('sku')"
                    >
                        <input
                            type="text"
                            id="edition-sku"
                            name="sku"
                            class="bs-ad-input @error('sku') bs-ad-input-error @enderror"
                            value="{{ old('sku', $editingEdition?->sku) }}"
                            placeholder="Ví dụ: {{ $book->slug }}-mem"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Mã ISBN" for="edition-isbn" :error="$errors->first('isbn')">
                        <input
                            type="text"
                            id="edition-isbn"
                            name="isbn"
                            class="bs-ad-input @error('isbn') bs-ad-input-error @enderror"
                            value="{{ old('isbn', $editingEdition?->isbn) }}"
                            placeholder="978-604-1-00000-1"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Số trang" for="edition-page-count" :error="$errors->first('page_count')">
                        <input
                            type="number"
                            id="edition-page-count"
                            name="page_count"
                            class="bs-ad-input @error('page_count') bs-ad-input-error @enderror"
                            min="1"
                            value="{{ old('page_count', $editingEdition?->page_count) }}"
                            placeholder="300"
                        >
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-form-grid-2">
                    <x-admin.form-field label="Giá bán (VNĐ)" for="edition-price-vnd" :required="true" :error="$errors->first('price_vnd')">
                        <input
                            type="number"
                            id="edition-price-vnd"
                            name="price_vnd"
                            class="bs-ad-input @error('price_vnd') bs-ad-input-error @enderror"
                            min="0"
                            step="1000"
                            value="{{ old('price_vnd', $editingEdition?->price_vnd) }}"
                            placeholder="115000"
                            required
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Giá bìa / Giá so sánh (VNĐ)" for="edition-compare-price" :error="$errors->first('compare_at_price_vnd')">
                        <input
                            type="number"
                            id="edition-compare-price"
                            name="compare_at_price_vnd"
                            class="bs-ad-input @error('compare_at_price_vnd') bs-ad-input-error @enderror"
                            min="0"
                            step="1000"
                            value="{{ old('compare_at_price_vnd', $editingEdition?->compare_at_price_vnd) }}"
                            placeholder="135000"
                        >
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field label="Loại bìa (Sách in)" for="edition-cover-type" :error="$errors->first('cover_type')">
                        <input
                            type="text"
                            id="edition-cover-type"
                            name="cover_type"
                            class="bs-ad-input @error('cover_type') bs-ad-input-error @enderror"
                            value="{{ old('cover_type', $editingEdition?->cover_type) }}"
                            placeholder="Bìa mềm / Bìa cứng"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Khối lượng gram (Sách in)" for="edition-weight" :error="$errors->first('weight_grams')">
                        <input
                            type="number"
                            id="edition-weight"
                            name="weight_grams"
                            class="bs-ad-input @error('weight_grams') bs-ad-input-error @enderror"
                            min="1"
                            value="{{ old('weight_grams', $editingEdition?->weight_grams) }}"
                            placeholder="350"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Kích thước (Sách in)" for="edition-dimensions" :error="$errors->first('dimensions')">
                        <input
                            type="text"
                            id="edition-dimensions"
                            name="dimensions"
                            class="bs-ad-input @error('dimensions') bs-ad-input-error @enderror"
                            value="{{ old('dimensions', $editingEdition?->dimensions) }}"
                            placeholder="13 x 20.5 cm"
                        >
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-form-grid-3">
                    <x-admin.form-field label="Định dạng tệp (eBook)" for="edition-ebook-format" :error="$errors->first('ebook_file_format')">
                        <select id="edition-ebook-format" name="ebook_file_format" class="bs-ad-select @error('ebook_file_format') bs-ad-input-error @enderror">
                            <option value="PDF" @selected(old('ebook_file_format', $editingEdition?->ebook_file_format ?? 'PDF') === 'PDF')>PDF</option>
                            <option value="EPUB" @selected(old('ebook_file_format', $editingEdition?->ebook_file_format) === 'EPUB')>EPUB</option>
                        </select>
                    </x-admin.form-field>

                    <x-admin.form-field label="Tệp đọc thử công khai (PDF)" for="edition-preview-file" :error="$errors->first('preview_file')">
                        <input
                            type="file"
                            id="edition-preview-file"
                            name="preview_file"
                            accept=".pdf"
                            class="bs-ad-file-input @error('preview_file') bs-ad-input-error @enderror"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field label="Tệp eBook đầy đủ (Riêng tư)" for="edition-full-file" :error="$errors->first('full_content_file')">
                        <input
                            type="file"
                            id="edition-full-file"
                            name="full_content_file"
                            accept=".pdf,.epub"
                            class="bs-ad-file-input @error('full_content_file') bs-ad-input-error @enderror"
                        >
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-form-footer-bar">
                    @if ($editingEdition)
                        <x-admin.button variant="secondary" :href="route('admin.books.show', $book)">
                            Hủy
                        </x-admin.button>
                    @else
                        <x-admin.button type="button" variant="secondary" data-ui-modal-close>
                            Đóng
                        </x-admin.button>
                    @endif
                    <x-admin.button type="submit" variant="primary">
                        {{ $editingEdition ? 'Lưu cập nhật phiên bản' : 'Thêm phiên bản bán hàng' }}
                    </x-admin.button>
                </div>
            </form>
        </x-admin.modal>
    @endif
</div>
@endsection
