{{--
    Quản trị Thu thập Dữ liệu Sách, Xem trước Manifest & Phê duyệt Nhập danh mục
    - Entry point: GET /quan-tri/danh-muc-sach/nhap-du-lieu (`admin.catalog.import.index`)
    - Thu thập xem trước (dry-run, tách biệt khỏi Gemini): POST /quan-tri/danh-muc-sach/nhap-du-lieu/thu-thap
    - Phê duyệt nhập manifest đã xem xét thành sách Bản nháp: POST /quan-tri/danh-muc-sach/nhap-du-lieu/{manifestId}/phe-duyet
--}}
@extends('layouts.admin')

@section('title', 'Nhập dữ liệu sách — Book_Store')
@section('header_title', 'Nhập dữ liệu sách')

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== 1. PAGE HEADER ==================== --}}
    <x-admin.page-header
        title="Thu thập & Nhập dữ liệu sách"
        subtitle="Thu thập siêu dữ liệu sách thật từ Google Books và Open Library, xem trước manifest và phê duyệt nhập ở trạng thái Bản nháp."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.books.index') }}">Quản lý sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Nhập dữ liệu sách</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.books.index')">
                Quản lý sách
            </x-admin.button>
            <x-admin.button variant="secondary" :href="route('admin.catalog.taxonomy.index')">
                Phân loại danh mục
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. BÁO CÁO KẾT QUẢ NHẬP (NẾU VỪA PHÊ DUYỆT) ==================== --}}
    @if (is_array($importReport))
        <x-admin.preview-card
            title="Báo cáo nhập dữ liệu gần nhất"
            :subtitle="'Manifest: ' . ($importReport['manifest_id'] ?? '')"
            heading-id="import-report-heading"
        >
            <div class="bs-ad-kpi-grid">
                <x-admin.kpi-card label="Đã nhập mới (Bản nháp)" :value="$importReport['imported'] ?? 0" variant="green" />
                <x-admin.kpi-card label="Đã bỏ qua (Trùng / thiếu dữ liệu)" :value="$importReport['skipped'] ?? 0" variant="amber" />
                <x-admin.kpi-card label="Thất bại" :value="$importReport['failed'] ?? 0" variant="purple" />
            </div>
        </x-admin.preview-card>
    @endif

    {{-- ==================== 3. BIỂU MẪU THU THẬP XEM TRƯỚC (DRY-RUN) ==================== --}}
    <div class="bs-ad-dash-columns">
        <div class="bs-ad-dash-col-main">
            <x-admin.form-section
                title="Thu thập siêu dữ liệu xem trước (Dry-Run)"
                subtitle="Bước thu thập chỉ tạo tệp manifest JSON xem trước, KHÔNG ghi trực tiếp vào cơ sở dữ liệu."
                heading-id="catalog-collect-form-heading"
            >
                <form
                    method="POST"
                    action="{{ route('admin.catalog.import.collect') }}"
                    class="bs-ad-form-stack"
                    data-admin-form
                    novalidate
                >
                    @csrf

                    <div class="bs-ad-form-grid-2">
                        <x-admin.form-field
                            label="Số lượng ứng viên mục tiêu"
                            for="import-limit"
                            :required="true"
                            help="Tối đa 50 ứng viên mỗi đợt để đảm bảo thời gian phản hồi nhanh."
                            :error="$errors->first('limit')"
                        >
                            <input
                                type="number"
                                id="import-limit"
                                name="limit"
                                class="bs-ad-input @error('limit') bs-ad-input-error @enderror"
                                min="1"
                                max="50"
                                value="{{ old('limit', 20) }}"
                                required
                            >
                        </x-admin.form-field>

                        <x-admin.form-field
                            label="Từ khóa tùy chỉnh (tùy chọn)"
                            for="import-query"
                            help="Để trống để dùng bộ từ khóa sách Việt Nam & quốc tế mặc định."
                            :error="$errors->first('custom_query')"
                        >
                            <input
                                type="text"
                                id="import-query"
                                name="custom_query"
                                class="bs-ad-input @error('custom_query') bs-ad-input-error @enderror"
                                value="{{ old('custom_query') }}"
                                placeholder="Ví dụ: Văn học Việt Nam"
                            >
                        </x-admin.form-field>
                    </div>

                    <div>
                        <input type="hidden" name="enable_gemini" value="0">
                        <x-admin.toggle-switch
                            id="import-enable-gemini"
                            name="enable_gemini"
                            label="Bật làm giàu mô tả tiếng Việt tùy chọn bằng Gemini (lỗi Gemini không làm mất dữ liệu thu thập)"
                            :checked="(bool) old('enable_gemini', false)"
                        />
                    </div>

                    <div class="bs-ad-form-footer-bar">
                        <x-admin.button type="submit" variant="primary">
                            Thu thập manifest xem trước
                        </x-admin.button>
                    </div>
                </form>
            </x-admin.form-section>
        </div>

        <div class="bs-ad-dash-col-side">
            <x-admin.preview-card
                title="Manifest xem trước đã tạo"
                subtitle="Chọn một manifest để rà soát cảnh báo trùng lặp và trạng thái Gemini."
                :count="count($manifests) . ' tệp'"
                heading-id="manifest-history-heading"
            >
                @if ($manifests === [])
                    <x-admin.empty-state
                        title="Chưa có manifest nào"
                        description="Chạy thu thập xem trước ở bên trái hoặc dùng lệnh CLI bookstore:ai:catalog-import --dry-run."
                    />
                @else
                    <x-admin.bounded-scroll max-height="sm" label="Danh sách tệp manifest gần đây">
                        <table class="bs-ad-table">
                            <thead>
                                <tr>
                                    <th>MÃ MANIFEST</th>
                                    <th>HỢP LỆ</th>
                                    <th class="bs-ad-th-action">XEM</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($manifests as $m)
                                    <tr>
                                        <td>
                                            <div class="bs-ad-branch-cell">
                                                <span class="bs-ad-branch-code-tag">{{ $m['manifest_id'] }}</span>
                                                <span class="bs-ad-muted-meta">{{ $m['summary']['collected'] ?? 0 }} thu thập · {{ $m['summary']['duplicates'] ?? 0 }} trùng</span>
                                            </div>
                                        </td>
                                        <td>{{ $m['summary']['valid'] ?? 0 }}</td>
                                        <td class="bs-ad-td-action">
                                            <x-admin.button
                                                variant="{{ ($activeManifest['manifest_id'] ?? '') === $m['manifest_id'] ? 'primary' : 'secondary' }}"
                                                size="sm"
                                                :href="route('admin.catalog.import.index', ['manifest' => $m['manifest_id']])"
                                            >
                                                Chọn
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
    </div>

    {{-- ==================== 4. XEM TRƯỚC ỨNG VIÊN & PHÊ DUYỆT NHẬP ==================== --}}
    @if ($activeManifest !== null)
        @php
            $summary = (array) ($activeManifest['summary'] ?? []);
            $candidates = (array) ($activeManifest['candidates'] ?? []);
        @endphp

        <x-admin.content-card
            :title="'Xem trước ứng viên: ' . $activeManifest['manifest_id']"
            heading-id="manifest-candidates-heading"
        >
            <x-slot:headerActions>
                <div class="bs-ad-inline-actions">
                    <span class="bs-ad-muted-meta">
                        Hợp lệ: {{ $summary['valid'] ?? 0 }} · Trùng: {{ $summary['duplicates'] ?? 0 }} · Cần rà soát: {{ $summary['requires_manual_review'] ?? 0 }}
                    </span>
                    <form
                        method="POST"
                        action="{{ route('admin.catalog.import.approve', $activeManifest['manifest_id']) }}"
                        data-admin-form
                    >
                        @csrf
                        <x-admin.button type="submit" variant="primary" size="sm">
                            Phê duyệt nhập ({{ $summary['valid'] ?? 0 }} bản ghi nháp)
                        </x-admin.button>
                    </form>
                </div>
            </x-slot:headerActions>

            @if ($candidates === [])
                <x-admin.empty-state
                    title="Manifest chưa có ứng viên nào"
                    description="Thử thu thập lại với từ khóa khác hoặc tăng giới hạn số lượng."
                />
            @else
                <x-admin.bounded-scroll max-height="lg" label="Bảng xem trước các ứng viên sách trong manifest">
                    <table class="bs-ad-table">
                        <thead>
                            <tr>
                                <th>SÁCH &amp; TÁC GIẢ</th>
                                <th>NGUỒN / ISBN</th>
                                <th>TRÙNG LẶP</th>
                                <th>LÀM GIÀU GEMINI</th>
                                <th>CẢNH BÁO RÀ SOÁT</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($candidates as $candidate)
                                @php
                                    $enrichEnum = \App\Enums\EnrichmentStatus::tryFrom((string) ($candidate['ai_enrichment_status'] ?? 'skipped'))
                                        ?? \App\Enums\EnrichmentStatus::Skipped;
                                    $dupStatus = (string) ($candidate['duplicate_status'] ?? 'unique');
                                    $warnings = (array) ($candidate['validation_warnings'] ?? []);
                                @endphp
                                <tr>
                                    <td>
                                        <div class="bs-ad-branch-cell">
                                            <span class="bs-ad-user-name">{{ $candidate['title'] ?? '(Không tên)' }}</span>
                                            <span class="bs-ad-muted-meta">
                                                {{ ! empty($candidate['authors']) ? implode(', ', $candidate['authors']) : 'Thiếu tác giả' }}
                                                @if (! empty($candidate['publisher']))
                                                    · {{ $candidate['publisher'] }}
                                                @endif
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="bs-ad-branch-cell">
                                            <x-admin.status-badge variant="info">
                                                {{ ($candidate['source_provider'] ?? '') === 'google_books' ? 'Google Books' : 'Open Library' }}
                                            </x-admin.status-badge>
                                            <span class="bs-ad-muted-meta">
                                                {{ ! empty($candidate['isbn']) ? 'ISBN: ' . $candidate['isbn'] : 'Chưa có ISBN' }}
                                            </span>
                                        </div>
                                    </td>
                                    <td>
                                        @if ($dupStatus === 'unique')
                                            <x-admin.status-badge variant="success" :dot="true">Duy nhất</x-admin.status-badge>
                                        @elseif ($dupStatus === 'duplicate_in_database')
                                            <x-admin.status-badge variant="danger">Đã có trong CSDL</x-admin.status-badge>
                                        @else
                                            <x-admin.status-badge variant="warning">Trùng trong manifest</x-admin.status-badge>
                                        @endif
                                    </td>
                                    <td>
                                        <x-admin.status-badge :variant="$enrichEnum->badgeVariant()">
                                            {{ $enrichEnum->label() }}
                                        </x-admin.status-badge>
                                    </td>
                                    <td>
                                        @if ($warnings === [])
                                            <span class="bs-ad-muted-meta">Đủ thông tin cơ bản</span>
                                        @else
                                            <span class="bs-ad-muted-meta">{{ implode('; ', array_slice($warnings, 0, 2)) }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </x-admin.bounded-scroll>
            @endif
        </x-admin.content-card>
    @endif
</div>
@endsection
