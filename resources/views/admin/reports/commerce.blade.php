{{--
    Báo cáo Kinh doanh Chuyên sâu — Book_Store Liquid White
    Entry point: GET /quan-tri/bao-cao-kinh-doanh (`admin.reports.commerce`)
    Export CSV: GET /quan-tri/bao-cao-kinh-doanh/xuat-csv (`admin.reports.commerce.export`)
    Data source: CommercialReportController::index -> CommercialReportingService (nguồn chuẩn duy nhất)
--}}
@extends('layouts.admin')

@section('title', 'Báo cáo kinh doanh — Book_Store')
@section('header_title', 'Báo cáo kinh doanh')

@section('content')
@php
    $period = $periodData['period'];
    $selectedBranchId = $branchScope['selected_branch_id'];
    $baseFilterQuery = array_filter([
        'period' => $period,
        'start_date' => $period === 'custom' ? $periodData['start_date_input'] : null,
        'end_date' => $period === 'custom' ? $periodData['end_date_input'] : null,
        'branch_id' => $selectedBranchId !== null ? (string) $selectedBranchId : null,
    ], static fn ($v) => $v !== null && $v !== '');

    $exportQuery = array_merge($baseFilterQuery, array_filter([
        'tab' => $activeTab,
        'supplier_id' => $activeTab === 'suppliers' && ($selectedSupplierId ?? null) !== null ? (string) $selectedSupplierId : null,
        'edition_id' => $activeTab === 'suppliers' && ($selectedEditionId ?? null) !== null ? (string) $selectedEditionId : null,
    ], static fn ($v) => $v !== null && $v !== ''));
    $trendPoints = $trendSeries['points'] ?? [];
    $pointCount = count($trendPoints);
@endphp

<div class="bs-cr-canvas" data-cr-root>
    {{-- ==================== 1. HEADER & ACTION BAR ==================== --}}
    <x-admin.page-header
        title="Báo cáo kinh doanh và Giá vốn FIFO"
        subtitle="Phân tích chuyên sâu doanh thu thực thu, giá vốn FIFO, hiệu quả chi nhánh, đối soát COD, tồn kho hiện tại, thu mua và giao vận."
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">Báo cáo kinh doanh</span>
            </nav>
        </x-slot:breadcrumb>
        <x-slot:actions>
            <x-admin.button
                variant="secondary"
                size="sm"
                :href="route('admin.reports.commerce.export', $exportQuery)"
                class="bs-cr-no-print"
            >
                Xuất CSV ({{ $tabs[$activeTab] ?? 'Báo cáo' }})
            </x-admin.button>
            <x-admin.button
                type="button"
                variant="secondary"
                size="sm"
                data-cr-print-btn
                class="bs-cr-no-print"
            >
                In báo cáo
            </x-admin.button>
            <x-admin.button
                variant="primary"
                size="sm"
                :href="route('admin.orders.index')"
                class="bs-cr-no-print"
            >
                Danh sách đơn hàng
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== 2. INTERACTIVE FILTER BAR ==================== --}}
    <section class="bs-cr-filter-card bs-cr-no-print" aria-label="Bộ lọc kỳ báo cáo và chi nhánh">
        <div class="bs-cr-filter-meta">
            <span>Kỳ hiện tại: <strong>{{ $periodData['label'] }}</strong></span>
            <span aria-hidden="true">·</span>
            <span>Kỳ so sánh: <strong>{{ $periodData['previous_label'] }}</strong></span>
            <span aria-hidden="true">·</span>
            <span>Phạm vi: <strong>{{ $branchScope['scope_label'] }}</strong></span>
        </div>

        @if (! empty($periodData['error']))
            <p class="bs-cr-alert-inline" role="alert">{{ $periodData['error'] }}</p>
        @endif

        <div class="bs-cr-filter-row">
            {{-- Bộ chọn nhanh kỳ báo cáo --}}
            <div class="bs-cr-period-group" role="group" aria-label="Chọn nhanh kỳ báo cáo">
                @foreach ($periodPresets as $preset)
                    @php
                        $presetQuery = array_filter([
                            'period' => $preset['key'],
                            'branch_id' => $selectedBranchId !== null ? (string) $selectedBranchId : null,
                            'tab' => $activeTab,
                        ], static fn ($v) => $v !== null && $v !== '');
                    @endphp
                    <a
                        href="{{ route('admin.reports.commerce', $presetQuery) }}"
                        class="bs-cr-period-pill {{ $period === $preset['key'] ? 'is-active' : '' }}"
                        @if ($period === $preset['key']) aria-current="page" @endif
                    >
                        {{ $preset['label'] }}
                    </a>
                @endforeach

                <button
                    type="button"
                    class="bs-cr-period-pill {{ $period === 'custom' ? 'is-active' : '' }}"
                    data-cr-custom-toggle
                    aria-expanded="{{ $period === 'custom' ? 'true' : 'false' }}"
                    aria-controls="cr-custom-period-panel"
                >
                    Tùy chọn ngày
                </button>
            </div>

            {{-- Bộ lọc phạm vi chi nhánh (giữ nguyên kỳ báo cáo và tab) --}}
            <form method="GET" action="{{ route('admin.reports.commerce') }}" class="bs-cr-branch-form">
                <input type="hidden" name="period" value="{{ $period }}">
                <input type="hidden" name="tab" value="{{ $activeTab }}">
                @if ($period === 'custom')
                    <input type="hidden" name="start_date" value="{{ $periodData['start_date_input'] }}">
                    <input type="hidden" name="end_date" value="{{ $periodData['end_date_input'] }}">
                @endif
                <label for="cr-branch-scope" class="bs-cr-branch-label">Chi nhánh</label>
                <select
                    id="cr-branch-scope"
                    name="branch_id"
                    class="bs-cr-branch-select"
                    data-cr-auto-submit
                >
                    <option value="all" @selected($selectedBranchId === null)>
                        {{ $branchScope['scoped_branch_ids'] === null && $selectedBranchId === null ? 'Toàn hệ thống' : 'Tất cả chi nhánh được phân quyền' }}
                    </option>
                    @foreach ($branchScope['branches'] as $branch)
                        <option value="{{ $branch->id }}" @selected($selectedBranchId === $branch->id)>
                            {{ $branch->name }} ({{ $branch->code }})
                        </option>
                    @endforeach
                </select>
                <noscript>
                    <x-admin.button type="submit" variant="secondary" size="sm">Áp dụng</x-admin.button>
                </noscript>
            </form>
        </div>

        {{-- Biểu mẫu khoảng ngày tùy chọn --}}
        <form
            id="cr-custom-period-panel"
            method="GET"
            action="{{ route('admin.reports.commerce') }}"
            class="bs-cr-custom-panel"
            data-cr-custom-panel
            @if ($period !== 'custom') hidden @endif
        >
            <input type="hidden" name="period" value="custom">
            <input type="hidden" name="tab" value="{{ $activeTab }}">
            @if ($selectedBranchId !== null)
                <input type="hidden" name="branch_id" value="{{ $selectedBranchId }}">
            @endif

            <div class="bs-cr-custom-fields">
                <div class="bs-cr-custom-field">
                    <label for="cr-start-date" class="bs-cr-field-label">Từ ngày</label>
                    <input
                        id="cr-start-date"
                        type="date"
                        name="start_date"
                        value="{{ $periodData['start_date_input'] }}"
                        max="{{ now($periodData['timezone'])->toDateString() }}"
                        class="bs-cr-date-input"
                        required
                    >
                </div>
                <div class="bs-cr-custom-field">
                    <label for="cr-end-date" class="bs-cr-field-label">Đến ngày</label>
                    <input
                        id="cr-end-date"
                        type="date"
                        name="end_date"
                        value="{{ $periodData['end_date_input'] }}"
                        max="{{ now($periodData['timezone'])->toDateString() }}"
                        class="bs-cr-date-input"
                        required
                    >
                </div>
            </div>

            <div class="bs-cr-custom-actions">
                <x-admin.button type="submit" variant="primary" size="sm">
                    Áp dụng khoảng ngày
                </x-admin.button>
            </div>
        </form>
    </section>

    {{-- Ghi chú chuẩn hóa mốc thời gian báo cáo --}}
    <div class="bs-cr-semantics-note" role="note">
        <strong>Quy ước mốc thời gian:</strong>
        Doanh thu thực thu và Đối soát COD được ghi nhận theo <em>ngày xác nhận thu tiền thực tế</em>;
        Đơn hàng, Doanh số sản phẩm và Giá vốn FIFO theo <em>ngày đặt đơn</em>;
        Tồn kho luôn là <em>ảnh chụp tại thời điểm hiện tại</em> (không phụ thuộc bộ lọc ngày).
        Điều chuyển nội bộ không bao giờ tính là doanh thu.
    </div>

    {{-- ==================== 3. 7-TAB NAVIGATION BAR ==================== --}}
    <nav class="bs-cr-tabs bs-cr-no-print" aria-label="Phân hệ báo cáo kinh doanh">
        @foreach ($tabs as $tabKey => $tabLabel)
            <a
                href="{{ route('admin.reports.commerce', array_merge($baseFilterQuery, ['tab' => $tabKey])) }}"
                class="bs-cr-tab-link {{ $activeTab === $tabKey ? 'is-active' : '' }}"
                @if ($activeTab === $tabKey) aria-current="page" @endif
            >
                {{ $tabLabel }}
            </a>
        @endforeach
    </nav>

    {{-- ==================== TAB 1: TỔNG HỢP KINH DOANH ==================== --}}
    @if ($activeTab === 'overview')
        <section aria-labelledby="cr-overview-kpi-heading" class="bs-cr-section">
            <h2 id="cr-overview-kpi-heading" class="sr-only">Chỉ số tổng hợp kinh doanh</h2>

            <div class="bs-cr-kpi-grid bs-cr-kpi-grid-6">
                @php
                    $overviewKpis = [
                        [
                            'label' => 'Doanh thu thực thu',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['collected_revenue_vnd']),
                            'delta' => $kpiDeltas['collected_revenue'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['collected_revenue_vnd']),
                            'tone' => 'success',
                            'note' => 'Theo ngày xác nhận thu tiền (loại trừ hủy & hoàn)',
                        ],
                        [
                            'label' => 'Giá trị bán hoàn tất',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['net_completed_sales_vnd']),
                            'delta' => $kpiDeltas['net_completed_sales'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['net_completed_sales_vnd']),
                            'tone' => 'brand',
                            'note' => number_format($commerceSummary['completed_orders'], 0, ',', '.').' đơn hoàn tất trong kỳ',
                        ],
                        [
                            'label' => 'Giá vốn FIFO xác định',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['known_cost_cogs_vnd']),
                            'delta' => $kpiDeltas['known_cost_cogs'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['known_cost_cogs_vnd']),
                            'tone' => 'neutral',
                            'note' => 'Trên '.number_format($commerceSummary['known_cost_orders_count'], 0, ',', '.').' đơn đủ lô giá vốn FIFO',
                        ],
                        [
                            'label' => 'Lợi nhuận gộp (FIFO)',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['gross_profit_vnd']),
                            'delta' => $kpiDeltas['gross_profit'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['gross_profit_vnd']),
                            'tone' => $commerceSummary['gross_profit_vnd'] >= 0 ? 'success' : 'danger',
                            'note' => $commerceSummary['gross_margin_percent'] !== null
                                ? 'Biên lợi nhuận gộp '.$commerceSummary['gross_margin_percent'].'%'
                                : ($commerceSummary['unknown_cost_orders_count'] > 0
                                    ? 'Chưa tính được do thiếu giá vốn lô đầu kỳ'
                                    : 'Chưa có đơn đủ giá vốn FIFO trong kỳ'),
                        ],
                        [
                            'label' => 'COD chưa thu',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['unpaid_cod_value_vnd']),
                            'delta' => $kpiDeltas['unpaid_cod'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['unpaid_cod_value_vnd']),
                            'tone' => 'warning',
                            'note' => 'Chưa ghi nhận vào doanh thu thực thu',
                        ],
                        [
                            'label' => 'Giá trị hoàn tiền',
                            'value' => \App\Support\Formatters::formatVnd($commerceSummary['refunded_amount_vnd']),
                            'delta' => $kpiDeltas['refunded_amount'],
                            'prev' => \App\Support\Formatters::formatVnd($previousCommerceSummary['refunded_amount_vnd']),
                            'tone' => $commerceSummary['refunded_amount_vnd'] > 0 ? 'danger' : 'neutral',
                            'note' => 'Đã loại trừ khỏi doanh thu & lợi nhuận',
                        ],
                    ];
                @endphp

                @foreach ($overviewKpis as $kpi)
                    <article class="bs-cr-kpi-card bs-cr-kpi-tone-{{ $kpi['tone'] }}">
                        <div class="bs-cr-kpi-label">{{ $kpi['label'] }}</div>
                        <div class="bs-cr-kpi-value">{{ $kpi['value'] }}</div>
                        <div class="bs-cr-kpi-delta">
                            @if ($kpi['delta'] !== null)
                                <span class="bs-cr-delta-pill {{ $kpi['delta'] > 0 ? 'is-up' : ($kpi['delta'] < 0 ? 'is-down' : 'is-flat') }}">
                                    {{ $kpi['delta'] > 0 ? '+' : '' }}{{ number_format($kpi['delta'], 1, ',', '.') }}%
                                </span>
                                <span class="bs-cr-delta-prev">Kỳ trước: {{ $kpi['prev'] }}</span>
                            @else
                                <span class="bs-cr-delta-prev">Kỳ trước: {{ $kpi['prev'] }} (không tính %)</span>
                            @endif
                        </div>
                        <div class="bs-cr-kpi-note">{{ $kpi['note'] }}</div>
                    </article>
                @endforeach
            </div>

            {{-- Dải tóm tắt phụ gọn cho Tổng đơn hàng & AOV (tránh thẻ đơn lẻ bị đẩy xuống hàng 2) --}}
            <div class="bs-cr-secondary-strip" aria-label="Tóm tắt quy mô đơn hàng và AOV">
                <div class="bs-cr-secondary-item">
                    <span class="bs-cr-secondary-label">Tổng đơn hàng trong kỳ</span>
                    <span class="bs-cr-secondary-value">{{ number_format($commerceSummary['total_orders'], 0, ',', '.') }} đơn</span>
                    @if ($kpiDeltas['total_orders'] !== null)
                        <span class="bs-cr-delta-pill {{ $kpiDeltas['total_orders'] > 0 ? 'is-up' : ($kpiDeltas['total_orders'] < 0 ? 'is-down' : 'is-flat') }}">
                            {{ $kpiDeltas['total_orders'] > 0 ? '+' : '' }}{{ number_format($kpiDeltas['total_orders'], 1, ',', '.') }}%
                        </span>
                    @else
                        <span class="bs-cr-delta-prev">Kỳ trước: {{ number_format($previousCommerceSummary['total_orders'], 0, ',', '.') }} đơn</span>
                    @endif
                </div>
                <div class="bs-cr-secondary-divider" aria-hidden="true"></div>
                <div class="bs-cr-secondary-item">
                    <span class="bs-cr-secondary-label">Giá trị đơn hoàn tất TB (AOV)</span>
                    <span class="bs-cr-secondary-value">{{ \App\Support\Formatters::formatVnd($commerceSummary['average_completed_order_value_vnd']) }}</span>
                </div>
                <div class="bs-cr-secondary-divider" aria-hidden="true"></div>
                <div class="bs-cr-secondary-item">
                    <span class="bs-cr-secondary-label">Tỷ lệ hoàn tất đơn</span>
                    @php
                        $completionPct = $commerceSummary['total_orders'] > 0
                            ? round(($commerceSummary['completed_orders'] / $commerceSummary['total_orders']) * 100, 1)
                            : null;
                    @endphp
                    <span class="bs-cr-secondary-value">
                        {{ $completionPct !== null ? number_format($completionPct, 1, ',', '.').'%' : 'Chưa có đơn' }}
                    </span>
                </div>
            </div>
        </section>

        {{-- Cảnh báo minh bạch giá vốn nếu có đơn chưa xác định giá vốn --}}
        @if ($commerceSummary['unknown_cost_orders_count'] > 0)
            <div class="bs-cr-warning-banner" role="status">
                <strong>Cảnh báo minh bạch giá vốn FIFO:</strong>
                Có <strong>{{ number_format($commerceSummary['unknown_cost_orders_count'], 0, ',', '.') }}</strong> đơn hàng đã thanh toán/hoàn tất
                (tổng giá trị {{ \App\Support\Formatters::formatVnd($commerceSummary['unknown_cost_revenue_vnd']) }})
                sử dụng lô tồn đầu kỳ chưa xác định giá vốn. Các đơn này được <strong>loại trừ hoàn toàn khỏi lợi nhuận gộp</strong> để đảm bảo số liệu trung thực.
            </div>
        @endif

        {{-- Lưới biểu đồ gọn song song (Desktop: ~62% Xu hướng | ~38% Phân bổ trạng thái đơn hàng) --}}
        <div class="bs-cr-overview-charts">
            {{-- Biểu đồ xu hướng SVG (Doanh thu thực thu & Lợi nhuận gộp FIFO) --}}
            <x-admin.content-card title="Xu hướng Doanh thu thực thu và Lợi nhuận gộp" heading-id="cr-trend-heading" class="bs-cr-chart-card">
                <x-slot:headerActions>
                    <span class="bs-cr-chip">{{ $trendSeries['granularity_label'] ?? 'Theo ngày' }}</span>
                </x-slot:headerActions>

                <div class="bs-ad-card-body bs-cr-chart-card-body">
                    @if (! ($trendSeries['has_financial_data'] ?? false))
                        <div class="bs-cr-chart-empty" role="status">
                            <p class="bs-cr-chart-empty-title">Chưa phát sinh doanh thu trong kỳ báo cáo.</p>
                            <p class="bs-cr-chart-empty-desc">
                                @if ($commerceSummary['unknown_cost_orders_count'] > 0)
                                    Các đơn trong kỳ chưa có giá vốn lô đầu kỳ xác định nên không thể tính lợi nhuận gộp.
                                @else
                                    Thử mở rộng khoảng ngày hoặc chọn phạm vi toàn hệ thống để xem xu hướng doanh thu và lợi nhuận.
                                @endif
                            </p>
                        </div>
                    @else
                        @php
                            $yAxis = $trendSeries['y_axis'] ?? ['min' => 0, 'max' => 1, 'span' => 1, 'ticks' => []];
                            $axisMin = (int) $yAxis['min'];
                            $axisMax = (int) $yAxis['max'];
                            $axisSpan = max(1, (int) $yAxis['span']);
                            $yTicks = $yAxis['ticks'] ?? [];

                            $svgW = 640;
                            $svgH = 220;
                            $padL = 56;
                            $padR = 16;
                            $padT = 14;
                            $padB = 34;
                            $plotW = $svgW - $padL - $padR;
                            $plotH = $svgH - $padT - $padB;

                            $valueToY = static function (int $val) use ($padT, $plotH, $axisMin, $axisSpan): float {
                                $ratio = ($val - $axisMin) / $axisSpan;

                                return round($padT + $plotH - ($ratio * $plotH), 1);
                            };

                            $stepX = $pointCount > 1 ? $plotW / ($pointCount - 1) : 0;
                            $revCoords = [];
                            $profitCoords = [];
                            foreach ($trendPoints as $idx => $pt) {
                                $x = $pointCount > 1 ? round($padL + ($idx * $stepX), 1) : round($padL + ($plotW / 2), 1);
                                $revVal = (int) $pt['collected_revenue_vnd'];
                                $profVal = (int) $pt['known_gross_profit_vnd'];
                                $revCoords[] = [$x, $valueToY($revVal)];
                                $profitCoords[] = [$x, $valueToY($profVal)];
                            }
                            $revPolyline = implode(' ', array_map(static fn ($c) => $c[0].','.$c[1], $revCoords));
                            $profitPolyline = implode(' ', array_map(static fn ($c) => $c[0].','.$c[1], $profitCoords));

                            $maxVisibleLabels = $pointCount <= 7 ? $pointCount : ($pointCount <= 14 ? 7 : 6);
                            $labelStep = max(1, (int) ceil(($pointCount - 1) / max(1, $maxVisibleLabels - 1)));
                            $pointRadius = $pointCount > 20 ? 3.2 : 4.2;
                            $zeroY = $axisMin < 0 && $axisMax > 0 ? $valueToY(0) : null;
                        @endphp

                        <div class="bs-cr-chart-legend" aria-label="Chú giải biểu đồ">
                            <span class="bs-cr-legend-item">
                                <span class="bs-cr-legend-dot bs-cr-dot-brand" aria-hidden="true"></span>
                                Doanh thu thực thu
                            </span>
                            <span class="bs-cr-legend-item">
                                <span class="bs-cr-legend-dot bs-cr-dot-profit" aria-hidden="true"></span>
                                Lợi nhuận gộp (FIFO xác định)
                            </span>
                        </div>

                        <div class="bs-cr-chart-stage" data-cr-chart-stage>
                            <div class="bs-cr-chart-tooltip" data-cr-chart-tooltip role="status" aria-live="polite" hidden></div>
                            <svg
                                viewBox="0 0 {{ $svgW }} {{ $svgH }}"
                                class="bs-cr-svg-chart"
                                preserveAspectRatio="xMidYMid meet"
                                role="img"
                                aria-label="Biểu đồ xu hướng doanh thu thực thu và lợi nhuận gộp {{ $trendSeries['granularity_label'] ?? '' }}"
                            >
                                @foreach ($yTicks as $tick)
                                    @php
                                        $gy = $valueToY((int) $tick['value']);
                                    @endphp
                                    <line x1="{{ $padL }}" y1="{{ $gy }}" x2="{{ $svgW - $padR }}" y2="{{ $gy }}" class="bs-cr-grid-line" />
                                    <text x="{{ $padL - 8 }}" y="{{ $gy + 4 }}" text-anchor="end" class="bs-cr-axis-label">
                                        {{ $tick['label'] }}
                                    </text>
                                @endforeach

                                @if ($zeroY !== null)
                                    <line x1="{{ $padL }}" y1="{{ $zeroY }}" x2="{{ $svgW - $padR }}" y2="{{ $zeroY }}" class="bs-cr-zero-line" />
                                @endif

                                @if ($pointCount > 1)
                                    <polyline points="{{ $revPolyline }}" class="bs-cr-line-revenue" />
                                    <polyline points="{{ $profitPolyline }}" class="bs-cr-line-profit" />
                                @endif

                                @foreach ($trendPoints as $idx => $pt)
                                    @php
                                        [$px, $pyRev] = $revCoords[$idx];
                                        [, $pyProf] = $profitCoords[$idx];
                                        $showLabel = $idx === 0 || $idx === $pointCount - 1 || ($idx % $labelStep === 0 && ($pointCount - 1 - $idx) >= max(1, (int) floor($labelStep * 0.6)));
                                        $anchor = $idx === 0 ? 'start' : ($idx === $pointCount - 1 ? 'end' : 'middle');
                                    @endphp
                                    <circle
                                        cx="{{ $px }}"
                                        cy="{{ $pyProf }}"
                                        r="{{ max(2.5, $pointRadius - 0.8) }}"
                                        class="bs-cr-point-profit"
                                        aria-hidden="true"
                                    />
                                    <circle
                                        cx="{{ $px }}"
                                        cy="{{ $pyRev }}"
                                        r="{{ $pointRadius }}"
                                        class="bs-cr-point-revenue"
                                        aria-hidden="true"
                                    />
                                    <circle
                                        cx="{{ $px }}"
                                        cy="{{ $pyRev }}"
                                        r="10"
                                        class="bs-cr-point-hit"
                                        tabindex="0"
                                        data-cr-chart-point
                                        data-tooltip-title="{{ $pt['full_label'] }}"
                                        data-tooltip-primary="Thực thu: {{ \App\Support\Formatters::formatVnd((int) $pt['collected_revenue_vnd']) }}"
                                        data-tooltip-secondary="Lợi nhuận gộp: {{ \App\Support\Formatters::formatVnd((int) $pt['known_gross_profit_vnd']) }}"
                                        data-tooltip-extra="Đơn đặt mới: {{ $pt['orders_count'] }} · Giá vốn FIFO: {{ \App\Support\Formatters::formatVnd((int) $pt['known_cogs_vnd']) }}"
                                    />
                                    @if ($showLabel)
                                        <text x="{{ $px }}" y="{{ $svgH - 10 }}" text-anchor="{{ $anchor }}" class="bs-cr-axis-label">
                                            {{ $pt['label'] }}
                                        </text>
                                    @endif
                                @endforeach
                            </svg>
                        </div>
                    @endif
                </div>
            </x-admin.content-card>

            {{-- Phân bổ trạng thái đơn hàng dạng biểu đồ Donut gọn + chú giải --}}
            <x-admin.content-card title="Phân bổ trạng thái đơn hàng" heading-id="cr-order-status-heading" class="bs-cr-chart-card">
                <x-slot:headerActions>
                    <span class="bs-cr-chip">{{ number_format($commerceSummary['total_orders'], 0, ',', '.') }} đơn</span>
                </x-slot:headerActions>

                <div class="bs-ad-card-body bs-cr-chart-card-body">
                    @php
                        $statusRows = $commerceSummary['status_distribution'] ?? [];
                        $totalStatusOrders = (int) ($commerceSummary['total_orders'] ?? 0);
                        $statusPalette = [
                            'completed' => '#15803D',
                            'delivered' => '#1E4D3B',
                            'shipping' => '#2563EB',
                            'processing' => '#0284C7',
                            'confirmed' => '#0D9488',
                            'pending_confirmation' => '#D97706',
                            'delivery_failed' => '#EA580C',
                            'cancelled' => '#DC2626',
                        ];
                        $nonZeroStatuses = array_values(array_filter(
                            $statusRows,
                            static fn (array $st): bool => (int) ($st['count'] ?? 0) > 0
                        ));
                        $donutRadius = 56;
                        $donutCircumference = 2 * M_PI * $donutRadius;
                        $cumulativeOffset = 0.0;
                    @endphp

                    @if ($totalStatusOrders <= 0 || $nonZeroStatuses === [])
                        <div class="bs-cr-chart-empty" role="status">
                            <p class="bs-cr-chart-empty-title">Chưa có đơn hàng trong kỳ báo cáo.</p>
                            <p class="bs-cr-chart-empty-desc">Khi phát sinh đơn hàng mới, tỷ trọng theo từng trạng thái sẽ hiển thị tại đây.</p>
                        </div>
                    @else
                        <div class="bs-cr-donut-layout">
                            <div class="bs-cr-donut-wrap">
                                <svg
                                    viewBox="0 0 160 160"
                                    class="bs-cr-donut-svg"
                                    role="img"
                                    aria-label="Biểu đồ tròn phân bổ {{ $totalStatusOrders }} đơn hàng theo trạng thái"
                                >
                                    <circle cx="80" cy="80" r="{{ $donutRadius }}" class="bs-cr-donut-track" />
                                    @foreach ($nonZeroStatuses as $seg)
                                        @php
                                            $segCount = (int) $seg['count'];
                                            $segFraction = $segCount / $totalStatusOrders;
                                            $segLength = round($segFraction * $donutCircumference, 2);
                                            $segColor = $statusPalette[$seg['status']] ?? '#6E6E73';
                                            $dashOffset = round(-$cumulativeOffset, 2);
                                            $cumulativeOffset += $segLength;
                                        @endphp
                                        <circle
                                            cx="80"
                                            cy="80"
                                            r="{{ $donutRadius }}"
                                            fill="none"
                                            stroke="{{ $segColor }}"
                                            stroke-width="18"
                                            stroke-dasharray="{{ $segLength }} {{ round($donutCircumference, 2) }}"
                                            stroke-dashoffset="{{ $dashOffset }}"
                                            transform="rotate(-90 80 80)"
                                        >
                                            <title>{{ $seg['label'] }}: {{ number_format($segCount, 0, ',', '.') }} đơn ({{ number_format($seg['share_percent'], 1, ',', '.') }}%)</title>
                                        </circle>
                                    @endforeach
                                    <text x="80" y="76" text-anchor="middle" class="bs-cr-donut-total">
                                        {{ number_format($totalStatusOrders, 0, ',', '.') }}
                                    </text>
                                    <text x="80" y="94" text-anchor="middle" class="bs-cr-donut-sub">
                                        đơn hàng
                                    </text>
                                </svg>
                            </div>

                            <ul class="bs-cr-donut-legend" role="list">
                                @foreach ($nonZeroStatuses as $seg)
                                    @php
                                        $segColor = $statusPalette[$seg['status']] ?? '#6E6E73';
                                    @endphp
                                    <li class="bs-cr-donut-legend-item">
                                        <span class="bs-cr-donut-swatch" style="background-color: {{ $segColor }}" aria-hidden="true"></span>
                                        <span class="bs-cr-donut-name">{{ $seg['label'] }}</span>
                                        <span class="bs-cr-donut-metric">
                                            <strong>{{ number_format($seg['count'], 0, ',', '.') }}</strong>
                                            <span>({{ number_format($seg['share_percent'], 1, ',', '.') }}%)</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>

                        <details class="bs-cr-status-details">
                            <summary class="bs-cr-status-summary">Xem bảng chi tiết tất cả trạng thái ({{ count($statusRows) }})</summary>
                            <div class="bs-cr-status-mini-wrap">
                                <table class="bs-cr-status-mini-table">
                                    <thead>
                                        <tr>
                                            <th>Trạng thái</th>
                                            <th class="text-right">Số đơn</th>
                                            <th class="text-right">Tỷ trọng</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($statusRows as $st)
                                            <tr>
                                                <td>{{ $st['label'] }}</td>
                                                <td class="text-right font-semibold">{{ number_format($st['count'], 0, ',', '.') }}</td>
                                                <td class="text-right">{{ number_format($st['share_percent'], 1, ',', '.') }}%</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </details>
                    @endif
                </div>
            </x-admin.content-card>
        </div>

    {{-- ==================== TAB 2: BÁN HÀNG VÀ SẢN PHẨM ==================== --}}
    @elseif ($activeTab === 'sales')
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-compact">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Tổng số cuốn sách in đã bán</div>
                <div class="bs-cr-kpi-value">{{ number_format($salesAnalytics['total_units_sold'], 0, ',', '.') }} cuốn</div>
                <div class="bs-cr-kpi-note">Đơn đã thanh toán / hoàn tất (không tính đơn hủy, giao thất bại, hoàn tiền)</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">Doanh thu hàng hóa (sách in)</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($salesAnalytics['total_product_revenue_vnd']) }}</div>
                <div class="bs-cr-kpi-note">Không bao gồm phí vận chuyển và điều chuyển nội bộ</div>
            </article>
        </div>

        <x-admin.content-card title="Top phiên bản sách in bán chạy trong kỳ" heading-id="cr-top-books-heading">
            @if ($salesAnalytics['products'] === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có dữ liệu bán sách trong kỳ"
                        description="Chưa có đơn hàng đã thanh toán hoặc hoàn tất nào chứa phiên bản sách in trong phạm vi bộ lọc hiện tại."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Sách và Phiên bản</th>
                            <th>SKU</th>
                            <th class="text-right">SL bán</th>
                            <th class="text-right">Doanh thu</th>
                            <th class="text-right">Giá vốn FIFO</th>
                            <th class="text-right">Lợi nhuận gộp</th>
                            <th class="text-right">Tồn khả dụng</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($salesAnalytics['products'] as $item)
                        <tr>
                            <td>
                                <a href="{{ $item['admin_url'] }}" class="bs-cr-row-link">{{ $item['title'] }}</a>
                                <div class="bs-cr-row-meta">{{ $item['edition_label'] }} · {{ $item['orders_count'] }} đơn</div>
                            </td>
                            <td><span class="bs-cr-mono">{{ $item['sku'] !== '' ? $item['sku'] : '—' }}</span></td>
                            <td class="text-right font-semibold">{{ number_format($item['units_sold'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($item['revenue_vnd']) }}</td>
                            <td class="text-right">
                                @if ($item['known_cogs_vnd'] !== null)
                                    {{ \App\Support\Formatters::formatVnd($item['known_cogs_vnd']) }}
                                @else
                                    <span class="bs-cr-muted">Chưa rõ vốn</span>
                                @endif
                            </td>
                            <td class="text-right">
                                @if ($item['gross_profit_vnd'] !== null)
                                    <span class="{{ $item['gross_profit_vnd'] >= 0 ? 'bs-cr-text-success' : 'bs-cr-text-danger' }} font-semibold">
                                        {{ \App\Support\Formatters::formatVnd($item['gross_profit_vnd']) }}
                                    </span>
                                @else
                                    <span class="bs-cr-muted">Tách riêng</span>
                                @endif
                            </td>
                            <td class="text-right">
                                <span class="{{ $item['available_stock'] <= 0 ? 'bs-cr-text-danger font-semibold' : '' }}">
                                    {{ number_format($item['available_stock'], 0, ',', '.') }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

        <x-admin.content-card title="Doanh số theo Danh mục sách" heading-id="cr-sales-category-heading">
            @if ($salesAnalytics['categories'] === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có dữ liệu doanh số theo danh mục"
                        description="Chưa có sách thuộc danh mục nào phát sinh đơn hoàn tất/đã thanh toán trong kỳ."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Danh mục</th>
                            <th class="text-right">Đầu sách bán được</th>
                            <th class="text-right">Số đơn</th>
                            <th class="text-right">Số lượng bán</th>
                            <th class="text-right">Doanh thu ghi nhận</th>
                            <th class="text-right">Tỷ trọng ước tính</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($salesAnalytics['categories'] as $cat)
                        <tr>
                            <td class="font-medium">{{ $cat['category_name'] }}</td>
                            <td class="text-right">{{ number_format($cat['books_count'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ number_format($cat['orders_count'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ number_format($cat['units_sold'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($cat['revenue_vnd']) }}</td>
                            <td class="text-right">{{ number_format($cat['share_percent'], 1, ',', '.') }}%</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
                <div class="bs-ad-card-body">
                    <p class="bs-cr-footnote">
                        Lưu ý: Một đầu sách có thể được gắn nhiều danh mục, vì vậy tổng doanh thu cộng gộp giữa các dòng danh mục có thể lớn hơn tổng doanh thu toàn kỳ.
                    </p>
                </div>
            @endif
        </x-admin.content-card>

    {{-- ==================== TAB 3: HIỆU QUẢ CHI NHÁNH ==================== --}}
    @elseif ($activeTab === 'branches')
        <x-admin.content-card title="So sánh doanh thu thực thu giữa các chi nhánh" heading-id="cr-branch-chart-heading">
            <div class="bs-ad-card-body">
                @php
                    $maxBranchRev = 0;
                    foreach ($branchPerformance as $bp) {
                        $maxBranchRev = max($maxBranchRev, (int) $bp['collected_revenue_vnd']);
                    }
                @endphp

                @if ($branchPerformance === [] || $maxBranchRev === 0)
                    <x-admin.empty-state
                        title="Chưa có doanh thu thực thu theo chi nhánh trong kỳ"
                        description="Biểu đồ so sánh sẽ hiển thị tự động khi phát sinh giao dịch đã xác nhận thu tiền."
                    />
                @else
                    <div class="bs-cr-hbar-list" role="list" aria-label="Biểu đồ thanh ngang so sánh doanh thu chi nhánh">
                        @foreach ($branchPerformance as $bp)
                            @php
                                $barPct = $maxBranchRev > 0 ? round(($bp['collected_revenue_vnd'] / $maxBranchRev) * 100, 1) : 0;
                            @endphp
                            <div class="bs-cr-hbar-row" role="listitem">
                                <div class="bs-cr-hbar-header">
                                    <span class="bs-cr-hbar-name">{{ $bp['branch_name'] }} <span class="bs-cr-muted">({{ $bp['branch_code'] }})</span></span>
                                    <span class="bs-cr-hbar-val">{{ \App\Support\Formatters::formatVnd($bp['collected_revenue_vnd']) }} ({{ number_format($bp['revenue_share_percent'], 1, ',', '.') }}%)</span>
                                </div>
                                <svg viewBox="0 0 100 6" preserveAspectRatio="none" class="bs-cr-hbar-svg" aria-hidden="true">
                                    <rect x="0" y="0" width="100" height="6" rx="3" class="bs-cr-hbar-track" />
                                    <rect x="0" y="0" width="{{ $barPct }}" height="6" rx="3" class="bs-cr-hbar-fill" />
                                </svg>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-admin.content-card>

        <x-admin.content-card title="Bảng hiệu quả hoạt động theo chi nhánh được phân quyền" heading-id="cr-branch-table-heading">
            @if ($branchPerformance === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Không có chi nhánh nào trong phạm vi hiển thị"
                        description="Kiểm tra lại phân quyền chi nhánh hoặc bộ lọc đang chọn."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Chi nhánh</th>
                            <th class="text-right">Số đơn</th>
                            <th class="text-right">Doanh thu hoàn tất</th>
                            <th class="text-right">Thực thu kỳ</th>
                            <th class="text-right">COD chưa thu</th>
                            <th class="text-right">Tỷ lệ hoàn tất</th>
                            <th class="text-right">Tồn kho hiện tại</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($branchPerformance as $bp)
                        <tr>
                            <td>
                                <div class="font-semibold">{{ $bp['branch_name'] }}</div>
                                <div class="bs-cr-row-meta">{{ $bp['branch_code'] }} · {{ $bp['branch_type_label'] }}</div>
                            </td>
                            <td class="text-right">{{ number_format($bp['orders_count'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($bp['net_completed_sales_vnd']) }}</td>
                            <td class="text-right font-semibold bs-cr-text-success">{{ \App\Support\Formatters::formatVnd($bp['collected_revenue_vnd']) }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($bp['unpaid_cod_vnd']) }}</td>
                            <td class="text-right">
                                {{ $bp['completion_rate_percent'] !== null ? number_format($bp['completion_rate_percent'], 1, ',', '.').'%' : '—' }}
                            </td>
                            <td class="text-right font-medium">{{ number_format($bp['current_available_units'], 0, ',', '.') }} cuốn</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

    {{-- ==================== TAB 4: THANH TOÁN VÀ ĐỐI SOÁT COD ==================== --}}
    @elseif ($activeTab === 'payments')
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">COD đã thu trong kỳ</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($paymentBreakdown['cod']['collected_vnd']) }}</div>
                <div class="bs-cr-kpi-note">{{ number_format($paymentBreakdown['cod']['collected_count'], 0, ',', '.') }} giao dịch đã xác nhận thu tiền</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">COD đã đối soát</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($paymentBreakdown['cod']['reconciled_vnd']) }}</div>
                <div class="bs-cr-kpi-note">{{ number_format($paymentBreakdown['cod']['reconciled_count'], 0, ',', '.') }} giao dịch đã chốt sổ</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-warning">
                <div class="bs-cr-kpi-label">COD chờ đối soát / Chưa thu</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($paymentBreakdown['cod']['unreconciled_vnd']) }}</div>
                <div class="bs-cr-kpi-note">
                    Chờ đối soát: {{ $paymentBreakdown['cod']['unreconciled_count'] }} · Chưa thu: {{ \App\Support\Formatters::formatVnd($paymentBreakdown['cod']['pending_vnd']) }}
                </div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Hóa đơn thương mại &amp; Hoàn tiền</div>
                <div class="bs-cr-kpi-value">{{ number_format($paymentBreakdown['invoices']['issued_count'], 0, ',', '.') }} phát hành</div>
                <div class="bs-cr-kpi-note">
                    Hủy: {{ $paymentBreakdown['invoices']['cancelled_count'] }} · Hoàn tiền: {{ \App\Support\Formatters::formatVnd($paymentBreakdown['refunds']['amount_vnd']) }}
                </div>
            </article>
        </div>

        <div class="bs-cr-two-col">
            <x-admin.content-card title="Giao dịch theo Phương thức thanh toán" heading-id="cr-pay-method-heading">
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Phương thức</th>
                            <th class="text-right">Số giao dịch</th>
                            <th class="text-right">Dự kiến thu</th>
                            <th class="text-right">Thực thu</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($paymentBreakdown['by_method'] as $m)
                        <tr>
                            <td class="font-medium">{{ $m['label'] }}</td>
                            <td class="text-right">{{ number_format($m['tx_count'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($m['expected_vnd']) }}</td>
                            <td class="text-right font-semibold bs-cr-text-success">{{ \App\Support\Formatters::formatVnd($m['paid_vnd']) }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            </x-admin.content-card>

            <x-admin.content-card title="Giao dịch theo Trạng thái thanh toán" heading-id="cr-pay-status-heading">
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Trạng thái</th>
                            <th class="text-right">Số giao dịch</th>
                            <th class="text-right">Tổng giá trị</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($paymentBreakdown['by_status'] as $s)
                        <tr>
                            <td><x-admin.status-badge :variant="$s['variant']">{{ $s['label'] }}</x-admin.status-badge></td>
                            <td class="text-right">{{ number_format($s['tx_count'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($s['amount_vnd']) }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            </x-admin.content-card>
        </div>

        <x-admin.content-card title="Tổng hợp Hóa đơn thương mại trong kỳ" heading-id="cr-invoices-heading">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>Loại trạng thái hóa đơn</th>
                        <th class="text-right">Số lượng</th>
                        <th class="text-right">Tổng giá trị</th>
                    </tr>
                </x-slot:head>
                <tr>
                    <td><x-admin.status-badge variant="success">Đã phát hành</x-admin.status-badge></td>
                    <td class="text-right font-semibold">{{ number_format($paymentBreakdown['invoices']['issued_count'], 0, ',', '.') }}</td>
                    <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($paymentBreakdown['invoices']['issued_value_vnd']) }}</td>
                </tr>
                <tr>
                    <td><x-admin.status-badge variant="danger">Đã hủy</x-admin.status-badge></td>
                    <td class="text-right">{{ number_format($paymentBreakdown['invoices']['cancelled_count'], 0, ',', '.') }}</td>
                    <td class="text-right">{{ \App\Support\Formatters::formatVnd($paymentBreakdown['invoices']['cancelled_value_vnd']) }}</td>
                </tr>
            </x-admin.data-table>
        </x-admin.content-card>

    {{-- ==================== TAB 5: TỒN KHO VÀ GIÁ VỐN ==================== --}}
    @elseif ($activeTab === 'inventory')
        <div class="bs-cr-snapshot-banner" role="note">
            <strong>Tồn kho hiện tại (không phụ thuộc bộ lọc ngày):</strong>
            Toàn bộ số liệu tồn kho, định giá FIFO và danh sách hết hàng / tồn thấp dưới đây phản ánh đúng trạng thái thực tế ngay tại thời điểm truy cập.
        </div>

        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Kho trung tâm (khả dụng)</div>
                <div class="bs-cr-kpi-value">{{ number_format($stockReport['central_units'], 0, ',', '.') }} cuốn</div>
                <div class="bs-cr-kpi-note">Đang giữ chỗ toàn phạm vi: {{ number_format($stockReport['reserved_units'], 0, ',', '.') }} cuốn</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Chi nhánh bán lẻ (khả dụng)</div>
                <div class="bs-cr-kpi-value">{{ number_format($stockReport['retail_units_total'], 0, ',', '.') }} cuốn</div>
                <div class="bs-cr-kpi-note">Đang điều chuyển nội bộ: {{ number_format($stockReport['in_transit_units'], 0, ',', '.') }} cuốn (0₫ doanh thu)</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">Giá trị tồn kho FIFO xác định</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($stockReport['known_inventory_value_vnd']) }}</div>
                <div class="bs-cr-kpi-note">Tính theo đơn giá nhập của từng lô tồn kho còn lại</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-warning">
                <div class="bs-cr-kpi-label">Cảnh báo tồn thấp / Hết hàng</div>
                <div class="bs-cr-kpi-value">{{ number_format($stockReport['out_of_stock_editions_count'], 0, ',', '.') }} hết · {{ number_format($stockReport['low_stock_editions_count'], 0, ',', '.') }} thấp</div>
                <div class="bs-cr-kpi-note">Chưa phân bổ đầu kỳ: {{ number_format($stockReport['unallocated_opening_units'], 0, ',', '.') }} cuốn</div>
            </article>
        </div>

        @if ($stockReport['unknown_cost_units'] > 0 || $stockReport['unallocated_opening_units'] > 0)
            <div class="bs-cr-warning-banner" role="status">
                <strong>Cảnh báo lô tồn đầu kỳ / chưa rõ giá vốn:</strong>
                Hiện có <strong>{{ number_format($stockReport['unknown_cost_units'], 0, ',', '.') }}</strong> cuốn chưa có đơn giá vốn FIFO
                và <strong>{{ number_format($stockReport['unallocated_opening_units'], 0, ',', '.') }}</strong> cuốn tồn đầu kỳ chưa phân bổ chi nhánh.
                Cần bổ sung phân bổ lô để đảm bảo định giá tồn kho và lợi nhuận gộp chính xác.
            </div>
        @endif

        <x-admin.content-card title="Tồn kho và định giá FIFO theo địa điểm" heading-id="cr-inv-branch-heading">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>Địa điểm</th>
                        <th>Loại hình</th>
                        <th class="text-right">Khả dụng</th>
                        <th class="text-right">Đang giữ chỗ</th>
                        <th class="text-right">Tổng tồn lô</th>
                        <th class="text-right">Giá trị FIFO xác định</th>
                        <th class="text-right">SL chưa rõ vốn</th>
                    </tr>
                </x-slot:head>
                @forelse ($stockReport['branch_rows'] as $row)
                    <tr>
                        <td>
                            <div class="font-semibold">{{ $row['branch']->name }}</div>
                            <div class="bs-cr-row-meta">{{ $row['branch']->code }}</div>
                        </td>
                        <td>{{ $row['branch']->type->label() }}</td>
                        <td class="text-right font-semibold">{{ number_format($row['available_units'], 0, ',', '.') }}</td>
                        <td class="text-right">{{ number_format($row['reserved_units'], 0, ',', '.') }}</td>
                        <td class="text-right">{{ number_format($row['on_hand_units'], 0, ',', '.') }}</td>
                        <td class="text-right font-medium">{{ \App\Support\Formatters::formatVnd($row['known_value_vnd']) }}</td>
                        <td class="text-right">{{ number_format($row['unknown_cost_units'], 0, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center bs-cr-muted">Chưa có dữ liệu tồn kho trong phạm vi chi nhánh hiện tại.</td>
                    </tr>
                @endforelse
            </x-admin.data-table>
        </x-admin.content-card>

        <x-admin.content-card title="Phiên bản sách in hết hàng và tồn thấp (≤ 5 cuốn)" heading-id="cr-inv-lowstock-heading">
            @if ($inventoryHealth === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Tình trạng tồn kho ổn định"
                        description="Hiện không có phiên bản sách in đang bán nào ở ngưỡng hết hàng hoặc tồn thấp."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Sách và Phiên bản</th>
                            <th>SKU</th>
                            <th class="text-right">Khả dụng</th>
                            <th class="text-right">Đang giữ chỗ</th>
                            <th>Tình trạng</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($inventoryHealth as $ed)
                        <tr>
                            <td>
                                <a href="{{ $ed['admin_url'] }}" class="bs-cr-row-link">{{ $ed['title'] }}</a>
                                <div class="bs-cr-row-meta">{{ $ed['edition_label'] }}</div>
                            </td>
                            <td><span class="bs-cr-mono">{{ $ed['sku'] !== '' ? $ed['sku'] : '—' }}</span></td>
                            <td class="text-right font-semibold">{{ number_format($ed['available_units'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ number_format($ed['reserved_units'], 0, ',', '.') }}</td>
                            <td>
                                @if ($ed['is_out_of_stock'])
                                    <x-admin.status-badge variant="danger">Hết hàng</x-admin.status-badge>
                                @else
                                    <x-admin.status-badge variant="warning">Tồn thấp</x-admin.status-badge>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

    {{-- ==================== TAB 6: THU MUA VÀ NHÀ CUNG CẤP ==================== --}}
    @elseif ($activeTab === 'procurement' && $canViewProcurement)
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Đơn đặt mua (PO) tạo trong kỳ</div>
                <div class="bs-cr-kpi-value">{{ number_format($procurementAnalytics['period_po_count'], 0, ',', '.') }}</div>
                <div class="bs-cr-kpi-note">Tổng giá trị (trừ PO hủy): {{ \App\Support\Formatters::formatVnd($procurementAnalytics['period_po_value_vnd']) }}</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">Giá trị hàng thực nhập trong kỳ</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($procurementAnalytics['received_value_vnd']) }}</div>
                <div class="bs-cr-kpi-note">{{ number_format($procurementAnalytics['received_units'], 0, ',', '.') }} cuốn qua {{ number_format($procurementAnalytics['goods_receipts_count'], 0, ',', '.') }} phiếu nhập</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Tổng PO lũy kế toàn hệ thống</div>
                <div class="bs-cr-kpi-value">{{ number_format($procurementReport['total_po_count'], 0, ',', '.') }}</div>
                <div class="bs-cr-kpi-note">Đã nhập kho (một phần/đủ): {{ number_format($procurementReport['received_po_count'], 0, ',', '.') }}</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Tổng giá trị thực nhập lũy kế</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd($procurementReport['received_po_value_vnd']) }}</div>
                <div class="bs-cr-kpi-note">Ghi nhận tại Kho trung tâm theo lô FIFO</div>
            </article>
        </div>

        <x-admin.content-card title="Đơn đặt mua (PO) theo trạng thái trong kỳ" heading-id="cr-po-status-heading">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>Trạng thái PO</th>
                        <th class="text-right">Số đơn PO</th>
                        <th class="text-right">Tổng giá trị PO</th>
                    </tr>
                </x-slot:head>
                @foreach ($procurementAnalytics['status_breakdown'] as $st)
                    <tr>
                        <td><x-admin.status-badge :variant="$st['variant']">{{ $st['label'] }}</x-admin.status-badge></td>
                        <td class="text-right font-semibold">{{ number_format($st['count'], 0, ',', '.') }}</td>
                        <td class="text-right">{{ \App\Support\Formatters::formatVnd($st['value_vnd']) }}</td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        </x-admin.content-card>

        <x-admin.content-card title="Nhà cung cấp nổi bật trong kỳ" heading-id="cr-suppliers-heading">
            @if ($procurementAnalytics['supplier_rows'] === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có dữ liệu nhà cung cấp"
                        description="Chưa có nhà cung cấp hoặc đơn đặt mua nào được ghi nhận."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Nhà cung cấp</th>
                            <th class="text-right">Số PO trong kỳ</th>
                            <th class="text-right">SL đặt mua</th>
                            <th class="text-right">SL thực nhập</th>
                            <th class="text-right">Giá trị thực nhập</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($procurementAnalytics['supplier_rows'] as $sup)
                        <tr>
                            <td>
                                <div class="font-semibold">{{ $sup['name'] }}</div>
                                <div class="bs-cr-row-meta">{{ $sup['code'] }}</div>
                            </td>
                            <td class="text-right">{{ number_format($sup['po_count'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ number_format($sup['ordered_units'], 0, ',', '.') }}</td>
                            <td class="text-right">{{ number_format($sup['received_units'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($sup['received_value_vnd']) }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

        <x-admin.content-card title="Phiếu nhập kho (Goods Receipts) gần đây trong kỳ" heading-id="cr-receipts-heading">
            @if ($procurementAnalytics['recent_receipts'] === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có phiếu nhập kho trong kỳ"
                        description="Các phiếu nhập kho phát sinh lô FIFO tại Kho trung tâm sẽ xuất hiện tại đây."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Mã phiếu nhập</th>
                            <th>Đơn PO</th>
                            <th>Nhà cung cấp</th>
                            <th>Thời điểm nhập</th>
                            <th class="text-right">SL nhập</th>
                            <th class="text-right">Tổng giá vốn</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($procurementAnalytics['recent_receipts'] as $gr)
                        <tr>
                            <td><span class="bs-cr-mono font-semibold">{{ $gr['receipt_code'] }}</span></td>
                            <td><span class="bs-cr-mono">{{ $gr['po_code'] }}</span></td>
                            <td>{{ $gr['supplier_name'] }}</td>
                            <td>{{ $gr['received_at'] }}</td>
                            <td class="text-right font-semibold">{{ number_format($gr['quantity'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($gr['total_cost_vnd']) }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

    {{-- ==================== TAB 7: LỢI NHUẬN NHÀ CUNG CẤP (FIFO) ==================== --}}
    @elseif ($activeTab === 'suppliers' && $canViewProcurement)
        @php
            $spSummary = $supplierProfitability['summary'] ?? [];
            $spRows = $supplierProfitability['suppliers'] ?? [];
            $spUnknown = $supplierProfitability['unknown_supplier'] ?? null;
            $spEstimated = $supplierProfitability['estimated_offers'] ?? [];
            $spFilterSuppliers = $supplierProfitability['filter_options']['suppliers'] ?? [];
            $spFilterEditions = $supplierProfitability['filter_options']['editions'] ?? [];
            $spBasisLabel = $supplierProfitability['estimated_basis_label'] ?? 'Ước tính từ báo giá hiện tại';
        @endphp

        {{-- Bộ lọc Nhà cung cấp & Phiên bản sách --}}
        <x-admin.content-card title="Bộ lọc phân tích lợi nhuận theo Nhà cung cấp" heading-id="cr-supplier-filter-heading" class="bs-cr-no-print">
            <div class="bs-ad-card-body">
                <form method="GET" action="{{ route('admin.reports.commerce') }}" class="bs-cr-custom-fields">
                    <input type="hidden" name="period" value="{{ $period }}">
                    <input type="hidden" name="tab" value="suppliers">
                    @if ($period === 'custom')
                        <input type="hidden" name="start_date" value="{{ $periodData['start_date_input'] }}">
                        <input type="hidden" name="end_date" value="{{ $periodData['end_date_input'] }}">
                    @endif
                    @if ($selectedBranchId !== null)
                        <input type="hidden" name="branch_id" value="{{ $selectedBranchId }}">
                    @endif

                    <div class="bs-cr-custom-field">
                        <label for="cr-supplier-id" class="bs-cr-field-label">Nhà cung cấp</label>
                        <select id="cr-supplier-id" name="supplier_id" class="bs-cr-branch-select">
                            <option value="">Tất cả nhà cung cấp</option>
                            @foreach ($spFilterSuppliers as $supOpt)
                                <option value="{{ $supOpt['id'] }}" @selected(($selectedSupplierId ?? null) === $supOpt['id'])>
                                    {{ $supOpt['name'] }} ({{ $supOpt['code'] }})
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="bs-cr-custom-field">
                        <label for="cr-edition-id" class="bs-cr-field-label">Phiên bản sách in</label>
                        <select id="cr-edition-id" name="edition_id" class="bs-cr-branch-select">
                            <option value="">Tất cả phiên bản sách in</option>
                            @foreach ($spFilterEditions as $edOpt)
                                <option value="{{ $edOpt['id'] }}" @selected(($selectedEditionId ?? null) === $edOpt['id'])>
                                    {{ $edOpt['label'] }}@if ($edOpt['sku'] !== '') ({{ $edOpt['sku'] }}) @endif
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="bs-cr-custom-actions">
                        <x-admin.button type="submit" variant="primary" size="sm">Lọc dữ liệu</x-admin.button>
                        @if (($selectedSupplierId ?? null) !== null || ($selectedEditionId ?? null) !== null)
                            <x-admin.button
                                variant="secondary"
                                size="sm"
                                :href="route('admin.reports.commerce', array_merge($baseFilterQuery, ['tab' => 'suppliers']))"
                            >
                                Xóa bộ lọc
                            </x-admin.button>
                        @endif
                    </div>
                </form>
            </div>
        </x-admin.content-card>

        {{-- 4 KPI Thực tế theo Lô FIFO --}}
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Doanh thu hàng hóa phân bổ</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd((int) ($spSummary['total_allocated_merchandise_sales_vnd'] ?? 0)) }}</div>
                <div class="bs-cr-kpi-note">{{ number_format((int) ($spSummary['total_net_sold_quantity'] ?? 0), 0, ',', '.') }} cuốn bán ròng (đã trừ hoàn trả &amp; không tính phí vận chuyển)</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-neutral">
                <div class="bs-cr-kpi-label">Giá vốn FIFO thực tế</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd((int) ($spSummary['total_known_fifo_cogs_vnd'] ?? 0)) }}</div>
                <div class="bs-cr-kpi-note">Theo đúng đơn giá nhập thực tế của từng lô đã tiêu thụ</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-{{ ((int) ($spSummary['total_matched_gross_profit_vnd'] ?? 0)) >= 0 ? 'success' : 'danger' }}">
                <div class="bs-cr-kpi-label">Lợi nhuận gộp thực tế (FIFO)</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd((int) ($spSummary['total_matched_gross_profit_vnd'] ?? 0)) }}</div>
                <div class="bs-cr-kpi-note">
                    @if (($spSummary['gross_margin_percent'] ?? null) !== null)
                        Biên lợi nhuận gộp thực tế: {{ number_format((float) $spSummary['gross_margin_percent'], 1, ',', '.') }}%
                    @else
                        Chưa phát sinh lô tiêu thụ có giá vốn xác định trong kỳ
                    @endif
                </div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-warning">
                <div class="bs-cr-kpi-label">Tồn kho còn lại (theo lô NCC)</div>
                <div class="bs-cr-kpi-value">{{ \App\Support\Formatters::formatVnd((int) ($spSummary['total_remaining_stock_value_vnd'] ?? 0)) }}</div>
                <div class="bs-cr-kpi-note">{{ number_format((int) ($spSummary['total_remaining_stock_qty'] ?? 0), 0, ',', '.') }} cuốn tồn hiện tại · Nhập kỳ: {{ number_format((int) ($spSummary['total_received_quantity'] ?? 0), 0, ',', '.') }} cuốn</div>
            </article>
        </div>

        @if (((int) ($spSummary['total_unknown_cost_sold_quantity'] ?? 0)) > 0 || ($spSummary['has_unknown_supplier_data'] ?? false))
            <div class="bs-cr-warning-banner" role="status">
                <strong>Minh bạch nguồn gốc và giá vốn FIFO:</strong>
                @if (((int) ($spSummary['total_unknown_cost_sold_quantity'] ?? 0)) > 0)
                    Có <strong>{{ number_format((int) $spSummary['total_unknown_cost_sold_quantity'], 0, ',', '.') }}</strong> cuốn đã bán thuộc lô chưa có đơn giá nhập (đã loại trừ khỏi lợi nhuận gộp).
                @endif
                @if ($spSummary['has_unknown_supplier_data'] ?? false)
                    Các lô không gắn mã nhà cung cấp được tách riêng vào dòng <strong>Chưa gắn nhà cung cấp</strong> để không làm sai lệch hiệu quả của các nhà cung cấp thực tế.
                @endif
            </div>
        @endif

        {{-- Bảng 1: Hiệu quả lợi nhuận thực tế theo Nhà cung cấp (FIFO) --}}
        <x-admin.content-card title="Hiệu quả lợi nhuận thực tế theo Nhà cung cấp (FIFO)" heading-id="cr-supplier-fifo-heading">
            <x-slot:headerActions>
                <span class="bs-cr-chip">Dữ liệu thực tế từ lô FIFO đã tiêu thụ</span>
            </x-slot:headerActions>

            @if ($spRows === [] && $spUnknown === null)
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có dữ liệu lợi nhuận thực tế theo nhà cung cấp"
                        description="Chưa phát sinh lô nhập kho hoặc đơn hàng hợp lệ tiêu thụ lô FIFO trong phạm vi bộ lọc hiện tại."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Nhà cung cấp</th>
                            <th class="text-right">SL nhập kỳ / Giá TB</th>
                            <th class="text-right">SL bán ròng</th>
                            <th class="text-right">Doanh thu phân bổ</th>
                            <th class="text-right">Giá vốn FIFO</th>
                            <th class="text-right">Lợi nhuận gộp</th>
                            <th class="text-right">Biên LN</th>
                            <th class="text-right">Tồn còn lại</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($spRows as $sup)
                        <tr>
                            <td>
                                @if ($sup['admin_url'] !== null)
                                    <a href="{{ $sup['admin_url'] }}" class="bs-cr-row-link">{{ $sup['supplier_name'] }}</a>
                                @else
                                    <span class="font-semibold">{{ $sup['supplier_name'] }}</span>
                                @endif
                                <div class="bs-cr-row-meta">
                                    {{ $sup['supplier_code'] }} · {{ number_format($sup['supplied_editions_count'], 0, ',', '.') }} ấn bản
                                    @if ($sup['unknown_cost_sold_quantity'] > 0)
                                        · {{ number_format($sup['unknown_cost_sold_quantity'], 0, ',', '.') }} cuốn chưa rõ vốn
                                    @endif
                                </div>
                            </td>
                            <td class="text-right">
                                <div class="font-medium">{{ number_format($sup['received_quantity'], 0, ',', '.') }} cuốn</div>
                                <div class="bs-cr-row-meta">
                                    @if ($sup['weighted_avg_acquisition_cost_vnd'] !== null)
                                        TB: {{ \App\Support\Formatters::formatVnd($sup['weighted_avg_acquisition_cost_vnd']) }}
                                    @elseif ($sup['latest_acquisition_cost_vnd'] !== null)
                                        Gần nhất: {{ \App\Support\Formatters::formatVnd($sup['latest_acquisition_cost_vnd']) }}
                                    @else
                                        —
                                    @endif
                                </div>
                            </td>
                            <td class="text-right font-semibold">{{ number_format($sup['net_sold_quantity'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($sup['allocated_merchandise_sales_vnd']) }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($sup['known_fifo_cogs_vnd']) }}</td>
                            <td class="text-right">
                                <span class="{{ $sup['matched_gross_profit_vnd'] >= 0 ? 'bs-cr-text-success' : 'bs-cr-text-danger' }} font-semibold">
                                    {{ \App\Support\Formatters::formatVnd($sup['matched_gross_profit_vnd']) }}
                                </span>
                            </td>
                            <td class="text-right">
                                {{ $sup['gross_margin_percent'] !== null ? number_format($sup['gross_margin_percent'], 1, ',', '.').'%' : '—' }}
                            </td>
                            <td class="text-right">
                                <div class="font-medium">{{ number_format($sup['remaining_stock_qty'], 0, ',', '.') }} cuốn</div>
                                <div class="bs-cr-row-meta">{{ \App\Support\Formatters::formatVnd($sup['remaining_stock_value_vnd']) }}</div>
                            </td>
                        </tr>
                    @endforeach
                    @if ($spUnknown !== null)
                        <tr>
                            <td>
                                <span class="font-semibold">{{ $spUnknown['supplier_name'] }}</span>
                                <div class="bs-cr-row-meta">
                                    Tách riêng nguồn gốc · {{ number_format($spUnknown['supplied_editions_count'], 0, ',', '.') }} ấn bản
                                    @if ($spUnknown['unknown_cost_sold_quantity'] > 0)
                                        · {{ number_format($spUnknown['unknown_cost_sold_quantity'], 0, ',', '.') }} cuốn chưa rõ vốn
                                    @endif
                                </div>
                            </td>
                            <td class="text-right">
                                <div class="font-medium">{{ number_format($spUnknown['received_quantity'], 0, ',', '.') }} cuốn</div>
                                <div class="bs-cr-row-meta">
                                    {{ $spUnknown['weighted_avg_acquisition_cost_vnd'] !== null ? 'TB: '.\App\Support\Formatters::formatVnd($spUnknown['weighted_avg_acquisition_cost_vnd']) : '—' }}
                                </div>
                            </td>
                            <td class="text-right font-semibold">{{ number_format($spUnknown['net_sold_quantity'], 0, ',', '.') }}</td>
                            <td class="text-right font-semibold">{{ \App\Support\Formatters::formatVnd($spUnknown['allocated_merchandise_sales_vnd']) }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($spUnknown['known_fifo_cogs_vnd']) }}</td>
                            <td class="text-right">
                                <span class="{{ $spUnknown['matched_gross_profit_vnd'] >= 0 ? 'bs-cr-text-success' : 'bs-cr-text-danger' }} font-semibold">
                                    {{ \App\Support\Formatters::formatVnd($spUnknown['matched_gross_profit_vnd']) }}
                                </span>
                            </td>
                            <td class="text-right">
                                {{ $spUnknown['gross_margin_percent'] !== null ? number_format($spUnknown['gross_margin_percent'], 1, ',', '.').'%' : '—' }}
                            </td>
                            <td class="text-right">
                                <div class="font-medium">{{ number_format($spUnknown['remaining_stock_qty'], 0, ',', '.') }} cuốn</div>
                                <div class="bs-cr-row-meta">{{ \App\Support\Formatters::formatVnd($spUnknown['remaining_stock_value_vnd']) }}</div>
                            </td>
                        </tr>
                    @endif
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

        {{-- Bảng 2: Ước tính lợi nhuận theo báo giá hiện tại (tách bạch hoàn toàn khỏi số liệu FIFO lịch sử) --}}
        <x-admin.content-card title="Ước tính lợi nhuận theo báo giá hiện tại" heading-id="cr-supplier-estimated-heading">
            <x-slot:headerActions>
                <span class="bs-cr-chip">{{ $spBasisLabel }}</span>
            </x-slot:headerActions>

            <div class="bs-ad-card-body">
                <p class="bs-cr-footnote">
                    Lưu ý tách bạch: Bảng dưới đây chỉ là <strong>{{ $spBasisLabel }}</strong> (so sánh giá bán lẻ niêm yết hiện tại với đơn giá báo giá đang hoạt động của nhà cung cấp), hoàn toàn không thay đổi giá vốn FIFO và lợi nhuận thực tế đã chốt trong lịch sử.
                </p>
            </div>

            @if ($spEstimated === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Chưa có báo giá nhà cung cấp đang hoạt động"
                        description="Khi nhà cung cấp cập nhật báo giá cho các ấn bản sách in, ước tính biên lợi nhuận sẽ hiển thị tại đây."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Nhà cung cấp</th>
                            <th>Sách và Phiên bản</th>
                            <th class="text-right">Giá báo nhập hiện tại</th>
                            <th class="text-right">Giá bán niêm yết</th>
                            <th class="text-right">Lợi nhuận ước tính / cuốn</th>
                            <th class="text-right">Biên ước tính</th>
                            <th class="text-right">SL NCC khai báo</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($spEstimated as $offer)
                        <tr>
                            <td>
                                <a href="{{ $offer['admin_url'] }}" class="bs-cr-row-link">{{ $offer['supplier_name'] }}</a>
                                <div class="bs-cr-row-meta">{{ $offer['supplier_code'] }} · {{ $offer['last_quoted_at'] }}</div>
                            </td>
                            <td>
                                <div class="font-medium">{{ $offer['book_title'] }}</div>
                                <div class="bs-cr-row-meta">{{ $offer['edition_label'] }}@if ($offer['sku'] !== '') · {{ $offer['sku'] }} @endif</div>
                            </td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($offer['quoted_unit_cost_vnd']) }}</td>
                            <td class="text-right">{{ \App\Support\Formatters::formatVnd($offer['current_retail_price_vnd']) }}</td>
                            <td class="text-right">
                                <span class="{{ $offer['estimated_unit_profit_vnd'] >= 0 ? 'bs-cr-text-success' : 'bs-cr-text-danger' }} font-semibold">
                                    {{ \App\Support\Formatters::formatVnd($offer['estimated_unit_profit_vnd']) }}
                                </span>
                            </td>
                            <td class="text-right">
                                {{ $offer['estimated_margin_percent'] !== null ? number_format($offer['estimated_margin_percent'], 1, ',', '.').'%' : '—' }}
                            </td>
                            <td class="text-right">{{ number_format($offer['declared_available_qty'], 0, ',', '.') }} cuốn</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

    {{-- ==================== TAB 8: GIAO NHẬN VÀ HOÀN HÀNG ==================== --}}
    @elseif ($activeTab === 'fulfillment')
        <div class="bs-cr-kpi-grid bs-cr-kpi-grid-4">
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-brand">
                <div class="bs-cr-kpi-label">Tổng vận đơn trong kỳ</div>
                <div class="bs-cr-kpi-value">{{ number_format($fulfillmentAnalytics['total_shipments'], 0, ',', '.') }}</div>
                <div class="bs-cr-kpi-note">Đã giao thành công: {{ number_format($fulfillmentAnalytics['delivered_count'], 0, ',', '.') }}</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-success">
                <div class="bs-cr-kpi-label">Tỷ lệ giao hàng thành công</div>
                <div class="bs-cr-kpi-value">
                    {{ $fulfillmentAnalytics['delivery_success_rate'] !== null ? number_format($fulfillmentAnalytics['delivery_success_rate'], 1, ',', '.').'%' : '—' }}
                </div>
                <div class="bs-cr-kpi-note">Trên các vận đơn đã có kết quả giao nhận</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-danger">
                <div class="bs-cr-kpi-label">Tỷ lệ giao thất bại / Hoàn trả</div>
                <div class="bs-cr-kpi-value">
                    {{ $fulfillmentAnalytics['delivery_failure_rate'] !== null ? number_format($fulfillmentAnalytics['delivery_failure_rate'], 1, ',', '.').'%' : '—' }}
                </div>
                <div class="bs-cr-kpi-note">{{ number_format($fulfillmentAnalytics['failed_outcome_count'], 0, ',', '.') }} vận đơn giao thất bại hoặc hoàn kho</div>
            </article>
            <article class="bs-cr-kpi-card bs-cr-kpi-tone-warning">
                <div class="bs-cr-kpi-label">Phiếu tiếp nhận hàng hoàn</div>
                <div class="bs-cr-kpi-value">{{ number_format($fulfillmentAnalytics['returns_count'], 0, ',', '.') }} phiếu</div>
                <div class="bs-cr-kpi-note">
                    Bán lại được: {{ number_format($fulfillmentAnalytics['sellable_units'], 0, ',', '.') }} · Hư hỏng: {{ number_format($fulfillmentAnalytics['damaged_units'], 0, ',', '.') }} cuốn
                </div>
            </article>
        </div>

        <x-admin.content-card title="Thống kê vận đơn theo trạng thái trong kỳ" heading-id="cr-shipments-status-heading">
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th>Trạng thái vận đơn</th>
                        <th class="text-right">Số vận đơn</th>
                        <th class="text-right">Tổng COD trên vận đơn</th>
                    </tr>
                </x-slot:head>
                @foreach ($fulfillmentAnalytics['status_breakdown'] as $st)
                    <tr>
                        <td><x-admin.status-badge :variant="$st['variant']">{{ $st['label'] }}</x-admin.status-badge></td>
                        <td class="text-right font-semibold">{{ number_format($st['count'], 0, ',', '.') }}</td>
                        <td class="text-right">{{ \App\Support\Formatters::formatVnd($st['cod_vnd']) }}</td>
                    </tr>
                @endforeach
            </x-admin.data-table>
        </x-admin.content-card>

        <x-admin.content-card title="Phiếu tiếp nhận hàng hoàn trong kỳ" heading-id="cr-returns-heading">
            @if ($fulfillmentAnalytics['recent_returns'] === [])
                <div class="bs-ad-card-body">
                    <x-admin.empty-state
                        title="Không có phiếu hoàn hàng nào trong kỳ"
                        description="Mọi hàng hóa hoàn trả được kiểm định bán lại được hoặc hư hỏng sẽ hiển thị chi tiết tại đây."
                    />
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th>Mã phiếu hoàn</th>
                            <th>Mã đơn hàng</th>
                            <th>Chi nhánh tiếp nhận</th>
                            <th>Thời điểm tiếp nhận</th>
                            <th class="text-right">Bán lại được</th>
                            <th class="text-right">Hư hỏng</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($fulfillmentAnalytics['recent_returns'] as $ret)
                        <tr>
                            <td><span class="bs-cr-mono font-semibold">{{ $ret['return_code'] }}</span></td>
                            <td><span class="bs-cr-mono">{{ $ret['order_code'] }}</span></td>
                            <td>{{ $ret['branch_name'] }}</td>
                            <td>{{ $ret['received_at'] }}</td>
                            <td class="text-right bs-cr-text-success font-semibold">{{ number_format($ret['sellable_quantity'], 0, ',', '.') }}</td>
                            <td class="text-right bs-cr-text-danger font-semibold">{{ number_format($ret['damaged_quantity'], 0, ',', '.') }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>
    @endif
</div>
@endsection
