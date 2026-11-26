{{--
    Biểu mẫu biên mục dùng chung cho Tạo mới và Chỉnh sửa Sách
    - Tham số: `$book` (null khi tạo mới), `$categories`, `$authors`, `$publishers`, `$submitLabel`, `$cancelHref`.
    - Bố cục 2 cột cân đối trên desktop (Nội dung chính bên trái, Ảnh bìa & Hiển thị bên phải), tự xếp 1 cột trên tablet/mobile.
    - Toàn bộ điều khiển dùng chuẩn Liquid White (`.bs-ad-input`, `.bs-ad-select`, `.bs-ad-textarea`, `.bs-ad-file-input`, `<x-admin.toggle-switch>`).
--}}
@php
    $selectedCategories = collect(old('category_ids', $book?->categories?->pluck('id')->all() ?? []))
        ->map(static fn ($id): int => (int) $id)
        ->all();
    $selectedAuthors = collect(old('author_ids', $book?->authors?->pluck('id')->all() ?? []))
        ->map(static fn ($id): int => (int) $id)
        ->all();
    $selectedTags = collect(old('tag_ids', ($book && $book->relationLoaded('tags')) ? $book->tags->pluck('id')->all() : []))
        ->map(static fn ($id): int => (int) $id)
        ->all();
    $existingCoverUrl = $book?->coverUrl();
@endphp

<div class="bs-ad-book-form-layout">
    {{-- Cột chính: Thông tin cơ bản, Xuất bản, Nội dung giới thiệu --}}
    <div class="bs-ad-book-form-main">
        {{-- A. Thông tin cơ bản --}}
        <x-admin.form-section
            title="Thông tin cơ bản"
            subtitle="Các trường có dấu (*) là bắt buộc để phân loại và biên mục tác phẩm."
            heading-id="book-basic-info-heading"
        >
            <div class="bs-ad-form-stack">
                <div class="bs-ad-form-grid-2">
                    <x-admin.form-field
                        label="Tên sách"
                        for="book-title"
                        :required="true"
                        :error="$errors->first('title')"
                    >
                        <input
                            type="text"
                            id="book-title"
                            name="title"
                            class="bs-ad-input @error('title') bs-ad-input-error @enderror"
                            value="{{ old('title', $book?->title) }}"
                            placeholder="Ví dụ: Mắt Biếc"
                            maxlength="200"
                            required
                        >
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Phụ đề"
                        for="book-subtitle"
                        :error="$errors->first('subtitle')"
                    >
                        <input
                            type="text"
                            id="book-subtitle"
                            name="subtitle"
                            class="bs-ad-input @error('subtitle') bs-ad-input-error @enderror"
                            value="{{ old('subtitle', $book?->subtitle) }}"
                            placeholder="Ví dụ: Phiên bản kỷ niệm"
                            maxlength="255"
                        >
                    </x-admin.form-field>
                </div>

                <div class="bs-ad-quick-toast bs-hidden" role="status" aria-live="polite" data-quick-create-toast></div>

                <x-admin.form-field
                    label="Nhà xuất bản"
                    for="book-publisher"
                    :error="$errors->first('publisher_id')"
                >
                    <x-slot:labelAction>
                        <button
                            type="button"
                            class="bs-ad-quick-add-btn"
                            data-quick-create-open="publisher"
                            aria-haspopup="dialog"
                            aria-controls="book-quick-create-modal"
                        >
                            + Thêm nhanh
                        </button>
                        <noscript>
                            <a href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'publishers']) }}" target="_blank" rel="noopener" class="bs-ad-link">Mở quản lý NXB</a>
                        </noscript>
                    </x-slot:labelAction>

                    <select
                        id="book-publisher"
                        name="publisher_id"
                        class="bs-ad-select @error('publisher_id') bs-ad-input-error @enderror"
                        data-quick-create-select="publisher"
                    >
                        <option value="">Chọn nhà xuất bản</option>
                        @foreach ($publishers as $publisher)
                            <option
                                value="{{ $publisher->id }}"
                                @selected((string) old('publisher_id', $book?->publisher_id) === (string) $publisher->id)
                            >
                                {{ $publisher->name }}
                            </option>
                        @endforeach
                    </select>
                </x-admin.form-field>

                <div class="bs-ad-form-grid-2">
                    <x-admin.form-field
                        label="Thể loại"
                        :required="true"
                        help="Chọn ít nhất một thể loại phù hợp."
                        :error="$errors->first('category_ids') ?: $errors->first('category_ids.*')"
                    >
                        <x-slot:labelAction>
                            <button
                                type="button"
                                class="bs-ad-quick-add-btn"
                                data-quick-create-open="category"
                                aria-haspopup="dialog"
                                aria-controls="book-quick-create-modal"
                            >
                                + Thêm nhanh
                            </button>
                            <noscript>
                                <a href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'categories']) }}" target="_blank" rel="noopener" class="bs-ad-link">Quản lý thể loại</a>
                            </noscript>
                        </x-slot:labelAction>

                        <div class="bs-ad-readonly-box{{ $categories->isEmpty() ? '' : ' bs-hidden' }}" data-quick-create-empty="category">
                            <span class="bs-ad-muted-meta">Chưa có thể loại nào.</span>
                            <a href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'categories']) }}" class="bs-ad-link">Quản lý thể loại</a>
                        </div>

                        <div class="bs-ad-checklist-box{{ $categories->isEmpty() ? ' bs-hidden' : '' }}" data-quick-create-box="category">
                            <x-admin.bounded-scroll max-height="sm" label="Danh sách thể loại sách">
                                <div class="bs-ad-checklist-list" data-quick-create-list="category">
                                    @foreach ($categories as $category)
                                        <label class="bs-ad-checklist-item">
                                            <input
                                                type="checkbox"
                                                name="category_ids[]"
                                                value="{{ $category->id }}"
                                                @checked(in_array($category->id, $selectedCategories, true))
                                            >
                                            <span>{{ $category->name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </x-admin.bounded-scroll>
                        </div>
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Tác giả"
                        :required="true"
                        help="Chọn một hoặc nhiều tác giả của tác phẩm."
                        :error="$errors->first('author_ids') ?: $errors->first('author_ids.*')"
                    >
                        <x-slot:labelAction>
                            <button
                                type="button"
                                class="bs-ad-quick-add-btn"
                                data-quick-create-open="author"
                                aria-haspopup="dialog"
                                aria-controls="book-quick-create-modal"
                            >
                                + Thêm nhanh
                            </button>
                            <noscript>
                                <a href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'authors']) }}" target="_blank" rel="noopener" class="bs-ad-link">Quản lý tác giả</a>
                            </noscript>
                        </x-slot:labelAction>

                        <div class="bs-ad-readonly-box{{ $authors->isEmpty() ? '' : ' bs-hidden' }}" data-quick-create-empty="author">
                            <span class="bs-ad-muted-meta">Chưa có tác giả nào.</span>
                            <a href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'authors']) }}" class="bs-ad-link">Quản lý tác giả</a>
                        </div>

                        <div class="bs-ad-checklist-box{{ $authors->isEmpty() ? ' bs-hidden' : '' }}" data-quick-create-box="author">
                            <x-admin.bounded-scroll max-height="sm" label="Danh sách tác giả">
                                <div class="bs-ad-checklist-list" data-quick-create-list="author">
                                    @foreach ($authors as $author)
                                        <label class="bs-ad-checklist-item">
                                            <input
                                                type="checkbox"
                                                name="author_ids[]"
                                                value="{{ $author->id }}"
                                                @checked(in_array($author->id, $selectedAuthors, true))
                                            >
                                            <span>{{ $author->name }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </x-admin.bounded-scroll>
                        </div>
                    </x-admin.form-field>
                </div>

                <x-admin.form-field
                    label="Thẻ mô tả (Tags)"
                    help="Chọn các thẻ chủ đề dùng chung để hỗ trợ lọc và gợi ý sách."
                    :error="$errors->first('tag_ids') ?: $errors->first('tag_ids.*')"
                >
                    <x-slot:labelAction>
                        <button
                            type="button"
                            class="bs-ad-quick-add-btn"
                            data-quick-create-open="tag"
                            aria-haspopup="dialog"
                            aria-controls="book-quick-create-modal"
                        >
                            + Thêm nhanh
                        </button>
                    </x-slot:labelAction>

                    @php $hasTags = isset($tags) && $tags->isNotEmpty(); @endphp
                    <div class="bs-ad-readonly-box{{ $hasTags ? ' bs-hidden' : '' }}" data-quick-create-empty="tag">
                        <span class="bs-ad-muted-meta">Chưa có thẻ mô tả nào. Nhấn "+ Thêm nhanh" để tạo thẻ mới.</span>
                    </div>

                    <div class="bs-ad-checklist-box{{ $hasTags ? '' : ' bs-hidden' }}" data-quick-create-box="tag">
                        <x-admin.bounded-scroll max-height="sm" label="Danh sách thẻ mô tả">
                            <div class="bs-ad-checklist-list" data-quick-create-list="tag">
                                @if (isset($tags))
                                    @foreach ($tags as $tag)
                                        <label class="bs-ad-checklist-item">
                                            <input
                                                type="checkbox"
                                                name="tag_ids[]"
                                                value="{{ $tag->id }}"
                                                @checked(in_array($tag->id, $selectedTags, true))
                                            >
                                            <span>#{{ $tag->name }}</span>
                                        </label>
                                    @endforeach
                                @endif
                            </div>
                        </x-admin.bounded-scroll>
                    </div>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        {{-- B. Thông tin xuất bản --}}
        <x-admin.form-section
            title="Thông tin xuất bản"
            subtitle="Dữ liệu năm phát hành và ngôn ngữ chính của tác phẩm."
            heading-id="book-publish-meta-heading"
        >
            <div class="bs-ad-form-grid-2">
                <x-admin.form-field
                    label="Năm xuất bản"
                    for="book-publication-year"
                    :error="$errors->first('publication_year')"
                >
                    <input
                        type="number"
                        id="book-publication-year"
                        name="publication_year"
                        class="bs-ad-input @error('publication_year') bs-ad-input-error @enderror"
                        min="1900"
                        max="{{ (int) date('Y') + 2 }}"
                        value="{{ old('publication_year', $book?->publication_year) }}"
                        placeholder="Ví dụ: 2026"
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Ngôn ngữ"
                    for="book-language-code"
                    :error="$errors->first('language_code')"
                >
                    <select
                        id="book-language-code"
                        name="language_code"
                        class="bs-ad-select @error('language_code') bs-ad-input-error @enderror"
                    >
                        <option value="vi" @selected(old('language_code', $book?->language_code ?? 'vi') === 'vi')>Tiếng Việt (vi)</option>
                        <option value="en" @selected(old('language_code', $book?->language_code) === 'en')>Tiếng Anh (en)</option>
                        <option value="other" @selected(old('language_code', $book?->language_code) === 'other')>Ngôn ngữ khác</option>
                    </select>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>

        {{-- D. Nội dung giới thiệu --}}
        <x-admin.form-section
            title="Nội dung giới thiệu"
            subtitle="Hiển thị trên thẻ sản phẩm và trang chi tiết sách công khai."
            heading-id="book-description-heading"
        >
            <div class="bs-ad-form-stack">
                <x-admin.form-field
                    label="Tóm tắt ngắn"
                    for="book-summary"
                    help="Khuyến nghị 1–3 câu súc tích (tối đa 1.000 ký tự)."
                    :error="$errors->first('summary')"
                >
                    <textarea
                        id="book-summary"
                        name="summary"
                        rows="3"
                        class="bs-ad-textarea @error('summary') bs-ad-input-error @enderror"
                        placeholder="Giới thiệu nhanh về chủ đề và điểm nổi bật của tác phẩm..."
                    >{{ old('summary', $book?->summary) }}</textarea>
                </x-admin.form-field>

                <x-admin.form-field
                    label="Mô tả chi tiết"
                    for="book-description"
                    :error="$errors->first('description')"
                >
                    <textarea
                        id="book-description"
                        name="description"
                        rows="5"
                        class="bs-ad-textarea @error('description') bs-ad-input-error @enderror"
                        placeholder="Nội dung chi tiết, bố cục chương mục hoặc ghi chú biên tập..."
                    >{{ old('description', $book?->description) }}</textarea>
                </x-admin.form-field>
            </div>
        </x-admin.form-section>
    </div>

    {{-- Cột phụ: Ảnh bìa & Cài đặt hiển thị / Hành động lưu --}}
    <div class="bs-ad-book-form-side">
        {{-- C. Hình ảnh --}}
        <x-admin.form-section
            title="Hình ảnh bìa"
            subtitle="Định dạng JPG, PNG hoặc WEBP, tối đa 3 MB."
            heading-id="book-cover-heading"
        >
            <div class="bs-ad-cover-uploader" data-cover-uploader>
                <div class="bs-ad-cover-preview-frame">
                    <img
                        src="{{ $existingCoverUrl ?? '' }}"
                        alt="Xem trước ảnh bìa sách"
                        class="bs-ad-cover-preview-img{{ $existingCoverUrl ? '' : ' bs-hidden' }}"
                        data-cover-preview
                        data-initial-src="{{ $existingCoverUrl ?? '' }}"
                    >
                    <div class="bs-ad-cover-placeholder{{ $existingCoverUrl ? ' bs-hidden' : '' }}" data-cover-placeholder>
                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="3" y="3" width="18" height="18" rx="2" ry="2"/>
                            <circle cx="8.5" cy="8.5" r="1.5"/>
                            <polyline points="21 15 16 10 5 21"/>
                        </svg>
                        <span>Chưa có ảnh bìa</span>
                    </div>
                </div>

                <x-admin.form-field
                    label="Chọn tệp ảnh bìa"
                    for="book-cover"
                    :error="$errors->first('cover')"
                >
                    <input
                        type="file"
                        id="book-cover"
                        name="cover"
                        accept=".jpg,.jpeg,.png,.webp"
                        class="bs-ad-file-input @error('cover') bs-ad-input-error @enderror"
                        data-cover-input
                    >
                </x-admin.form-field>

                <div class="bs-ad-cover-actions">
                    <span class="bs-ad-muted-meta" data-cover-filename>
                        {{ $existingCoverUrl ? 'Đang dùng ảnh bìa hiện tại' : 'Chưa chọn tệp ảnh bìa' }}
                    </span>
                    <button
                        type="button"
                        class="bs-ui-btn bs-ui-btn-secondary bs-ui-btn-sm bs-hidden"
                        data-cover-clear
                    >
                        Hủy chọn ảnh
                    </button>
                </div>
            </div>
        </x-admin.form-section>

        {{-- E. Hiển thị trên cửa hàng & Lưu --}}
        <x-admin.form-section
            title="Hiển thị trên cửa hàng"
            subtitle="{{ $book ? 'Trạng thái phát hành được điều chỉnh tại trang chi tiết tác phẩm.' : 'Tác phẩm mới được lưu ở trạng thái Bản nháp cho tới khi có ít nhất 1 phiên bản đang bán.' }}"
            heading-id="book-visibility-heading"
        >
            <div class="bs-ad-form-stack">
                <div>
                    <input type="hidden" name="is_featured" value="0">
                    <x-admin.toggle-switch
                        id="book-is-featured"
                        name="is_featured"
                        label="Đánh dấu là sách nổi bật"
                        :checked="(bool) old('is_featured', $book?->is_featured ?? false)"
                    />
                </div>

                <div class="bs-ad-form-footer-bar">
                    <x-admin.button variant="secondary" :href="$cancelHref">
                        Hủy
                    </x-admin.button>
                    <x-admin.button type="submit" variant="primary">
                        {{ $submitLabel }}
                    </x-admin.button>
                </div>
            </div>
        </x-admin.form-section>
    </div>
</div>
