{{--
    Trung tâm Công cụ Phát triển (Developer-Only Hub)
    - Entry point: GET /quan-tri/cong-cu-phat-trien (`admin.devtools.index`)
    - Chỉ khả dụng khi `APP_ENV=local` VÀ `BOOKSTORE_DEV_TOOLS_ENABLED=true` (trả về HTTP 404 trong Production).
    - Tổ chức bằng Data-First Preview Cards liên kết đến: Tạo cấu trúc danh mục, Thu thập dữ liệu sách,
      Xem manifest, Kiểm tra độ phủ và Chẩn đoán AI.
--}}
@extends('layouts.admin')

@section('title', 'Công cụ phát triển — Book_Store')
@section('header_title', 'Công cụ phát triển')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Công cụ phát triển"
        subtitle="Không gian nội bộ phục vụ chuẩn bị cấu trúc danh mục, thu thập dữ liệu sách xem trước và chẩn đoán AI (chỉ mở trong môi trường local)."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Công cụ phát triển</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.catalog.statistics.index')">
                Kiểm tra độ phủ
            </x-admin.button>
            <x-admin.button variant="secondary" :href="route('admin.catalog.structure.index')">
                Tạo cấu trúc danh mục
            </x-admin.button>
            <x-admin.button variant="primary" :href="route('admin.catalog.import.index')">
                Thu thập dữ liệu sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <div class="bs-ad-dash-columns">
        <div class="bs-ad-dash-col-main">
            {{-- 1. Xem nhanh Manifest Sách & Thu thập --}}
            <x-admin.preview-card
                title="Thu thập dữ liệu sách & Xem Manifest"
                subtitle="Danh sách các tệp manifest ứng viên sách thật từ Google Books và Open Library."
                :count="count($bookManifests) . ' manifest'"
                heading-id="dev-book-manifests-heading"
                :footer-href="route('admin.catalog.import.index')"
                footer-label="Mở công cụ thu thập & phê duyệt manifest"
            >
                @if ($bookManifests === [])
                    <x-admin.empty-state
                        title="Chưa có manifest sách nào"
                        description="Mở công cụ thu thập để tạo manifest dry-run từ Google Books và Open Library."
                    />
                @else
                    <x-admin.bounded-scroll max-height="sm" label="Danh sách manifest sách gần đây">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>MÃ MANIFEST</th>
                                    <th>THU THẬP / HỢP LỆ</th>
                                    <th>TRÙNG</th>
                                    <th class="bs-ad-th-action">XEM</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($bookManifests as $bm)
                                    <tr>
                                        <td><span class="bs-ad-branch-code-tag">{{ $bm['manifest_id'] }}</span></td>
                                        <td>{{ $bm['summary']['collected'] ?? 0 }} / {{ $bm['summary']['valid'] ?? 0 }}</td>
                                        <td>{{ $bm['summary']['duplicates'] ?? 0 }}</td>
                                        <td class="bs-ad-td-action">
                                            <x-admin.button
                                                variant="secondary"
                                                size="sm"
                                                :href="route('admin.catalog.import.index', ['manifest' => $bm['manifest_id']])"
                                            >
                                                Xem manifest
                                            </x-admin.button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-admin.bounded-scroll>
                @endif
            </x-admin.preview-card>

            {{-- 2. Xem nhanh Đề xuất Cấu trúc Danh mục --}}
            <x-admin.preview-card
                title="Tạo cấu trúc danh mục (Cha – Con – Thẻ)"
                subtitle="Rà soát đề xuất 5 danh mục cha, 25 danh mục con và tập thẻ mô tả dùng chung."
                :count="count($taxonomyProposals) . ' đề xuất'"
                heading-id="dev-taxonomy-proposals-heading"
                :footer-href="route('admin.catalog.structure.index')"
                footer-label="Mở trình tạo & rà soát cấu trúc danh mục"
            >
                @if ($taxonomyProposals === [])
                    <x-admin.empty-state
                        title="Chưa có đề xuất cấu trúc nào"
                        description="Mở trình tạo cấu trúc danh mục để sinh đề xuất dry-run."
                    />
                @else
                    <x-admin.bounded-scroll max-height="sm" label="Danh sách đề xuất cấu trúc danh mục">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>MÃ ĐỀ XUẤT</th>
                                    <th>CHA / CON / THẺ</th>
                                    <th>LIÊN KẾT</th>
                                    <th class="bs-ad-th-action">XEM</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($taxonomyProposals as $tp)
                                    <tr>
                                        <td><span class="bs-ad-branch-code-tag">{{ $tp['manifest_id'] }}</span></td>
                                        <td>
                                            {{ $tp['summary']['parent_categories'] ?? 0 }} /
                                            {{ $tp['summary']['child_categories'] ?? 0 }} /
                                            {{ $tp['summary']['distinct_tags'] ?? 0 }}
                                        </td>
                                        <td>{{ $tp['summary']['category_tag_associations'] ?? 0 }}</td>
                                        <td class="bs-ad-td-action">
                                            <x-admin.button
                                                variant="secondary"
                                                size="sm"
                                                :href="route('admin.catalog.structure.index', ['manifest' => $tp['manifest_id']])"
                                            >
                                                Xem đề xuất
                                            </x-admin.button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </x-admin.bounded-scroll>
                @endif
            </x-admin.preview-card>
        </div>

        <div class="bs-ad-dash-col-side">
            {{-- 3. Chẩn đoán AI & Trạng thái Môi trường --}}
            <x-admin.preview-card
                title="Chẩn đoán AI & Độ phủ"
                subtitle="Trạng thái cấu hình Gemini hiện tại (ẩn khóa bảo mật) và liên kết kiểm tra độ phủ."
                heading-id="dev-ai-diagnostics-heading"
                :footer-href="route('admin.catalog.statistics.index')"
                footer-label="Mở bảng Kiểm tra độ phủ danh mục"
            >
                <x-admin.compact-status-list :items="[
                    [
                        'label' => 'Khóa API Gemini',
                        'value' => $aiDiagnostics['has_api_key'] ? 'Đã cấu hình (Đã ẩn)' : 'Chưa cấu hình',
                        'dot' => $aiDiagnostics['has_api_key'] ? 'green' : 'amber',
                    ],
                    [
                        'label' => 'Chế độ điều phối',
                        'value' => $aiDiagnostics['selection_mode'] === 'auto' ? 'Tự động (Tác vụ & Chi phí)' : 'Thủ công',
                        'dot' => 'blue',
                    ],
                    [
                        'label' => 'Chính sách chi phí',
                        'value' => $aiDiagnostics['cost_priority'],
                        'dot' => 'neutral',
                    ],
                    [
                        'label' => 'Model ưu tiên',
                        'value' => $aiDiagnostics['preferred_model'],
                        'dot' => 'blue',
                    ],
                    [
                        'label' => 'Model dự phòng',
                        'value' => $aiDiagnostics['fallback_models'] !== [] ? implode(', ', $aiDiagnostics['fallback_models']) : 'Tự động chọn',
                        'dot' => 'neutral',
                    ],
                    [
                        'label' => 'Bảng thẻ mô tả (book_tags)',
                        'value' => $coverage['has_tags_table'] ? 'Đã tạo trong CSDL' : 'Chờ duyệt migration',
                        'dot' => $coverage['has_tags_table'] ? 'green' : 'amber',
                    ],
                ]" />
            </x-admin.preview-card>
        </div>
    </div>
</div>
@endsection
