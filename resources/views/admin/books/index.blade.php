{{--
    Danh sách Quản trị Sách (Tác phẩm & Phiên bản Sách in / eBook)
    - Entry point: GET /quan-tri/sach (`admin.books.index`)
    - Hỗ trợ lọc theo từ khóa (tên sách, tác giả, SKU, ISBN), thể loại, định dạng và trạng thái phát hành.
--}}
@extends('layouts.admin')

@section('title', 'Quản lý sách — Book_Store')
@section('header_title', 'Quản lý sách')

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Quản lý sách"
        subtitle="Quản lý danh mục tác phẩm, phiên bản sách in, eBook và trạng thái phát hành."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Quản lý sách</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            @if (\App\Support\Environment\DeveloperToolsGate::isEnabled())
                <x-admin.button variant="secondary" :href="route('admin.devtools.index')">
                    Công cụ phát triển
                </x-admin.button>
            @endif
            <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index')">
                Phân loại danh mục
            </x-admin.button>
            <x-admin.button variant="primary" :href="route('admin.books.create')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <line x1="12" y1="5" x2="12" y2="19"/>
                    <line x1="5" y1="12" x2="19" y2="12"/>
                </svg>
                <span>Thêm sách mới</span>
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. KPI SUMMARY CARDS ==================== --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng tác phẩm"
            :value="number_format($summary['total_books'], 0, ',', '.')"
            subtext="Hồ sơ tác phẩm trong hệ thống"
            variant="blue"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                    <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Đang phát hành"
            :value="number_format($summary['published_books'], 0, ',', '.')"
            subtext="Hiển thị công khai tại /sach"
            variant="green"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                    <polyline points="22 4 12 14.01 9 11.01"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Phiên bản sách in"
            :value="number_format($summary['printed_editions'], 0, ',', '.')"
            subtext="Phiên bản vật lý có SKU / ISBN"
            variant="purple"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/>
                    <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>

        <x-admin.kpi-card
            label="Phiên bản eBook"
            :value="number_format($summary['ebook_editions'], 0, ',', '.')"
            subtext="Ấn phẩm số bảo vệ tệp riêng tư"
            variant="amber"
        >
            <x-slot:icon>
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <rect x="4" y="2" width="16" height="20" rx="2" ry="2"/>
                    <line x1="8" y1="6" x2="16" y2="6"/>
                    <line x1="8" y1="10" x2="16" y2="10"/>
                    <line x1="8" y1="14" x2="12" y2="14"/>
                </svg>
            </x-slot:icon>
        </x-admin.kpi-card>
    </div>

    {{-- ==================== 3. CONTENT CARD + FILTER TOOLBAR + TABLE ==================== --}}
    <x-admin.content-card title="Danh sách tác phẩm" heading-id="books-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $books->firstItem() ?? 0 }} – {{ $books->lastItem() ?? 0 }} / {{ number_format($books->total(), 0, ',', '.') }} tác phẩm
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.books.index')">
            <x-admin.search-field
                id="books-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm tác phẩm sách"
                placeholder="Tìm theo tên sách, tác giả, ISBN hoặc SKU..."
            />

            <x-admin.filter-select id="books-category-filter" name="category_id" label="Lọc theo thể loại">
                <option value="">Tất cả thể loại</option>
                @foreach ($categoryOptions as $categoryOption)
                    <option
                        value="{{ $categoryOption->id }}"
                        @selected((string) $filters['category_id'] === (string) $categoryOption->id)
                    >
                        {{ $categoryOption->name }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="books-format-filter" name="format" label="Lọc theo định dạng">
                <option value="">Tất cả định dạng</option>
                @foreach ($formatOptions as $formatOption)
                    <option
                        value="{{ $formatOption->value }}"
                        @selected($filters['format'] === $formatOption->value)
                    >
                        {{ $formatOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="books-status-filter" name="status" label="Lọc theo trạng thái">
                <option value="">Tất cả trạng thái</option>
                @foreach ($statusOptions as $statusOption)
                    <option
                        value="{{ $statusOption->value }}"
                        @selected($filters['status'] === $statusOption->value)
                    >
                        {{ $statusOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

            @if ($filters['search'] !== '' || $filters['status'] !== '' || $filters['category_id'] !== null || $filters['format'] !== '')
                <x-admin.button variant="secondary" size="sm" :href="route('admin.books.index')">
                    Xóa lọc
                </x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($books->isEmpty())
            <x-admin.empty-state
                title="Chưa có sách nào"
                description="{{ ($filters['search'] !== '' || $filters['status'] !== '' || $filters['category_id'] !== null || $filters['format'] !== '') ? 'Không tìm thấy tác phẩm nào phù hợp với bộ lọc hiện tại.' : 'Bắt đầu xây dựng danh mục bằng cách thêm tác phẩm sách đầu tiên.' }}"
            >
                <x-slot:icon>
                    <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/>
                        <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>
                    </svg>
                </x-slot:icon>
                <x-admin.button variant="primary" size="sm" :href="route('admin.books.create')">
                    + Thêm sách mới
                </x-admin.button>
            </x-admin.empty-state>
        @else
            <form
                id="bulk-publish-books-form"
                method="POST"
                action="{{ route('admin.books.bulk-publish') }}"
                class="bs-ad-col-toolbar"
                data-confirm-state
                data-confirm-title="Phát hành hàng loạt sách đã chọn"
                data-confirm-message="Xác nhận phát hành các tác phẩm đủ điều kiện đã được đánh dấu? Các sách thiếu ảnh bìa chính hoặc chưa có phiên bản đang bán hợp lệ sẽ được giữ lại ở trạng thái Bản nháp."
                data-confirm-action="Phát hành sách đã chọn"
                data-confirm-variant="primary"
            >
                @csrf
                <x-admin.button type="submit" variant="secondary" size="sm">
                    Phát hành sách đã chọn
                </x-admin.button>
                <span class="bs-ad-muted-meta">
                    Đánh dấu các sách muốn phát hành rồi nhấn xác nhận 1 lần (hệ thống tự tái kiểm tra điều kiện và ghi Nhật ký hoạt động).
                </span>
            </form>

            <x-admin.data-table>
                <thead>
                    <tr>
                        <th style="width: 2.5rem;" aria-label="Chọn sách">CHỌN</th>
                        <th>TÁC PHẨM &amp; TÁC GIẢ</th>
                        <th>THỂ LOẠI</th>
                        <th>ĐỊNH DẠNG</th>
                        <th>GIÁ TỪ (VNĐ)</th>
                        <th>TRẠNG THÁI</th>
                        <th>CẬP NHẬT</th>
                        <th class="bs-ad-th-action">THAO TÁC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($books as $book)
                        @php
                            $lowestPrice = $book->lowestActivePriceVnd();
                            $hasPrinted = $book->editions->contains(fn ($e) => $e->isPrinted());
                            $hasEbook = $book->editions->contains(fn ($e) => $e->isEbook());
                        @endphp
                        <tr>
                            <td>
                                <input
                                    type="checkbox"
                                    name="book_ids[]"
                                    value="{{ $book->id }}"
                                    form="bulk-publish-books-form"
                                    aria-label="Chọn sách {{ $book->title }}"
                                >
                            </td>
                            <td>
                                <div class="bs-ad-book-cell">
                                    @if ($book->coverUrl())
                                        <div class="bs-ad-book-thumb">
                                            <img src="{{ $book->coverUrl() }}" alt="Ảnh bìa {{ $book->title }}" loading="lazy">
                                        </div>
                                    @else
                                        <div class="bs-ad-book-thumb-placeholder" aria-hidden="true">
                                            {{ mb_strtoupper(mb_substr($book->title, 0, 2)) }}
                                        </div>
                                    @endif
                                    <div class="bs-ad-branch-cell">
                                        <span class="bs-ad-user-name">{{ $book->title }}</span>
                                        <span class="bs-ad-muted-meta">
                                            {{ $book->authors->isNotEmpty() ? $book->authors->pluck('name')->implode(', ') : 'Chưa gắn tác giả' }}
                                        </span>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-login-badges">
                                    @foreach ($book->categories->take(2) as $category)
                                        <x-admin.status-badge variant="neutral">{{ $category->name }}</x-admin.status-badge>
                                    @endforeach
                                    @if ($book->categories->count() > 2)
                                        <x-admin.status-badge variant="neutral">+{{ $book->categories->count() - 2 }}</x-admin.status-badge>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="bs-ad-login-badges">
                                    @if ($hasPrinted)
                                        <x-admin.status-badge variant="info">Sách in</x-admin.status-badge>
                                    @endif
                                    @if ($hasEbook)
                                        <x-admin.status-badge variant="success">eBook</x-admin.status-badge>
                                    @endif
                                    @if (! $hasPrinted && ! $hasEbook)
                                        <span class="bs-ad-muted-meta">Chưa có phiên bản</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                @if ($lowestPrice !== null)
                                    <span class="bs-ad-user-name">{{ \App\Support\Formatters::formatVnd($lowestPrice) }}</span>
                                @else
                                    <span class="bs-ad-muted-meta">—</span>
                                @endif
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$book->status->badgeVariant()" :dot="$book->status === \App\Enums\BookStatus::Published">
                                    {{ $book->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td>
                                <span class="bs-ad-muted-meta">{{ \App\Support\Formatters::formatDateTime($book->updated_at) }}</span>
                            </td>
                            <td class="bs-ad-td-action">
                                <div class="bs-ad-inline-actions">
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.books.show', $book)">
                                        Chi tiết
                                    </x-admin.button>
                                    @if ($book->editions->isNotEmpty())
                                        <x-admin.button variant="secondary" size="sm" :href="route('admin.books.show', ['book' => $book, 'tab' => 'pricing']) . '#commercial-pricing-section'">
                                            Định giá
                                        </x-admin.button>
                                    @endif
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.books.edit', $book)">
                                        Sửa
                                    </x-admin.button>
                                    <form
                                        method="POST"
                                        action="{{ route('admin.books.destroy', $book) }}"
                                        data-confirm-state
                                        data-confirm-title="Xóa tác phẩm sách"
                                        data-confirm-message="Xóa tác phẩm {{ $book->title }} cùng toàn bộ phiên bản, ảnh và bản đọc thử? Thao tác không thể hoàn tác."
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
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            <x-admin.pagination :paginator="$books" />
        @endif
    </x-admin.content-card>
</div>
@endsection
