{{--
    Danh sách Chứng từ kho đặc biệt có kiểm soát phê duyệt (`/quan-tri/chung-tu-kho`)
    - Entry point: GET /quan-tri/chung-tu-kho (`admin.inventory-documents.index`)
    - Điều hướng: Tạo chứng từ mới (`admin.inventory-documents.create`), Xem chi tiết (`admin.inventory-documents.show`).
--}}
@extends('layouts.admin')

@section('title', 'Chứng từ kho đặc biệt — Book_Store')
@section('header_title', 'Chứng từ kho đặc biệt')

@section('content')
@php
    $filters = $filters ?? ['document_type' => '', 'status' => '', 'branch_id' => null, 'search' => ''];
    $tablesReady = (bool) ($tablesReady ?? true);
    $hasActiveFilters = ($filters['document_type'] ?? '') !== ''
        || ($filters['status'] ?? '') !== ''
        || ($filters['branch_id'] ?? null) !== null
        || ($filters['search'] ?? '') !== '';
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        title="Chứng từ kho đặc biệt"
        subtitle="Quản lý phiếu nhập kho đặc biệt, phiếu xuất kho khác và phiếu kiểm kê theo quy trình phê duyệt hai cấp"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory.index') }}">Quản lý kho hàng</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Chứng từ kho</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.button variant="primary" size="sm" :href="route('admin.inventory-documents.create')">
                <span>Lập chứng từ kho</span>
            </x-admin.button>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory.index')">
                <span>Quay lại kho hàng</span>
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    <x-admin.content-card title="Bộ lọc chứng từ kho" heading-id="inv-docs-filter-heading">
        <div class="bs-ad-card-body">
            <form method="GET" action="{{ route('admin.inventory-documents.index') }}" class="bs-doc-form-grid">
                <div class="bs-doc-field">
                    <label class="bs-doc-label" for="doc-filter-search">Tìm kiếm</label>
                    <input
                        id="doc-filter-search"
                        type="search"
                        name="search"
                        value="{{ $filters['search'] ?? '' }}"
                        placeholder="Mã chứng từ, số biên bản, lý do..."
                        class="bs-doc-input"
                    >
                </div>

                <div class="bs-doc-field">
                    <label class="bs-doc-label" for="doc-filter-type">Loại chứng từ</label>
                    <select id="doc-filter-type" name="document_type" class="bs-doc-select">
                        <option value="">Tất cả loại chứng từ</option>
                        @foreach (($documentTypes ?? \App\Enums\InventoryDocumentType::cases()) as $typeCase)
                            <option value="{{ $typeCase->value }}" @selected(($filters['document_type'] ?? '') === $typeCase->value)>
                                {{ $typeCase->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="bs-doc-field">
                    <label class="bs-doc-label" for="doc-filter-status">Trạng thái</label>
                    <select id="doc-filter-status" name="status" class="bs-doc-select">
                        <option value="">Tất cả trạng thái</option>
                        @foreach (($documentStatuses ?? \App\Enums\InventoryDocumentStatus::cases()) as $statusCase)
                            <option value="{{ $statusCase->value }}" @selected(($filters['status'] ?? '') === $statusCase->value)>
                                {{ $statusCase->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="bs-doc-field">
                    <label class="bs-doc-label" for="doc-filter-branch">Kho áp dụng</label>
                    <select id="doc-filter-branch" name="branch_id" class="bs-doc-select">
                        <option value="">Tất cả kho được phân quyền</option>
                        @foreach (($activeBranches ?? collect()) as $branch)
                            <option value="{{ $branch->id }}" @selected((int) ($filters['branch_id'] ?? 0) === (int) $branch->id)>
                                {{ $branch->name }} ({{ $branch->code }})
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="bs-doc-field bs-doc-field--full">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-admin.button type="submit" variant="primary" size="sm">Áp dụng bộ lọc</x-admin.button>
                        @if ($hasActiveFilters)
                            <x-admin.button variant="ghost" size="sm" :href="route('admin.inventory-documents.index')">
                                Xóa bộ lọc
                            </x-admin.button>
                        @endif
                    </div>
                </div>
            </form>
        </div>
    </x-admin.content-card>

    <x-admin.content-card title="Danh sách chứng từ kho" heading-id="inv-docs-list-heading">
        @if (! $tablesReady)
            <div class="bs-ad-card-body">
                <div class="bs-doc-notice">
                    Hệ thống chứng từ kho đang chờ khởi tạo bảng dữ liệu. Vui lòng chạy migration cơ sở dữ liệu trước khi sử dụng.
                </div>
            </div>
        @elseif ($documents === null || $documents->isEmpty())
            <div class="bs-ad-card-body">
                <x-admin.empty-state
                    title="Chưa có chứng từ kho nào"
                    description="Tạo phiếu nhập kho đặc biệt, phiếu xuất kho khác hoặc phiếu kiểm kê để bắt đầu quy trình phê duyệt và ghi sổ kho."
                >
                    <x-admin.button variant="primary" size="sm" :href="route('admin.inventory-documents.create')">
                        Lập chứng từ đầu tiên
                    </x-admin.button>
                </x-admin.empty-state>
            </div>
        @else
            <div class="bs-wh-table-viewport">
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Mã chứng từ</th>
                            <th>Loại chứng từ</th>
                            <th>Kho áp dụng</th>
                            <th>Số dòng</th>
                            <th>Người lập</th>
                            <th>Trạng thái</th>
                            <th class="bs-ad-th-action">Thao tác</th>
                        </tr>
                    </x-slot:head>

                    @foreach ($documents as $doc)
                        @php
                            $docType = $doc->document_type instanceof \App\Enums\InventoryDocumentType
                                ? $doc->document_type
                                : \App\Enums\InventoryDocumentType::tryFrom((string) $doc->document_type);
                            $docStatus = $doc->status instanceof \App\Enums\InventoryDocumentStatus
                                ? $doc->status
                                : \App\Enums\InventoryDocumentStatus::tryFrom((string) $doc->status);
                            $subtypeLabel = $docType?->allowedSubtypes()[$doc->operation_subtype] ?? $doc->operation_subtype;
                        @endphp
                        <tr>
                            <td>
                                <div class="flex flex-col gap-0.5">
                                    <a href="{{ route('admin.inventory-documents.show', $doc) }}" class="font-mono text-sm font-semibold text-[#1E4D3B] hover:underline">
                                        {{ $doc->document_code }}
                                    </a>
                                    <span class="bs-ad-muted-meta">
                                        Tham chiếu: {{ $doc->reference_code }}
                                    </span>
                                </div>
                            </td>
                            <td>
                                <div class="flex flex-col gap-0.5">
                                    <span class="font-medium text-[#1D1D1F]">{{ $docType?->label() ?? $doc->document_type }}</span>
                                    <span class="bs-ad-muted-meta">{{ $subtypeLabel }}</span>
                                </div>
                            </td>
                            <td>
                                <span class="text-sm text-[#1D1D1F]">
                                    {{ $doc->branch?->name ?? '—' }}
                                </span>
                            </td>
                            <td>
                                <span class="font-medium text-[#1D1D1F]">{{ number_format((int) ($doc->lines_count ?? 0), 0, ',', '.') }}</span>
                            </td>
                            <td>
                                <div class="flex flex-col gap-0.5">
                                    <span class="text-sm text-[#1D1D1F]">{{ $doc->creator?->name ?? '—' }}</span>
                                    <span class="bs-ad-muted-meta">{{ $doc->created_at?->format('d/m/Y H:i') ?? '—' }}</span>
                                </div>
                            </td>
                            <td>
                                <x-admin.status-badge :variant="$docStatus?->badgeVariant() ?? 'neutral'" :dot="true">
                                    {{ $docStatus?->label() ?? $doc->status }}
                                </x-admin.status-badge>
                            </td>
                            <td class="bs-ad-td-action">
                                <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory-documents.show', $doc)">
                                    Xem chi tiết
                                </x-admin.button>
                            </td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            </div>

            <x-admin.pagination :paginator="$documents" />
        @endif
    </x-admin.content-card>
</div>
@endsection
