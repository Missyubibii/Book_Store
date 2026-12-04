{{--
    Cổng Nhà cung cấp — Trang Tổng quan (`supplier.portal.index`)
    Entry point: GET /nha-cung-cap -> SupplierPortalController::index
    Hiển thị KPI vận hành thực tế của nhà cung cấp đang chọn, danh sách đơn cần xác nhận,
    lịch giao dự kiến, báo giá mới cập nhật và tổng hợp giá trị PO so với giá trị hàng đã nhập kho.
--}}
@extends('layouts.supplier')

@section('title', 'Tổng quan — '.$supplier->name.' — Cổng Nhà cung cấp')

@section('content')
<div class="bs-sp-stack">
    {{-- Đầu trang Nhà cung cấp --}}
    <section class="bs-sp-hero-card">
        <div class="bs-sp-hero-main">
            <div class="bs-sp-hero-badges">
                <x-admin.status-badge :variant="$supplier->status->badgeVariant()" :dot="true">
                    {{ $supplier->status->label() }}
                </x-admin.status-badge>
                <span class="bs-sp-code-pill">Mã đối tác: {{ $supplier->code }}</span>
                @if ($activeSuppliers->count() >= 2)
                    <span class="bs-sp-context-pill">Đang xem ngữ cảnh 1/{{ $activeSuppliers->count() }} nhà cung cấp</span>
                @endif
            </div>
            <h1 class="bs-sp-page-title">{{ $supplier->name }}</h1>
            <p class="bs-sp-page-subtitle">
                Theo dõi đơn đặt mua từ Book_Store, quản lý báo giá nhập hàng và đối chiếu lịch sử phiếu nhập kho thực tế.
            </p>
        </div>

        <div class="bs-sp-hero-actions">
            <x-admin.button :href="route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::Submitted->value])" variant="primary">
                Đơn chờ xác nhận ({{ $kpis['submitted_po_count'] }})
            </x-admin.button>
            <x-admin.button :href="route('supplier.portal.offers')" variant="secondary">
                Quản lý báo giá
            </x-admin.button>
        </div>
    </section>

    {{-- Lưới chỉ số KPI thực tế (mỗi thẻ dẫn thẳng tới danh sách đã lọc) --}}
    <section aria-label="Chỉ số vận hành nhà cung cấp" class="bs-sp-kpi-grid">
        <a href="{{ route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::Submitted->value]) }}" class="bs-sp-kpi-card is-warning">
            <span class="bs-sp-kpi-label">PO chờ xác nhận</span>
            <strong class="bs-sp-kpi-value">{{ number_format($kpis['submitted_po_count'], 0, ',', '.') }}</strong>
            <span class="bs-sp-kpi-note">Cần phản hồi để Kho trung tâm lên lịch nhập</span>
        </a>

        <a href="{{ route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::SupplierConfirmed->value]) }}" class="bs-sp-kpi-card">
            <span class="bs-sp-kpi-label">PO đã xác nhận chờ giao/nhận</span>
            <strong class="bs-sp-kpi-value">{{ number_format($kpis['confirmed_po_count'], 0, ',', '.') }}</strong>
            <span class="bs-sp-kpi-note">Đã xác nhận, đang chờ bàn giao về kho</span>
        </a>

        <a href="{{ route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::PartiallyReceived->value]) }}" class="bs-sp-kpi-card">
            <span class="bs-sp-kpi-label">PO nhận một phần</span>
            <strong class="bs-sp-kpi-value">{{ number_format($kpis['partially_received_po_count'], 0, ',', '.') }}</strong>
            <span class="bs-sp-kpi-note">Đã nhập một phần, còn số lượng cần giao tiếp</span>
        </a>

        <a href="{{ route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::Received->value]) }}" class="bs-sp-kpi-card">
            <span class="bs-sp-kpi-label">PO hoàn tất</span>
            <strong class="bs-sp-kpi-value">{{ number_format($kpis['received_po_count'], 0, ',', '.') }}</strong>
            <span class="bs-sp-kpi-note">Đã hoàn tất nhập kho toàn bộ số lượng</span>
        </a>

        <a href="{{ route('supplier.portal.offers', ['status' => 'active']) }}" class="bs-sp-kpi-card">
            <span class="bs-sp-kpi-label">Báo giá đang hoạt động</span>
            <strong class="bs-sp-kpi-value">{{ number_format($kpis['active_offers_count'], 0, ',', '.') }}</strong>
            <span class="bs-sp-kpi-note">Trên tổng {{ number_format($kpis['total_offers_count'], 0, ',', '.') }} báo giá đã khai báo</span>
        </a>

        <a href="{{ route('supplier.portal.transactions') }}" class="bs-sp-kpi-card is-accent">
            <span class="bs-sp-kpi-label">Tổng giá trị PO trong kỳ</span>
            <strong class="bs-sp-kpi-value bs-sp-kpi-money">{{ \App\Support\Formatters::formatVnd($kpis['total_po_value_vnd']) }}</strong>
            <span class="bs-sp-kpi-note">
                Giá trị hàng đã nhập kho thực tế:
                <strong>{{ \App\Support\Formatters::formatVnd($kpis['total_received_value_vnd']) }}</strong>
                ({{ number_format($kpis['total_receipts_count'], 0, ',', '.') }} phiếu nhập)
            </span>
        </a>
    </section>

    {{-- Khu vực việc cần xử lý ngay (Đơn đặt mua chờ xác nhận) --}}
    <section class="bs-sp-card">
        <div class="bs-sp-card-header">
            <div class="min-w-0">
                <h2 class="bs-sp-card-title">Đơn đặt mua cần xác nhận</h2>
                <p class="bs-sp-card-desc">
                    Xác nhận đơn giúp Kho trung tâm Book_Store chuẩn bị lịch tiếp nhận; tồn kho chỉ tăng khi Kho lập phiếu nhập kho thực tế.
                </p>
            </div>
            <x-admin.button :href="route('supplier.portal.purchase-orders', ['status' => \App\Enums\PurchaseOrderStatus::Submitted->value])" variant="secondary" size="sm">
                Xem tất cả
            </x-admin.button>
        </div>

        @if ($pendingActionPos->isEmpty())
            <div class="bs-sp-empty">
                <p class="bs-sp-empty-title">Không có đơn đặt mua nào đang chờ xác nhận</p>
                <p class="bs-sp-empty-desc">Khi Book_Store gửi đơn đặt mua mới cho {{ $supplier->name }}, đơn sẽ xuất hiện tại đây.</p>
            </div>
        @else
            <div class="bs-sp-action-list">
                @foreach ($pendingActionPos as $po)
                    @php
                        $orderedQty = (int) $po->items->sum('ordered_quantity');
                    @endphp
                    <article class="bs-sp-action-row">
                        <div class="bs-sp-action-info">
                            <div class="bs-sp-action-head">
                                <a href="{{ route('supplier.portal.purchase-orders.show', $po) }}" class="bs-sp-code-link">
                                    {{ $po->po_code }}
                                </a>
                                <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                    {{ $po->status->label() }}
                                </x-admin.status-badge>
                            </div>
                            <p class="bs-sp-action-meta">
                                Kho nhận: <strong>{{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}</strong>
                                · {{ number_format($orderedQty, 0, ',', '.') }} cuốn
                                · Giá trị PO: <strong>{{ $po->formattedTotal() }}</strong>
                                @if ($po->expected_delivery_date)
                                    · Dự kiến giao: <strong>{{ $po->expected_delivery_date->format('d/m/Y') }}</strong>
                                @endif
                            </p>
                        </div>

                        <div class="bs-sp-action-controls">
                            <x-admin.button :href="route('supplier.portal.purchase-orders.show', $po)" variant="secondary" size="sm">
                                Xem chi tiết
                            </x-admin.button>

                            <form
                                method="POST"
                                action="{{ route('supplier.portal.purchase-orders.confirm', $po) }}"
                                data-confirm-state
                                data-confirm-title="Xác nhận đơn đặt mua {{ $po->po_code }}"
                                data-confirm-message="Bạn xác nhận tiếp nhận đơn đặt mua {{ $po->po_code }} ({{ number_format($orderedQty, 0, ',', '.') }} cuốn, giá trị {{ $po->formattedTotal() }})? Thao tác này chỉ xác nhận cam kết giao hàng và KHÔNG làm tăng tồn kho Book_Store cho đến khi Kho trung tâm lập phiếu nhập kho."
                                data-confirm-action="Xác nhận đơn đặt mua"
                                data-confirm-variant="primary"
                            >
                                @csrf
                                <x-admin.button type="submit" variant="primary" size="sm">
                                    Xác nhận đơn
                                </x-admin.button>
                            </form>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    {{-- Lưới 2 cột: Đơn đặt mua gần đây + Lịch giao hàng dự kiến & Báo giá gần đây --}}
    <div class="bs-sp-two-col">
        <section class="bs-sp-card">
            <div class="bs-sp-card-header">
                <div class="min-w-0">
                    <h2 class="bs-sp-card-title">Đơn đặt mua gần đây</h2>
                    <p class="bs-sp-card-desc">5 đơn đặt mua mới nhất đã được gửi tới {{ $supplier->name }}.</p>
                </div>
                <x-admin.button :href="route('supplier.portal.purchase-orders')" variant="ghost" size="sm">
                    Xem danh sách
                </x-admin.button>
            </div>

            @if ($recentPos->isEmpty())
                <div class="bs-sp-empty">
                    <p class="bs-sp-empty-title">Chưa có đơn đặt mua nào</p>
                    <p class="bs-sp-empty-desc">Các đơn đặt mua chính thức từ Book_Store sẽ được tổng hợp tại đây.</p>
                </div>
            @else
                <div class="bs-sp-table-wrap">
                    <table class="bs-sp-table">
                        <thead>
                            <tr>
                                <th>Mã PO</th>
                                <th>Trạng thái</th>
                                <th class="text-right">SL đặt / đã nhận</th>
                                <th class="text-right">Giá trị PO</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($recentPos as $po)
                                @php
                                    $ordered = (int) $po->items->sum('ordered_quantity');
                                    $received = (int) $po->items->sum('received_quantity');
                                @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('supplier.portal.purchase-orders.show', $po) }}" class="bs-sp-code-link">
                                            {{ $po->po_code }}
                                        </a>
                                        <div class="bs-sp-cell-sub">{{ $po->created_at?->format('d/m/Y') ?? '—' }}</div>
                                    </td>
                                    <td>
                                        <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                            {{ $po->status->label() }}
                                        </x-admin.status-badge>
                                    </td>
                                    <td class="text-right whitespace-nowrap">
                                        <strong>{{ number_format($received, 0, ',', '.') }}</strong> / {{ number_format($ordered, 0, ',', '.') }}
                                    </td>
                                    <td class="text-right whitespace-nowrap font-semibold">
                                        {{ $po->formattedTotal() }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="bs-sp-stack-sm">
            {{-- Lịch giao hàng dự kiến sắp tới --}}
            <section class="bs-sp-card">
                <div class="bs-sp-card-header">
                    <div class="min-w-0">
                        <h2 class="bs-sp-card-title">Lịch giao hàng dự kiến</h2>
                        <p class="bs-sp-card-desc">Các đơn đang triển khai có ngày giao dự kiến.</p>
                    </div>
                </div>

                @if ($upcomingDeliveries->isEmpty())
                    <div class="bs-sp-empty bs-sp-empty-compact">
                        <p class="bs-sp-empty-desc">Hiện chưa có đơn đặt mua nào có lịch giao dự kiến sắp tới.</p>
                    </div>
                @else
                    <ul class="bs-sp-simple-list">
                        @foreach ($upcomingDeliveries as $po)
                            <li class="bs-sp-simple-item">
                                <div class="min-w-0">
                                    <a href="{{ route('supplier.portal.purchase-orders.show', $po) }}" class="bs-sp-code-link">
                                        {{ $po->po_code }}
                                    </a>
                                    <p class="bs-sp-cell-sub">{{ $po->warehouseBranch?->name ?? 'Kho trung tâm' }}</p>
                                </div>
                                <div class="text-right">
                                    <span class="bs-sp-date-pill">{{ $po->expected_delivery_date?->format('d/m/Y') }}</span>
                                    <div class="bs-sp-cell-sub mt-1">{{ $po->status->label() }}</div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>

            {{-- Báo giá cập nhật gần đây --}}
            <section class="bs-sp-card">
                <div class="bs-sp-card-header">
                    <div class="min-w-0">
                        <h2 class="bs-sp-card-title">Báo giá cập nhật gần đây</h2>
                        <p class="bs-sp-card-desc">Giá nhập khai báo và số lượng sẵn có tại nhà cung cấp.</p>
                    </div>
                    <x-admin.button :href="route('supplier.portal.offers')" variant="ghost" size="sm">
                        Quản lý
                    </x-admin.button>
                </div>

                @if ($recentOffers->isEmpty())
                    <div class="bs-sp-empty bs-sp-empty-compact">
                        <p class="bs-sp-empty-desc">Bạn chưa khai báo báo giá nào. Mở mục Báo giá để thêm báo giá đầu tiên.</p>
                    </div>
                @else
                    <ul class="bs-sp-simple-list">
                        @foreach ($recentOffers as $offer)
                            <li class="bs-sp-simple-item">
                                <div class="min-w-0">
                                    <p class="bs-sp-item-title">{{ $offer->bookEdition?->book?->title ?? 'Tác phẩm' }}</p>
                                    <p class="bs-sp-cell-sub">
                                        {{ $offer->bookEdition?->edition_label ?? '—' }}
                                        · SL khai báo: {{ number_format($offer->declared_available_qty, 0, ',', '.') }}
                                    </p>
                                </div>
                                <div class="text-right whitespace-nowrap">
                                    <strong class="text-sm text-[#1D1D1F]">{{ $offer->formattedQuotedCost() }}</strong>
                                    <div class="bs-sp-cell-sub">
                                        {{ $offer->lead_time_days !== null ? $offer->lead_time_days.' ngày' : 'Chưa đặt ngày chuẩn bị' }}
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>

    {{-- Tổng hợp giá trị PO và giá trị hàng đã nhập kho theo tháng (khi có dữ liệu) --}}
    @if ($monthlySummary !== [])
        <section class="bs-sp-card">
            <div class="bs-sp-card-header">
                <div class="min-w-0">
                    <h2 class="bs-sp-card-title">Tổng hợp giá trị đơn đặt mua &amp; hàng đã nhập kho (6 tháng gần nhất)</h2>
                    <p class="bs-sp-card-desc">
                        Giá trị đơn đặt mua phản ánh tổng cam kết đặt hàng; giá trị đã nhập kho phản ánh lượng hàng thực tế đã được Kho trung tâm nghiệm thu.
                    </p>
                </div>
            </div>

            <div class="bs-sp-table-wrap">
                <table class="bs-sp-table">
                    <thead>
                        <tr>
                            <th>Kỳ tháng</th>
                            <th class="text-right">Số đơn đặt mua</th>
                            <th class="text-right">Giá trị đơn đặt mua (PO)</th>
                            <th class="text-right">SL thực nhập kho</th>
                            <th class="text-right">Giá trị hàng đã nhập kho</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($monthlySummary as $row)
                            <tr>
                                <td class="font-medium">{{ $row['label'] }}</td>
                                <td class="text-right">{{ number_format($row['po_count'], 0, ',', '.') }}</td>
                                <td class="text-right whitespace-nowrap">{{ \App\Support\Formatters::formatVnd($row['po_value_vnd']) }}</td>
                                <td class="text-right">{{ number_format($row['received_quantity'], 0, ',', '.') }}</td>
                                <td class="text-right whitespace-nowrap font-semibold text-[#1E4D3B]">
                                    {{ \App\Support\Formatters::formatVnd($row['received_value_vnd']) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
@endsection
