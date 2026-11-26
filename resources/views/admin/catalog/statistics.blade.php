{{--
    Thống kê Danh mục Sách (Production-Safe Business Analytics)
    - Entry point: GET /quan-tri/danh-muc-sach/thong-ke (`admin.catalog.statistics.index`)
    - Hiển thị độ phủ sách thực tế theo Danh mục cha, Danh mục con và Thẻ mô tả (DISTINCT).
    - Không chứa manifest thô, công cụ thu thập hàng loạt hay nút sinh dữ liệu phát triển.
--}}
@extends('layouts.admin')

@section('title', 'Thống kê danh mục — Book_Store')
@section('header_title', 'Thống kê danh mục')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Thống kê danh mục"
        subtitle="Theo dõi độ phủ số lượng đầu sách riêng biệt (DISTINCT), sách đang phát hành và bản nháp theo từng danh mục và thẻ."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Thống kê danh mục</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index')">
                Phân loại danh mục
            </x-admin.button>
            <x-admin.button variant="primary" :href="route('admin.books.create')">
                + Thêm sách mới
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="bs-ad-dash-columns">
        <div class="bs-ad-dash-col-main">
            <x-admin.preview-card
                title="Độ phủ sách theo Danh mục"
                subtitle="Mỗi cuốn sách gắn nhiều danh mục con chỉ được tính 1 lần tại danh mục cha tương ứng."
                :count="count($coverage['parents']) . ' danh mục cha'"
                heading-id="prod-category-coverage-heading"
            >
                @if ($coverage['parents'] === [])
                    <x-admin.empty-state
                        title="Chưa có danh mục sách nào"
                        description="Tạo thể loại tại trang Phân loại danh mục để bắt đầu theo dõi thống kê độ phủ."
                    >
                        <x-admin.button variant="primary" size="sm" :href="route('admin.catalog.taxonomy.index')">
                            Mở Phân loại danh mục
                        </x-admin.button>
                    </x-admin.empty-state>
                @else
                    <x-admin.bounded-scroll max-height="lg" label="Bảng thống kê độ phủ sách theo danh mục">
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
                title="Độ phủ theo Thẻ mô tả"
                subtitle="Số lượng sách riêng biệt gắn với từng thẻ mô tả dùng chung."
                :count="count($coverage['tags']) . ' thẻ'"
                heading-id="prod-tag-coverage-heading"
            >
                @if ($coverage['tags'] === [])
                    <x-admin.empty-state
                        title="Chưa có dữ liệu thẻ mô tả"
                        description="Chưa có thẻ mô tả nào được khởi tạo trong hệ thống."
                    />
                @else
                    <x-admin.bounded-scroll max-height="lg" label="Bảng thống kê độ phủ theo thẻ mô tả">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>THẺ MÔ TẢ</th>
                                    <th>SÁCH</th>
                                    <th>CÒN THIẾU</th>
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
