{{--
    Trang kết quả Tìm kiếm Toàn cục Quản trị (Admin Global Search Results)
    - Entry point: GET /quan-tri/tim-kiem (`admin.search.index`)
    - Flow: GlobalSearchController::index -> AdminGlobalSearchService::searchFull -> Blade View
    - Bảo mật: Tuyệt đối không sử dụng `{!! !!}`; tô sáng từ khóa bằng mảng phân đoạn thoát HTML an toàn.
--}}
@extends('layouts.admin')

@php
    use App\Services\Search\AdminGlobalSearchService;
@endphp

@section('title', ($query !== '' ? 'Tìm kiếm: '.$query.' — ' : 'Tìm kiếm toàn cục — ').'Book_Store')
@section('header_title', 'Tìm kiếm toàn cục')

@section('content')
<div class="bs-ad-dashboard-canvas bs-gs-page">
    <x-admin.page-header
        title="Tìm kiếm toàn cục quản trị"
        subtitle="Tra cứu nhanh sách, đơn hàng, hóa đơn, vận đơn, tồn kho, nhà cung cấp và nhân sự trong phạm vi được cấp quyền."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ $homeUrl }}">Quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Tìm kiếm toàn cục</span>
            </nav>
        </x-slot:breadcrumb>
    </x-admin.page-header>

    {{-- Khung nhập từ khóa tìm kiếm --}}
    <x-admin.content-card title="Từ khóa tra cứu" heading-id="global-search-form-heading">
        <div class="bs-ad-card-body">
            <form method="GET" action="{{ route('admin.search.index') }}" class="bs-gs-page-form" role="search" aria-label="Biểu mẫu tìm kiếm toàn cục quản trị">
                @if ($activeType !== 'all')
                    <input type="hidden" name="type" value="{{ $activeType }}">
                @endif

                <div class="bs-gs-page-input-wrap">
                    <label for="admin-global-search-page-input" class="bs-gs-sr-only">Nhập từ khóa tìm kiếm</label>
                    <svg class="bs-gs-page-input-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8"/>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"/>
                    </svg>
                    <input
                        id="admin-global-search-page-input"
                        type="search"
                        name="q"
                        value="{{ $query }}"
                        placeholder="Nhập mã đơn hàng, ISBN, SKU, tên sách, vận đơn, hóa đơn, khách hàng..."
                        class="bs-gs-page-input"
                        autocomplete="off"
                    >
                </div>

                <div class="bs-gs-page-actions">
                    <x-admin.button type="submit" variant="primary" size="md">
                        Tìm kiếm
                    </x-admin.button>
                    @if ($query !== '' || $activeType !== 'all')
                        <x-admin.button variant="secondary" size="md" :href="route('admin.search.index')">
                            Đặt lại
                        </x-admin.button>
                    @endif
                </div>
            </form>

            {{-- Thẻ lọc theo loại đối tượng được phép --}}
            @if (mb_strlen($query) >= 2)
                <nav class="bs-gs-tabs" aria-label="Lọc kết quả theo phân hệ">
                    @foreach ($tabs as $tab)
                        @php
                            $isActiveTab = $activeType === $tab['key'];
                            $tabUrl = route('admin.search.index', array_filter([
                                'q' => $query,
                                'type' => $tab['key'] !== 'all' ? $tab['key'] : null,
                            ], static fn (mixed $v): bool => $v !== null));
                        @endphp
                        @if ($tab['key'] === 'all' || $tab['count'] > 0 || $isActiveTab)
                            <a
                                href="{{ $tabUrl }}"
                                class="bs-gs-tab {{ $isActiveTab ? 'is-active' : '' }}"
                                @if ($isActiveTab) aria-current="page" @endif
                            >
                                <span>{{ $tab['label'] }}</span>
                                <span class="bs-gs-tab-count">{{ $tab['count'] }}</span>
                            </a>
                        @endif
                    @endforeach
                </nav>
            @endif
        </div>
    </x-admin.content-card>

    {{-- Khu vực kết quả hoặc điều hướng nhanh --}}
    @if (mb_strlen($query) < 2)
        <x-admin.content-card title="Điều hướng nhanh" heading-id="global-search-quick-nav-heading">
            <div class="bs-ad-card-body">
                <p class="bs-gs-helper-text">
                    Nhập tối thiểu <strong>2 ký tự</strong> để tìm kiếm (hỗ trợ tiếng Việt có dấu và không dấu). Nhấn <kbd class="bs-gs-kbd">Ctrl</kbd> + <kbd class="bs-gs-kbd">K</kbd> bất kỳ lúc nào để mở nhanh bảng tìm kiếm.
                </p>

                @if ($quickPages !== [])
                    <ul class="bs-gs-result-list" role="list">
                        @foreach ($quickPages as $pageItem)
                            <li class="bs-gs-result-row">
                                <a href="{{ $pageItem['url'] }}" class="bs-gs-result-link">
                                    <div class="bs-gs-result-main">
                                        <div class="bs-gs-result-title-line">
                                            <span class="bs-gs-badge">{{ $pageItem['badge'] }}</span>
                                            <span class="bs-gs-result-title">{{ $pageItem['title'] }}</span>
                                        </div>
                                        @if (! empty($pageItem['subtitle']))
                                            <p class="bs-gs-result-subtitle">{{ $pageItem['subtitle'] }}</p>
                                        @endif
                                    </div>
                                    <span class="bs-gs-result-meta" aria-hidden="true">Mở trang &rarr;</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </x-admin.content-card>
    @else
        <x-admin.content-card title="Kết quả tìm kiếm" heading-id="global-search-results-heading">
            <x-slot:headerActions>
                <span class="bs-ad-muted-meta">
                    Tìm thấy {{ $results->total() }} kết quả{{ $activeType !== 'all' ? ' trong nhóm đang chọn' : '' }} (tổng {{ $totalMatches }} khớp trên mọi phân hệ được phép)
                </span>
            </x-slot:headerActions>

            <div class="bs-ad-card-body">
                @if ($results->isEmpty())
                    <div class="bs-gs-empty" role="status">
                        <p class="bs-gs-empty-title">Không tìm thấy kết quả phù hợp cho “{{ $query }}”</p>
                        <p class="bs-gs-empty-desc">
                            Hãy thử kiểm tra lại chính tả, tìm bằng từ khóa ngắn gọn hơn (ví dụ mã đơn hàng, SKU, ISBN, tên sách không dấu), hoặc chuyển sang thẻ <strong>Tất cả</strong>.
                        </p>
                    </div>
                @else
                    <ul class="bs-gs-result-list" role="list">
                        @foreach ($results as $item)
                            <li class="bs-gs-result-row">
                                <a href="{{ $item['url'] }}" class="bs-gs-result-link">
                                    <div class="bs-gs-result-main">
                                        <div class="bs-gs-result-title-line">
                                            <span class="bs-gs-badge">{{ $item['type_label'] }}</span>
                                            @if (! empty($item['badge']) && $item['badge'] !== $item['type_label'])
                                                <span class="bs-gs-status-pill">{{ $item['badge'] }}</span>
                                            @endif
                                            <span class="bs-gs-result-title">@foreach (AdminGlobalSearchService::highlightSegments((string) $item['title'], $query) as $seg)@if ($seg['match'])<mark class="bs-gs-mark">{{ $seg['text'] }}</mark>@else{{ $seg['text'] }}@endif{{ '' }}@endforeach</span>
                                        </div>

                                        @if (! empty($item['subtitle']))
                                            <p class="bs-gs-result-subtitle">@foreach (AdminGlobalSearchService::highlightSegments((string) $item['subtitle'], $query) as $seg)@if ($seg['match'])<mark class="bs-gs-mark">{{ $seg['text'] }}</mark>@else{{ $seg['text'] }}@endif{{ '' }}@endforeach</p>
                                        @endif
                                    </div>

                                    @if (! empty($item['meta']))
                                        <span class="bs-gs-result-meta">{{ $item['meta'] }}</span>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    <x-admin.pagination :paginator="$results" />
                @endif
            </div>
        </x-admin.content-card>
    @endif
</div>
@endsection
