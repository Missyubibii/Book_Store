{{--
    Quản lý Phân loại Danh mục Sách (Thể loại, Tác giả, Nhà xuất bản)
    - Entry point: GET /quan-tri/danh-muc-sach (`admin.catalog.taxonomy.index`)
    - Biểu mẫu tạo mới đóng mặc định bên trong Modal `<x-admin.modal>`, chỉ mở khi người dùng nhấn nút
      `+ Thêm thể loại` / `+ Thêm tác giả` / `+ Thêm nhà xuất bản`, hoặc tự mở khi đang chỉnh sửa / có lỗi xác thực.
    - Ràng buộc an toàn: Chặn vòng lặp phân cấp thể loại và chặn xóa khi còn bản ghi liên kết.
--}}
@extends('layouts.admin')

@section('title', 'Phân loại danh mục — Book_Store')
@section('header_title', 'Phân loại danh mục')

@section('content')
@php
    $isEditing = $editingCategory !== null || $editingAuthor !== null || $editingPublisher !== null;
    $shouldOpenModal = $isEditing || $errors->any();

    $createButtonLabel = match ($activeTab) {
        'authors' => 'Thêm tác giả',
        'publishers' => 'Thêm nhà xuất bản',
        default => 'Thêm thể loại',
    };

    $modalTitle = match ($activeTab) {
        'authors' => $editingAuthor ? 'Chỉnh sửa tác giả' : 'Thêm tác giả',
        'publishers' => $editingPublisher ? 'Chỉnh sửa nhà xuất bản' : 'Thêm nhà xuất bản',
        default => $editingCategory ? 'Chỉnh sửa thể loại' : 'Thêm thể loại',
    };

    $activePaginator = match ($activeTab) {
        'authors' => $authors,
        'publishers' => $publishers,
        default => $categories,
    };

    $cardTitle = match ($activeTab) {
        'authors' => 'Danh sách tác giả',
        'publishers' => 'Danh sách nhà xuất bản',
        default => 'Danh sách thể loại',
    };
@endphp

<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Phân loại danh mục"
        subtitle="Quản lý thể loại, tác giả và nhà xuất bản."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Phân loại danh mục</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.books.index')">
                Quản lý sách
            </x-admin.button>
            <x-admin.button
                type="button"
                variant="primary"
                data-ui-modal-open="taxonomy-form-modal"
            >
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="12" y1="5" x2="12" y2="19"/>
                    <line x1="5" y1="12" x2="19" y2="12"/>
                </svg>
                <span>{{ $createButtonLabel }}</span>
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. LINE TABS ==================== --}}
    <x-admin.line-tabs label="Nhóm phân loại danh mục sách">
        <a
            href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'categories']) }}"
            class="bs-ui-line-tab {{ $activeTab === 'categories' ? 'is-active' : '' }}"
            role="tab"
            aria-selected="{{ $activeTab === 'categories' ? 'true' : 'false' }}"
        >
            <span>Thể loại</span>
            <span class="bs-ui-line-tab-count">{{ number_format($counts['categories'], 0, ',', '.') }}</span>
        </a>
        <a
            href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'authors']) }}"
            class="bs-ui-line-tab {{ $activeTab === 'authors' ? 'is-active' : '' }}"
            role="tab"
            aria-selected="{{ $activeTab === 'authors' ? 'true' : 'false' }}"
        >
            <span>Tác giả</span>
            <span class="bs-ui-line-tab-count">{{ number_format($counts['authors'], 0, ',', '.') }}</span>
        </a>
        <a
            href="{{ route('admin.catalog.taxonomy.index', ['tab' => 'publishers']) }}"
            class="bs-ui-line-tab {{ $activeTab === 'publishers' ? 'is-active' : '' }}"
            role="tab"
            aria-selected="{{ $activeTab === 'publishers' ? 'true' : 'false' }}"
        >
            <span>Nhà xuất bản</span>
            <span class="bs-ui-line-tab-count">{{ number_format($counts['publishers'], 0, ',', '.') }}</span>
        </a>
    </x-admin.line-tabs>

    {{-- ==================== 3. FULL-WIDTH TABLE CARD ==================== --}}
    <x-admin.content-card :title="$cardTitle" heading-id="taxonomy-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $activePaginator->firstItem() ?? 0 }} – {{ $activePaginator->lastItem() ?? 0 }} / {{ number_format($activePaginator->total(), 0, ',', '.') }} mục
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.catalog.taxonomy.index')">
            <input type="hidden" name="tab" value="{{ $activeTab }}">
            <x-admin.search-field
                id="taxonomy-search"
                name="search"
                :value="$search"
                label="Tìm kiếm trong nhóm phân loại"
                :placeholder="match ($activeTab) {
                    'authors' => 'Tìm theo tên tác giả hoặc quốc tịch...',
                    'publishers' => 'Tìm theo tên nhà xuất bản hoặc địa chỉ...',
                    default => 'Tìm theo tên thể loại hoặc slug...',
                }"
            />
            <x-admin.button type="submit" variant="primary" size="sm">Tìm kiếm</x-admin.button>
            @if ($search !== '')
                <x-admin.button
                    variant="secondary"
                    size="sm"
                    :href="route('admin.catalog.taxonomy.index', ['tab' => $activeTab])"
                >
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($activeTab === 'categories')
            @if ($categories->isEmpty())
                <x-admin.empty-state
                    title="Chưa có thể loại nào"
                    description="Tạo thể loại để phân nhóm tác phẩm sách in và eBook một cách rõ ràng."
                >
                    <x-slot:icon>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/>
                            <line x1="7" y1="7" x2="7.01" y2="7"/>
                        </svg>
                    </x-slot:icon>
                    <x-admin.button type="button" variant="primary" size="sm" data-ui-modal-open="taxonomy-form-modal">
                        + Thêm thể loại
                    </x-admin.button>
                </x-admin.empty-state>
            @else
                <x-admin.data-table>
                    <thead>
                        <tr>
                            <th>THỂ LOẠI</th>
                            <th>THỂ LOẠI CHA</th>
                            <th>SỐ TÁC PHẨM</th>
                            <th>THỨ TỰ</th>
                            <th>TRẠNG THÁI</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($categories as $category)
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name">{{ $category->name }}</span>
                                        <span class="bs-ad-branch-code-tag">{{ $category->slug }}</span>
                                    </div>
                                </td>
                                <td>{{ $category->parent?->name ?? 'Cấp gốc' }}</td>
                                <td>{{ $category->books_count }} tác phẩm</td>
                                <td>{{ $category->sort_order }}</td>
                                <td>
                                    <x-admin.status-badge :variant="$category->is_active ? 'success' : 'neutral'" :dot="$category->is_active">
                                        {{ $category->is_active ? 'Đang hiển thị' : 'Đang ẩn' }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="bs-ad-td-action">
                                    <div class="bs-ad-inline-actions">
                                        <x-admin.button
                                            variant="secondary"
                                            size="sm"
                                            :href="route('admin.catalog.taxonomy.index', ['tab' => 'categories', 'edit' => $category->id])"
                                        >
                                            Sửa
                                        </x-admin.button>
                                        <form method="POST" action="{{ route('admin.catalog.categories.destroy', $category) }}" data-admin-form>
                                            @csrf
                                            @method('DELETE')
                                            <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                Xóa
                                            </x-admin.button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-admin.data-table>
                <x-admin.pagination :paginator="$categories" />
            @endif
        @elseif ($activeTab === 'authors')
            @if ($authors->isEmpty())
                <x-admin.empty-state
                    title="Chưa có tác giả nào"
                    description="Thêm hồ sơ tác giả để gắn kết nhiều-nhiều với các tác phẩm trong danh mục."
                >
                    <x-slot:icon>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                            <circle cx="12" cy="7" r="4"/>
                        </svg>
                    </x-slot:icon>
                    <x-admin.button type="button" variant="primary" size="sm" data-ui-modal-open="taxonomy-form-modal">
                        + Thêm tác giả
                    </x-admin.button>
                </x-admin.empty-state>
            @else
                <x-admin.data-table>
                    <thead>
                        <tr>
                            <th>TÁC GIẢ</th>
                            <th>QUỐC TỊCH</th>
                            <th>SỐ TÁC PHẨM</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($authors as $author)
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name">{{ $author->name }}</span>
                                        <span class="bs-ad-branch-code-tag">{{ $author->slug }}</span>
                                    </div>
                                </td>
                                <td>{{ $author->nationality ?? 'Chưa cập nhật' }}</td>
                                <td>{{ $author->books_count }} tác phẩm</td>
                                <td class="bs-ad-td-action">
                                    <div class="bs-ad-inline-actions">
                                        <x-admin.button
                                            variant="secondary"
                                            size="sm"
                                            :href="route('admin.catalog.taxonomy.index', ['tab' => 'authors', 'edit' => $author->id])"
                                        >
                                            Sửa
                                        </x-admin.button>
                                        <form method="POST" action="{{ route('admin.catalog.authors.destroy', $author) }}" data-admin-form>
                                            @csrf
                                            @method('DELETE')
                                            <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                Xóa
                                            </x-admin.button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-admin.data-table>
                <x-admin.pagination :paginator="$authors" />
            @endif
        @else
            @if ($publishers->isEmpty())
                <x-admin.empty-state
                    title="Chưa có nhà xuất bản nào"
                    description="Thêm nhà xuất bản (tách biệt với nhà cung cấp và chi nhánh) để gắn vào thông tin tác phẩm."
                >
                    <x-slot:icon>
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M3 21h18"/>
                            <path d="M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16"/>
                        </svg>
                    </x-slot:icon>
                    <x-admin.button type="button" variant="primary" size="sm" data-ui-modal-open="taxonomy-form-modal">
                        + Thêm nhà xuất bản
                    </x-admin.button>
                </x-admin.empty-state>
            @else
                <x-admin.data-table>
                    <thead>
                        <tr>
                            <th>NHÀ XUẤT BẢN</th>
                            <th>ĐỊA CHỈ / TRANG WEB</th>
                            <th>SỐ TÁC PHẨM</th>
                            <th class="bs-ad-th-action">THAO TÁC</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($publishers as $publisher)
                            <tr>
                                <td>
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name">{{ $publisher->name }}</span>
                                        <span class="bs-ad-branch-code-tag">{{ $publisher->slug }}</span>
                                    </div>
                                </td>
                                <td>
                                    <div class="bs-ad-branch-cell">
                                        <span>{{ $publisher->address ?? 'Chưa cập nhật địa chỉ' }}</span>
                                        @if ($publisher->website)
                                            <span class="bs-ad-muted-meta">{{ $publisher->website }}</span>
                                        @endif
                                    </div>
                                </td>
                                <td>{{ $publisher->books_count }} tác phẩm</td>
                                <td class="bs-ad-td-action">
                                    <div class="bs-ad-inline-actions">
                                        <x-admin.button
                                            variant="secondary"
                                            size="sm"
                                            :href="route('admin.catalog.taxonomy.index', ['tab' => 'publishers', 'edit' => $publisher->id])"
                                        >
                                            Sửa
                                        </x-admin.button>
                                        <form method="POST" action="{{ route('admin.catalog.publishers.destroy', $publisher) }}" data-admin-form>
                                            @csrf
                                            @method('DELETE')
                                            <x-admin.button type="submit" variant="danger-soft" size="sm">
                                                Xóa
                                            </x-admin.button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </x-admin.data-table>
                <x-admin.pagination :paginator="$publishers" />
            @endif
        @endif
    </x-admin.content-card>

    {{-- ==================== 4. MODAL TẠO MỚI / CHỈNH SỬA (ĐÓNG MẶC ĐỊNH) ==================== --}}
    <x-admin.modal
        id="taxonomy-form-modal"
        :title="$modalTitle"
        :open="$shouldOpenModal"
        size="lg"
    >
        @if ($activeTab === 'categories')
            <form
                method="POST"
                action="{{ $editingCategory ? route('admin.catalog.categories.update', $editingCategory) : route('admin.catalog.categories.store') }}"
                class="bs-ad-form-stack"
                data-admin-form
                novalidate
            >
                @csrf
                @if ($editingCategory)
                    @method('PATCH')
                @endif

                <x-admin.form-field
                    label="Tên thể loại"
                    for="category-name"
                    :required="true"
                    :error="$errors->first('name')"
                >
                    <input
                        type="text"
                        id="category-name"
                        name="name"
                        class="bs-ad-input @error('name') bs-ad-input-error @enderror"
                        value="{{ old('name', $editingCategory?->name) }}"
                        placeholder="Ví dụ: Văn học Việt Nam"
                        required
                    >
                </x-admin.form-field>

                <div class="bs-ad-form-grid-2">
                    <x-admin.form-field
                        label="Thể loại cha"
                        for="category-parent-id"
                        :error="$errors->first('parent_id')"
                    >
                        <select
                            id="category-parent-id"
                            name="parent_id"
                            class="bs-ad-select @error('parent_id') bs-ad-input-error @enderror"
                        >
                            <option value="">Cấp gốc (Không có thể loại cha)</option>
                            @foreach ($parentCategoryOptions as $parentOption)
                                <option
                                    value="{{ $parentOption->id }}"
                                    @selected((string) old('parent_id', $editingCategory?->parent_id) === (string) $parentOption->id)
                                >
                                    {{ $parentOption->name }}
                                </option>
                            @endforeach
                        </select>
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Thứ tự hiển thị"
                        for="category-sort-order"
                        :error="$errors->first('sort_order')"
                    >
                        <input
                            type="number"
                            id="category-sort-order"
                            name="sort_order"
                            class="bs-ad-input @error('sort_order') bs-ad-input-error @enderror"
                            min="0"
                            max="9999"
                            value="{{ old('sort_order', $editingCategory?->sort_order ?? 0) }}"
                        >
                    </x-admin.form-field>
                </div>

                <x-admin.form-field
                    label="Mô tả ngắn"
                    for="category-description"
                    :error="$errors->first('description')"
                >
                    <textarea
                        id="category-description"
                        name="description"
                        rows="3"
                        class="bs-ad-textarea @error('description') bs-ad-input-error @enderror"
                        placeholder="Giới thiệu ngắn gọn về thể loại này..."
                    >{{ old('description', $editingCategory?->description) }}</textarea>
                </x-admin.form-field>

                <div>
                    <input type="hidden" name="is_active" value="0">
                    <x-admin.toggle-switch
                        id="category-is-active"
                        name="is_active"
                        label="Hiển thị thể loại trên danh mục công khai"
                        :checked="(bool) old('is_active', $editingCategory?->is_active ?? true)"
                    />
                </div>

                <div class="bs-ad-form-footer-bar">
                    @if ($editingCategory)
                        <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index', ['tab' => 'categories'])">
                            Hủy
                        </x-admin.button>
                    @else
                        <x-admin.button type="button" variant="secondary" data-ui-modal-close>
                            Hủy
                        </x-admin.button>
                    @endif
                    <x-admin.button type="submit" variant="primary">
                        {{ $editingCategory ? 'Lưu thay đổi' : 'Tạo thể loại' }}
                    </x-admin.button>
                </div>
            </form>
        @elseif ($activeTab === 'authors')
            <form
                method="POST"
                action="{{ $editingAuthor ? route('admin.catalog.authors.update', $editingAuthor) : route('admin.catalog.authors.store') }}"
                class="bs-ad-form-stack"
                data-admin-form
                novalidate
            >
                @csrf
                @if ($editingAuthor)
                    @method('PATCH')
                @endif

                <x-admin.form-field
                    label="Tên tác giả"
                    for="author-name"
                    :required="true"
                    :error="$errors->first('name')"
                >
                    <input
                        type="text"
                        id="author-name"
                        name="name"
                        class="bs-ad-input @error('name') bs-ad-input-error @enderror"
                        value="{{ old('name', $editingAuthor?->name) }}"
                        placeholder="Ví dụ: Nguyễn Nhật Ánh"
                        required
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Quốc tịch"
                    for="author-nationality"
                    :error="$errors->first('nationality')"
                >
                    <input
                        type="text"
                        id="author-nationality"
                        name="nationality"
                        class="bs-ad-input @error('nationality') bs-ad-input-error @enderror"
                        value="{{ old('nationality', $editingAuthor?->nationality) }}"
                        placeholder="Ví dụ: Việt Nam"
                    >
                </x-admin.form-field>

                <x-admin.form-field
                    label="Tiểu sử ngắn"
                    for="author-bio"
                    :error="$errors->first('bio')"
                >
                    <textarea
                        id="author-bio"
                        name="bio"
                        rows="3"
                        class="bs-ad-textarea @error('bio') bs-ad-input-error @enderror"
                        placeholder="Thông tin giới thiệu tác giả..."
                    >{{ old('bio', $editingAuthor?->bio) }}</textarea>
                </x-admin.form-field>

                <div class="bs-ad-form-footer-bar">
                    @if ($editingAuthor)
                        <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index', ['tab' => 'authors'])">
                            Hủy
                        </x-admin.button>
                    @else
                        <x-admin.button type="button" variant="secondary" data-ui-modal-close>
                            Hủy
                        </x-admin.button>
                    @endif
                    <x-admin.button type="submit" variant="primary">
                        {{ $editingAuthor ? 'Lưu thay đổi' : 'Thêm tác giả' }}
                    </x-admin.button>
                </div>
            </form>
        @else
            <form
                method="POST"
                action="{{ $editingPublisher ? route('admin.catalog.publishers.update', $editingPublisher) : route('admin.catalog.publishers.store') }}"
                class="bs-ad-form-stack"
                data-admin-form
                novalidate
            >
                @csrf
                @if ($editingPublisher)
                    @method('PATCH')
                @endif

                <x-admin.form-field
                    label="Tên nhà xuất bản"
                    for="publisher-name"
                    :required="true"
                    :error="$errors->first('name')"
                >
                    <input
                        type="text"
                        id="publisher-name"
                        name="name"
                        class="bs-ad-input @error('name') bs-ad-input-error @enderror"
                        value="{{ old('name', $editingPublisher?->name) }}"
                        placeholder="Ví dụ: NXB Trẻ"
                        required
                    >
                </x-admin.form-field>

                <div class="bs-ad-form-grid-2">
                    <x-admin.form-field
                        label="Trang web"
                        for="publisher-website"
                        :error="$errors->first('website')"
                    >
                        <input
                            type="url"
                            id="publisher-website"
                            name="website"
                            class="bs-ad-input @error('website') bs-ad-input-error @enderror"
                            value="{{ old('website', $editingPublisher?->website) }}"
                            placeholder="https://nxbtre.com.vn"
                        >
                    </x-admin.form-field>

                    <x-admin.form-field
                        label="Địa chỉ"
                        for="publisher-address"
                        :error="$errors->first('address')"
                    >
                        <input
                            type="text"
                            id="publisher-address"
                            name="address"
                            class="bs-ad-input @error('address') bs-ad-input-error @enderror"
                            value="{{ old('address', $editingPublisher?->address) }}"
                            placeholder="Quận 3, TP. Hồ Chí Minh"
                        >
                    </x-admin.form-field>
                </div>

                <x-admin.form-field
                    label="Mô tả"
                    for="publisher-description"
                    :error="$errors->first('description')"
                >
                    <textarea
                        id="publisher-description"
                        name="description"
                        rows="3"
                        class="bs-ad-textarea @error('description') bs-ad-input-error @enderror"
                        placeholder="Ghi chú thông tin nhà xuất bản..."
                    >{{ old('description', $editingPublisher?->description) }}</textarea>
                </x-admin.form-field>

                <div class="bs-ad-form-footer-bar">
                    @if ($editingPublisher)
                        <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index', ['tab' => 'publishers'])">
                            Hủy
                        </x-admin.button>
                    @else
                        <x-admin.button type="button" variant="secondary" data-ui-modal-close>
                            Hủy
                        </x-admin.button>
                    @endif
                    <x-admin.button type="submit" variant="primary">
                        {{ $editingPublisher ? 'Lưu thay đổi' : 'Thêm nhà xuất bản' }}
                    </x-admin.button>
                </div>
            </form>
        @endif
    </x-admin.modal>
</div>
@endsection
