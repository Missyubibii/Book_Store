{{--
    Chi tiết Đơn đặt mua hàng (PO), Nhập kho (Goods Receipt) & Lô FIFO
    Entry point: GET /quan-tri/thu-mua/{purchaseOrder} (`admin.procurement.show`)
--}}
@extends('layouts.admin')

@section('title', $purchaseOrder->po_code.' — Thu mua — Book_Store')
@section('header_title', 'Chi tiết đơn đặt mua')

@section('content')
@php
    $canReceive = in_array($purchaseOrder->status, [
        \App\Enums\PurchaseOrderStatus::SupplierConfirmed,
        \App\Enums\PurchaseOrderStatus::PartiallyReceived,
    ], true);
    $totalReceivedAcrossItems = (int) $purchaseOrder->items->sum('received_quantity');
    $canCancel = ! in_array($purchaseOrder->status, [
        \App\Enums\PurchaseOrderStatus::Received,
        \App\Enums\PurchaseOrderStatus::Cancelled,
    ], true) && $totalReceivedAcrossItems === 0;
@endphp

<div class="bs-ad-dashboard-canvas">
    <x-admin.page-header
        :title="'Đơn đặt mua '.$purchaseOrder->po_code"
        :subtitle="'Nhà cung cấp: '.($purchaseOrder->supplier?->name ?? '—').' · Kho nhận: '.($purchaseOrder->warehouseBranch?->name ?? 'Kho trung tâm')"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.procurement.index') }}">Thu mua & Nhập kho</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $purchaseOrder->po_code }}</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-admin.status-badge :variant="$purchaseOrder->status->badgeVariant()">
                {{ $purchaseOrder->status->label() }}
            </x-admin.status-badge>

            @if ($purchaseOrder->status === \App\Enums\PurchaseOrderStatus::Draft)
                <form method="POST" action="{{ route('admin.procurement.submit', $purchaseOrder) }}">
                    @csrf
                    <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                        Gửi nhà cung cấp
                    </button>
                </form>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        <div class="xl:col-span-8 space-y-6 min-w-0">
            <x-admin.content-card title="Chi tiết dòng đặt mua & Tiến độ nhập kho" heading-id="po-items-heading">
                <div class="overflow-x-auto">
                    <table class="bs-ad-table w-full text-left">
                        <thead>
                            <tr>
                                <th>Sách / Phiên bản</th>
                                <th>Đơn giá nhập</th>
                                <th>Đặt mua</th>
                                <th>Đã nhận</th>
                                <th>Còn lại</th>
                                <th class="text-right">Thành tiền</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($purchaseOrder->items as $item)
                                <tr>
                                    <td>
                                        <div class="font-medium text-[#1C1C1E] break-words">{{ $item->book_title_snapshot }}</div>
                                        <div class="text-xs text-[#6E6E73]">{{ $item->edition_label_snapshot }} · SKU: {{ $item->sku_snapshot ?? '—' }}</div>
                                    </td>
                                    <td class="whitespace-nowrap">{{ $item->formattedUnitCost() }}</td>
                                    <td>{{ number_format($item->ordered_quantity, 0, ',', '.') }}</td>
                                    <td class="font-medium text-emerald-700">{{ number_format($item->received_quantity, 0, ',', '.') }}</td>
                                    <td class="font-medium text-amber-700">{{ number_format($item->remainingQuantity(), 0, ',', '.') }}</td>
                                    <td class="text-right font-semibold whitespace-nowrap">{{ $item->formattedLineTotal() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="5" class="text-right font-semibold text-[#1C1C1E]">Tổng giá trị đơn đặt mua:</td>
                                <td class="text-right font-bold text-[#1C1C1E] whitespace-nowrap">{{ $purchaseOrder->formattedTotal() }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </x-admin.content-card>

            @if ($canReceive)
                <x-admin.content-card title="Lập Phiếu nhập kho & Tạo Lô FIFO tại Kho trung tâm" heading-id="po-receive-heading">
                    <form method="POST" action="{{ route('admin.procurement.receive', $purchaseOrder) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $receiptIdempotencyKey }}">

                        <div class="space-y-3">
                            @foreach ($purchaseOrder->items as $item)
                                @if ($item->remainingQuantity() > 0)
                                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-2xl border border-[#E5E5EA] p-3">
                                        <div class="min-w-0">
                                            <div class="font-medium text-[#1C1C1E] break-words">{{ $item->book_title_snapshot }}</div>
                                            <div class="text-xs text-[#6E6E73]">
                                                Còn lại cần nhận: <strong>{{ $item->remainingQuantity() }}</strong> cuốn · Giá vốn lô: {{ $item->formattedUnitCost() }}
                                            </div>
                                        </div>
                                        <div class="w-full sm:w-40">
                                            <label for="receive-item-{{ $item->id }}" class="sr-only">Số lượng thực nhận</label>
                                            <input
                                                id="receive-item-{{ $item->id }}"
                                                type="number"
                                                name="items[{{ $item->id }}]"
                                                min="0"
                                                max="{{ $item->remainingQuantity() }}"
                                                value="{{ old('items.'.$item->id, $item->remainingQuantity()) }}"
                                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                                            >
                                        </div>
                                    </div>
                                @endif
                            @endforeach
                        </div>

                        <div>
                            <label for="receipt-notes" class="block text-sm font-medium text-[#1C1C1E] mb-1">Ghi chú phiếu nhập kho</label>
                            <input
                                id="receipt-notes"
                                type="text"
                                name="notes"
                                value="{{ old('notes') }}"
                                placeholder="VD: Đã kiểm đếm đủ số lượng và chất lượng bìa..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                            >
                        </div>

                        <button type="submit" class="bs-ad-btn bs-ad-btn-primary min-h-[44px]">
                            Xác nhận nhập kho & Sinh lô FIFO
                        </button>
                    </form>
                </x-admin.content-card>
            @endif

            <x-admin.content-card title="Lịch sử Phiếu nhập kho & Lô tồn kho FIFO" heading-id="po-receipts-heading">
                @if ($purchaseOrder->goodsReceipts->isEmpty())
                    <p class="text-sm text-[#6E6E73]">Chưa có phiếu nhập kho nào được lập cho đơn đặt mua này.</p>
                @else
                    <div class="space-y-4">
                        @foreach ($purchaseOrder->goodsReceipts as $receipt)
                            <div class="rounded-2xl border border-[#E5E5EA] p-4 space-y-2">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div class="font-semibold text-[#1C1C1E]">{{ $receipt->receipt_code }}</div>
                                    <div class="text-xs text-[#6E6E73]">
                                        {{ \App\Support\Formatters::formatDateTime($receipt->received_at) }} · Người nhận: {{ $receipt->receivedBy?->name ?? '—' }}
                                    </div>
                                </div>
                                <div class="text-sm text-[#3A3A3C]">
                                    Tổng nhập: <strong>{{ number_format($receipt->total_quantity_received, 0, ',', '.') }} cuốn</strong> · Giá vốn: <strong>{{ $receipt->formattedTotalCost() }}</strong>
                                </div>
                                @if ($receipt->inventoryLots->isNotEmpty())
                                    <ul class="text-xs text-[#6E6E73] space-y-1 pt-2 border-t border-[#E5E5EA]">
                                        @foreach ($receipt->inventoryLots as $lot)
                                            <li>
                                                Lô <strong>{{ $lot->lot_code }}</strong> — Nhập: {{ $lot->original_quantity }}, Còn lại: {{ $lot->remaining_quantity }}, Giá vốn: {{ $lot->formattedUnitCost() }}
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </x-admin.content-card>
        </div>

        <div class="xl:col-span-4 space-y-6 min-w-0">
            <x-admin.content-card title="Thông tin điều phối" heading-id="po-meta-heading">
                <dl class="space-y-3 text-sm">
                    <div class="flex justify-between gap-2">
                        <dt class="text-[#6E6E73]">Nhà cung cấp</dt>
                        <dd class="font-medium text-[#1C1C1E] text-right">{{ $purchaseOrder->supplier?->name ?? '—' }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="text-[#6E6E73]">Kho tiếp nhận</dt>
                        <dd class="font-medium text-[#1C1C1E] text-right">{{ $purchaseOrder->warehouseBranch?->name ?? '—' }}</dd>
                    </div>
                    <div class="flex justify-between gap-2">
                        <dt class="text-[#6E6E73]">Ngày lập</dt>
                        <dd class="text-[#1C1C1E] text-right">{{ \App\Support\Formatters::formatDateTime($purchaseOrder->created_at) }}</dd>
                    </div>
                    @if ($purchaseOrder->supplier_confirmed_at)
                        <div class="flex justify-between gap-2">
                            <dt class="text-[#6E6E73]">NCC xác nhận</dt>
                            <dd class="text-[#1C1C1E] text-right">{{ \App\Support\Formatters::formatDateTime($purchaseOrder->supplier_confirmed_at) }}</dd>
                        </div>
                    @endif
                    @if ($purchaseOrder->supplier_note)
                        <div class="pt-2 border-t border-[#E5E5EA]">
                            <dt class="text-[#6E6E73] mb-1">Ghi chú từ nhà cung cấp</dt>
                            <dd class="text-[#1C1C1E] break-words">{{ $purchaseOrder->supplier_note }}</dd>
                        </div>
                    @endif
                    @if ($purchaseOrder->notes)
                        <div class="pt-2 border-t border-[#E5E5EA]">
                            <dt class="text-[#6E6E73] mb-1">Ghi chú nội bộ</dt>
                            <dd class="text-[#1C1C1E] break-words">{{ $purchaseOrder->notes }}</dd>
                        </div>
                    @endif
                </dl>
            </x-admin.content-card>

            @if ($canCancel)
                <x-admin.content-card title="Hủy đơn đặt mua" heading-id="po-cancel-heading">
                    <form method="POST" action="{{ route('admin.procurement.cancel', $purchaseOrder) }}" class="space-y-3">
                        @csrf
                        <div>
                            <label for="cancel-reason" class="block text-sm font-medium text-[#1C1C1E] mb-1">Lý do hủy đơn</label>
                            <input
                                id="cancel-reason"
                                name="reason"
                                type="text"
                                placeholder="Nhập lý do hủy đơn đặt mua..."
                                class="w-full min-h-[44px] rounded-xl border border-[#E5E5EA] bg-white px-3 py-2 text-base"
                            >
                        </div>
                        <button type="submit" class="bs-ad-btn bs-ad-btn-danger w-full min-h-[44px]">
                            Hủy đơn đặt mua
                        </button>
                    </form>
                </x-admin.content-card>
            @endif
        </div>
    </div>
</div>
@endsection
