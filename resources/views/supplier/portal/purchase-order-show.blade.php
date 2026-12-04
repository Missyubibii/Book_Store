{{--
    Cổng Nhà cung cấp — Chi tiết Đơn đặt mua (`supplier.portal.purchase-orders.show`)
    Entry point: GET /nha-cung-cap/don-dat-mua/{purchaseOrder} -> SupplierPortalController::showPurchaseOrder
    Hiển thị đầy đủ thông tin đơn đặt mua, từng dòng sách (ảnh bìa, tên sách, phiên bản, SKU, ISBN, SL đặt/nhận/còn lại,
    đơn giá thỏa thuận, thành tiền), nút xác nhận khi ở trạng thái `submitted` và lịch sử phiếu nhập kho.
--}}
@extends('layouts.supplier')

@section('title', 'Đơn đặt mua '.$purchaseOrder->po_code.' — '.$supplier->name)

@section('content')
<div class="bs-sp-stack">
    {{-- Thanh tiêu đề & Điều hướng quay lại --}}
    <section class="bs-sp-page-head">
        <div class="min-w-0">
            <a href="{{ route('supplier.portal.purchase-orders') }}" class="bs-sp-back-link">
                &larr; Quay lại danh sách đơn đặt mua
            </a>
            <div class="bs-sp-title-row">
                <h1 class="bs-sp-page-title">Đơn đặt mua {{ $purchaseOrder->po_code }}</h1>
                <x-admin.status-badge :variant="$purchaseOrder->status->badgeVariant()" :dot="true">
                    {{ $purchaseOrder->status->label() }}
                </x-admin.status-badge>
            </div>
            <p class="bs-sp-page-subtitle">
                Nhà cung cấp: <strong>{{ $supplier->name }}</strong> ({{ $supplier->code }})
                · Kho tiếp nhận: <strong>{{ $purchaseOrder->warehouseBranch?->name ?? 'Kho trung tâm' }}</strong>
            </p>
        </div>
    </section>

    {{-- Thông tin tóm tắt đơn đặt mua --}}
    <section class="bs-sp-summary-grid">
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Ngày gửi đơn</span>
            <strong class="bs-sp-summary-value">{{ ($purchaseOrder->submitted_at ?? $purchaseOrder->created_at)?->format('d/m/Y H:i') ?? '—' }}</strong>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Ngày giao dự kiến</span>
            <strong class="bs-sp-summary-value">{{ $purchaseOrder->expected_delivery_date?->format('d/m/Y') ?? 'Chưa ấn định' }}</strong>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Tiến độ giao nhận</span>
            <strong class="bs-sp-summary-value">
                {{ number_format($totalReceivedQty, 0, ',', '.') }} / {{ number_format($totalOrderedQty, 0, ',', '.') }} cuốn
            </strong>
            <span class="bs-sp-summary-sub">Còn lại: {{ number_format($totalOutstandingQty, 0, ',', '.') }} cuốn</span>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Tổng giá trị PO</span>
            <strong class="bs-sp-summary-value text-[#1E4D3B]">{{ $purchaseOrder->formattedTotal() }}</strong>
            <span class="bs-sp-summary-sub">Đã nhập kho: {{ \App\Support\Formatters::formatVnd($totalReceivedValueVnd) }}</span>
        </div>
    </section>

    {{-- Khu vực xác nhận đơn đặt mua (CHỈ hiển thị khi trạng thái là `submitted`) --}}
    @if ($purchaseOrder->status === \App\Enums\PurchaseOrderStatus::Submitted)
        <section class="bs-sp-confirm-banner">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Xác nhận tiếp nhận đơn đặt mua</h2>
                <p class="bs-sp-card-desc">
                    Vui lòng kiểm tra kỹ số lượng, đơn giá nhập thỏa thuận và lịch giao dự kiến trước khi xác nhận.
                    Thao tác xác nhận không làm tăng tồn kho Book_Store cho đến khi Kho trung tâm nhận hàng thực tế.
                </p>
            </div>

            <form
                method="POST"
                action="{{ route('supplier.portal.purchase-orders.confirm', $purchaseOrder) }}"
                class="bs-sp-confirm-form"
                data-confirm-state
                data-confirm-title="Xác nhận đơn đặt mua {{ $purchaseOrder->po_code }}"
                data-confirm-message="Bạn chắc chắn xác nhận đơn đặt mua {{ $purchaseOrder->po_code }} gồm {{ number_format($totalOrderedQty, 0, ',', '.') }} cuốn với tổng giá trị {{ $purchaseOrder->formattedTotal() }}? Lưu ý: Xác nhận đơn KHÔNG làm tăng tồn kho Book_Store cho đến khi Kho trung tâm lập phiếu nhập kho."
                data-confirm-action="Xác nhận đơn đặt mua"
                data-confirm-variant="primary"
            >
                @csrf
                <input type="hidden" name="redirect_to" value="show">
                <div class="bs-sp-field flex-1">
                    <label for="po-confirm-note" class="bs-sp-label">Ghi chú lịch giao hàng cho Kho trung tâm (tùy chọn)</label>
                    <input
                        id="po-confirm-note"
                        type="text"
                        name="supplier_note"
                        maxlength="500"
                        value="{{ old('supplier_note') }}"
                        placeholder="Ví dụ: Dự kiến giao đợt 1 vào sáng thứ Năm..."
                        class="bs-sp-input"
                    >
                    @error('supplier_note')
                        <p class="bs-sp-error-text">{{ $message }}</p>
                    @enderror
                </div>
                <div class="bs-sp-confirm-submit-wrap">
                    <x-admin.button type="submit" variant="primary">
                        Xác nhận đơn đặt mua
                    </x-admin.button>
                </div>
            </form>
        </section>
    @endif

    {{-- Thông tin kho nhận & ghi chú --}}
    @if ($purchaseOrder->notes || $purchaseOrder->supplier_note || $purchaseOrder->warehouseBranch?->address || $purchaseOrder->supplier_confirmed_at)
        <section class="bs-sp-card">
            <h2 class="bs-sp-card-title mb-3">Thông tin tiếp nhận &amp; ghi chú</h2>
            <dl class="bs-sp-dl-grid">
                <div>
                    <dt>Kho tiếp nhận</dt>
                    <dd>
                        {{ $purchaseOrder->warehouseBranch?->name ?? 'Kho trung tâm' }}
                        @if ($purchaseOrder->warehouseBranch?->address)
                            <div class="bs-sp-cell-sub">{{ $purchaseOrder->warehouseBranch->address }}</div>
                        @endif
                    </dd>
                </div>
                @if ($purchaseOrder->supplier_confirmed_at)
                    <div>
                        <dt>Thời điểm nhà cung cấp xác nhận</dt>
                        <dd>
                            {{ $purchaseOrder->supplier_confirmed_at->format('d/m/Y H:i') }}
                            @if ($purchaseOrder->supplierConfirmedBy)
                                <div class="bs-sp-cell-sub">Bởi: {{ $purchaseOrder->supplierConfirmedBy->name }}</div>
                            @endif
                        </dd>
                    </div>
                @endif
                @if ($purchaseOrder->notes)
                    <div>
                        <dt>Ghi chú từ Book_Store</dt>
                        <dd>{{ $purchaseOrder->notes }}</dd>
                    </div>
                @endif
                @if ($purchaseOrder->supplier_note)
                    <div>
                        <dt>Ghi chú xác nhận của nhà cung cấp</dt>
                        <dd>{{ $purchaseOrder->supplier_note }}</dd>
                    </div>
                @endif
            </dl>
        </section>
    @endif

    {{-- Bảng chi tiết các dòng sản phẩm trong PO --}}
    <section class="bs-sp-card">
        <div class="bs-sp-card-header">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Chi tiết ấn phẩm đặt mua ({{ $purchaseOrder->items->count() }} dòng)</h2>
                <p class="bs-sp-card-desc">Đơn giá nhập thỏa thuận theo từng phiên bản sách in.</p>
            </div>
        </div>

        <div class="bs-sp-table-wrap">
            <table class="bs-sp-table">
                <thead>
                    <tr>
                        <th>Ấn phẩm</th>
                        <th>SKU / ISBN</th>
                        <th class="text-right">SL đặt</th>
                        <th class="text-right">SL đã nhận</th>
                        <th class="text-right">SL còn lại</th>
                        <th class="text-right">Đơn giá thỏa thuận</th>
                        <th class="text-right">Thành tiền</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($purchaseOrder->items as $item)
                        @php
                            $book = $item->bookEdition?->book;
                            $coverUrl = $book?->coverUrl();
                            $sku = $item->sku_snapshot ?: ($item->bookEdition?->sku ?? '—');
                            $isbn = $item->bookEdition?->isbn;
                        @endphp
                        <tr>
                            <td>
                                <div class="bs-sp-book-cell">
                                    @if ($coverUrl)
                                        <img src="{{ $coverUrl }}" alt="" class="bs-sp-book-thumb" loading="lazy">
                                    @else
                                        <span class="bs-sp-book-thumb bs-sp-book-thumb-empty" aria-hidden="true">Sách</span>
                                    @endif
                                    <div class="min-w-0">
                                        <div class="bs-sp-item-title">{{ $item->book_title_snapshot }}</div>
                                        <div class="bs-sp-cell-sub">{{ $item->edition_label_snapshot }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <div class="font-mono text-xs text-[#1D1D1F]">{{ $sku }}</div>
                                @if ($isbn)
                                    <div class="bs-sp-cell-sub font-mono">ISBN: {{ $isbn }}</div>
                                @endif
                            </td>
                            <td class="text-right whitespace-nowrap">{{ number_format($item->ordered_quantity, 0, ',', '.') }}</td>
                            <td class="text-right whitespace-nowrap text-[#157F3B] font-medium">{{ number_format($item->received_quantity, 0, ',', '.') }}</td>
                            <td class="text-right whitespace-nowrap {{ $item->remainingQuantity() > 0 ? 'font-semibold text-[#B54708]' : 'text-[#6E6E73]' }}">
                                {{ number_format($item->remainingQuantity(), 0, ',', '.') }}
                            </td>
                            <td class="text-right whitespace-nowrap">{{ $item->formattedUnitCost() }}</td>
                            <td class="text-right whitespace-nowrap font-semibold">{{ $item->formattedLineTotal() }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="2" class="font-semibold">Tổng cộng đơn đặt mua</td>
                        <td class="text-right font-semibold whitespace-nowrap">{{ number_format($totalOrderedQty, 0, ',', '.') }}</td>
                        <td class="text-right font-semibold whitespace-nowrap text-[#157F3B]">{{ number_format($totalReceivedQty, 0, ',', '.') }}</td>
                        <td class="text-right font-semibold whitespace-nowrap">{{ number_format($totalOutstandingQty, 0, ',', '.') }}</td>
                        <td></td>
                        <td class="text-right font-bold whitespace-nowrap text-[#1E4D3B]">{{ $purchaseOrder->formattedTotal() }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>

    {{-- Lịch sử phiếu nhập kho đã ghi nhận cho PO này --}}
    <section class="bs-sp-card">
        <div class="bs-sp-card-header">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Lịch sử phiếu nhập kho ({{ $purchaseOrder->goodsReceipts->count() }})</h2>
                <p class="bs-sp-card-desc">Các đợt bàn giao đã được Kho trung tâm Book_Store nghiệm thu thực tế.</p>
            </div>
        </div>

        @if ($purchaseOrder->goodsReceipts->isEmpty())
            <div class="bs-sp-empty bs-sp-empty-compact">
                <p class="bs-sp-empty-desc">Chưa có phiếu nhập kho nào được ghi nhận cho đơn đặt mua này.</p>
            </div>
        @else
            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Mã phiếu nhập</th>
                            <th>Ngày nhập kho</th>
                            <th>Kho tiếp nhận</th>
                            <th class="text-right">SL thực nhập</th>
                            <th class="text-right">Giá trị nhập kho</th>
                            <th>Ghi chú</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($purchaseOrder->goodsReceipts as $receipt)
                            <tr>
                                <td class="font-mono font-semibold text-[#1D1D1F]">{{ $receipt->receipt_code }}</td>
                                <td class="whitespace-nowrap">{{ $receipt->received_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td>{{ $receipt->warehouseBranch?->name ?? 'Kho trung tâm' }}</td>
                                <td class="text-right whitespace-nowrap font-medium">{{ number_format($receipt->total_quantity_received, 0, ',', '.') }}</td>
                                <td class="text-right whitespace-nowrap font-semibold text-[#1E4D3B]">{{ $receipt->formattedTotalCost() }}</td>
                                <td class="bs-sp-cell-sub">{{ $receipt->notes ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
</div>
@endsection
