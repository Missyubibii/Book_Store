{{--
    Chi tiết Đơn đặt mua hàng (PO), Nhập kho (Goods Receipt) & Lô FIFO
    - Entry point: GET /quan-tri/thu-mua/{purchaseOrder} (`admin.procurement.show`) -> `PurchaseOrderController::show`
    - Các luồng xử lý chính:
      1. POST `admin.procurement.submit`: Chuyển Bản nháp -> Đã gửi nhà cung cấp (`PurchaseOrderController::submit`)
      2. POST `admin.procurement.receive`: Lập phiếu nhập kho lũy đẳng và sinh Lô tồn kho FIFO (`PurchaseOrderController::receive`)
      3. POST `admin.procurement.cancel`: Hủy đơn khi chưa phát sinh nhập kho (`PurchaseOrderController::cancel`)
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

            <x-admin.button variant="secondary" size="sm" :href="route('admin.procurement.index')">
                Danh sách đơn mua
            </x-admin.button>

            @if ($purchaseOrder->status === \App\Enums\PurchaseOrderStatus::Draft)
                <form
                    method="POST"
                    action="{{ route('admin.procurement.submit', $purchaseOrder) }}"
                    data-admin-form
                    data-confirm-state
                    data-confirm-title="Xác nhận gửi đơn đặt mua cho nhà cung cấp"
                    data-confirm-message="Đơn đặt mua {{ $purchaseOrder->po_code }} sẽ chuyển sang trạng thái Đã gửi nhà cung cấp và hiển thị trên Cổng Nhà cung cấp để đối tác xác nhận giao hàng."
                    data-confirm-action="Gửi nhà cung cấp"
                    data-confirm-variant="primary"
                >
                    @csrf
                    <x-admin.button type="submit" variant="primary" size="sm" data-loading-text="Đang gửi...">
                        Gửi nhà cung cấp
                    </x-admin.button>
                </form>
            @endif
        </x-slot:actions>
    </x-admin.page-header>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-12">
        <div class="xl:col-span-8 space-y-6 min-w-0">
            <x-admin.content-card title="Chi tiết dòng đặt mua & Tiến độ nhập kho" heading-id="po-items-heading">
                <div class="bs-ad-table-wrap">
                    <table class="bs-ad-table">
                        <thead>
                            <tr>
                                <th>SÁCH / PHIÊN BẢN</th>
                                <th>ĐƠN GIÁ NHẬP</th>
                                <th>ĐẶT MUA</th>
                                <th>ĐÃ NHẬN</th>
                                <th>CÒN LẠI</th>
                                <th class="bs-ad-th-action">THÀNH TIỀN</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($purchaseOrder->items as $item)
                                <tr>
                                    <td>
                                        <div class="font-medium text-[#1C1C1E] break-words">{{ $item->book_title_snapshot }}</div>
                                        <div class="bs-ad-muted-meta">{{ $item->edition_label_snapshot }} · SKU: {{ $item->sku_snapshot ?? '—' }}</div>
                                    </td>
                                    <td class="whitespace-nowrap">{{ $item->formattedUnitCost() }}</td>
                                    <td>{{ number_format($item->ordered_quantity, 0, ',', '.') }}</td>
                                    <td class="font-medium text-emerald-700">{{ number_format($item->received_quantity, 0, ',', '.') }}</td>
                                    <td class="font-medium text-amber-700">{{ number_format($item->remainingQuantity(), 0, ',', '.') }}</td>
                                    <td class="bs-ad-td-action font-semibold whitespace-nowrap">{{ $item->formattedLineTotal() }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="border-t border-[#E5E5EA] bg-[#FAFAFC]">
                                <td colspan="5" class="text-right font-semibold text-[#1C1C1E]">Tổng giá trị đơn đặt mua:</td>
                                <td class="bs-ad-td-action font-bold text-[#1C1C1E] whitespace-nowrap">{{ $purchaseOrder->formattedTotal() }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </x-admin.content-card>

            @if ($canReceive)
                <x-admin.content-card title="Lập Phiếu nhập kho & Tạo Lô FIFO tại Kho trung tâm" heading-id="po-receive-heading">
                    <div class="bs-ad-card-body">
                        <form
                            method="POST"
                            action="{{ route('admin.procurement.receive', $purchaseOrder) }}"
                            class="bs-ad-form-stack"
                            data-admin-form
                            data-confirm-state
                            data-confirm-title="Xác nhận nhập kho và sinh lô tồn kho FIFO"
                            data-confirm-message="Hệ thống sẽ lập phiếu nhập kho cho đơn {{ $purchaseOrder->po_code }}, cộng tồn kho sách in tại Kho trung tâm và khởi tạo các lô FIFO theo đơn giá nhập đã chốt. Thao tác này không thể hoàn tác trực tiếp."
                            data-confirm-action="Xác nhận nhập kho"
                            data-confirm-variant="primary"
                        >
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ $receiptIdempotencyKey }}">

                            @if ($errors->has('items') || $errors->has('items.*'))
                                <div class="rounded-xl border border-[#FFD6D6] bg-[#FFF5F5] px-4 py-3 text-sm text-[#D70015] space-y-1" role="alert">
                                    @error('items')
                                        <p class="font-medium">{{ $message }}</p>
                                    @enderror
                                    @foreach ($errors->get('items.*') as $messages)
                                        @foreach ($messages as $message)
                                            <p>{{ $message }}</p>
                                        @endforeach
                                    @endforeach
                                </div>
                            @endif

                            <div class="space-y-3">
                                @foreach ($purchaseOrder->items as $item)
                                    @if ($item->remainingQuantity() > 0)
                                        <div class="bs-line-editor-row flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                            <div class="min-w-0">
                                                <div class="font-medium text-[#1C1C1E] break-words">{{ $item->book_title_snapshot }}</div>
                                                <div class="bs-ad-muted-meta">
                                                    Còn lại cần nhận: <strong>{{ number_format($item->remainingQuantity(), 0, ',', '.') }}</strong> cuốn · Giá vốn lô: {{ $item->formattedUnitCost() }}
                                                </div>
                                            </div>
                                            <div class="w-full sm:w-44 shrink-0">
                                                <label for="receive-item-{{ $item->id }}" class="sr-only">Số lượng thực nhận cho {{ $item->book_title_snapshot }}</label>
                                                <input
                                                    id="receive-item-{{ $item->id }}"
                                                    type="number"
                                                    name="items[{{ $item->id }}]"
                                                    min="0"
                                                    max="{{ $item->remainingQuantity() }}"
                                                    value="{{ old('items.'.$item->id, $item->remainingQuantity()) }}"
                                                    class="bs-ad-input @error('items.'.$item->id) bs-ad-input-error @enderror"
                                                >
                                            </div>
                                        </div>
                                    @endif
                                @endforeach
                            </div>

                            <x-admin.form-field label="Ghi chú phiếu nhập kho" for="receipt-notes" :error="$errors->first('notes')">
                                <input
                                    id="receipt-notes"
                                    type="text"
                                    name="notes"
                                    maxlength="1000"
                                    value="{{ old('notes') }}"
                                    placeholder="VD: Đã kiểm đếm đủ số lượng và chất lượng bìa..."
                                    class="bs-ad-input @error('notes') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <div class="bs-ad-form-actions">
                                <x-admin.button type="submit" variant="primary" size="sm" data-loading-text="Đang nhập kho...">
                                    Xác nhận nhập kho & Sinh lô FIFO
                                </x-admin.button>
                            </div>
                        </form>
                    </div>
                </x-admin.content-card>
            @endif

            <x-admin.content-card title="Lịch sử Phiếu nhập kho & Lô tồn kho FIFO" heading-id="po-receipts-heading">
                <div class="bs-ad-card-body">
                    @if ($purchaseOrder->goodsReceipts->isEmpty())
                        <p class="text-sm text-[#6E6E73]">Chưa có phiếu nhập kho nào được lập cho đơn đặt mua này.</p>
                    @else
                        <div class="space-y-4">
                            @foreach ($purchaseOrder->goodsReceipts as $receipt)
                                <div class="rounded-2xl border border-[#E5E5EA] bg-[#FAFAFC] p-4 space-y-2">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="font-semibold text-[#1C1C1E]">{{ $receipt->receipt_code }}</div>
                                        <div class="bs-ad-muted-meta">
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
                                                    Lô <strong>{{ $lot->lot_code }}</strong> — Nhập: {{ number_format($lot->original_quantity, 0, ',', '.') }}, Còn lại: {{ number_format($lot->remaining_quantity, 0, ',', '.') }}, Giá vốn: {{ $lot->formattedUnitCost() }}
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </x-admin.content-card>
        </div>

        <div class="xl:col-span-4 space-y-6 min-w-0">
            <x-admin.content-card title="Thông tin điều phối" heading-id="po-meta-heading">
                <div class="bs-ad-card-body">
                    <dl class="space-y-3 text-sm">
                        <div class="flex justify-between gap-2">
                            <dt class="text-[#6E6E73]">Nhà cung cấp</dt>
                            <dd class="font-medium text-[#1C1C1E] text-right break-words">{{ $purchaseOrder->supplier?->name ?? '—' }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-[#6E6E73]">Kho tiếp nhận</dt>
                            <dd class="font-medium text-[#1C1C1E] text-right break-words">{{ $purchaseOrder->warehouseBranch?->name ?? '—' }}</dd>
                        </div>
                        <div class="flex justify-between gap-2">
                            <dt class="text-[#6E6E73]">Ngày lập</dt>
                            <dd class="text-[#1C1C1E] text-right">{{ \App\Support\Formatters::formatDateTime($purchaseOrder->created_at) }}</dd>
                        </div>
                        @if ($purchaseOrder->expected_delivery_date)
                            <div class="flex justify-between gap-2">
                                <dt class="text-[#6E6E73]">Giao dự kiến</dt>
                                <dd class="text-[#1C1C1E] text-right">{{ \App\Support\Formatters::formatDate($purchaseOrder->expected_delivery_date) }}</dd>
                            </div>
                        @endif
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
                        @if ($purchaseOrder->cancel_reason)
                            <div class="pt-2 border-t border-[#E5E5EA]">
                                <dt class="text-[#D70015] mb-1 font-medium">Lý do hủy đơn</dt>
                                <dd class="text-[#1C1C1E] break-words">{{ $purchaseOrder->cancel_reason }}</dd>
                            </div>
                        @endif
                    </dl>
                </div>
            </x-admin.content-card>

            @if ($canCancel)
                <x-admin.content-card title="Hủy đơn đặt mua" heading-id="po-cancel-heading">
                    <div class="bs-ad-card-body">
                        <form
                            method="POST"
                            action="{{ route('admin.procurement.cancel', $purchaseOrder) }}"
                            class="bs-ad-form-stack"
                            data-admin-form
                            data-confirm-state
                            data-confirm-title="Xác nhận hủy đơn đặt mua"
                            data-confirm-message="Đơn đặt mua {{ $purchaseOrder->po_code }} sẽ bị chuyển sang trạng thái Đã hủy và không thể tiếp tục gửi nhà cung cấp hay nhập kho. Bạn có chắc chắn muốn hủy đơn này?"
                            data-confirm-action="Hủy đơn đặt mua"
                            data-confirm-variant="danger"
                        >
                            @csrf
                            <x-admin.form-field label="Lý do hủy đơn" for="cancel-reason" :error="$errors->first('reason')">
                                <input
                                    id="cancel-reason"
                                    name="reason"
                                    type="text"
                                    maxlength="500"
                                    value="{{ old('reason') }}"
                                    placeholder="Nhập lý do hủy đơn đặt mua..."
                                    class="bs-ad-input @error('reason') bs-ad-input-error @enderror"
                                >
                            </x-admin.form-field>

                            <x-admin.button type="submit" variant="danger" size="sm" class="w-full" data-loading-text="Đang hủy...">
                                Hủy đơn đặt mua
                            </x-admin.button>
                        </form>
                    </div>
                </x-admin.content-card>
            @endif
        </div>
    </div>
</div>
@endsection
