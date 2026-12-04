{{--
    Bảng điều khiển vận hành Kho Trung tâm Book_Store (`CENTRAL_WH`)
    - Entry point: GET /quan-tri/kho-trung-tam (`admin.central-warehouse.show`)
    - Chế độ hồ sơ kho chỉ đọc tuyệt đối: không có biểu mẫu sửa đổi, chuyển đổi loại, ngừng hoạt động hoặc xóa kho.
    - CSS riêng: `resources/css/central-warehouse.css`
    - Tương tác Vanilla JS (tab, biểu đồ 7/30 ngày, phân trang AJAX từng bảng): `resources/js/central-warehouse.js`
--}}
@extends('layouts.admin')

@section('title', 'Kho Trung tâm Book_Store — Vận hành & Tồn kho — Book_Store')
@section('header_title', 'Kho trung tâm')

@section('content')
@php
    use App\Enums\PurchaseOrderStatus;
    use App\Enums\StockTransferStatus;
    use App\Support\Formatters;

    $lowStockThreshold = (int) ($kpis['low_stock_threshold'] ?? 5);
    $inTransitTotal = (int) ($kpis['in_transit_outbound_units'] ?? 0) + (int) ($kpis['in_transit_inbound_units'] ?? 0);
    $urgentTaskCount = count(array_filter($taskQueue, static fn (array $item): bool => ($item['priority'] ?? '') === 'urgent'));
    $actionableTaskCount = count(array_filter($taskQueue, static fn (array $item): bool => (int) ($item['count'] ?? 0) > 0));

    $preserveParams = static function (array $excludeKeys = [], array $overrides = []): array {
        $current = request()->query();
        foreach ($excludeKeys as $key) {
            unset($current[$key]);
        }
        foreach ($overrides as $key => $val) {
            if ($val === null || $val === '') {
                unset($current[$key]);
            } else {
                $current[$key] = $val;
            }
        }
        return $current;
    };

    $renderMovementSvg = static function (array $analytics): array {
        $series = $analytics['series'] ?? [];
        $count = count($series);
        $maxVal = max(1, (int) ($analytics['max_daily_value'] ?? 0));
        $chartHeight = 148;
        $topPad = 14;
        $bottomLabelHeight = 26;
        $svgHeight = $topPad + $chartHeight + $bottomLabelHeight;
        $slotWidth = $count <= 7 ? 74 : 24;
        $svgWidth = max(320, $count * $slotWidth + 24);
        $barWidth = $count <= 7 ? 18 : 7;
        $barGap = $count <= 7 ? 5 : 2;
        $labelStep = $count <= 7 ? 1 : 5;

        return [
            'series' => $series,
            'count' => $count,
            'maxVal' => $maxVal,
            'chartHeight' => $chartHeight,
            'topPad' => $topPad,
            'svgHeight' => $svgHeight,
            'slotWidth' => $slotWidth,
            'svgWidth' => $svgWidth,
            'barWidth' => $barWidth,
            'barGap' => $barGap,
            'labelStep' => $labelStep,
        ];
    };

    $chart7 = $renderMovementSvg($movement7d);
    $chart30 = $renderMovementSvg($movement30d);

    $stockStatusOptions = [
        'all' => 'Tất cả trạng thái',
        'in_stock' => 'Còn nhiều hàng (> '.$lowStockThreshold.')',
        'low_stock' => 'Sắp hết hàng (1–'.$lowStockThreshold.')',
        'out_of_stock' => 'Hết hàng tại kho (0)',
    ];

    $inboundStatusOptions = [
        'all' => 'Tất cả đơn đang mở',
        PurchaseOrderStatus::Submitted->value => PurchaseOrderStatus::Submitted->label(),
        PurchaseOrderStatus::SupplierConfirmed->value => PurchaseOrderStatus::SupplierConfirmed->label(),
        PurchaseOrderStatus::PartiallyReceived->value => PurchaseOrderStatus::PartiallyReceived->label(),
    ];

    $lotStatusOptions = [
        'active' => 'Còn tồn trong kho',
        'available' => 'Còn khả dụng',
        'reserved' => 'Đang có giữ chỗ',
        'depleted' => 'Đã xuất hết',
        'all' => 'Tất cả lô FIFO',
    ];
@endphp

<div class="bs-cw-canvas" data-central-warehouse-page>
    {{-- ==================== ĐƯỜNG DẪN ĐIỀU HƯỚNG ==================== --}}
    <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
        @if ($canViewGlobalAuditLogs)
            <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
            <span aria-hidden="true">/</span>
        @endif
        @if ($isGlobalBranchViewer)
            <a href="{{ route('admin.branches.index') }}">Chi nhánh bán lẻ</a>
            <span aria-hidden="true">/</span>
        @endif
        <span aria-current="page">Kho trung tâm</span>
    </nav>

    {{-- ==================== PHẦN A. HEADER GỌN & THAO TÁC NHANH ==================== --}}
    <header class="bs-cw-header-card">
        <div class="bs-cw-header-top">
            <div class="bs-cw-header-identity">
                <div class="bs-cw-title-row">
                    <h1 class="bs-cw-title">{{ $centralWarehouse?->name ?? $canonicalName }}</h1>
                    <span class="bs-cw-code-pill">{{ $centralWarehouse?->code ?? $canonicalCode }}</span>
                    @if ($centralWarehouse !== null)
                        <x-admin.status-badge variant="success" :dot="true">
                            {{ $centralWarehouse->status->label() }}
                        </x-admin.status-badge>
                    @endif
                </div>

                <div class="bs-cw-meta-strip">
                    <span class="bs-cw-meta-item">
                        Đầu mối trung tâm nhập hàng NCC &amp; điều phối toàn mạng lưới
                    </span>
                    <span aria-hidden="true">&bull;</span>
                    <span class="bs-cw-meta-item">
                        Chi nhánh kết nối:
                        <strong>{{ $retailSummary['active'] }} hoạt động / {{ $retailSummary['total'] }} tổng số</strong>
                    </span>
                    <span aria-hidden="true">&bull;</span>
                    <span class="bs-cw-meta-item">
                        Hồ sơ hạ tầng: <strong>Bất biến (Chỉ đọc)</strong>
                    </span>
                </div>
            </div>

            @if ($centralWarehouse !== null)
                <div class="bs-cw-quick-actions" role="navigation" aria-label="Thao tác nhanh Kho trung tâm">
                    @if ($canViewInventory && \Illuminate\Support\Facades\Route::has('admin.inventory.index'))
                        <x-admin.button
                            variant="primary"
                            size="sm"
                            :href="route('admin.inventory.index', ['branch_id' => $centralWarehouse->id])"
                        >
                            Quản lý tồn kho
                        </x-admin.button>
                    @endif

                    @if ($canViewProcurement && \Illuminate\Support\Facades\Route::has('admin.procurement.index'))
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="route('admin.procurement.index')"
                        >
                            Nhập hàng
                        </x-admin.button>
                    @endif

                    @if ($canViewTransfers && \Illuminate\Support\Facades\Route::has('admin.transfers.create'))
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="route('admin.transfers.create')"
                        >
                            Tạo phiếu điều chuyển
                        </x-admin.button>
                    @endif

                    @if ($canViewInventory && \Illuminate\Support\Facades\Route::has('admin.inventory.movements'))
                        <x-admin.button
                            variant="secondary"
                            size="sm"
                            :href="route('admin.inventory.movements')"
                        >
                            Lịch sử biến động kho
                        </x-admin.button>
                    @endif

                    @if ($isGlobalBranchViewer && \Illuminate\Support\Facades\Route::has('admin.branches.index'))
                        <x-admin.button
                            variant="ghost"
                            size="sm"
                            :href="route('admin.branches.index')"
                        >
                            Xem danh sách chi nhánh bán lẻ ({{ $retailSummary['total'] }})
                        </x-admin.button>
                    @endif
                </div>
            @endif
        </div>
    </header>

    @if ($centralWarehouse === null)
        <x-admin.content-card title="Chưa tìm thấy bản ghi Kho trung tâm" heading-id="cw-missing-heading">
            <div class="bs-ad-card-body">
                <p class="bs-ad-panel-subtitle">
                    Hệ thống chưa phát hiện bản ghi Kho trung tâm trong cơ sở dữ liệu hiện tại. Khi khởi tạo chuẩn hóa qua seeder, bảng điều khiển vận hành Kho trung tâm sẽ tự động hoạt động tại đây.
                </p>
            </div>
        </x-admin.content-card>
    @else
        {{-- ==================== PHẦN B. KPI TỒN KHO CENTRAL_WH (TỪ inventory_lots) ==================== --}}
        <section aria-label="Chỉ số tồn kho chuẩn xác tại Kho trung tâm">
            <div class="bs-cw-kpi-primary">
                <x-admin.kpi-card
                    label="Tồn vật lý tại kho"
                    :value="number_format($kpis['on_hand_units'], 0, ',', '.').' cuốn'"
                    :subtext="'Khả dụng '.number_format($kpis['available_units'], 0, ',', '.').' · Giữ chỗ '.number_format($kpis['reserved_units'], 0, ',', '.')"
                    variant="green"
                >
                    <x-slot:icon>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/>
                            <polyline points="3.27 6.96 12 12.01 20.73 6.96"/>
                            <line x1="12" y1="22.08" x2="12" y2="12"/>
                        </svg>
                    </x-slot:icon>
                </x-admin.kpi-card>

                <x-admin.kpi-card
                    label="Khả dụng sẵn sàng xuất"
                    :value="number_format($kpis['available_units'], 0, ',', '.').' cuốn'"
                    :subtext="number_format($kpis['distinct_editions_in_stock'], 0, ',', '.').' / '.number_format($kpis['active_physical_editions_count'], 0, ',', '.').' phiên bản sách in có hàng'"
                    variant="blue"
                >
                    <x-slot:icon>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/>
                            <polyline points="22 4 12 14.01 9 11.01"/>
                        </svg>
                    </x-slot:icon>
                </x-admin.kpi-card>

                <x-admin.kpi-card
                    label="Giá trị tồn kho đã xác định"
                    :value="Formatters::formatVnd($kpis['known_inventory_value_vnd'])"
                    :subtext="$kpis['unknown_cost_units'] > 0
                        ? 'Còn '.number_format($kpis['unknown_cost_units'], 0, ',', '.').' cuốn chưa xác định giá vốn (không tính 0 đ)'
                        : '100% lô tồn kho tại CENTRAL_WH đã có giá vốn FIFO'"
                    variant="purple"
                >
                    <x-slot:icon>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="12" y1="1" x2="12" y2="23"/>
                            <path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>
                        </svg>
                    </x-slot:icon>
                </x-admin.kpi-card>

                <x-admin.kpi-card
                    label="Hàng chờ nhập từ NCC"
                    :value="number_format($kpis['expected_inbound_procurement_units'], 0, ',', '.').' cuốn'"
                    subtext="Đơn PO đã gửi / xác nhận / nhận dở (chưa tính tồn kho)"
                    variant="amber"
                >
                    <x-slot:icon>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M12 3v12"/>
                            <polyline points="7 10 12 15 17 10"/>
                            <path d="M20 21H4"/>
                        </svg>
                    </x-slot:icon>
                </x-admin.kpi-card>

                <x-admin.kpi-card
                    label="Hàng đang vận chuyển nội bộ"
                    :value="number_format($inTransitTotal, 0, ',', '.').' cuốn'"
                    :subtext="'Xuất đi '.number_format($kpis['in_transit_outbound_units'], 0, ',', '.').' · Đang về kho '.number_format($kpis['in_transit_inbound_units'], 0, ',', '.')"
                    variant="blue"
                >
                    <x-slot:icon>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="1" y="3" width="15" height="13"/>
                            <polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/>
                            <circle cx="5.5" cy="18.5" r="2.5"/>
                            <circle cx="18.5" cy="18.5" r="2.5"/>
                        </svg>
                    </x-slot:icon>
                </x-admin.kpi-card>
            </div>

            {{-- Dải chỉ số phụ gọn --}}
            <div class="bs-cw-secondary-strip mt-3" aria-label="Chỉ số bổ sung Kho trung tâm">
                <div class="bs-cw-mini-metric">
                    <span class="bs-cw-mini-label">Đang giữ chỗ (Reserved)</span>
                    <span class="bs-cw-mini-value">{{ number_format($kpis['reserved_units'], 0, ',', '.') }} cuốn</span>
                    <span class="bs-cw-mini-note">Khóa cho đơn gom hàng / xuất kho</span>
                </div>

                <div class="bs-cw-mini-metric">
                    <span class="bs-cw-mini-label">Chờ xuất điều chuyển</span>
                    <span class="bs-cw-mini-value is-brand">{{ number_format($kpis['pending_outbound_transfer_units'], 0, ',', '.') }} cuốn</span>
                    <span class="bs-cw-mini-note">Phiếu nháp &amp; đã duyệt từ CENTRAL_WH</span>
                </div>

                <div class="bs-cw-mini-metric">
                    <span class="bs-cw-mini-label">Sắp hết hàng (1–{{ $lowStockThreshold }} cuốn)</span>
                    <span class="bs-cw-mini-value {{ $kpis['low_stock_editions_count'] > 0 ? 'is-warning' : '' }}">
                        {{ number_format($kpis['low_stock_editions_count'], 0, ',', '.') }} phiên bản
                    </span>
                    <span class="bs-cw-mini-note">Ngưỡng cảnh báo tại Kho trung tâm</span>
                </div>

                <div class="bs-cw-mini-metric">
                    <span class="bs-cw-mini-label">Hết hàng tại Kho (0 cuốn)</span>
                    <span class="bs-cw-mini-value {{ $kpis['out_of_stock_editions_count'] > 0 ? 'is-danger' : '' }}">
                        {{ number_format($kpis['out_of_stock_editions_count'], 0, ',', '.') }} phiên bản
                    </span>
                    <span class="bs-cw-mini-note">Phiên bản sách in đang mở bán</span>
                </div>

                <div class="bs-cw-mini-metric">
                    <span class="bs-cw-mini-label">Chưa xác định giá vốn</span>
                    <span class="bs-cw-mini-value {{ $kpis['unknown_cost_units'] > 0 ? 'is-warning' : '' }}">
                        {{ number_format($kpis['unknown_cost_units'], 0, ',', '.') }} cuốn
                    </span>
                    <span class="bs-cw-mini-note">Công bố riêng, không gán 0 đ</span>
                </div>
            </div>
        </section>

        {{-- ==================== PHẦN C. HÀNG ĐỢI CÔNG VIỆC CẦN XỬ LÝ ==================== --}}
        @if ($taskQueue !== [])
            <x-admin.content-card title="Công việc cần xử lý" heading-id="cw-task-queue-heading">
                <x-slot:headerActions>
                    <x-admin.status-badge :variant="$urgentTaskCount > 0 ? 'danger' : ($actionableTaskCount > 0 ? 'warning' : 'success')">
                        @if ($urgentTaskCount > 0)
                            {{ $urgentTaskCount }} hạng mục ưu tiên cao
                        @elseif ($actionableTaskCount > 0)
                            {{ $actionableTaskCount }} hạng mục đang có việc
                        @else
                            Không có tồn đọng khẩn cấp
                        @endif
                    </x-admin.status-badge>
                </x-slot:headerActions>

                <div class="bs-ad-card-body">
                    <div class="bs-cw-task-grid">
                        @foreach ($taskQueue as $task)
                            @php
                                $badgeVariant = match ($task['priority']) {
                                    'urgent' => 'danger',
                                    'normal' => 'warning',
                                    default => 'neutral',
                                };
                            @endphp
                            <a href="{{ $task['url'] }}" class="bs-cw-task-card is-{{ $task['priority'] }}">
                                <div class="bs-cw-task-top">
                                    <div>
                                        <span class="bs-cw-task-count">{{ number_format($task['count'], 0, ',', '.') }}</span>
                                        <span class="bs-cw-task-unit">{{ $task['unit_label'] }}</span>
                                    </div>
                                    <x-admin.status-badge :variant="$badgeVariant">
                                        {{ $task['priority_label'] }}
                                    </x-admin.status-badge>
                                </div>

                                <div>
                                    <h3 class="bs-cw-task-title">{{ $task['title'] }}</h3>
                                    <p class="bs-cw-task-desc">{{ $task['description'] }}</p>
                                </div>

                                <span class="bs-cw-task-cta">
                                    <span>{{ $task['action_label'] }}</span>
                                    <span aria-hidden="true">&rarr;</span>
                                </span>
                            </a>
                        @endforeach
                    </div>
                </div>
            </x-admin.content-card>
        @endif

        {{-- ==================== PHẦN D. PHÂN TÍCH NHẬP/XUẤT, MẠNG LƯỚI & TUỔI LÔ FIFO ==================== --}}
        <section class="bs-cw-analytics-grid" aria-label="Phân tích vận hành Kho trung tâm">
            {{-- Biểu đồ lưu lượng biến động kho (Native SVG — không dùng thư viện ngoài) --}}
            <x-admin.content-card title="Lưu lượng nhập và xuất Kho trung tâm" heading-id="cw-movement-chart-heading">
                <x-slot:headerActions>
                    <div class="bs-cw-range-toggle" data-cw-range-toggle role="group" aria-label="Chọn khung thời gian biểu đồ">
                        <a
                            href="{{ route('admin.central-warehouse.show', $preserveParams([], ['range' => 7])) }}"
                            class="bs-cw-range-btn {{ $movementRange === 7 ? 'is-active' : '' }}"
                            data-cw-range-btn="7"
                            aria-pressed="{{ $movementRange === 7 ? 'true' : 'false' }}"
                        >
                            7 ngày
                        </a>
                        <a
                            href="{{ route('admin.central-warehouse.show', $preserveParams([], ['range' => 30])) }}"
                            class="bs-cw-range-btn {{ $movementRange === 30 ? 'is-active' : '' }}"
                            data-cw-range-btn="30"
                            aria-pressed="{{ $movementRange === 30 ? 'true' : 'false' }}"
                        >
                            30 ngày
                        </a>
                    </div>
                </x-slot:headerActions>

                <div class="bs-ad-card-body">
                    <div class="bs-cw-chart-legend">
                        <span class="bs-cw-legend-item">
                            <span class="bs-cw-legend-dot is-in" aria-hidden="true"></span>
                            <span>Nhập kho (PO, nhận điều chuyển, hoàn đơn, thủ công)</span>
                        </span>
                        <span class="bs-cw-legend-item">
                            <span class="bs-cw-legend-dot is-out" aria-hidden="true"></span>
                            <span>Xuất kho (xuất điều chuyển, xuất bán đơn hàng, thủ công)</span>
                        </span>
                    </div>

                    @foreach (['7' => ['analytics' => $movement7d, 'chart' => $chart7], '30' => ['analytics' => $movement30d, 'chart' => $chart30]] as $rangeKey => $bundle)
                        @php
                            $mAnalytics = $bundle['analytics'];
                            $mChart = $bundle['chart'];
                            $mTotals = $mAnalytics['totals'];
                            $isRangeVisible = (string) $movementRange === (string) $rangeKey;
                        @endphp
                        <div data-cw-range-panel="{{ $rangeKey }}" @if (! $isRangeVisible) hidden @endif>
                            <div class="bs-cw-svg-wrap">
                                <svg
                                    class="bs-cw-svg-chart"
                                    viewBox="0 0 {{ $mChart['svgWidth'] }} {{ $mChart['svgHeight'] }}"
                                    role="img"
                                    aria-label="Biểu đồ lưu lượng nhập xuất Kho trung tâm {{ $rangeKey }} ngày gần nhất"
                                >
                                    {{-- Đường lưới ngang --}}
                                    @for ($g = 0; $g <= 3; $g++)
                                        @php
                                            $gy = $mChart['topPad'] + (int) round(($mChart['chartHeight'] / 3) * $g);
                                        @endphp
                                        <line
                                            x1="12"
                                            y1="{{ $gy }}"
                                            x2="{{ $mChart['svgWidth'] - 12 }}"
                                            y2="{{ $gy }}"
                                            stroke="rgba(29,29,31,0.08)"
                                            stroke-width="1"
                                        />
                                    @endfor

                                    @foreach ($mChart['series'] as $idx => $point)
                                        @php
                                            $xBase = 12 + ($idx * $mChart['slotWidth']);
                                            $groupWidth = ($mChart['barWidth'] * 2) + $mChart['barGap'];
                                            $xStart = $xBase + (int) floor(($mChart['slotWidth'] - $groupWidth) / 2);
                                            $inHeight = $point['inbound'] > 0
                                                ? max(4, (int) round(($point['inbound'] / $mChart['maxVal']) * $mChart['chartHeight']))
                                                : 2;
                                            $outHeight = $point['outbound'] > 0
                                                ? max(4, (int) round(($point['outbound'] / $mChart['maxVal']) * $mChart['chartHeight']))
                                                : 2;
                                            $baseY = $mChart['topPad'] + $mChart['chartHeight'];
                                            $showLabel = ($idx % $mChart['labelStep'] === 0) || ($idx === $mChart['count'] - 1);
                                        @endphp

                                        <g>
                                            <rect
                                                x="{{ $xStart }}"
                                                y="{{ $baseY - $inHeight }}"
                                                width="{{ $mChart['barWidth'] }}"
                                                height="{{ $inHeight }}"
                                                rx="3"
                                                fill="{{ $point['inbound'] > 0 ? '#1E4D3B' : 'rgba(29,29,31,0.08)' }}"
                                            >
                                                <title>{{ $point['label'] }} — Nhập: {{ number_format($point['inbound'], 0, ',', '.') }} cuốn</title>
                                            </rect>

                                            <rect
                                                x="{{ $xStart + $mChart['barWidth'] + $mChart['barGap'] }}"
                                                y="{{ $baseY - $outHeight }}"
                                                width="{{ $mChart['barWidth'] }}"
                                                height="{{ $outHeight }}"
                                                rx="3"
                                                fill="{{ $point['outbound'] > 0 ? '#D97706' : 'rgba(29,29,31,0.08)' }}"
                                            >
                                                <title>{{ $point['label'] }} — Xuất: {{ number_format($point['outbound'], 0, ',', '.') }} cuốn</title>
                                            </rect>

                                            @if ($showLabel)
                                                <text
                                                    x="{{ $xBase + (int) floor($mChart['slotWidth'] / 2) }}"
                                                    y="{{ $baseY + 18 }}"
                                                    text-anchor="middle"
                                                    font-size="10"
                                                    fill="#6E6E73"
                                                >{{ $point['label'] }}</text>
                                            @endif
                                        </g>
                                    @endforeach
                                </svg>
                            </div>

                            <div class="bs-cw-breakdown-grid">
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Nhập hàng NCC (PO)</span>
                                    <span class="bs-cw-breakdown-chip-val">+{{ number_format((int) ($mTotals['procurement_receipt'] ?? 0), 0, ',', '.') }}</span>
                                </div>
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Nhận điều chuyển</span>
                                    <span class="bs-cw-breakdown-chip-val">+{{ number_format((int) ($mTotals['transfer_receipt'] ?? 0), 0, ',', '.') }}</span>
                                </div>
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Hoàn trả đơn hàng</span>
                                    <span class="bs-cw-breakdown-chip-val">+{{ number_format((int) ($mTotals['order_return'] ?? 0), 0, ',', '.') }}</span>
                                </div>
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Xuất điều chuyển</span>
                                    <span class="bs-cw-breakdown-chip-val">-{{ number_format((int) ($mTotals['transfer_dispatch'] ?? 0), 0, ',', '.') }}</span>
                                </div>
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Xuất bán đơn hàng</span>
                                    <span class="bs-cw-breakdown-chip-val">-{{ number_format((int) ($mTotals['order_deduction'] ?? 0), 0, ',', '.') }}</span>
                                </div>
                                <div class="bs-cw-breakdown-chip">
                                    <span class="bs-cw-breakdown-chip-label">Điều chỉnh / Thủ công</span>
                                    <span class="bs-cw-breakdown-chip-val">
                                        +{{ number_format((int) ($mTotals['manual_in'] ?? 0), 0, ',', '.') }} / -{{ number_format((int) ($mTotals['manual_out'] ?? 0), 0, ',', '.') }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </x-admin.content-card>

            <div class="bs-cw-analytics-side">
                {{-- So sánh tồn kho toàn mạng lưới (nếu có quyền) hoặc Cơ cấu CENTRAL_WH --}}
                <x-admin.content-card
                    :title="$canViewNetworkStock ? 'So sánh tồn kho toàn mạng lưới' : 'Cơ cấu tồn kho Kho trung tâm'"
                    heading-id="cw-network-stock-heading"
                >
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">
                            Tổng: <strong>{{ number_format((int) ($networkDistribution['total_units'] ?? 0), 0, ',', '.') }}</strong> cuốn
                        </span>
                    </x-slot:headerActions>

                    <div class="bs-ad-card-body">
                        @if (empty($networkDistribution['items']))
                            <p class="bs-ad-muted-meta">Chưa có dữ liệu tồn kho theo địa điểm.</p>
                        @else
                            <div class="bs-cw-bar-list">
                                @foreach ($networkDistribution['items'] as $item)
                                    <div class="bs-cw-bar-row">
                                        <div class="bs-cw-bar-head">
                                            <span class="bs-cw-bar-label">
                                                {{ $item['label'] }}
                                                <span class="bs-ad-muted-meta">({{ $item['code'] }})</span>
                                            </span>
                                            <span class="bs-cw-bar-value">
                                                <strong>{{ number_format($item['on_hand_units'], 0, ',', '.') }}</strong> cuốn ({{ $item['share_percent'] }}%)
                                            </span>
                                        </div>
                                        <div class="bs-cw-bar-track" aria-hidden="true">
                                            <div
                                                class="bs-cw-bar-fill {{ $item['is_central'] ? 'is-central' : '' }}"
                                                style="width: {{ max(0, min(100, $item['share_percent'])) }}%"
                                            ></div>
                                        </div>
                                        @if ($canViewNetworkStock)
                                            <span class="bs-cw-bar-sub">
                                                Khả dụng: {{ number_format($item['available_units'], 0, ',', '.') }} · Giữ chỗ: {{ number_format($item['reserved_units'], 0, ',', '.') }}
                                            </span>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </x-admin.content-card>

                {{-- Tuổi lô tồn kho FIFO tại CENTRAL_WH --}}
                <x-admin.content-card title="Phân tích tuổi lô FIFO tại Kho trung tâm" heading-id="cw-fifo-aging-heading">
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">Theo ngày nhập lô</span>
                    </x-slot:headerActions>

                    <div class="bs-ad-card-body">
                        <div class="bs-cw-bar-list">
                            @foreach ($fifoAging['buckets'] as $bucket)
                                @php
                                    $agingClass = match ($bucket['key']) {
                                        '0_30' => 'is-aging-fresh',
                                        '31_90' => 'is-aging-mid',
                                        default => 'is-aging-old',
                                    };
                                @endphp
                                <div class="bs-cw-bar-row">
                                    <div class="bs-cw-bar-head">
                                        <span class="bs-cw-bar-label">{{ $bucket['label'] }}</span>
                                        <span class="bs-cw-bar-value">
                                            <strong>{{ number_format($bucket['units'], 0, ',', '.') }}</strong> cuốn · {{ $bucket['lot_count'] }} lô ({{ $bucket['share_percent'] }}%)
                                        </span>
                                    </div>
                                    <div class="bs-cw-bar-track" aria-hidden="true">
                                        <div
                                            class="bs-cw-bar-fill {{ $agingClass }}"
                                            style="width: {{ max(0, min(100, $bucket['share_percent'])) }}%"
                                        ></div>
                                    </div>
                                    <span class="bs-cw-bar-sub">
                                        Giá trị đã xác định: {{ Formatters::formatVnd($bucket['known_value_vnd']) }}
                                        @if ($bucket['unknown_cost_units'] > 0)
                                            · {{ number_format($bucket['unknown_cost_units'], 0, ',', '.') }} cuốn chưa xác định giá vốn
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </x-admin.content-card>
            </div>
        </section>

        {{-- ==================== PHẦN E. CÁC BẢNG VẬN HÀNH CHI TIẾT (7 DÒNG/TRANG) & HỒ SƠ KHO ==================== --}}
        <section class="bs-cw-tabs-shell" aria-label="Chi tiết vận hành Kho trung tâm">
            <div class="bs-cw-tablist" role="tablist" aria-label="Chuyển đổi phân khu vận hành Kho trung tâm" data-cw-tablist>
                <button
                    type="button"
                    role="tab"
                    id="cw-tab-stock"
                    aria-controls="cw-panel-stock"
                    aria-selected="{{ $activeTab === 'stock' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'stock' ? '0' : '-1' }}"
                    class="bs-cw-tab-btn {{ $activeTab === 'stock' ? 'is-active' : '' }}"
                    data-cw-tab="stock"
                >
                    <span>Tồn kho hiện tại</span>
                    <span class="bs-cw-tab-badge">{{ number_format($stockPaginator->total(), 0, ',', '.') }}</span>
                </button>

                <button
                    type="button"
                    role="tab"
                    id="cw-tab-inbound"
                    aria-controls="cw-panel-inbound"
                    aria-selected="{{ $activeTab === 'inbound' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'inbound' ? '0' : '-1' }}"
                    class="bs-cw-tab-btn {{ $activeTab === 'inbound' ? 'is-active' : '' }}"
                    data-cw-tab="inbound"
                >
                    <span>Hàng chờ nhập</span>
                    <span class="bs-cw-tab-badge">{{ number_format($inboundPaginator->total(), 0, ',', '.') }}</span>
                </button>

                <button
                    type="button"
                    role="tab"
                    id="cw-tab-transfers"
                    aria-controls="cw-panel-transfers"
                    aria-selected="{{ $activeTab === 'transfers' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'transfers' ? '0' : '-1' }}"
                    class="bs-cw-tab-btn {{ $activeTab === 'transfers' ? 'is-active' : '' }}"
                    data-cw-tab="transfers"
                >
                    <span>Hàng chờ xuất &amp; điều chuyển</span>
                    <span class="bs-cw-tab-badge">{{ number_format($transferPaginator->total(), 0, ',', '.') }}</span>
                </button>

                <button
                    type="button"
                    role="tab"
                    id="cw-tab-lots"
                    aria-controls="cw-panel-lots"
                    aria-selected="{{ $activeTab === 'lots' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'lots' ? '0' : '-1' }}"
                    class="bs-cw-tab-btn {{ $activeTab === 'lots' ? 'is-active' : '' }}"
                    data-cw-tab="lots"
                >
                    <span>Lô hàng FIFO</span>
                    <span class="bs-cw-tab-badge">{{ number_format($lotPaginator->total(), 0, ',', '.') }}</span>
                </button>

                @if ($canViewGlobalAuditLogs)
                    <button
                        type="button"
                        role="tab"
                        id="cw-tab-audit"
                        aria-controls="cw-panel-audit"
                        aria-selected="{{ $activeTab === 'audit' ? 'true' : 'false' }}"
                        tabindex="{{ $activeTab === 'audit' ? '0' : '-1' }}"
                        class="bs-cw-tab-btn {{ $activeTab === 'audit' ? 'is-active' : '' }}"
                        data-cw-tab="audit"
                    >
                        <span>Nhật ký hoạt động</span>
                    </button>
                @endif

                <button
                    type="button"
                    role="tab"
                    id="cw-tab-profile"
                    aria-controls="cw-panel-profile"
                    aria-selected="{{ $activeTab === 'profile' ? 'true' : 'false' }}"
                    tabindex="{{ $activeTab === 'profile' ? '0' : '-1' }}"
                    class="bs-cw-tab-btn {{ $activeTab === 'profile' ? 'is-active' : '' }}"
                    data-cw-tab="profile"
                >
                    <span>Hồ sơ kho &amp; Bất biến</span>
                </button>
            </div>

            {{-- ---------- TAB A: TỒN KHO HIỆN TẠI (cw_stock_page, 7 dòng) ---------- --}}
            <div
                id="cw-panel-stock"
                role="tabpanel"
                aria-labelledby="cw-tab-stock"
                class="bs-cw-tabpanel"
                data-cw-tabpanel="stock"
                @if ($activeTab !== 'stock') hidden @endif
            >
                <x-admin.content-card
                    title="Tồn kho hiện tại tại Kho trung tâm"
                    heading-id="cw-stock-heading"
                    class="bs-cw-table-section"
                    data-cw-table-section="stock"
                >
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">
                            Hiển thị {{ $stockPaginator->firstItem() ?? 0 }} – {{ $stockPaginator->lastItem() ?? 0 }} / {{ number_format($stockPaginator->total(), 0, ',', '.') }} phiên bản
                        </span>
                    </x-slot:headerActions>

                    <x-admin.filter-toolbar :action="route('admin.central-warehouse.show')" data-cw-ajax-filter>
                        <input type="hidden" name="tab" value="stock">
                        @foreach ($preserveParams(['tab', 'cw_stock_search', 'cw_stock_status', 'cw_stock_page']) as $pKey => $pVal)
                            @if (is_scalar($pVal))
                                <input type="hidden" name="{{ $pKey }}" value="{{ $pVal }}">
                            @endif
                        @endforeach

                        <x-admin.search-field
                            id="cw-stock-search"
                            name="cw_stock_search"
                            :value="$stockFilters['search']"
                            label="Tìm phiên bản sách in tại Kho trung tâm"
                            placeholder="Tên sách, SKU hoặc ISBN..."
                        />

                        <x-admin.filter-select id="cw-stock-status" name="cw_stock_status" label="Trạng thái tồn tại kho">
                            @foreach ($stockStatusOptions as $optVal => $optLabel)
                                <option value="{{ $optVal }}" @selected($stockFilters['status'] === $optVal)>
                                    {{ $optLabel }}
                                </option>
                            @endforeach
                        </x-admin.filter-select>

                        <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

                        @if ($stockFilters['search'] !== '' || $stockFilters['status'] !== 'all')
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                data-cw-ajax-link
                                :href="route('admin.central-warehouse.show', $preserveParams(['cw_stock_search', 'cw_stock_status', 'cw_stock_page'], ['tab' => 'stock']))"
                            >
                                Xóa lọc
                            </x-admin.button>
                        @endif
                    </x-admin.filter-toolbar>

                    @if ($stockPaginator->isEmpty())
                        <x-admin.empty-state
                            title="Không có phiên bản sách in phù hợp"
                            description="Không tìm thấy phiên bản sách in nào khớp với bộ lọc tồn kho tại Kho trung tâm."
                        />
                    @else
                        <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng tồn kho hiện tại tại Kho trung tâm">
                            <table class="bs-ad-table">
                                <thead>
                                    <tr>
                                        <th>SÁCH &amp; PHIÊN BẢN</th>
                                        <th>TỒN VẬT LÝ</th>
                                        <th>GIỮ CHỖ</th>
                                        <th>KHẢ DỤNG</th>
                                        <th>SỐ LÔ FIFO</th>
                                        <th>TRẠNG THÁI</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($stockPaginator as $edition)
                                        @php
                                            $onHand = (int) ($edition->cw_on_hand_qty ?? 0);
                                            $reserved = (int) ($edition->cw_reserved_qty ?? 0);
                                            $avail = (int) ($edition->cw_available_qty ?? 0);
                                            $lotCount = (int) ($edition->cw_active_lot_count ?? 0);
                                            $badgeVariant = match (true) {
                                                $avail <= 0 => 'danger',
                                                $avail <= $lowStockThreshold => 'warning',
                                                default => 'success',
                                            };
                                            $badgeText = match (true) {
                                                $avail <= 0 => 'Hết hàng tại kho',
                                                $avail <= $lowStockThreshold => 'Sắp hết hàng',
                                                default => 'Còn hàng',
                                            };
                                        @endphp
                                        <tr>
                                            <td>
                                                <div class="bs-ad-branch-cell min-w-0">
                                                    <span class="bs-ad-user-name break-words">{{ $edition->book?->title ?? 'Tác phẩm #'.$edition->book_id }}</span>
                                                    <span class="bs-ad-muted-meta break-words">
                                                        {{ $edition->edition_label }} · SKU: {{ $edition->sku }}
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="whitespace-nowrap font-semibold text-[#1D1D1F]">
                                                {{ number_format($onHand, 0, ',', '.') }}
                                            </td>
                                            <td class="whitespace-nowrap {{ $reserved > 0 ? 'font-semibold text-[#B45309]' : 'text-[#6E6E73]' }}">
                                                {{ number_format($reserved, 0, ',', '.') }}
                                            </td>
                                            <td class="whitespace-nowrap font-bold {{ $avail > 0 ? 'text-[#1E4D3B]' : 'text-[#C62828]' }}">
                                                {{ number_format($avail, 0, ',', '.') }}
                                            </td>
                                            <td class="whitespace-nowrap text-[#6E6E73]">
                                                {{ number_format($lotCount, 0, ',', '.') }} lô
                                            </td>
                                            <td>
                                                <x-admin.status-badge :variant="$badgeVariant" :dot="$avail > 0">
                                                    {{ $badgeText }}
                                                </x-admin.status-badge>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <x-admin.pagination :paginator="$stockPaginator" />
                    @endif
                </x-admin.content-card>
            </div>

            {{-- ---------- TAB B: HÀNG CHỜ NHẬP (cw_inbound_page, 7 dòng) ---------- --}}
            <div
                id="cw-panel-inbound"
                role="tabpanel"
                aria-labelledby="cw-tab-inbound"
                class="bs-cw-tabpanel"
                data-cw-tabpanel="inbound"
                @if ($activeTab !== 'inbound') hidden @endif
            >
                <x-admin.content-card
                    title="Hàng chờ nhập từ Nhà cung cấp (PO mở)"
                    heading-id="cw-inbound-heading"
                    class="bs-cw-table-section"
                    data-cw-table-section="inbound"
                >
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">
                            Hiển thị {{ $inboundPaginator->firstItem() ?? 0 }} – {{ $inboundPaginator->lastItem() ?? 0 }} / {{ number_format($inboundPaginator->total(), 0, ',', '.') }} đơn
                        </span>
                    </x-slot:headerActions>

                    <x-admin.filter-toolbar :action="route('admin.central-warehouse.show')" data-cw-ajax-filter>
                        <input type="hidden" name="tab" value="inbound">
                        @foreach ($preserveParams(['tab', 'cw_inbound_search', 'cw_inbound_status', 'cw_inbound_page']) as $pKey => $pVal)
                            @if (is_scalar($pVal))
                                <input type="hidden" name="{{ $pKey }}" value="{{ $pVal }}">
                            @endif
                        @endforeach

                        <x-admin.search-field
                            id="cw-inbound-search"
                            name="cw_inbound_search"
                            :value="$inboundFilters['search']"
                            label="Tìm đơn đặt mua hàng chờ nhập"
                            placeholder="Mã PO hoặc tên nhà cung cấp..."
                        />

                        <x-admin.filter-select id="cw-inbound-status" name="cw_inbound_status" label="Trạng thái đơn mua hàng">
                            @foreach ($inboundStatusOptions as $optVal => $optLabel)
                                <option value="{{ $optVal }}" @selected($inboundFilters['status'] === $optVal)>
                                    {{ $optLabel }}
                                </option>
                            @endforeach
                        </x-admin.filter-select>

                        <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

                        @if ($inboundFilters['search'] !== '' || $inboundFilters['status'] !== 'all')
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                data-cw-ajax-link
                                :href="route('admin.central-warehouse.show', $preserveParams(['cw_inbound_search', 'cw_inbound_status', 'cw_inbound_page'], ['tab' => 'inbound']))"
                            >
                                Xóa lọc
                            </x-admin.button>
                        @endif
                    </x-admin.filter-toolbar>

                    @if ($inboundPaginator->isEmpty())
                        <x-admin.empty-state
                            title="Không có đơn nhập hàng nào đang chờ tiếp nhận"
                            description="Hiện không có đơn đặt mua hàng NCC nào đang mở về Kho trung tâm khớp với bộ lọc."
                        />
                    @else
                        <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng đơn đặt mua hàng chờ nhập tại Kho trung tâm">
                            <table class="bs-ad-table">
                                <thead>
                                    <tr>
                                        <th>MÃ ĐƠN PO</th>
                                        <th>NHÀ CUNG CẤP</th>
                                        <th>NGÀY GIAO DỰ KIẾN</th>
                                        <th>ĐẶT / ĐÃ NHẬN / CÒN CHỜ</th>
                                        <th>TRẠNG THÁI</th>
                                        <th class="bs-ad-th-action">CHI TIẾT</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($inboundPaginator as $po)
                                        @php
                                            $isOverdue = $po->expected_delivery_date !== null
                                                && $po->expected_delivery_date->lt(\Illuminate\Support\Carbon::today());
                                        @endphp
                                        <tr>
                                            <td class="whitespace-nowrap font-mono text-xs font-semibold text-[#1D1D1F]">
                                                {{ $po->po_code }}
                                            </td>
                                            <td>
                                                <div class="bs-ad-branch-cell min-w-0">
                                                    <span class="bs-ad-user-name break-words">{{ $po->supplier?->name ?? '—' }}</span>
                                                    @if ($po->supplier?->code)
                                                        <span class="bs-ad-muted-meta">{{ $po->supplier->code }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                @if ($po->expected_delivery_date)
                                                    <span class="{{ $isOverdue ? 'font-semibold text-[#C62828]' : 'text-[#1D1D1F]' }}">
                                                        {{ $po->expected_delivery_date->format('d/m/Y') }}
                                                    </span>
                                                    @if ($isOverdue)
                                                        <span class="block text-xs text-[#C62828]">Quá hạn dự kiến</span>
                                                    @endif
                                                @else
                                                    <span class="text-[#6E6E73]">Chưa ấn định</span>
                                                @endif
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                <span class="text-[#6E6E73]">{{ number_format((int) ($po->ordered_total ?? 0), 0, ',', '.') }}</span>
                                                <span class="text-[#8E8E93]">/</span>
                                                <span class="text-[#1E4D3B] font-medium">{{ number_format((int) ($po->received_total ?? 0), 0, ',', '.') }}</span>
                                                <span class="text-[#8E8E93]">/</span>
                                                <strong class="text-[#B45309]">{{ number_format((int) ($po->outstanding_total ?? 0), 0, ',', '.') }}</strong>
                                            </td>
                                            <td>
                                                <x-admin.status-badge :variant="$po->status->badgeVariant()">
                                                    {{ $po->status->label() }}
                                                </x-admin.status-badge>
                                            </td>
                                            <td class="bs-ad-td-action">
                                                @if ($canViewProcurement && \Illuminate\Support\Facades\Route::has('admin.procurement.show'))
                                                    <x-admin.button variant="ghost" size="sm" :href="route('admin.procurement.show', $po)">
                                                        Xem chi tiết
                                                    </x-admin.button>
                                                @else
                                                    <span class="bs-ad-muted-meta">Chỉ xem</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <x-admin.pagination :paginator="$inboundPaginator" />
                    @endif
                </x-admin.content-card>
            </div>

            {{-- ---------- TAB C: HÀNG CHỜ XUẤT & ĐIỀU CHUYỂN (cw_transfer_page, 7 dòng) ---------- --}}
            <div
                id="cw-panel-transfers"
                role="tabpanel"
                aria-labelledby="cw-tab-transfers"
                class="bs-cw-tabpanel"
                data-cw-tabpanel="transfers"
                @if ($activeTab !== 'transfers') hidden @endif
            >
                <x-admin.content-card
                    title="Phiếu điều chuyển liên quan tới Kho trung tâm"
                    heading-id="cw-transfers-heading"
                    class="bs-cw-table-section"
                    data-cw-table-section="transfers"
                >
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">
                            Hiển thị {{ $transferPaginator->firstItem() ?? 0 }} – {{ $transferPaginator->lastItem() ?? 0 }} / {{ number_format($transferPaginator->total(), 0, ',', '.') }} phiếu
                        </span>
                    </x-slot:headerActions>

                    <x-admin.filter-toolbar :action="route('admin.central-warehouse.show')" data-cw-ajax-filter>
                        <input type="hidden" name="tab" value="transfers">
                        @foreach ($preserveParams(['tab', 'cw_transfer_search', 'cw_transfer_status', 'cw_transfer_page']) as $pKey => $pVal)
                            @if (is_scalar($pVal))
                                <input type="hidden" name="{{ $pKey }}" value="{{ $pVal }}">
                            @endif
                        @endforeach

                        <x-admin.search-field
                            id="cw-transfer-search"
                            name="cw_transfer_search"
                            :value="$transferFilters['search']"
                            label="Tìm phiếu điều chuyển nội bộ"
                            placeholder="Mã phiếu điều chuyển hoặc mã đơn hàng..."
                        />

                        <x-admin.filter-select id="cw-transfer-status" name="cw_transfer_status" label="Trạng thái điều chuyển">
                            <option value="open" @selected($transferFilters['status'] === 'open')>Đang xử lý (Nháp / Đã duyệt / Đang đi)</option>
                            <option value="all" @selected($transferFilters['status'] === 'all')>Tất cả trạng thái</option>
                            @foreach ($transferStatuses as $st)
                                <option value="{{ $st->value }}" @selected($transferFilters['status'] === $st->value)>
                                    {{ $st->label() }}
                                </option>
                            @endforeach
                        </x-admin.filter-select>

                        <x-admin.button type="submit" variant="primary" size="sm">Lọc</x-admin.button>

                        @if ($transferFilters['search'] !== '' || $transferFilters['status'] !== 'open')
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                data-cw-ajax-link
                                :href="route('admin.central-warehouse.show', $preserveParams(['cw_transfer_search', 'cw_transfer_status', 'cw_transfer_page'], ['tab' => 'transfers']))"
                            >
                                Xóa lọc
                            </x-admin.button>
                        @endif
                    </x-admin.filter-toolbar>

                    @if ($transferPaginator->isEmpty())
                        <x-admin.empty-state
                            title="Không có phiếu điều chuyển phù hợp"
                            description="Hiện không có phiếu điều chuyển nội bộ nào liên quan tới Kho trung tâm khớp với điều kiện lọc."
                        />
                    @else
                        <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng phiếu điều chuyển Kho trung tâm">
                            <table class="bs-ad-table">
                                <thead>
                                    <tr>
                                        <th>MÃ PHIẾU</th>
                                        <th>TUYẾN ĐIỀU CHUYỂN</th>
                                        <th>SỐ LƯỢNG (YC / XUẤT / NHẬN)</th>
                                        <th>ĐƠN HÀNG LIÊN KẾT</th>
                                        <th>TRẠNG THÁI</th>
                                        <th class="bs-ad-th-action">CHI TIẾT</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($transferPaginator as $transfer)
                                        @php
                                            $isOutboundFromCw = (int) $transfer->source_branch_id === (int) $centralWarehouse->id;
                                        @endphp
                                        <tr>
                                            <td>
                                                <div class="bs-ad-branch-cell min-w-0">
                                                    <span class="font-mono text-xs font-semibold text-[#1D1D1F] whitespace-nowrap">{{ $transfer->transfer_code }}</span>
                                                    <span class="bs-cw-direction-pill {{ $isOutboundFromCw ? 'is-outbound' : 'is-inbound' }}">
                                                        {{ $isOutboundFromCw ? 'Xuất từ Kho' : 'Nhập về Kho' }}
                                                    </span>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="text-sm text-[#1D1D1F] break-words">
                                                    {{ $transfer->sourceBranch?->code ?? '—' }} &rarr; {{ $transfer->destinationBranch?->code ?? '—' }}
                                                </span>
                                                <span class="block bs-ad-muted-meta break-words">
                                                    {{ $transfer->sourceBranch?->name ?? '—' }} &rarr; {{ $transfer->destinationBranch?->name ?? '—' }}
                                                </span>
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                <strong class="text-[#1D1D1F]">{{ number_format((int) ($transfer->requested_total ?? 0), 0, ',', '.') }}</strong>
                                                <span class="text-[#8E8E93]">/</span>
                                                <span class="text-[#B45309]">{{ number_format((int) ($transfer->dispatched_total ?? 0), 0, ',', '.') }}</span>
                                                <span class="text-[#8E8E93]">/</span>
                                                <span class="text-[#1E4D3B]">{{ number_format((int) ($transfer->received_total ?? 0), 0, ',', '.') }}</span>
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                @if ($transfer->linkedOrder)
                                                    <span class="font-mono text-xs font-medium text-[#1D1D1F]">{{ $transfer->linkedOrder->order_code }}</span>
                                                @else
                                                    <span class="text-[#6E6E73]">—</span>
                                                @endif
                                            </td>
                                            <td>
                                                <x-admin.status-badge :variant="$transfer->status->badgeVariant()">
                                                    {{ $transfer->status->label() }}
                                                </x-admin.status-badge>
                                            </td>
                                            <td class="bs-ad-td-action">
                                                @if ($canViewTransfers && \Illuminate\Support\Facades\Route::has('admin.transfers.show'))
                                                    <x-admin.button variant="ghost" size="sm" :href="route('admin.transfers.show', $transfer)">
                                                        Xem chi tiết
                                                    </x-admin.button>
                                                @else
                                                    <span class="bs-ad-muted-meta">Chỉ xem</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <x-admin.pagination :paginator="$transferPaginator" />
                    @endif
                </x-admin.content-card>
            </div>

            {{-- ---------- TAB D: LÔ HÀNG FIFO (cw_lot_page, 7 dòng) ---------- --}}
            <div
                id="cw-panel-lots"
                role="tabpanel"
                aria-labelledby="cw-tab-lots"
                class="bs-cw-tabpanel"
                data-cw-tabpanel="lots"
                @if ($activeTab !== 'lots') hidden @endif
            >
                <x-admin.content-card
                    title="Danh sách Lô tồn kho FIFO tại Kho trung tâm"
                    heading-id="cw-lots-heading"
                    class="bs-cw-table-section"
                    data-cw-table-section="lots"
                >
                    <x-slot:headerActions>
                        <span class="bs-ad-muted-meta">
                            Thứ tự xuất FIFO · Hiển thị {{ $lotPaginator->firstItem() ?? 0 }} – {{ $lotPaginator->lastItem() ?? 0 }} / {{ number_format($lotPaginator->total(), 0, ',', '.') }} lô
                        </span>
                    </x-slot:headerActions>

                    <x-admin.filter-toolbar :action="route('admin.central-warehouse.show')" data-cw-ajax-filter>
                        <input type="hidden" name="tab" value="lots">
                        @foreach ($preserveParams(['tab', 'cw_lot_search', 'cw_lot_origin', 'cw_lot_status', 'cw_lot_page']) as $pKey => $pVal)
                            @if (is_scalar($pVal))
                                <input type="hidden" name="{{ $pKey }}" value="{{ $pVal }}">
                            @endif
                        @endforeach

                        <x-admin.search-field
                            id="cw-lot-search"
                            name="cw_lot_search"
                            :value="$lotFilters['search']"
                            label="Tìm lô tồn kho FIFO tại Kho trung tâm"
                            placeholder="Mã lô, tên sách, SKU, NCC hoặc mã PO..."
                        />

                        <x-admin.filter-select id="cw-lot-origin" name="cw_lot_origin" label="Nguồn gốc lô">
                            <option value="">Tất cả nguồn gốc</option>
                            @foreach ($lotOrigins as $origin)
                                <option value="{{ $origin->value }}" @selected($lotFilters['origin'] === $origin->value)>
                                    {{ $origin->label() }}
                                </option>
                            @endforeach
                        </x-admin.filter-select>

                        <x-admin.filter-select id="cw-lot-status" name="cw_lot_status" label="Trạng thái lô">
                            @foreach ($lotStatusOptions as $optVal => $optLabel)
                                <option value="{{ $optVal }}" @selected($lotFilters['status'] === $optVal)>
                                    {{ $optLabel }}
                                </option>
                            @endforeach
                        </x-admin.filter-select>

                        <x-admin.button type="submit" variant="primary" size="sm">Lọc lô</x-admin.button>

                        @if ($lotFilters['search'] !== '' || $lotFilters['origin'] !== '' || $lotFilters['status'] !== 'active')
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                data-cw-ajax-link
                                :href="route('admin.central-warehouse.show', $preserveParams(['cw_lot_search', 'cw_lot_origin', 'cw_lot_status', 'cw_lot_page'], ['tab' => 'lots']))"
                            >
                                Xóa lọc
                            </x-admin.button>
                        @endif
                    </x-admin.filter-toolbar>

                    @if ($lotPaginator->isEmpty())
                        <x-admin.empty-state
                            title="Không có lô FIFO phù hợp tại Kho trung tâm"
                            description="Không tìm thấy lô tồn kho FIFO nào khớp với điều kiện lọc hiện tại."
                        />
                    @else
                        <div class="bs-wh-table-viewport" tabindex="0" role="region" aria-label="Bảng lô tồn kho FIFO tại Kho trung tâm">
                            <table class="bs-ad-table">
                                <thead>
                                    <tr>
                                        <th>MÃ LÔ</th>
                                        <th>SÁCH &amp; PHIÊN BẢN</th>
                                        <th>NGÀY NHẬP (FIFO)</th>
                                        <th>CÒN LẠI / GIỮ CHỖ / KHẢ DỤNG</th>
                                        <th>GIÁ VỐN (VNĐ)</th>
                                        <th>NGUỒN GỐC</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($lotPaginator as $lot)
                                        @php
                                            $lotRemaining = (int) $lot->remaining_quantity;
                                            $lotReserved = (int) $lot->reserved_quantity;
                                            $lotAvailable = $lot->availableQuantity();
                                        @endphp
                                        <tr>
                                            <td class="whitespace-nowrap font-mono text-xs font-semibold text-[#1D1D1F]">
                                                {{ $lot->lot_code }}
                                            </td>
                                            <td>
                                                <div class="bs-ad-branch-cell min-w-0">
                                                    <span class="bs-ad-user-name break-words">
                                                        {{ $lot->bookEdition?->book?->title ?? 'Phiên bản #'.$lot->book_edition_id }}
                                                    </span>
                                                    <span class="bs-ad-muted-meta break-words">
                                                        {{ $lot->bookEdition?->edition_label ?? '' }}
                                                        @if ($lot->bookEdition?->sku)
                                                            · SKU: {{ $lot->bookEdition->sku }}
                                                        @endif
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="whitespace-nowrap text-sm text-[#1D1D1F]">
                                                {{ Formatters::formatDateTime($lot->acquired_at) }}
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                <span class="font-medium text-[#1D1D1F]">{{ number_format($lotRemaining, 0, ',', '.') }}</span>
                                                <span class="text-[#8E8E93]">/</span>
                                                <span class="{{ $lotReserved > 0 ? 'font-semibold text-[#B45309]' : 'text-[#6E6E73]' }}">{{ number_format($lotReserved, 0, ',', '.') }}</span>
                                                <span class="text-[#8E8E93]">/</span>
                                                <strong class="{{ $lotAvailable > 0 ? 'text-[#1E4D3B]' : 'text-[#6E6E73]' }}">{{ number_format($lotAvailable, 0, ',', '.') }}</strong>
                                            </td>
                                            <td class="whitespace-nowrap text-sm">
                                                @if ($lot->unit_cost_vnd === null)
                                                    <span class="text-[#B45309] font-medium">Chưa xác định</span>
                                                @else
                                                    <span class="font-medium text-[#1D1D1F]">{{ Formatters::formatVnd((int) $lot->unit_cost_vnd) }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                <div class="bs-ad-branch-cell min-w-0">
                                                    <span class="text-xs font-medium text-[#1D1D1F]">{{ $lot->origin_type->label() }}</span>
                                                    @if ($lot->purchaseOrder?->po_code)
                                                        <span class="bs-ad-muted-meta">PO: {{ $lot->purchaseOrder->po_code }}</span>
                                                    @elseif ($lot->sourceLot?->lot_code)
                                                        <span class="bs-ad-muted-meta">Lô gốc: {{ $lot->sourceLot->lot_code }}</span>
                                                    @endif
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        <x-admin.pagination :paginator="$lotPaginator" />
                    @endif
                </x-admin.content-card>
            </div>

            {{-- ---------- TAB E: NHẬT KÝ HOẠT ĐỘNG (Chỉ hiển thị cho Super Admin) ---------- --}}
            @if ($canViewGlobalAuditLogs)
                <div
                    id="cw-panel-audit"
                    role="tabpanel"
                    aria-labelledby="cw-tab-audit"
                    class="bs-cw-tabpanel"
                    data-cw-tabpanel="audit"
                    @if ($activeTab !== 'audit') hidden @endif
                >
                    <x-admin.content-card title="Nhật ký hoạt động gần đây" heading-id="central-warehouse-audit-heading">
                        <x-slot:headerActions>
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                :href="route('admin.audit-logs.index', ['branch_id' => $centralWarehouse->id])"
                            >
                                Xem tất cả lịch sử
                            </x-admin.button>
                        </x-slot:headerActions>

                        <div class="bs-ad-card-body">
                            <p class="bs-ad-panel-subtitle mb-3">
                                Lịch sử hoạt động và phân bổ nhân sự gắn với Kho trung tâm Book_Store.
                            </p>

                            <div class="bs-ad-smart-scroll-wrap"
                                 data-smart-scroll
                                 data-endpoint="{{ route('admin.branches.audit-logs', $centralWarehouse) }}"
                                 data-cursor="{{ $nextAuditCursor ?? '' }}"
                                 data-has-more="{{ !empty($hasMoreAudits) ? 'true' : 'false' }}"
                                 data-scroll-mode="list">
                                <div class="bs-ad-smart-scroll-container bs-ad-audit-scroll"
                                     data-smart-scroll-container
                                     tabindex="0"
                                     role="region"
                                     aria-label="Danh sách nhật ký hoạt động của Kho trung tâm">
                                    @if ($recentAudits->isEmpty())
                                        <div class="bs-ad-info-banner m-3" data-smart-scroll-empty>Chưa có bản ghi hoạt động nào cho Kho trung tâm.</div>
                                        <div data-smart-scroll-items></div>
                                    @else
                                        <div class="divide-y divide-gray-100" data-smart-scroll-items>
                                            @foreach ($recentAudits as $audit)
                                                <article class="bs-ad-audit-item" data-item-id="{{ $audit->id }}">
                                                    <div class="flex items-start justify-between gap-2">
                                                        <div class="min-w-0 flex-1">
                                                            <div class="flex flex-wrap items-center gap-1.5">
                                                                <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-gray-100 text-gray-800">
                                                                    {{ $audit->action->label() }}
                                                                </span>
                                                                @if ($audit->targetUser !== null)
                                                                    <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[11px] font-medium bg-gray-100 text-gray-700">
                                                                        Nhân sự: {{ $audit->targetUser->name }}
                                                                    </span>
                                                                @endif
                                                            </div>
                                                            <p class="mt-1 text-xs text-gray-600">
                                                                <span class="font-medium text-gray-900">{{ $audit->actor?->name ?? 'Hệ thống / CLI' }}</span>
                                                                &bull;
                                                                <time datetime="{{ $audit->occurred_at }}" class="text-gray-500">{{ format_datetime($audit->occurred_at) }}</time>
                                                            </p>
                                                            @if ($audit->reason)
                                                                <p class="mt-1 text-xs text-gray-500 italic line-clamp-2">
                                                                    "{{ $audit->reason }}"
                                                                </p>
                                                            @endif
                                                        </div>
                                                        <div class="flex-shrink-0 pt-0.5">
                                                            <button type="button"
                                                                    class="inline-flex items-center gap-1 text-xs font-medium text-teal-700 hover:text-teal-900 focus:outline-none focus:underline"
                                                                    data-audit-detail-trigger
                                                                    data-audit-detail-url="{{ route('admin.audit-logs.show', $audit) }}"
                                                                    aria-label="Xem chi tiết sự kiện #{{ $audit->id }}">
                                                                Chi tiết
                                                            </button>
                                                        </div>
                                                    </div>
                                                </article>
                                            @endforeach
                                        </div>
                                    @endif
                                    <div class="bs-ad-smart-scroll-sentinel" data-smart-scroll-sentinel aria-hidden="true"></div>
                                </div>
                                <div class="bs-ad-smart-scroll-footer" data-smart-scroll-footer>
                                    <span class="bs-ad-smart-scroll-status bs-hidden" data-smart-scroll-status aria-live="polite"></span>
                                    <button type="button"
                                            class="bs-ad-smart-scroll-btn {{ empty($hasMoreAudits) ? 'bs-hidden' : '' }}"
                                            data-smart-scroll-load-more>
                                        Tải thêm
                                    </button>
                                    <button type="button"
                                            class="bs-ad-smart-scroll-btn bs-ad-smart-scroll-btn-retry bs-hidden"
                                            data-smart-scroll-retry>
                                        Thử lại
                                    </button>
                                </div>
                            </div>
                        </div>
                    </x-admin.content-card>
                </div>
            @endif

            {{-- ---------- TAB F: HỒ SƠ KHO & BẤT BIẾN HẠ TẦNG (CHỈ ĐỌC) ---------- --}}
            <div
                id="cw-panel-profile"
                role="tabpanel"
                aria-labelledby="cw-tab-profile"
                class="bs-cw-tabpanel"
                data-cw-tabpanel="profile"
                @if ($activeTab !== 'profile') hidden @endif
            >
                <x-admin.content-card title="Hồ sơ chi tiết Kho trung tâm (Chỉ đọc)" heading-id="central-warehouse-details-heading">
                    <div class="bs-ad-card-body">
                        <div class="bs-cw-profile-grid">
                            <div>
                                <p class="bs-ad-panel-subtitle mb-3">
                                    Dữ liệu Kho trung tâm được khóa khỏi thao tác chỉnh sửa trực tiếp trên giao diện để bảo vệ toàn vẹn chuỗi cung ứng và kế toán FIFO.
                                </p>

                                <dl class="bs-ad-meta-list">
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Mã kho chuẩn:</dt>
                                        <dd class="bs-ad-meta-value"><span class="bs-ad-code">{{ $centralWarehouse->code }}</span></dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Tên chính thức:</dt>
                                        <dd class="bs-ad-meta-value">{{ $centralWarehouse->name }}</dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Loại đơn vị:</dt>
                                        <dd class="bs-ad-meta-value">{{ $centralWarehouse->type->label() }}</dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Trạng thái vận hành:</dt>
                                        <dd class="bs-ad-meta-value">{{ $centralWarehouse->status->label() }} (Bất biến)</dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Số điện thoại liên hệ:</dt>
                                        <dd class="bs-ad-meta-value">{{ $centralWarehouse->phone ?: 'Chưa khai báo số điện thoại riêng' }}</dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Địa chỉ kho:</dt>
                                        <dd class="bs-ad-meta-value">{{ $centralWarehouse->address ?: 'Chưa khai báo địa chỉ kho trung tâm' }}</dd>
                                    </div>
                                    <div class="bs-ad-meta-row">
                                        <dt class="bs-ad-meta-label">Khởi tạo lúc:</dt>
                                        <dd class="bs-ad-meta-value">{{ format_datetime($centralWarehouse->created_at) }}</dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="bs-cw-invariant-box" aria-labelledby="central-warehouse-invariants-heading">
                                <h3 id="central-warehouse-invariants-heading" class="bs-ad-panel-title">Bất biến nghiệp vụ Kho trung tâm</h3>
                                <p class="bs-ad-panel-subtitle">
                                    Các quy tắc sau được thực thi đồng thời ở tầng dịch vụ nghiệp vụ, chính sách phân quyền và ràng buộc cơ sở dữ liệu:
                                </p>

                                <ul class="bs-cw-invariant-list">
                                    @foreach ($invariantRules as $rule)
                                        <li>{{ $rule }}</li>
                                    @endforeach
                                </ul>
                            </div>
                        </div>
                    </div>
                </x-admin.content-card>
            </div>
        </section>

        @if ($canViewGlobalAuditLogs)
            @include('admin.audit-logs.partials.drawer')
        @endif
    @endif
</div>
@endsection
