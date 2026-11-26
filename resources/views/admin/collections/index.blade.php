{{--
    Danh sách Quản trị Bộ sưu tập sách thông minh (Liquid White)
    - Entry point: GET /quan-tri/bo-suu-tap (`admin.collections.index`)
    - Hỗ trợ tìm kiếm và lọc theo loại bộ sưu tập, trạng thái phát hành và vị trí hiển thị.
--}}
@extends('layouts.admin')

@section('title', 'Bộ sưu tập sách — Book_Store')
@section('header_title', 'Bộ sưu tập sách')

@section('content')
<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Bộ sưu tập sách"
        subtitle="Quản trị các bộ sưu tập tuyển chọn thủ công, theo quy tắc tự động và đề xuất AI hiển thị trên cửa hàng."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Bộ sưu tập sách</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="secondary" :href="route('admin.books.index')">
                Quản lý sách
            </x-admin.button>
            <x-admin.button variant="primary" :href="route('admin.collections.create')">
                Tạo bộ sưu tập mới
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- Thẻ KPI tổng quan --}}
    <div class="bs-ad-kpi-grid">
        <x-admin.kpi-card
            label="Tổng bộ sưu tập"
            :value="number_format($summary['total'], 0, ',', '.')"
            subtext="Tất cả bộ sưu tập trong hệ thống"
            variant="blue"
        />

        <x-admin.kpi-card
            label="Đang phát hành"
            :value="number_format($summary['published'], 0, ',', '.')"
            subtext="Hiển thị công khai trên cửa hàng"
            variant="green"
        />

        <x-admin.kpi-card
            label="Nháp / Chờ rà soát"
            :value="number_format($summary['draft_or_review'], 0, ',', '.')"
            subtext="Chưa xuất bản công khai"
            variant="amber"
        />

        <x-admin.kpi-card
            label="Đề xuất chờ duyệt"
            :value="number_format($summary['pending_proposals'], 0, ',', '.')"
            subtext="Từ bộ quy tắc hoặc AI cần phê duyệt"
            variant="purple"
        />
    </div>

    <x-admin.content-card title="Danh sách bộ sưu tập" heading-id="collections-list-heading">
        <x-slot:headerActions>
            <span class="bs-ad-muted-meta">
                Hiển thị {{ $collections->firstItem() ?? 0 }} – {{ $collections->lastItem() ?? 0 }} / {{ number_format($collections->total(), 0, ',', '.') }} bộ sưu tập
            </span>
        </x-slot:headerActions>

        <x-admin.filter-toolbar :action="route('admin.collections.index')">
            <x-admin.search-field
                id="collections-search"
                name="search"
                :value="$filters['search']"
                label="Tìm kiếm bộ sưu tập"
                placeholder="Tìm theo tên, đường dẫn tĩnh hoặc mô tả..."
            />

            <x-admin.filter-select id="collections-type-filter" name="type" label="Lọc theo loại">
                <option value="">Tất cả loại</option>
                @foreach ($typeOptions as $typeOption)
                    <option value="{{ $typeOption->value }}" @selected($filters['type'] === $typeOption->value)>
                        {{ $typeOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="collections-status-filter" name="status" label="Lọc theo trạng thái">
                <option value="">Tất cả trạng thái</option>
                @foreach ($statusOptions as $statusOption)
                    <option value="{{ $statusOption->value }}" @selected($filters['status'] === $statusOption->value)>
                        {{ $statusOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.filter-select id="collections-placement-filter" name="placement" label="Lọc theo vị trí">
                <option value="">Tất cả vị trí</option>
                @foreach ($placementOptions as $placementOption)
                    <option value="{{ $placementOption->value }}" @selected($filters['placement'] === $placementOption->value)>
                        {{ $placementOption->label() }}
                    </option>
                @endforeach
            </x-admin.filter-select>

            <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>
            @if ($filters['search'] !== '' || $filters['type'] !== '' || $filters['status'] !== '' || $filters['placement'] !== '')
                <x-admin.button variant="secondary" size="sm" :href="route('admin.collections.index')">Đặt lại</x-admin.button>
            @endif
        </x-admin.filter-toolbar>

        @if ($collections->isEmpty())
            <x-admin.empty-state
                title="Chưa có bộ sưu tập phù hợp"
                description="Hãy tạo mới một bộ sưu tập thủ công, theo quy tắc hoặc thử nới lỏng bộ lọc hiện tại."
            >
                <x-slot:actions>
                    <x-admin.button variant="primary" :href="route('admin.collections.create')">
                        Tạo bộ sưu tập đầu tiên
                    </x-admin.button>
                </x-slot:actions>
            </x-admin.empty-state>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th>Bộ sưu tập</th>
                        <th>Loại &amp; Vị trí</th>
                        <th>Số sách</th>
                        <th>Ưu tiên</th>
                        <th>Trạng thái</th>
                        <th>Đề xuất chờ</th>
                        <th class="text-right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($collections as $collection)
                        <tr>
                            <td>
                                <a href="{{ route('admin.collections.show', $collection) }}" class="bs-ad-table-link">
                                    {{ $collection->title }}
                                </a>
                                <div class="bs-ad-muted-meta">/bo-suu-tap/{{ $collection->slug }}</div>
                            </td>
                            <td>
                                <div>{{ $collection->type->label() }}</div>
                                <div class="bs-ad-muted-meta">{{ $collection->placement->label() }}</div>
                            </td>
                            <td>
                                {{ number_format((int) $collection->visible_items_count, 0, ',', '.') }} / {{ $collection->max_items }}
                            </td>
                            <td>{{ $collection->display_priority }}</td>
                            <td>
                                <x-admin.status-badge :variant="$collection->status->badgeVariant()" :dot="true">
                                    {{ $collection->status->label() }}
                                </x-admin.status-badge>
                            </td>
                            <td>
                                @if ((int) $collection->pending_proposals_count > 0)
                                    <x-admin.status-badge variant="warning">
                                        {{ $collection->pending_proposals_count }} chờ duyệt
                                    </x-admin.status-badge>
                                @else
                                    <span class="bs-ad-muted-meta">Không có</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <div class="bs-ad-inline-actions">
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.collections.show', $collection)">
                                        Quản lý
                                    </x-admin.button>
                                    <x-admin.button variant="secondary" size="sm" :href="route('admin.collections.edit', $collection)">
                                        Sửa
                                    </x-admin.button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>

            <x-admin.pagination :paginator="$collections" />
        @endif
    </x-admin.content-card>
</div>
@endsection
