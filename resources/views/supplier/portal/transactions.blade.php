{{--
    Cổng Nhà cung cấp — Lịch sử giao dịch (`supplier.portal.transactions`)
    Entry point: GET /nha-cung-cap/lich-su-giao-dich -> SupplierPortalController::transactions
    Chỉ hiển thị các phiếu nhập kho (Goods Receipts) và tổng hợp đơn hoàn tất thuộc duy nhất nhà cung cấp đang chọn.
    Tuyệt đối không hiển thị biên lợi nhuận bán lẻ hoặc dữ liệu của nhà cung cấp khác.
--}}
@extends('layouts.supplier')

@section('title', 'Lịch sử giao dịch — '.$supplier->name.' — Cổng Nhà cung cấp')

@section('content')
<div class="bs-sp-stack">
    <section class="bs-sp-page-head">
        <div class="min-w-0">
            <h1 class="bs-sp-page-title">Lịch sử giao dịch &amp; Phiếu nhập kho</h1>
            <p class="bs-sp-page-subtitle">
                Đối chiếu các phiếu nhập kho đã được Kho trung tâm Book_Store nghiệm thu thực tế cho <strong>{{ $supplier->name }}</strong>.
            </p>
        </div>
    </section>

    {{-- Thẻ tóm tắt giao dịch thực nhập --}}
    <section class="bs-sp-summary-grid">
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Tổng số phiếu nhập kho</span>
            <strong class="bs-sp-summary-value">{{ number_format($summary['total_receipts_count'], 0, ',', '.') }}</strong>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Đơn đặt mua đã hoàn tất</span>
            <strong class="bs-sp-summary-value">{{ number_format($summary['completed_orders_count'], 0, ',', '.') }}</strong>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Tổng số lượng thực nhập</span>
            <strong class="bs-sp-summary-value">{{ number_format($summary['total_received_qty'], 0, ',', '.') }} cuốn</strong>
        </div>
        <div class="bs-sp-summary-box">
            <span class="bs-sp-summary-label">Tổng giá trị hàng đã nhập kho</span>
            <strong class="bs-sp-summary-value text-[#1E4D3B]">{{ \App\Support\Formatters::formatVnd($summary['total_received_value_vnd']) }}</strong>
        </div>
    </section>

    {{-- Bộ lọc tìm kiếm & khoảng ngày nhập kho --}}
    <section class="bs-sp-card">
        <form method="GET" action="{{ route('supplier.portal.transactions') }}" class="bs-sp-filter-grid">
            <div class="bs-sp-field">
                <label for="tx-filter-search" class="bs-sp-label">Tìm theo mã phiếu nhập hoặc mã PO</label>
                <input
                    id="tx-filter-search"
                    type="search"
                    name="search"
                    value="{{ $filters['search'] }}"
                    placeholder="Ví dụ: GR-2026 hoặc PO-2026..."
                    class="bs-sp-input"
                >
            </div>

            <div class="bs-sp-field">
                <label for="tx-filter-date-from" class="bs-sp-label">Từ ngày nhập kho</label>
                <input
                    id="tx-filter-date-from"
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
                <label for="tx-filter-date-to" class="bs-sp-label">Đến ngày nhập kho</label>
                <input
                    id="tx-filter-date-to"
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
                <x-admin.button type="submit" variant="primary">Lọc giao dịch</x-admin.button>
                @if ($filters['search'] !== '' || $filters['date_from'] !== '' || $filters['date_to'] !== '')
                    <x-admin.button :href="route('supplier.portal.transactions')" variant="secondary">Xóa bộ lọc</x-admin.button>
                @endif
            </div>
        </form>
    </section>

    {{-- Bảng lịch sử phiếu nhập kho --}}
    <section class="bs-sp-card">
        @if ($receipts->isEmpty())
            <div class="bs-sp-empty">
                <p class="bs-sp-empty-title">Chưa có phiếu nhập kho nào trong khoảng lọc</p>
                <p class="bs-sp-empty-desc">
                    Khi Kho trung tâm Book_Store tiếp nhận hàng từ các đơn đặt mua đã xác nhận, phiếu nhập kho sẽ xuất hiện tại đây.
                </p>
            </div>
        @else
            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Mã phiếu nhập</th>
                            <th>Đơn đặt mua (PO)</th>
                            <th>Ngày nhập kho</th>
                            <th>Kho tiếp nhận</th>
                            <th class="text-right">SL thực nhập</th>
                            <th class="text-right">Đơn giá nhập thỏa thuận</th>
                            <th class="text-right">Giá trị hàng nhập kho</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($receipts as $receipt)
                            @php
                                $distinctUnitCosts = $receipt->inventoryLots
                                    ->pluck('unit_cost_vnd')
                                    ->filter(static fn (mixed $cost): bool => $cost !== null)
                                    ->unique()
                                    ->values();
                                $avgUnitCost = $receipt->total_quantity_received > 0
                                    ? (int) round($receipt->total_cost_vnd / $receipt->total_quantity_received)
                                    : 0;
                            @endphp
                            <tr>
                                <td class="font-mono font-semibold text-[#1D1D1F]">
                                    {{ $receipt->receipt_code }}
                                </td>
                                <td>
                                    @if ($receipt->purchaseOrder)
                                        <a href="{{ route('supplier.portal.purchase-orders.show', $receipt->purchaseOrder) }}" class="bs-sp-code-link">
                                            {{ $receipt->purchaseOrder->po_code }}
                                        </a>
                                        <div class="bs-sp-cell-sub">{{ $receipt->purchaseOrder->status->label() }}</div>
                                    @else
                                        <span class="bs-sp-cell-sub">—</span>
                                    @endif
                                </td>
                                <td class="whitespace-nowrap">
                                    {{ $receipt->received_at?->format('d/m/Y H:i') ?? '—' }}
                                </td>
                                <td>{{ $receipt->warehouseBranch?->name ?? 'Kho trung tâm' }}</td>
                                <td class="text-right whitespace-nowrap font-medium">
                                    {{ number_format($receipt->total_quantity_received, 0, ',', '.') }}
                                </td>
                                <td class="text-right whitespace-nowrap">
                                    @if ($distinctUnitCosts->count() === 1)
                                        {{ \App\Support\Formatters::formatVnd((int) $distinctUnitCosts->first()) }}
                                    @elseif ($distinctUnitCosts->count() > 1)
                                        <span>{{ \App\Support\Formatters::formatVnd($avgUnitCost) }}</span>
                                        <div class="bs-sp-cell-sub">Bình quân {{ $distinctUnitCosts->count() }} mức giá</div>
                                    @else
                                        {{ \App\Support\Formatters::formatVnd($avgUnitCost) }}
                                    @endif
                                </td>
                                <td class="text-right whitespace-nowrap font-semibold text-[#1E4D3B]">
                                    {{ $receipt->formattedTotalCost() }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-admin.pagination :paginator="$receipts" />
        @endif
    </section>
</div>
@endsection
