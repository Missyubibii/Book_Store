{{--
    Màn hình Chi tiết Phiếu Điều chuyển Nội bộ & Phân bổ Lô FIFO
    - Entry point: GET /quan-tri/dieu-chuyen-kho/{transfer} (`admin.transfers.show`)
--}}
@extends('layouts.admin')

@section('title', 'Phiếu điều chuyển '.$transfer->transfer_code.' — Book_Store')
@section('header_title', 'Chi tiết phiếu điều chuyển')

@section('content')
@php
    $status = $transfer->status;
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="'Phiếu điều chuyển '.$transfer->transfer_code"
        :subtitle="($transfer->sourceBranch?->name ?? 'Kho xuất').' → '.($transfer->destinationBranch?->name ?? 'Kho nhận')"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                @if (auth()->user() && app(\App\Services\Authorization\AuthorizationService::class)->isEffectiveSuperAdmin(auth()->user()))
                    <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                    <span aria-hidden="true">/</span>
                @endif
                <a href="{{ route('admin.transfers.index') }}">Điều chuyển nội bộ</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $transfer->transfer_code }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.status-badge :variant="$status->badgeVariant()">
                {{ $status->label() }}
            </x-admin.status-badge>

            <x-admin.button variant="secondary" size="sm" :href="route('admin.transfers.index')">
                Danh sách phiếu
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- Thao tác chuyển trạng thái hợp lệ --}}
    <x-admin.content-card title="Thao tác xử lý phiếu điều chuyển" heading-id="transfer-actions-heading">
        <div class="bs-ad-card-body">
            <div class="flex flex-wrap items-center gap-3">
                @if ($status === \App\Enums\StockTransferStatus::Draft)
                    <form
                        method="POST"
                        action="{{ route('admin.transfers.approve', $transfer) }}"
                        data-confirm-state
                        data-confirm-title="Xác nhận phê duyệt phiếu điều chuyển"
                        data-confirm-message="Phiếu điều chuyển {{ $transfer->transfer_code }} sẽ chuyển sang trạng thái Đã duyệt và sẵn sàng xuất kho từ {{ $transfer->sourceBranch?->name ?? 'kho xuất' }}."
                        data-confirm-action="Phê duyệt phiếu"
                        data-confirm-variant="primary"
                    >
                        @csrf
                        <x-admin.button type="submit" variant="primary" size="sm">Phê duyệt phiếu</x-admin.button>
                    </form>
                @endif

                @if ($status === \App\Enums\StockTransferStatus::Approved)
                    <form
                        method="POST"
                        action="{{ route('admin.transfers.dispatch', $transfer) }}"
                        data-confirm-state
                        data-confirm-title="Xác nhận xuất kho và trừ lô FIFO nguồn"
                        data-confirm-message="Hệ thống sẽ phân bổ và trừ tồn kho theo thứ tự FIFO tại {{ $transfer->sourceBranch?->name ?? 'kho xuất' }}, đồng thời chuyển hàng sang trạng thái Đang vận chuyển. Khi đã xuất kho, phiếu không thể hủy trực tiếp."
                        data-confirm-action="Xuất kho ngay"
                        data-confirm-variant="primary"
                    >
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <x-admin.button type="submit" variant="primary" size="sm">Xuất kho (Trừ lô FIFO nguồn)</x-admin.button>
                    </form>
                @endif

                @if ($status === \App\Enums\StockTransferStatus::InTransit)
                    <form
                        method="POST"
                        action="{{ route('admin.transfers.receive', $transfer) }}"
                        data-confirm-state
                        data-confirm-title="Xác nhận nhận hàng và tạo lô FIFO tại kho đích"
                        data-confirm-message="Hệ thống sẽ cộng tồn kho cho {{ $transfer->destinationBranch?->name ?? 'kho nhận' }} và tạo các lô FIFO kế thừa nguyên giá vốn và ngày nhập gốc từ kho xuất."
                        data-confirm-action="Xác nhận nhận hàng"
                        data-confirm-variant="primary"
                    >
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                        <x-admin.button type="submit" variant="primary" size="sm">Xác nhận nhận hàng tại kho đích</x-admin.button>
                    </form>
                @endif

                @if ($status === \App\Enums\StockTransferStatus::Draft || $status === \App\Enums\StockTransferStatus::Approved)
                    <form
                        method="POST"
                        action="{{ route('admin.transfers.cancel', $transfer) }}"
                        class="flex flex-wrap items-center gap-2"
                        data-confirm-state
                        data-confirm-title="Xác nhận hủy phiếu điều chuyển"
                        data-confirm-message="Phiếu điều chuyển {{ $transfer->transfer_code }} sẽ bị hủy vĩnh viễn và không thể tiếp tục phê duyệt hoặc xuất kho. Bạn có chắc chắn muốn thực hiện?"
                        data-confirm-action="Hủy phiếu"
                        data-confirm-variant="danger"
                    >
                        @csrf
                        <input
                            type="text"
                            name="reason"
                            maxlength="500"
                            placeholder="Lý do hủy phiếu (tùy chọn)..."
                            class="min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base text-[#1C1C1E]"
                        >
                        <x-admin.button type="submit" variant="danger" size="sm">Hủy phiếu</x-admin.button>
                    </form>
                @endif

                @if ($status === \App\Enums\StockTransferStatus::InTransit)
                    <span class="text-sm text-[#6E6E73]">
                        Hàng đang vận chuyển không thể hủy trực tiếp; cần xác nhận nhận hàng để bảo toàn tồn kho.
                    </span>
                @elseif ($status === \App\Enums\StockTransferStatus::Received)
                    <span class="text-sm font-medium text-[#248A3D]">
                        Phiếu điều chuyển đã hoàn tất nhận hàng tại kho đích và bảo toàn lô FIFO.
                    </span>
                @elseif ($status === \App\Enums\StockTransferStatus::Cancelled)
                    <span class="text-sm text-[#6E6E73]">
                        Phiếu điều chuyển đã bị hủy{{ $transfer->cancel_reason ? ': '.$transfer->cancel_reason : '.' }}
                    </span>
                @endif
            </div>

            @if ($transfer->parentTransfer || $transfer->childTransfers->isNotEmpty() || $transfer->linkedOrder)
                <div class="mt-4 flex flex-wrap gap-3 border-t border-[#E5E5EA] pt-4 text-sm">
                    @if ($transfer->parentTransfer)
                        <a href="{{ route('admin.transfers.show', $transfer->parentTransfer) }}" class="text-[#007AFF] hover:underline">
                            ← Xem Chặng 1: {{ $transfer->parentTransfer->transfer_code }} ({{ $transfer->parentTransfer->status->label() }})
                        </a>
                    @endif

                    @foreach ($transfer->childTransfers as $child)
                        <a href="{{ route('admin.transfers.show', $child) }}" class="text-[#007AFF] hover:underline">
                            Xem Chặng 2: {{ $child->transfer_code }} → {{ $child->destinationBranch?->name }} ({{ $child->status->label() }})
                        </a>
                    @endforeach

                    @if ($transfer->linkedOrder)
                        <a href="{{ route('admin.orders.show', $transfer->linkedOrder) }}" class="text-[#007AFF] hover:underline">
                            Đơn hàng liên kết: {{ $transfer->linkedOrder->order_code }}
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </x-admin.content-card>

    {{-- Danh sách sách trong phiếu --}}
    <x-admin.content-card title="Danh sách phiên bản sách in điều chuyển" heading-id="transfer-items-heading">
        <x-admin.data-table>
            <x-slot:head>
                <tr>
                    <th>SÁCH &amp; PHIÊN BẢN</th>
                    <th>YÊU CẦU</th>
                    <th>ĐÃ XUẤT</th>
                    <th>ĐÃ NHẬN</th>
                </tr>
            </x-slot:head>

            @foreach ($transfer->items as $item)
                <tr>
                    <td>
                        <div class="bs-ad-branch-cell min-w-0">
                            <span class="bs-ad-user-name break-words">
                                {{ $item->bookEdition?->book?->title ?? 'Phiên bản #'.$item->book_edition_id }}
                            </span>
                            <span class="bs-ad-muted-meta break-words">
                                {{ $item->bookEdition?->edition_label }} · SKU: {{ $item->bookEdition?->sku }}
                            </span>
                        </div>
                    </td>
                    <td class="whitespace-nowrap">{{ number_format((int) $item->requested_quantity, 0, ',', '.') }}</td>
                    <td class="whitespace-nowrap">{{ number_format((int) $item->dispatched_quantity, 0, ',', '.') }}</td>
                    <td class="whitespace-nowrap font-semibold">{{ number_format((int) $item->received_quantity, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </x-admin.data-table>
    </x-admin.content-card>

    {{-- Bảng truy xuất nguồn gốc lô FIFO --}}
    @if ($transfer->lotAllocations->isNotEmpty())
        <x-admin.content-card title="Chi tiết phân bổ và bảo toàn lô FIFO" heading-id="transfer-lots-heading">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>LÔ NGUỒN</th>
                        <th>LÔ ĐÍCH</th>
                        <th>SỐ LƯỢNG</th>
                        <th>GIÁ VỐN ĐƠN VỊ</th>
                        <th>NGÀY NHẬP GỐC (FIFO)</th>
                    </tr>
                </x-slot:head>

                @foreach ($transfer->lotAllocations as $alloc)
                    <tr>
                        <td class="whitespace-nowrap font-mono text-sm">{{ $alloc->sourceLot?->lot_code ?? '#'.$alloc->source_lot_id }}</td>
                        <td class="whitespace-nowrap font-mono text-sm">
                            {{ $alloc->destinationLot?->lot_code ?? 'Đang vận chuyển' }}
                        </td>
                        <td class="whitespace-nowrap">
                            {{ number_format((int) $alloc->quantity, 0, ',', '.') }}
                            (nhận: {{ number_format((int) $alloc->received_quantity, 0, ',', '.') }})
                        </td>
                        <td class="whitespace-nowrap">
                            {{ $alloc->unit_cost_vnd !== null ? \App\Support\Formatters::formatVnd((int) $alloc->unit_cost_vnd) : 'Chưa xác định giá vốn' }}
                        </td>
                        <td class="whitespace-nowrap text-sm text-[#6E6E73]">
                            {{ \App\Support\Formatters::formatDateTime($alloc->acquired_at) }}
                        </td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        </x-admin.content-card>
    @endif
</div>
@endsection
