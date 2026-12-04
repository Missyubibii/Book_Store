{{--
    Cổng Nhà cung cấp — Danh sách Đơn đặt mua (`supplier.portal.purchase-orders`)
    Entry point: GET /nha-cung-cap/don-dat-mua -> SupplierPortalController::purchaseOrders
    Hiển thị danh sách đơn đặt mua của nhà cung cấp đang chọn (loại trừ Bản nháp),
    hỗ trợ tìm kiếm theo mã PO, lọc trạng thái và lọc khoảng ngày bằng bộ chọn lịch chuẩn HTML.
--}}
@extends('layouts.supplier')

@section('title', 'Đơn đặt mua — '.$supplier->name.' — Cổng Nhà cung cấp')

@section('content')
<div class="bs-sp-stack">
    <section class="bs-sp-page-head">
        <div class="min-w-0">
            <h1 class="bs-sp-page-title">Đơn đặt mua hàng</h1>
            <p class="bs-sp-page-subtitle">
                Danh sách đơn đặt mua gửi tới <strong>{{ $supplier->name }}</strong> ({{ $supplier->code }}). Các bản nháp nội bộ của Book_Store không hiển thị tại đây.
            </p>
        </div>
    </section>

    {{-- Bộ lọc tìm kiếm, trạng thái và khoảng ngày --}}
    <section class="bs-sp-card">
        <form method="GET" action="{{ route('supplier.portal.purchase-orders') }}" class="bs-sp-filter-grid">
            <div class="bs-sp-field">
                <label for="po-filter-search" class="bs-sp-label">Tìm theo mã đơn đặt mua</label>
                <input
                    id="po-filter-search"
                    type="search"
                    name="search"
                    value="{{ $filters['search'] }}"
                    placeholder="Ví dụ: PO-2026..."
                    class="bs-sp-input"
                >
            </div>

            <div class="bs-sp-field">
                <label for="po-filter-status" class="bs-sp-label">Trạng thái đơn</label>
                <select id="po-filter-status" name="status" class="bs-sp-input">
                    <option value="">Tất cả trạng thái</option>
                    @foreach ($statusOptions as $statusCase)
                        <option value="{{ $statusCase->value }}" @selected($filters['status'] === $statusCase->value)>
                            {{ $statusCase->label() }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="bs-sp-field">
                <label for="po-filter-date-from" class="bs-sp-label">Từ ngày lập đơn</label>
                <input
                    id="po-filter-date-from"
                    type="date"
                    name="date_from"
                    value="{{ old('date_from', $filters['date_from']) }}"
                    class="bs-sp-input"
                >
                @error('date_from')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>

            <div class="bs-sp-field">
                <label for="po-filter-date-to" class="bs-sp-label">Đến ngày lập đơn</label>
                <input
                    id="po-filter-date-to"
                    type="date"
                    name="date_to"
                    value="{{ old('date_to', $filters['date_to']) }}"
                    class="bs-sp-input"
                >
                @error('date_to')
                    <p class="bs-sp-error-text">{{ $message }}</p>
                @enderror
            </div>

            <div class="bs-sp-filter-actions">
                <x-admin.button type="submit" variant="primary">Lọc đơn đặt mua</x-admin.button>
                @if ($filters['search'] !== '' || $filters['status'] !== '' || $filters['date_from'] !== '' || $filters['date_to'] !== '')
                    <x-admin.button :href="route('supplier.portal.purchase-orders')" variant="secondary">Xóa bộ lọc</x-admin.button>
                @endif
            </div>
        </form>
    </section>

    {{-- Bảng danh sách đơn đặt mua --}}
    <section class="bs-sp-card">
        @if ($purchaseOrders->isEmpty())
            <div class="bs-sp-empty">
                <p class="bs-sp-empty-title">Không tìm thấy đơn đặt mua phù hợp</p>
                <p class="bs-sp-empty-desc">
                    Thử điều chỉnh từ khóa, trạng thái hoặc khoảng thời gian lọc.
                </p>
            </div>
        @else
            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Mã PO &amp; Ngày lập</th>
                            <th>Kho nhận</th>
                            <th>Dự kiến giao</th>
                            <th>Trạng thái</th>
                            <th class="text-right">SL đặt</th>
                            <th class="text-right">SL đã nhận</th>
                            <th class="text-right">SL còn lại</th>
                            <th class="text-right">Giá trị PO</th>
                            <th class="text-right">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($purchaseOrders as $po)
                            @php
                                $orderedQty = (int) $po->items->sum('ordered_quantity');
                                $receivedQty = (int) $po->items->sum('received_quantity');
                                $outstandingQty = max(0, $orderedQty - $receivedQty);
                            @endphp
                            <tr>
                                <td>
                                    <a href="{{ route('supplier.portal.purchase-orders.show', $po) }}" class="bs-sp-code-link">
                                        {{ $po->po_code }}
                                    </a>
                                    <div class="bs-sp-cell-sub">
                                        {{ $po->created_at?->format('d/m/Y H:i') ?? '—' }}
                                        · {{ $po->items_count }} dòng sách
                                    </div>
                                </td>
                                <td>
                                    <div class="font-medium text-[#1D1D1F]">{{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}</div>
                                    @if ($po->warehouseBranch?->code)
                                        <div class="bs-sp-cell-sub">{{ $po->warehouseBranch->code }}</div>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap">
                                    {{ $po->expected_delivery_date?->format('d/m/Y') ?? 'Chưa ấn định' }}
                                </td>
                                <td>
                                    <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                        {{ $po->status->label() }}
                                    </x-admin.status-badge>
                                </td>
                                <td class="text-right whitespace-nowrap">{{ number_format($orderedQty, 0, ',', '.') }}</td>
                                <td class="text-right whitespace-nowrap text-[#157F3B] font-medium">{{ number_format($receivedQty, 0, ',', '.') }}</td>
                                <td class="text-right whitespace-nowrap {{ $outstandingQty > 0 ? 'font-semibold text-[#B54708]' : 'text-[#6E6E73]' }}">
                                    {{ number_format($outstandingQty, 0, ',', '.') }}
                                </td>
                                <td class="text-right whitespace-nowrap font-semibold">{{ $po->formattedTotal() }}</td>
                                <td class="text-right">
                                    <div class="bs-sp-row-actions">
                                        <x-admin.button :href="route('supplier.portal.purchase-orders.show', $po)" variant="secondary" size="sm">
                                            Chi tiết
                                        </x-admin.button>

                                        @if ($po->status === \App\Enums\PurchaseOrderStatus::Submitted)
                                            <form
                                                method="POST"
                                                action="{{ route('supplier.portal.purchase-orders.confirm', $po) }}"
                                                data-confirm-state
                                                data-confirm-title="Xác nhận đơn đặt mua {{ $po->po_code }}"
                                                data-confirm-message="Bạn xác nhận tiếp nhận đơn đặt mua {{ $po->po_code }} với tổng giá trị {{ $po->formattedTotal() }}? Việc xác nhận này KHÔNG làm tăng tồn kho Book_Store cho đến khi Kho trung tâm nghiệm thu và lập phiếu nhập kho."
                                                data-confirm-action="Xác nhận đơn đặt mua"
                                                data-confirm-variant="primary"
                                            >
                                                @csrf
                                                <input type="hidden" name="redirect_to" value="purchase-orders">
                                                <x-admin.button type="submit" variant="primary" size="sm">
                                                    Xác nhận
                                                </x-admin.button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$purchaseOrders" />
        @endif
    </section>
</div>
@endsection
