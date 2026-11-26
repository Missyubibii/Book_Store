{{--
    Cấu trúc Danh mục Sách (Cây Cha -> Con -> Thẻ mô tả) & Bảng Độ phủ Sách
    - Entry point: GET /quan-tri/danh-muc-sach/cau-truc (`admin.catalog.structure.index`)
    - Hiển thị Data-First Preview Cards cho cả dữ liệu độ phủ thực tế trong CSDL lẫn đề xuất cấu trúc dry-run trước khi nhập.
--}}
@extends('layouts.admin')

@section('title', 'Cấu trúc danh mục sách — Book_Store')
@section('header_title', 'Cấu trúc danh mục sách')

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Cấu trúc danh mục sách"
        subtitle="Thiết lập và rà soát cây Danh mục cha – Danh mục con – Thẻ mô tả dùng chung cùng độ phủ số lượng sách."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Cấu trúc danh mục sách</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.catalog.import.index')">
                Nhập dữ liệu sách
            </x-admin.button>
            <form method="POST" action="{{ route('admin.catalog.structure.generate') }}" data-admin-form>
                @csrf
                <input type="hidden" name="enable_gemini" value="0">
                <x-admin.button type="submit" variant="primary">
                    + Tạo đề xuất cấu trúc (Dry-Run)
                </x-admin.button>
            </form>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. ĐỀ XUẤT CẤU TRÚC DANH MỤC (REVIEW TRƯỚC KHI NHẬP) ==================== --}}
    @if ($activeProposal !== null)
        @php
            $pSummary = (array) ($activeProposal['summary'] ?? []);
            $pParents = (array) ($activeProposal['parents'] ?? []);
            $pWarnings = (array) ($activeProposal['duplicate_warnings'] ?? []);
        @endphp

        <div class="bs-ad-kpi-grid">
            <x-admin.kpi-card label="Danh mục cha đề xuất" :value="$pSummary['parent_categories'] ?? 0" subtext="Nhóm ngành sách chính" variant="blue" />
            <x-admin.kpi-card label="Danh mục con đề xuất" :value="$pSummary['child_categories'] ?? 0" subtext="Tối thiểu 5 danh mục con / cha" variant="green" />
            <x-admin.kpi-card label="Thẻ mô tả dùng chung" :value="$pSummary['distinct_tags'] ?? 0" subtext="Tái sử dụng nhiều-nhiều, không trùng" variant="purple" />
            <x-admin.kpi-card label="Liên kết Danh mục – Thẻ" :value="$pSummary['category_tag_associations'] ?? 0" subtext="Mục tiêu >= 125 ánh xạ hợp lý" variant="amber" />
        </div>

        <x-admin.content-card
            :title="'Rà soát đề xuất cấu trúc: ' . $activeProposal['manifest_id']"
            heading-id="taxonomy-proposal-heading"
        >
            <x-slot:headerActions>
                <div class="bs-ad-inline-actions">
                    @if (! $coverage['has_tags_table'])
                        <x-admin.status-badge variant="warning">Chờ duyệt migration book_tags</x-admin.status-badge>
                    @else
                        <form method="POST" action="{{ route('admin.catalog.structure.approve', $activeProposal['manifest_id']) }}" data-admin-form>
                            @csrf
                            <x-admin.button type="submit" variant="primary" size="sm">
                                Phê duyệt nhập cấu trúc vào CSDL
                            </x-admin.button>
                        </form>
                    @endif
                </div>
            </x-slot:headerActions>

            @if ($pWarnings !== [])
                <div class="bs-ad-card-body">
                    <x-admin.status-badge variant="warning">Cảnh báo trùng lặp với CSDL ({{ count($pWarnings) }})</x-admin.status-badge>
                </div>
            @endif

            <x-admin.bounded-scroll max-height="lg" label="Cây đề xuất danh mục cha, danh mục con và thẻ mô tả">
                <table class="bs-ad-table">
                    <thead>
                        <tr>
                            <th>DANH MỤC CHA</th>
                            <th>DANH MỤC CON</th>
                            <th>THẺ MÔ TẢ LIÊN KẾT</th>
                            <th>TRẠNG THÁI CSDL</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($pParents as $parent)
                            @foreach ((array) ($parent['children'] ?? []) as $child)
                                <tr>
                                    <td><span class="bs-ad-user-name">{{ $parent['name'] }}</span></td>
                                    <td>
                                        <div class="bs-ad-branch-cell">
                                            <span class="bs-ad-user-name">{{ $child['name'] }}</span>
                                            <span class="bs-ad-branch-code-tag">{{ $child['slug'] }}</span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="bs-ad-login-badges">
                                            @foreach ((array) ($child['tags'] ?? []) as $tagRef)
                                                <x-admin.status-badge variant="neutral">{{ $tagRef['name'] }}</x-admin.status-badge>
                                            @endforeach
                                        </div>
                                    </td>
                                    <td>
                                        @if (! empty($child['exists_in_db']))
                                            <x-admin.status-badge variant="info">Đã có (sẽ khớp)</x-admin.status-badge>
                                        @else
                                            <x-admin.status-badge variant="success">Đề xuất tạo mới</x-admin.status-badge>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </x-admin.bounded-scroll>
        </x-admin.content-card>
    @endif

    {{-- ==================== 3. BẢNG ĐỘ PHỦ DỮ LIỆU THỰC TẾ TRONG CSDL ==================== --}}
    <div class="bs-ad-dash-columns">
        <div class="bs-ad-dash-col-main">
            <x-admin.preview-card
                title="Độ phủ sách theo Danh mục hiện có"
                subtitle="Đếm chính xác theo từng cuốn sách riêng biệt (DISTINCT), tách bạch Đã phát hành và Bản nháp."
                :count="count($coverage['parents']) . ' danh mục cha'"
                heading-id="category-coverage-heading"
            >
                @if ($coverage['parents'] === [])
                    <x-admin.empty-state
                        title="CSDL chưa có danh mục sách nào"
                        description="Sau khi phê duyệt migration book_tags và nhập đề xuất cấu trúc, bảng độ phủ sẽ hiển thị chi tiết từng nhánh danh mục."
                    />
                @else
                    <x-admin.bounded-scroll max-height="md" label="Bảng độ phủ sách theo danh mục cha và con">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>DANH MỤC</th>
                                    <th>TỔNG SÁCH (DISTINCT)</th>
                                    <th>PHÁT HÀNH / NHÁP</th>
                                    <th>MỤC TIÊU / CÒN THIẾU</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($coverage['parents'] as $pRow)
                                    <tr>
                                        <td><span class="bs-ad-user-name">{{ $pRow['name'] }} (Cha)</span></td>
                                        <td>{{ $pRow['distinct_books'] }}</td>
                                        <td>{{ $pRow['published_books'] }} / {{ $pRow['draft_books'] }}</td>
                                        <td>{{ $pRow['target_books'] }} (Thiếu {{ $pRow['remaining_gap'] }})</td>
                                    </tr>
                                    @foreach ($pRow['children'] as $cRow)
                                        <tr>
                                            <td><span class="bs-ad-muted-meta">— {{ $cRow['name'] }}</span></td>
                                            <td>{{ $cRow['distinct_books'] }}</td>
                                            <td>{{ $cRow['published_books'] }} / {{ $cRow['draft_books'] }}</td>
                                            <td>{{ $cRow['target_books'] }} (Thiếu {{ $cRow['remaining_gap'] }})</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </x-admin.bounded-scroll>
                @endif
            </x-admin.preview-card>
        </div>

        <div class="bs-ad-dash-col-side">
            <x-admin.preview-card
                title="Độ phủ theo Thẻ mô tả (Tags)"
                subtitle="Một cuốn sách gắn nhiều thẻ đóng góp hợp lệ vào từng thẻ, không đếm trùng trong cùng một thẻ."
                :count="count($coverage['tags']) . ' thẻ'"
                heading-id="tag-coverage-heading"
            >
                @if (! $coverage['has_tags_table'])
                    <x-admin.empty-state
                        title="Chưa chạy migration bảng thẻ (book_tags)"
                        description="Tệp migration 2026_11_19_100003_create_book_tags_tables.php đã sẵn sàng chờ chủ dự án phê duyệt."
                    />
                @elseif ($coverage['tags'] === [])
                    <x-admin.empty-state
                        title="Chưa có thẻ mô tả nào trong CSDL"
                        description="Phê duyệt tệp đề xuất cấu trúc ở phía trên để khởi tạo tập thẻ mô tả dùng chung."
                    />
                @else
                    <x-admin.bounded-scroll max-height="md" label="Bảng độ phủ sách theo thẻ mô tả">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>THẺ MÔ TẢ</th>
                                    <th>SÁCH</th>
                                    <th>THIẾU</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($coverage['tags'] as $tRow)
                                    <tr>
                                        <td><span class="bs-ad-user-name">{{ $tRow['name'] }}</span></td>
                                        <td>{{ $tRow['distinct_books'] }} ({{ $tRow['published_books'] }} PH)</td>
                                        <td>{{ $tRow['remaining_gap'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-admin.bounded-scroll>
                @endif
            </x-admin.preview-card>
        </div>
    </div>
</div>
@endsection
