{{--
    Chi tiết Chứng từ kho đặc biệt & Vòng đời phê duyệt (`/quan-tri/chung-tu-kho/{document}`)
    - Entry point: GET /quan-tri/chung-tu-kho/{document} (`admin.inventory-documents.show`)
    - Thao tác vòng đời: Gửi duyệt, Phê duyệt, Từ chối, Ghi sổ kho, Hủy phiếu
      (gắn `data-confirm-state` với `#admin-state-confirm-modal`).
--}}
@extends('layouts.admin')

@section('title', 'Chi tiết chứng từ '.$document->document_code.' — Book_Store')
@section('header_title', 'Chi tiết chứng từ kho')

@section('content')
@php
    $docType = $document->document_type instanceof \App\Enums\InventoryDocumentType
        ? $document->document_type
        : \App\Enums\InventoryDocumentType::tryFrom((string) $document->document_type);
    $docStatus = $document->status instanceof \App\Enums\InventoryDocumentStatus
        ? $document->status
        : \App\Enums\InventoryDocumentStatus::tryFrom((string) $document->status);

    $subtypeLabel = $docType?->allowedSubtypes()[$document->operation_subtype] ?? $document->operation_subtype;

    $statusOrder = [
        \App\Enums\InventoryDocumentStatus::Draft->value => 1,
        \App\Enums\InventoryDocumentStatus::PendingApproval->value => 2,
        \App\Enums\InventoryDocumentStatus::Approved->value => 3,
        \App\Enums\InventoryDocumentStatus::Posted->value => 4,
    ];
    $currentOrder = $statusOrder[$docStatus?->value ?? ''] ?? 0;
    $isRejectedOrCancelled = in_array($docStatus, [
        \App\Enums\InventoryDocumentStatus::Rejected,
        \App\Enums\InventoryDocumentStatus::Cancelled,
    ], true);

    $steps = [
        ['num' => 1, 'label' => 'Phiếu nháp'],
        ['num' => 2, 'label' => 'Chờ phê duyệt'],
        ['num' => 3, 'label' => 'Đã phê duyệt'],
        ['num' => 4, 'label' => 'Đã ghi sổ kho'],
    ];
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="$document->document_code"
        :subtitle="($docType?->label() ?? 'Chứng từ kho').' · '.$subtypeLabel"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory.index') }}">Quản lý kho hàng</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.inventory-documents.index') }}">Chứng từ kho</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $document->document_code }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.status-badge :variant="$docStatus?->badgeVariant() ?? 'neutral'" :dot="true">
                {{ $docStatus?->label() ?? $document->status }}
            </x-admin.status-badge>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.inventory-documents.index')">
                Quay lại danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- VÒNG ĐỜI CHỨNG TỪ --}}
    <x-admin.content-card title="Tiến trình xử lý chứng từ" heading-id="doc-show-stepper-heading">
        <div class="bs-ad-card-body flex flex-col gap-4">
            <ol class="bs-doc-stepper" aria-label="Vòng đời chứng từ kho">
                @foreach ($steps as $step)
                    @php
                        $stepClass = '';
                        if ($isRejectedOrCancelled) {
                            $stepClass = $step['num'] === 1 ? 'is-done' : '';
                        } elseif ($currentOrder > $step['num']) {
                            $stepClass = 'is-done';
                        } elseif ($currentOrder === $step['num']) {
                            $stepClass = 'is-current';
                        }
                    @endphp
                    <li class="bs-doc-step {{ $stepClass }}">
                        <span class="bs-doc-step-num" aria-hidden="true">{{ $step['num'] }}</span>
                        <span class="text-sm font-semibold">{{ $step['label'] }}</span>
                    </li>
                @endforeach

                @if ($isRejectedOrCancelled)
                    <li class="bs-doc-step is-terminal-danger">
                        <span class="bs-doc-step-num" aria-hidden="true">!</span>
                        <span class="text-sm font-semibold">{{ $docStatus?->label() }}</span>
                    </li>
                @endif
            </ol>

            @if ($docStatus === \App\Enums\InventoryDocumentStatus::Rejected && $document->rejection_reason)
                <div class="bs-doc-balance-pill is-danger">
                    Lý do từ chối: {{ $document->rejection_reason }}
                </div>
            @endif
        </div>
    </x-admin.content-card>

    {{-- THÔNG TIN CHUNG --}}
    <x-admin.content-card title="Thông tin chứng từ" heading-id="doc-show-meta-heading">
        <div class="bs-ad-card-body">
            <dl class="bs-doc-meta-grid">
                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Kho áp dụng</dt>
                    <dd class="bs-doc-meta-value">
                        {{ $document->branch?->name ?? '—' }}
                        @if ($document->branch?->code)
                            ({{ $document->branch->code }})
                        @endif
                    </dd>
                </div>

                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Số chứng từ / biên bản</dt>
                    <dd class="bs-doc-meta-value">{{ $document->reference_code }}</dd>
                </div>

                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Nguồn gốc / Đơn vị tiếp nhận</dt>
                    <dd class="bs-doc-meta-value">{{ $document->origin_or_recipient ?: '—' }}</dd>
                </div>

                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Người lập phiếu</dt>
                    <dd class="bs-doc-meta-value">
                        {{ $document->creator?->name ?? '—' }}
                        <span class="block text-xs font-normal text-[#6E6E73]">
                            {{ $document->created_at?->format('d/m/Y H:i') ?? '—' }}
                        </span>
                    </dd>
                </div>

                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Người phê duyệt</dt>
                    <dd class="bs-doc-meta-value">
                        {{ $document->approver?->name ?? 'Chưa phê duyệt' }}
                        @if ($document->approved_at)
                            <span class="block text-xs font-normal text-[#6E6E73]">
                                {{ $document->approved_at->format('d/m/Y H:i') }}
                            </span>
                        @endif
                    </dd>
                </div>

                <div class="bs-doc-meta-item">
                    <dt class="bs-doc-meta-label">Người ghi sổ kho</dt>
                    <dd class="bs-doc-meta-value">
                        {{ $document->poster?->name ?? 'Chưa ghi sổ' }}
                        @if ($document->posted_at)
                            <span class="block text-xs font-normal text-[#6E6E73]">
                                {{ $document->posted_at->format('d/m/Y H:i') }}
                            </span>
                        @endif
                    </dd>
                </div>

                <div class="bs-doc-meta-item" style="grid-column: 1 / -1;">
                    <dt class="bs-doc-meta-label">Lý do</dt>
                    <dd class="bs-doc-meta-value">{{ $document->reason }}</dd>
                </div>

                @if ($document->notes)
                    <div class="bs-doc-meta-item" style="grid-column: 1 / -1;">
                        <dt class="bs-doc-meta-label">Ghi chú</dt>
                        <dd class="bs-doc-meta-value font-normal">{{ $document->notes }}</dd>
                    </div>
                @endif
            </dl>
        </div>
    </x-admin.content-card>

    {{-- DANH SÁCH DÒNG SÁCH --}}
    <x-admin.content-card title="Chi tiết dòng sách in" heading-id="doc-show-lines-heading">
        <div class="bs-wh-table-viewport">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>Phiên bản sách in</th>
                        <th>Số lượng</th>
                        @if ($docType === \App\Enums\InventoryDocumentType::InventoryCount)
                            <th>Tồn sổ sách lúc lập</th>
                        @endif
                        <th>Giá vốn mỗi cuốn</th>
                        <th>Bút toán / Lô FIFO</th>
                    </tr>
                </x-slot:head>

                @foreach ($document->lines as $line)
                    <tr>
                        <td>
                            <div class="flex flex-col gap-0.5">
                                <span class="font-semibold text-[#1D1D1F]">
                                    {{ $line->bookEdition?->book?->title ?? 'Sách' }}
                                </span>
                                <span class="bs-ad-muted-meta">
                                    {{ $line->bookEdition?->edition_label ?? '—' }} · SKU: {{ $line->bookEdition?->sku ?? '—' }}
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="font-semibold text-[#1D1D1F]">
                                {{ number_format((int) $line->quantity, 0, ',', '.') }} cuốn
                            </span>
                        </td>
                        @if ($docType === \App\Enums\InventoryDocumentType::InventoryCount)
                            <td>
                                <span class="text-sm text-[#1D1D1F]">
                                    Vật lý: {{ number_format((int) ($line->recorded_physical_quantity ?? 0), 0, ',', '.') }}
                                    · Giữ chỗ: {{ number_format((int) ($line->recorded_reserved_quantity ?? 0), 0, ',', '.') }}
                                </span>
                            </td>
                        @endif
                        <td>
                            @if ($line->cost_mode === 'known' && $line->unit_cost_vnd !== null)
                                <span class="font-medium text-[#1D1D1F]">
                                    {{ number_format((int) $line->unit_cost_vnd, 0, ',', '.') }} đ
                                </span>
                            @else
                                <span class="bs-ad-muted-meta">Chưa xác định</span>
                            @endif
                        </td>
                        <td>
                            <div class="flex flex-col gap-0.5 text-xs">
                                @if ($line->inventory_movement_id)
                                    <a href="{{ route('admin.inventory.movements', ['edition_id' => $line->book_edition_id]) }}" class="font-mono text-[#1E4D3B] hover:underline">
                                        Bút toán #{{ $line->inventory_movement_id }}
                                    </a>
                                @else
                                    <span class="bs-ad-muted-meta">Chưa ghi sổ</span>
                                @endif
                                @if ($line->inventoryLot)
                                    <span class="font-mono text-[#6E6E73]">
                                        Lô: {{ $line->inventoryLot->lot_code }}
                                    </span>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        </div>
    </x-admin.content-card>

    {{-- THAO TÁC PHÊ DUYỆT & GHI SỔ --}}
    @if (($canSubmit ?? false) || ($canApprove ?? false) || ($canReject ?? false) || ($canPost ?? false) || ($canCancel ?? false))
        <x-admin.content-card title="Thao tác xử lý chứng từ" heading-id="doc-show-actions-heading">
            <div class="bs-ad-card-body flex flex-col gap-4">
                @if (($isMaker ?? false) && $docStatus === \App\Enums\InventoryDocumentStatus::PendingApproval)
                    <div class="bs-doc-notice">
                        Bạn là người lập chứng từ này. Theo nguyên tắc kiểm soát hai cấp (Maker-Checker), một quản trị viên hoặc quản lý kho khác cần thực hiện phê duyệt.
                    </div>
                @endif

                <div class="flex flex-wrap items-center gap-3">
                    @if ($canSubmit ?? false)
                        <form
                            method="POST"
                            action="{{ route('admin.inventory-documents.submit', $document) }}"
                            data-confirm-state
                            data-confirm-title="Gửi yêu cầu phê duyệt"
                            data-confirm-message="Gửi chứng từ {{ $document->document_code }} lên trạng thái Chờ phê duyệt? Tồn kho vẫn chưa thay đổi ở bước này."
                        >
                            @csrf
                            <x-admin.button type="submit" variant="primary" size="md">
                                Gửi duyệt
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canApprove ?? false)
                        <form
                            method="POST"
                            action="{{ route('admin.inventory-documents.approve', $document) }}"
                            data-confirm-state
                            data-confirm-title="Phê duyệt chứng từ kho"
                            data-confirm-message="Xác nhận phê duyệt chứng từ {{ $document->document_code }}? Tồn kho sẽ chỉ thay đổi sau bước Ghi sổ kho."
                        >
                            @csrf
                            <x-admin.button type="submit" variant="primary" size="md">
                                Phê duyệt
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canPost ?? false)
                        <form
                            method="POST"
                            action="{{ route('admin.inventory-documents.post', $document) }}"
                            data-confirm-state
                            data-confirm-title="Ghi sổ kho chứng từ"
                            data-confirm-message="Xác nhận ghi sổ kho chứng từ {{ $document->document_code }}? Thao tác này sẽ cập nhật tồn kho thực tế và chỉ thực hiện đúng một lần."
                        >
                            @csrf
                            <x-admin.button type="submit" variant="primary" size="md">
                                Ghi sổ kho
                            </x-admin.button>
                        </form>
                    @endif

                    @if ($canCancel ?? false)
                        <form
                            method="POST"
                            action="{{ route('admin.inventory-documents.cancel', $document) }}"
                            data-confirm-state
                            data-confirm-title="Hủy chứng từ kho"
                            data-confirm-message="Xác nhận hủy chứng từ {{ $document->document_code }}? Chứng từ đã hủy sẽ không thể ghi sổ kho."
                        >
                            @csrf
                            <x-admin.button type="submit" variant="secondary" size="md">
                                Hủy phiếu
                            </x-admin.button>
                        </form>
                    @endif
                </div>

                @if ($canReject ?? false)
                    <form
                        method="POST"
                        action="{{ route('admin.inventory-documents.reject', $document) }}"
                        data-confirm-state
                        data-confirm-title="Từ chối chứng từ kho"
                        data-confirm-message="Xác nhận từ chối chứng từ {{ $document->document_code }} với lý do đã nhập?"
                        class="flex flex-col gap-3 border-t border-[#E5E5EA] pt-4"
                    >
                        @csrf
                        <div class="bs-doc-field">
                            <label class="bs-doc-label" for="doc-rejection-reason">Lý do từ chối chứng từ</label>
                            <input
                                id="doc-rejection-reason"
                                type="text"
                                name="rejection_reason"
                                value="{{ old('rejection_reason', '') }}"
                                placeholder="Nhập lý do từ chối để người lập phiếu biết và điều chỉnh..."
                                class="bs-doc-input"
                                required
                            >
                        </div>
                        <div>
                            <x-admin.button type="submit" variant="danger" size="sm">
                                Từ chối chứng từ
                            </x-admin.button>
                        </div>
                    </form>
                @endif
            </div>
        </x-admin.content-card>
    @endif
</div>
@endsection
