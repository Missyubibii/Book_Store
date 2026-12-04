{{--
    Bảng điều khiển Điều hành Quản trị — Book_Store Liquid White
    Entry point: GET /quan-tri (`admin.dashboard`)
    Data source: AdminDashboardController::__invoke -> CommercialReportingService
--}}
@extends('layouts.admin')

@section('title', 'Tổng quan Quản trị — Book_Store')
@section('header_title', 'Tổng quan điều hành')

@section('content')
@php
    $selectedBranchId = $branchScope['selected_branch_id'];
    $selectedBranch = $branchScope['selected_branch'];
    $baseBranchQuery = $selectedBranchId !== null ? ['branch_id' => $selectedBranchId] : [];
    $trendPoints = $trendSeries['points'] ?? [];
    $pointCount = count($trendPoints);
@endphp

<div class="bs-ex-canvas">
    {{-- Khối tương thích kiểm thử & hỗ trợ trình đọc màn hình --}}
    <div class="sr-only">
        <span>Xin chào, {{ $adminUser->name }}</span>
        <span>{{ $effectiveGlobalPermissionCount }} quyền chuẩn hóa</span>
        <span>Quản lý &amp; Phê duyệt Nhân sự</span>
        <a href="{{ route('admin.staff.index') }}">Mở quản lý nhân sự</a>
        <span>Đang chuẩn bị (Chưa mở)</span>
    </div>

    {{-- ==================== 1. HEADER & GLOBAL FILTERS ==================== --}}
    <header class="bs-ex-header" aria-label="Bộ lọc và tiêu đề bảng điều khiển">
        <div class="bs-ex-header-top">
            <div class="min-w-0">
                <h1 class="bs-ex-title">Bảng điều khiển điều hành Book_Store</h1>
                <p class="bs-ex-subtitle">
                    Kỳ báo cáo: <strong>{{ $periodLabel }}</strong>
                    · So sánh kỳ trước: <strong>{{ $previousPeriodLabel }}</strong>
                    · Phạm vi: <strong>{{ $branchScope['scope_label'] }}</strong>
                </p>
                @if (! empty($periodError))
                    <p class="bs-ex-alert-inline" role="alert">{{ $periodError }}</p>
                @endif
            </div>

            <div class="bs-ex-header-links">
                <x-admin.button variant="secondary" size="sm" :href="route('admin.reports.commerce')">
                    Báo cáo kinh doanh &amp; FIFO
                </x-admin.button>
                <x-admin.button variant="primary" size="sm" :href="route('admin.orders.index')">
                    Quản lý đơn hàng
                </x-admin.button>
            </div>
        </div>

        <div class="bs-ex-controls">
            {{-- Bộ chọn nhanh kỳ báo cáo --}}
            <div class="bs-ex-period-group" role="group" aria-label="Chọn kỳ báo cáo">
                @foreach ($periodPresets as $preset)
                    <a
                        href="{{ route('admin.dashboard', array_merge(['period' => $preset['key']], $baseBranchQuery)) }}"
                        class="bs-ex-period-pill {{ $period === $preset['key'] ? 'is-active' : '' }}"
                        @if ($period === $preset['key']) aria-current="page" @endif
                    >
                        {{ $preset['label'] }}
                    </a>
                @endforeach

                <button
                    type="button"
                    class="bs-ex-period-pill {{ $period === 'custom' ? 'is-active' : '' }}"
                    data-custom-period-toggle
                    aria-expanded="{{ $period === 'custom' ? 'true' : 'false' }}"
                    aria-controls="custom-period-panel"
                >
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="3" y="4" width="18" height="18" rx="2" ry="2"/>
                        <line x1="16" y1="2" x2="16" y2="6"/>
                        <line x1="8" y1="2" x2="8" y2="6"/>
                        <line x1="3" y1="10" x2="21" y2="10"/>
                    </svg>
                    <span>Tùy chọn</span>
                </button>
            </div>

            {{-- Bộ lọc phạm vi chi nhánh (giữ nguyên tham số kỳ báo cáo) --}}
            <form method="GET" action="{{ route('admin.dashboard') }}" class="bs-ex-branch-form">
                <input type="hidden" name="period" value="{{ $period }}">
                @if ($period === 'custom')
                    <input type="hidden" name="start_date" value="{{ $startDateInput }}">
                    <input type="hidden" name="end_date" value="{{ $endDateInput }}">
                @endif
                <label for="exec-branch-scope" class="bs-ex-branch-label">Phạm vi chi nhánh</label>
                <select
                    id="exec-branch-scope"
                    name="branch_id"
                    class="bs-ex-branch-select"
                    data-exec-auto-submit
                >
                    <option value="all" @selected($selectedBranchId === null)>Toàn hệ thống</option>
                    @foreach ($branchScope['branches'] as $branch)
                        <option value="{{ $branch->id }}" @selected($selectedBranchId === $branch->id)>
                            {{ $branch->name }} ({{ $branch->code }})
                        </option>
                    @endforeach
                </select>
                <noscript>
                    <x-admin.button type="submit" variant="secondary" size="sm">Lọc</x-admin.button>
                </noscript>
            </form>
        </div>

        {{-- Biểu mẫu khoảng ngày tùy chọn --}}
        <form
            id="custom-period-panel"
            method="GET"
            action="{{ route('admin.dashboard') }}"
            class="bs-ex-custom-panel {{ $period === 'custom' ? 'is-open' : '' }}"
            data-custom-period-panel
            @if ($period !== 'custom') hidden @endif
        >
            <input type="hidden" name="period" value="custom">
            @if ($selectedBranchId !== null)
                <input type="hidden" name="branch_id" value="{{ $selectedBranchId }}">
            @endif
            <div class="bs-ex-custom-fields">
                <label class="bs-ex-custom-field">
                    <span>Ngày bắt đầu</span>
                    <input type="date" name="start_date" value="{{ $startDateInput }}" max="{{ now()->toDateString() }}" required>
                </label>
                <label class="bs-ex-custom-field">
                    <span>Ngày kết thúc</span>
                    <input type="date" name="end_date" value="{{ $endDateInput }}" max="{{ now()->toDateString() }}" required>
                </label>
            </div>
            <div class="bs-ex-custom-actions">
                <x-admin.button type="submit" variant="primary" size="sm">Áp dụng</x-admin.button>
                <x-admin.button type="button" variant="secondary" size="sm" data-custom-period-cancel>Đóng</x-admin.button>
            </div>
        </form>
    </header>

    {{-- ==================== 2. PRIMARY FINANCIAL & COMMERCIAL KPIS ==================== --}}
    <section aria-labelledby="heading-commercial-kpis">
        <div class="bs-ex-section-head">
            <h2 id="heading-commercial-kpis" class="bs-ex-section-title">Tổng quan Thương mại &amp; Doanh thu COD</h2>
            <p class="bs-ex-section-note">
                Điều chuyển nội bộ không tính vào doanh thu · Lợi nhuận gộp chỉ tính trên đơn đủ giá vốn FIFO.
            </p>
        </div>

        <div class="bs-ex-kpi-grid">
            @foreach ($financialKpis as $kpi)
                @php
                    $formattedValue = $kpi['format'] === 'vnd'
                        ? \App\Support\Formatters::formatVnd((int) $kpi['value'])
                        : number_format((int) $kpi['value'], 0, ',', '.');
                    $delta = $kpi['delta_percent'];
                    $deltaClass = $delta === null
                        ? 'is-flat'
                        : ($delta > 0 ? 'is-up' : ($delta < 0 ? 'is-down' : 'is-flat'));
                @endphp
                <article class="bs-ex-kpi-card">
                    <div class="bs-ex-kpi-label">{{ $kpi['label'] }}</div>
                    <div class="bs-ex-kpi-value is-{{ $kpi['tone'] }}">{{ $formattedValue }}</div>
                    <div class="bs-ex-kpi-meta">
                        @if ($delta !== null)
                            <span class="bs-ex-delta {{ $deltaClass }}">
                                {{ $delta > 0 ? '+' : '' }}{{ number_format($delta, 1, ',', '.') }}%
                            </span>
                            <span>so với kỳ trước</span>
                        @else
                            <span class="bs-ex-delta is-flat">Chưa có mốc so sánh</span>
                        @endif
                    </div>
                    <p class="bs-ex-kpi-subtext">{{ $kpi['subtext'] }}</p>
                </article>
            @endforeach
        </div>

        <div class="bs-ex-finance-strip">
            <span>Tổng giá trị đơn (trừ hủy/thất bại): <strong>{{ \App\Support\Formatters::formatVnd($commercialSummary['gross_order_value_vnd']) }}</strong></span>
            <span>COD đã đối soát: <strong>{{ \App\Support\Formatters::formatVnd($commercialSummary['reconciled_cod_vnd']) }}</strong> ({{ number_format($commercialSummary['reconciled_cod_count'], 0, ',', '.') }} GD)</span>
            <span>Đã hoàn tiền: <strong>{{ \App\Support\Formatters::formatVnd($commercialSummary['refunded_amount_vnd']) }}</strong></span>
            <span>Đơn hủy &amp; giao thất bại: <strong>{{ number_format($commercialSummary['cancelled_orders'] + $commercialSummary['delivery_failed_orders'], 0, ',', '.') }}</strong> ({{ \App\Support\Formatters::formatVnd($commercialSummary['cancelled_value_vnd']) }})</span>
        </div>

        @if ($commercialSummary['unknown_cost_orders_count'] > 0)
            <div class="bs-ex-disclosure" role="status">
                <strong>Minh bạch giá vốn FIFO:</strong>
                Có <strong>{{ number_format($commercialSummary['unknown_cost_orders_count'], 0, ',', '.') }}</strong> đơn hàng đã thanh toán/hoàn tất
                (tổng giá trị <strong>{{ \App\Support\Formatters::formatVnd($commercialSummary['unknown_cost_revenue_vnd']) }}</strong>)
                chưa có giá vốn FIFO đầy đủ. Các đơn này đã được tách riêng khỏi chỉ số <strong>Lợi nhuận gộp</strong> để không ghi nhận sai lệch 0₫ giá vốn.
            </div>
        @endif
    </section>

    {{-- ==================== 3. TREND CHARTS & ORDER STATUS DISTRIBUTION ==================== --}}
    <div class="bs-ex-grid-charts">
        {{-- Biểu đồ xu hướng SVG nhẹ, không dùng thư viện ngoài --}}
        <x-admin.content-card title="Xu hướng doanh thu & Lợi nhuận gộp" heading-id="heading-trend-chart" data-exec-chart-section>
            <x-slot:headerActions>
                <div class="bs-ex-chart-tabs" role="tablist" aria-label="Chọn biểu đồ xu hướng" data-exec-chart-tabs>
                    <button
                        type="button"
                        role="tab"
                        aria-selected="true"
                        class="bs-ex-chart-tab is-active"
                        data-exec-tab-target="revenue"
                    >
                        Doanh thu ({{ $trendSeries['granularity_label'] }})
                    </button>
                    <button
                        type="button"
                        role="tab"
                        aria-selected="false"
                        class="bs-ex-chart-tab"
                        data-exec-tab-target="profit"
                    >
                        Lợi nhuận gộp &amp; Giá vốn
                    </button>
                </div>
            </x-slot:headerActions>

            <div class="bs-ad-card-body">
                @if (! $trendSeries['has_data'])
                    <div class="bs-ex-empty">
                        Chưa phát sinh đơn hàng hoặc doanh thu trong kỳ <strong>{{ $periodLabel }}</strong>.
                    </div>
                @else
                    @php
                        $svgWidth = 680;
                        $svgHeight = 220;
                        $padLeft = 14;
                        $padRight = 14;
                        $padTop = 18;
                        $padBottom = 30;
                        $plotWidth = $svgWidth - $padLeft - $padRight;
                        $plotHeight = $svgHeight - $padTop - $padBottom;
                        $stepX = $pointCount > 1 ? $plotWidth / ($pointCount - 1) : 0;
                        $maxRev = max(1, (int) $trendSeries['max_revenue_vnd']);
                        $maxProfit = max(1, (int) $trendSeries['max_profit_cogs_vnd']);
                        $labelInterval = max(1, (int) ceil($pointCount / 7));

                        $collectedCoords = [];
                        $completedCoords = [];
                        foreach ($trendPoints as $idx => $pt) {
                            $x = $pointCount > 1 ? $padLeft + ($idx * $stepX) : $padLeft + ($plotWidth / 2);
                            $yCollected = $padTop + $plotHeight - (($pt['collected_revenue_vnd'] / $maxRev) * $plotHeight);
                            $yCompleted = $padTop + $plotHeight - (($pt['completed_sales_vnd'] / $maxRev) * $plotHeight);
                            $collectedCoords[] = round($x, 1).','.round($yCollected, 1);
                            $completedCoords[] = round($x, 1).','.round($yCompleted, 1);
                        }
                        $areaPoints = $padLeft.','.($padTop + $plotHeight).' '.implode(' ', $collectedCoords).' '.($pointCount > 1 ? ($padLeft + $plotWidth) : ($padLeft + $plotWidth / 2)).','.($padTop + $plotHeight);
                    @endphp

                    {{-- Panel 1: Doanh thu thực thu & Giá trị bán hoàn tất --}}
                    <div class="bs-ex-chart-panel" data-exec-tab-panel="revenue">
                        <div class="bs-ex-chart-stage" data-exec-chart-stage>
                            <div class="bs-ex-tooltip" data-exec-chart-tooltip hidden role="status" aria-live="polite"></div>
                            <svg
                                class="bs-ex-svg"
                                viewBox="0 0 {{ $svgWidth }} {{ $svgHeight }}"
                                role="img"
                                aria-label="Biểu đồ xu hướng doanh thu thực thu và giá trị bán hoàn tất"
                            >
                                {{-- Đường lưới ngang --}}
                                @for ($g = 0; $g <= 3; $g++)
                                    @php $gy = round($padTop + ($plotHeight * $g / 3), 1); @endphp
                                    <line x1="{{ $padLeft }}" y1="{{ $gy }}" x2="{{ $svgWidth - $padRight }}" y2="{{ $gy }}" stroke="#E5E5EA" stroke-width="1" />
                                @endfor

                                @if ($pointCount > 1)
                                    <polygon points="{{ $areaPoints }}" fill="rgba(30, 77, 59, 0.10)" />
                                    <polyline fill="none" stroke="#1E4D3B" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" points="{{ implode(' ', $collectedCoords) }}" />
                                    <polyline fill="none" stroke="#2563EB" stroke-width="2" stroke-dasharray="5 4" stroke-linejoin="round" stroke-linecap="round" points="{{ implode(' ', $completedCoords) }}" />
                                @endif

                                @foreach ($trendPoints as $idx => $pt)
                                    @php
                                        $x = $pointCount > 1 ? $padLeft + ($idx * $stepX) : $padLeft + ($plotWidth / 2);
                                        $yCollected = $padTop + $plotHeight - (($pt['collected_revenue_vnd'] / $maxRev) * $plotHeight);
                                        $yCompleted = $padTop + $plotHeight - (($pt['completed_sales_vnd'] / $maxRev) * $plotHeight);
                                        $showLabel = ($idx === 0 || $idx === $pointCount - 1 || $idx % $labelInterval === 0);
                                    @endphp
                                    <g
                                        class="bs-ex-chart-hit"
                                        tabindex="0"
                                        data-exec-chart-point
                                        data-tooltip-title="{{ $pt['full_label'] }}"
                                        data-tooltip-primary="Thực thu: {{ \App\Support\Formatters::formatVnd((int) $pt['collected_revenue_vnd']) }}"
                                        data-tooltip-secondary="Bán hoàn tất: {{ \App\Support\Formatters::formatVnd((int) $pt['completed_sales_vnd']) }}"
                                        data-tooltip-extra="{{ number_format((int) $pt['orders_count'], 0, ',', '.') }} đơn phát sinh"
                                    >
                                        <circle cx="{{ round($x, 1) }}" cy="{{ round($yCollected, 1) }}" r="4.5" fill="#1E4D3B" stroke="#FFFFFF" stroke-width="1.5" />
                                        <circle cx="{{ round($x, 1) }}" cy="{{ round($yCompleted, 1) }}" r="3.5" fill="#2563EB" stroke="#FFFFFF" stroke-width="1.5" />
                                    </g>
                                    @if ($showLabel)
                                        <text x="{{ round($x, 1) }}" y="{{ $svgHeight - 8 }}" text-anchor="middle" fill="#6E6E73" font-size="11">{{ $pt['label'] }}</text>
                                    @endif
                                @endforeach
                            </svg>
                            <div class="bs-ex-chart-legend">
                                <span class="bs-ex-legend-item">
                                    <span class="bs-ex-legend-swatch" style="background-color: #1E4D3B;" aria-hidden="true"></span>
                                    <span>Doanh thu thực thu</span>
                                </span>
                                <span class="bs-ex-legend-item">
                                    <span class="bs-ex-legend-swatch" style="background-color: #2563EB;" aria-hidden="true"></span>
                                    <span>Giá trị bán hoàn tất</span>
                                </span>
                                <span class="bs-ex-legend-item">Di chuột hoặc chạm vào điểm dữ liệu để xem chi tiết</span>
                            </div>
                        </div>
                    </div>

                    {{-- Panel 2: Lợi nhuận gộp (giá vốn xác định) & Giá vốn FIFO --}}
                    <div class="bs-ex-chart-panel" data-exec-tab-panel="profit" hidden>
                        <div class="bs-ex-chart-stage" data-exec-chart-stage>
                            <div class="bs-ex-tooltip" data-exec-chart-tooltip hidden role="status" aria-live="polite"></div>
                            @php
                                $slotWidth = $plotWidth / max(1, $pointCount);
                                $barW = min(16, max(4, ($slotWidth * 0.36)));
                            @endphp
                            <svg
                                class="bs-ex-svg"
                                viewBox="0 0 {{ $svgWidth }} {{ $svgHeight }}"
                                role="img"
                                aria-label="Biểu đồ xu hướng lợi nhuận gộp và giá vốn FIFO"
                            >
                                @for ($g = 0; $g <= 3; $g++)
                                    @php $gy = round($padTop + ($plotHeight * $g / 3), 1); @endphp
                                    <line x1="{{ $padLeft }}" y1="{{ $gy }}" x2="{{ $svgWidth - $padRight }}" y2="{{ $gy }}" stroke="#E5E5EA" stroke-width="1" />
                                @endfor

                                @foreach ($trendPoints as $idx => $pt)
                                    @php
                                        $centerX = $padLeft + ($idx * $slotWidth) + ($slotWidth / 2);
                                        $cogsH = ($pt['known_cogs_vnd'] / $maxProfit) * $plotHeight;
                                        $profitVal = (int) $pt['known_gross_profit_vnd'];
                                        $profitH = (abs($profitVal) / $maxProfit) * $plotHeight;
                                        $baseY = $padTop + $plotHeight;
                                        $showLabel = ($idx === 0 || $idx === $pointCount - 1 || $idx % $labelInterval === 0);
                                    @endphp
                                    <g
                                        class="bs-ex-chart-hit"
                                        tabindex="0"
                                        data-exec-chart-point
                                        data-tooltip-title="{{ $pt['full_label'] }}"
                                        data-tooltip-primary="Giá vốn FIFO: {{ \App\Support\Formatters::formatVnd((int) $pt['known_cogs_vnd']) }}"
                                        data-tooltip-secondary="Lợi nhuận gộp: {{ \App\Support\Formatters::formatVnd($profitVal) }}"
                                        data-tooltip-extra="Chỉ tính đơn đã xác định giá vốn"
                                    >
                                        <rect
                                            x="{{ round($centerX - $barW - 1, 1) }}"
                                            y="{{ round($baseY - $cogsH, 1) }}"
                                            width="{{ round($barW, 1) }}"
                                            height="{{ round(max(1, $cogsH), 1) }}"
                                            rx="2"
                                            fill="#94A3B8"
                                        />
                                        <rect
                                            x="{{ round($centerX + 1, 1) }}"
                                            y="{{ round($baseY - $profitH, 1) }}"
                                            width="{{ round($barW, 1) }}"
                                            height="{{ round(max(1, $profitH), 1) }}"
                                            rx="2"
                                            fill="{{ $profitVal >= 0 ? '#157F3B' : '#D92D20' }}"
                                        />
                                    </g>
                                    @if ($showLabel)
                                        <text x="{{ round($centerX, 1) }}" y="{{ $svgHeight - 8 }}" text-anchor="middle" fill="#6E6E73" font-size="11">{{ $pt['label'] }}</text>
                                    @endif
                                @endforeach
                            </svg>
                            <div class="bs-ex-chart-legend">
                                <span class="bs-ex-legend-item">
                                    <span class="bs-ex-legend-swatch" style="background-color: #94A3B8;" aria-hidden="true"></span>
                                    <span>Giá vốn FIFO</span>
                                </span>
                                <span class="bs-ex-legend-item">
                                    <span class="bs-ex-legend-swatch" style="background-color: #157F3B;" aria-hidden="true"></span>
                                    <span>Lợi nhuận gộp (giá vốn xác định)</span>
                                </span>
                            </div>
                        </div>
                    </div>
                @endif
            </div>
        </x-admin.content-card>

        {{-- Phân bổ trạng thái đơn hàng (loại trừ lẫn nhau, không đếm trùng) --}}
        <x-admin.content-card title="Phân bổ trạng thái đơn hàng" heading-id="heading-order-status-dist">
            <x-slot:headerActions>
                <span class="bs-ex-section-note">{{ number_format($commercialSummary['total_orders'], 0, ',', '.') }} đơn</span>
            </x-slot:headerActions>
            <div class="bs-ad-card-body">
                <div class="bs-ex-status-list">
                    @foreach ($commercialSummary['status_distribution'] as $row)
                        <div class="bs-ex-status-item">
                            <div class="bs-ex-status-row">
                                <span>{{ $row['label'] }}</span>
                                <span class="bs-ex-status-count">
                                    {{ number_format($row['count'], 0, ',', '.') }}
                                    <span class="text-xs font-normal text-[#6E6E73]">({{ number_format($row['share_percent'], 1, ',', '.') }}%)</span>
                                </span>
                            </div>
                            <div class="bs-ex-bar-track" aria-hidden="true">
                                <div
                                    class="bs-ex-bar-fill is-{{ $row['variant'] }}"
                                    style="width: {{ min(100, max($row['count'] > 0 ? 3 : 0, $row['share_percent'])) }}%;"
                                ></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </x-admin.content-card>
    </div>

    {{-- ==================== 4. MANAGEMENT ALERTS & OPERATIONAL QUEUE ==================== --}}
    <x-admin.content-card title="Cảnh báo & Công việc quản trị cần xử lý" heading-id="heading-management-alerts">
        <x-slot:headerActions>
            <span class="bs-ex-section-note">{{ count($managementAlerts) }} mục đang mở</span>
        </x-slot:headerActions>
        <div class="bs-ad-card-body">
            @if ($managementAlerts === [])
                <div class="bs-ex-empty">
                    Không có cảnh báo vận hành hoặc công việc tồn đọng nào cần xử lý ngay trong phạm vi hiện tại.
                </div>
            @else
                <div class="bs-ex-alert-list">
                    @foreach ($managementAlerts as $alert)
                        @php
                            $badgeVariant = match ($alert['severity']) {
                                'urgent' => 'danger',
                                'normal' => 'warning',
                                default => 'info',
                            };
                        @endphp
                        <div class="bs-ex-alert-row is-{{ $alert['severity'] }}">
                            <div class="bs-ex-alert-main">
                                <div class="bs-ex-alert-title-row">
                                    <x-admin.status-badge :variant="$badgeVariant" :dot="true">
                                        {{ $alert['severity_label'] }}
                                    </x-admin.status-badge>
                                    <span class="bs-ex-alert-title">{{ $alert['title'] }}</span>
                                </div>
                                <p class="bs-ex-alert-desc">{{ $alert['description'] }}</p>
                            </div>
                            <div class="bs-ex-alert-actions">
                                <span class="bs-ex-alert-metric">{{ number_format($alert['count'], 0, ',', '.') }} {{ $alert['unit'] }}</span>
                                <x-admin.button variant="secondary" size="sm" :href="$alert['url']">
                                    {{ $alert['action_label'] }}
                                </x-admin.button>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </x-admin.content-card>

    {{-- ==================== 5. BRANCH PERFORMANCE COMPARISON ==================== --}}
    <x-admin.content-card
        :title="$selectedBranch !== null ? 'Hiệu quả kinh doanh tại '.$selectedBranch->name : 'So sánh hiệu quả theo Chi nhánh'"
        heading-id="heading-branch-performance"
    >
        <x-slot:headerActions>
            @if ($selectedBranch !== null)
                <x-admin.button variant="secondary" size="sm" :href="route('admin.dashboard', ['period' => $period])">
                    Xem tất cả chi nhánh
                </x-admin.button>
            @else
                <x-admin.button variant="ghost" size="sm" :href="route('admin.branches.index')">
                    Quản lý chi nhánh
                </x-admin.button>
            @endif
        </x-slot:headerActions>

        @if ($selectedBranch !== null)
            @php $singleRow = $branchPerformance[0] ?? null; @endphp
            <div class="bs-ad-card-body">
                @if ($singleRow)
                    <div class="bs-ex-stat-grid">
                        <div class="bs-ex-stat-tile">
                            <div class="bs-ex-stat-label">Đơn phát sinh / Hoàn tất</div>
                            <div class="bs-ex-stat-value">{{ number_format($singleRow['orders_count'], 0, ',', '.') }} / {{ number_format($singleRow['completed_orders'], 0, ',', '.') }}</div>
                        </div>
                        <div class="bs-ex-stat-tile">
                            <div class="bs-ex-stat-label">Doanh thu thực thu</div>
                            <div class="bs-ex-stat-value is-brand">{{ \App\Support\Formatters::formatVnd($singleRow['collected_revenue_vnd']) }}</div>
                        </div>
                        <div class="bs-ex-stat-tile">
                            <div class="bs-ex-stat-label">COD chưa thu</div>
                            <div class="bs-ex-stat-value is-warning">{{ \App\Support\Formatters::formatVnd($singleRow['unpaid_cod_vnd']) }}</div>
                        </div>
                        <div class="bs-ex-stat-tile">
                            <div class="bs-ex-stat-label">Giá vốn FIFO (xác định)</div>
                            <div class="bs-ex-stat-value">{{ \App\Support\Formatters::formatVnd($singleRow['known_cogs_vnd']) }}</div>
                        </div>
                        <div class="bs-ex-stat-tile">
                            <div class="bs-ex-stat-label">Lợi nhuận gộp (xác định)</div>
                            <div class="bs-ex-stat-value {{ $singleRow['gross_profit_vnd'] >= 0 ? 'is-brand' : 'is-danger' }}">
                                {{ \App\Support\Formatters::formatVnd($singleRow['gross_profit_vnd']) }}
                            </div>
                        </div>
                    </div>
                @else
                    <div class="bs-ex-empty">Chưa có dữ liệu đơn hàng tại chi nhánh này trong kỳ báo cáo.</div>
                @endif
            </div>
        @else
            <x-admin.data-table>
                <x-slot:head>
                    <tr>
                        <th scope="col">Chi nhánh / Kho</th>
                        <th scope="col" class="bs-ex-num">Đơn / Hoàn tất</th>
                        <th scope="col" class="bs-ex-num">Doanh thu thực thu</th>
                        <th scope="col" class="bs-ex-num">Tỷ trọng</th>
                        <th scope="col" class="bs-ex-num">COD chưa thu</th>
                        <th scope="col" class="bs-ex-num">Giá vốn FIFO</th>
                        <th scope="col" class="bs-ex-num">Lợi nhuận gộp</th>
                    </tr>
                </x-slot:head>

                @forelse ($branchPerformance as $row)
                    <tr>
                        <td>
                            <div class="font-semibold text-[#1D1D1F]">
                                {{ $row['branch_name'] }}
                                @if (! $row['is_unassigned'])
                                    <span class="text-xs font-normal text-[#6E6E73]">({{ $row['branch_code'] }})</span>
                                @endif
                            </div>
                            <div class="text-xs text-[#6E6E73]">{{ $row['branch_type_label'] }}</div>
                        </td>
                        <td class="bs-ex-num">
                            {{ number_format($row['orders_count'], 0, ',', '.') }} / {{ number_format($row['completed_orders'], 0, ',', '.') }}
                        </td>
                        <td class="bs-ex-num font-semibold text-[#157F3B]">
                            {{ \App\Support\Formatters::formatVnd($row['collected_revenue_vnd']) }}
                        </td>
                        <td class="bs-ex-num">
                            {{ number_format($row['revenue_share_percent'], 1, ',', '.') }}%
                        </td>
                        <td class="bs-ex-num text-[#B54708]">
                            {{ \App\Support\Formatters::formatVnd($row['unpaid_cod_vnd']) }}
                        </td>
                        <td class="bs-ex-num">
                            {{ \App\Support\Formatters::formatVnd($row['known_cogs_vnd']) }}
                        </td>
                        <td class="bs-ex-num font-semibold {{ $row['gross_profit_vnd'] >= 0 ? 'text-[#1E4D3B]' : 'text-[#D92D20]' }}">
                            {{ \App\Support\Formatters::formatVnd($row['gross_profit_vnd']) }}
                            @if ($row['unknown_cost_orders_count'] > 0)
                                <div class="text-[11px] font-normal text-[#B54708]">+{{ $row['unknown_cost_orders_count'] }} đơn chưa rõ vốn</div>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="bs-ex-empty">Chưa có dữ liệu chi nhánh hoạt động.</td>
                    </tr>
                @endforelse
            </x-admin.data-table>
        @endif
    </x-admin.content-card>

    {{-- ==================== 6. CURRENT INVENTORY SNAPSHOT + PROCUREMENT & LOGISTICS ==================== --}}
    <div class="bs-ex-grid-2">
        {{-- Tồn kho hiện tại (tách biệt khỏi bộ lọc ngày) --}}
        <x-admin.content-card title="Tồn kho hiện tại" heading-id="heading-inventory-snapshot">
            <x-slot:headerActions>
                <span class="bs-ex-scope-tag">Trạng thái hiện tại · Không theo kỳ ngày</span>
            </x-slot:headerActions>
            <div class="bs-ad-card-body">
                <div class="bs-ex-stat-grid">
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Khả dụng bán</div>
                        <div class="bs-ex-stat-value is-brand">{{ number_format($inventorySnapshot['available_units'], 0, ',', '.') }} cuốn</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Đang giữ chỗ (Reserved)</div>
                        <div class="bs-ex-stat-value">{{ number_format($inventorySnapshot['reserved_units'], 0, ',', '.') }} cuốn</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Đang điều chuyển nội bộ</div>
                        <div class="bs-ex-stat-value is-warning">{{ number_format($inventorySnapshot['in_transit_units'], 0, ',', '.') }} cuốn</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Giá trị tồn xác định vốn</div>
                        <div class="bs-ex-stat-value">{{ \App\Support\Formatters::formatVnd($inventorySnapshot['known_inventory_value_vnd']) }}</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Chưa rõ giá vốn</div>
                        <div class="bs-ex-stat-value">{{ number_format($inventorySnapshot['unknown_cost_units'], 0, ',', '.') }} cuốn</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Sắp hết (≤ 5) / Hết hàng</div>
                        <div class="bs-ex-stat-value {{ $inventorySnapshot['out_of_stock_editions_count'] > 0 ? 'is-danger' : '' }}">
                            {{ number_format($inventorySnapshot['low_stock_editions_count'], 0, ',', '.') }} / {{ number_format($inventorySnapshot['out_of_stock_editions_count'], 0, ',', '.') }} ấn bản
                        </div>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-[#6E6E73]">
                    <span>Kho trung tâm: <strong>{{ number_format($inventorySnapshot['central_units'], 0, ',', '.') }}</strong> · Chi nhánh: <strong>{{ number_format($inventorySnapshot['retail_units_total'], 0, ',', '.') }}</strong> · Đầu kỳ chưa phân bổ: <strong>{{ number_format($inventorySnapshot['unallocated_opening_units'], 0, ',', '.') }}</strong></span>
                    <x-admin.button variant="ghost" size="sm" :href="route('admin.inventory.index')">Mở kho hàng FIFO</x-admin.button>
                </div>
            </div>
        </x-admin.content-card>

        {{-- Thu mua, Điều chuyển & Giao vận --}}
        <x-admin.content-card title="Thu mua, Điều chuyển & Giao vận" heading-id="heading-ops-summary">
            <x-slot:headerActions>
                <x-admin.button variant="ghost" size="sm" :href="route('admin.procurement.index')">Đơn đặt mua</x-admin.button>
            </x-slot:headerActions>
            <div class="bs-ad-card-body">
                <div class="bs-ex-stat-grid">
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Giá trị đơn đặt mua trong kỳ (PO)</div>
                        <div class="bs-ex-stat-value">{{ \App\Support\Formatters::formatVnd($operationalSummary['po_period_value_vnd']) }}</div>
                        <div class="text-[11px] text-[#6E6E73] mt-0.5">{{ number_format($operationalSummary['po_period_count'], 0, ',', '.') }} đơn PO · Không phải chi phí đã trả NCC</div>
                    </div>
                    <div class="bs-ex-stat-tile">
                        <div class="bs-ex-stat-label">Số lượng dự kiến nhập về</div>
                        <div class="bs-ex-stat-value is-brand">{{ number_format($operationalSummary['po_expected_inbound_units'], 0, ',', '.') }} cuốn</div>
                        <div class="text-[11px] text-[#6E6E73] mt-0.5">Từ PO đã gửi / NCC xác nhận / nhập một phần</div>
                    </div>
                </div>

                <div class="bs-ex-ops-list">
                    <a href="{{ route('admin.procurement.index') }}" class="bs-ex-ops-item">
                        <span>PO chờ NCC xác nhận</span>
                        <strong>{{ number_format($operationalSummary['po_awaiting_supplier_confirmation'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.procurement.index') }}" class="bs-ex-ops-item">
                        <span>PO chờ nhập / nhập 1 phần</span>
                        <strong>{{ number_format($operationalSummary['po_awaiting_receipt'] + $operationalSummary['po_partially_received'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.transfers.index') }}" class="bs-ex-ops-item">
                        <span>Điều chuyển chờ duyệt / xuất</span>
                        <strong>{{ number_format($operationalSummary['transfers_awaiting_approval'] + $operationalSummary['transfers_awaiting_dispatch'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.transfers.index') }}" class="bs-ex-ops-item">
                        <span>Điều chuyển đang vận chuyển</span>
                        <strong>{{ number_format($operationalSummary['transfers_in_transit'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.orders.index') }}" class="bs-ex-ops-item">
                        <span>Đơn chờ xác nhận / gom hàng</span>
                        <strong>{{ number_format($operationalSummary['orders_awaiting_confirmation'], 0, ',', '.') }} / {{ number_format($operationalSummary['orders_awaiting_consolidation'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.shipments.index') }}" class="bs-ex-ops-item">
                        <span>Vận đơn chờ giao / thất bại</span>
                        <strong>{{ number_format($operationalSummary['shipments_awaiting_dispatch'], 0, ',', '.') }} / {{ number_format($operationalSummary['shipments_failed_delivery'], 0, ',', '.') }}</strong>
                    </a>
                    <a href="{{ route('admin.orders.index') }}" class="bs-ex-ops-item">
                        <span>COD đã thu chưa đối soát</span>
                        <strong>{{ number_format($operationalSummary['unreconciled_cod_count'], 0, ',', '.') }} ({{ \App\Support\Formatters::formatVnd($operationalSummary['unreconciled_cod_vnd']) }})</strong>
                    </a>
                </div>
            </div>
        </x-admin.content-card>
    </div>

    {{-- ==================== 7. TOP-SELLING PHYSICAL BOOKS & RECENT ORDERS ==================== --}}
    <div class="bs-ex-grid-2">
        {{-- Sách in bán chạy nhất trong kỳ --}}
        <x-admin.content-card title="Sách in bán chạy trong kỳ" heading-id="heading-top-books">
            <x-slot:headerActions>
                <x-admin.button variant="ghost" size="sm" :href="route('admin.books.index')">Danh mục sách</x-admin.button>
            </x-slot:headerActions>
            <div class="bs-ad-card-body">
                @if ($topSellingBooks === [])
                    <div class="bs-ex-empty">Chưa có sách in nào bán hoàn tất hoặc đã thanh toán trong kỳ này.</div>
                @else
                    <div class="bs-ex-book-list">
                        @foreach ($topSellingBooks as $bookRow)
                            <div class="bs-ex-book-row">
                                @if (! empty($bookRow['cover_url']))
                                    <img src="{{ $bookRow['cover_url'] }}" alt="{{ $bookRow['title'] }}" class="bs-ex-book-thumb" loading="lazy">
                                @else
                                    <span class="bs-ex-book-fallback" aria-hidden="true">{{ mb_strtoupper(mb_substr($bookRow['title'], 0, 2)) }}</span>
                                @endif
                                <div class="bs-ex-book-info">
                                    <a href="{{ $bookRow['admin_url'] }}" class="bs-ex-book-title">{{ $bookRow['title'] }}</a>
                                    <div class="bs-ex-book-meta">
                                        {{ $bookRow['edition_label'] }}
                                        @if ($bookRow['sku'] !== '')
                                            · SKU: {{ $bookRow['sku'] }}
                                        @endif
                                    </div>
                                </div>
                                <div class="bs-ex-book-stats">
                                    <div class="bs-ex-book-qty">{{ number_format($bookRow['units_sold'], 0, ',', '.') }} cuốn</div>
                                    <div class="bs-ex-book-rev">{{ \App\Support\Formatters::formatVnd($bookRow['revenue_vnd']) }}</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-admin.content-card>

        {{-- Đơn hàng gần đây trong kỳ --}}
        <x-admin.content-card title="Đơn hàng gần đây trong kỳ" heading-id="heading-recent-orders">
            <x-slot:headerActions>
                <x-admin.button variant="ghost" size="sm" :href="route('admin.orders.index')">Xem tất cả</x-admin.button>
            </x-slot:headerActions>

            @if ($recentOrders->isEmpty())
                <div class="bs-ad-card-body">
                    <div class="bs-ex-empty">Chưa có đơn hàng nào phát sinh trong kỳ báo cáo này.</div>
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th scope="col">Mã đơn / Khách hàng</th>
                            <th scope="col" class="bs-ex-num">Tổng tiền</th>
                            <th scope="col">Trạng thái</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($recentOrders as $order)
                        <tr>
                            <td>
                                <a href="{{ route('admin.orders.show', $order) }}" class="font-semibold text-[#1E4D3B] hover:underline">
                                    {{ $order->order_code }}
                                </a>
                                <div class="text-xs text-[#6E6E73]">
                                    {{ $order->recipient_name }}
                                    @if ($order->fulfillmentBranch)
                                        · {{ $order->fulfillmentBranch->code }}
                                    @elseif ($order->pickupBranch)
                                        · {{ $order->pickupBranch->code }}
                                    @endif
                                </div>
                            </td>
                            <td class="bs-ex-num font-semibold text-[#1D1D1F]">
                                {{ \App\Support\Formatters::formatVnd((int) $order->grand_total_vnd) }}
                            </td>
                            <td>
                                <div class="flex flex-wrap gap-1">
                                    <x-admin.status-badge :variant="$order->status->badgeVariant()">
                                        {{ $order->status->label() }}
                                    </x-admin.status-badge>
                                    <x-admin.status-badge :variant="$order->payment_status->badgeVariant()">
                                        {{ $order->payment_status->label() }}
                                    </x-admin.status-badge>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>
    </div>

    {{-- ==================== 8. SECONDARY SYSTEM SUMMARIES & AUDIT ACTIVITY ==================== --}}
    <section aria-labelledby="heading-system-summary">
        <div class="bs-ex-section-head">
            <h2 id="heading-system-summary" class="bs-ex-section-title">Tổng quan hạ tầng &amp; Quản trị hệ thống</h2>
            <p class="bs-ex-section-note">
                Kho trung tâm: <strong>{{ $centralWarehouse?->name ?? 'Kho Trung Tâm Hệ Thống' }}</strong> ({{ $centralWarehouse?->code ?? 'CENTRAL_WH' }})
            </p>
        </div>

        <div class="bs-ex-system-grid">
            <a href="{{ route('admin.branches.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Chi nhánh bán lẻ hoạt động</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['active_branches'], 0, ',', '.') }} / {{ number_format($systemSummary['total_branches'], 0, ',', '.') }}</span>
            </a>
            <a href="{{ route('admin.suppliers.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Nhà cung cấp hoạt động</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['active_suppliers'], 0, ',', '.') }}</span>
            </a>
            <a href="{{ route('admin.accounts.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Khách hàng (mới trong kỳ)</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['total_customers'], 0, ',', '.') }} <span class="text-xs font-medium text-[#157F3B]">(+{{ number_format($systemSummary['new_customers_period'], 0, ',', '.') }})</span></span>
            </a>
            <a href="{{ route('admin.books.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Tác phẩm đã phát hành</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['published_books'], 0, ',', '.') }}</span>
            </a>
            <a href="{{ route('admin.inventory.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Ấn bản sách in mở bán</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['active_physical_editions'], 0, ',', '.') }}</span>
            </a>
            <a href="{{ route('admin.staff.approvals.index') }}" class="bs-ex-system-tile">
                <span class="bs-ex-stat-label">Nhân sự hoạt động / Chờ duyệt</span>
                <span class="bs-ex-stat-value">{{ number_format($systemSummary['active_staff'], 0, ',', '.') }} / {{ number_format($systemSummary['pending_approvals'], 0, ',', '.') }}</span>
            </a>
        </div>
    </section>

    <div class="bs-ex-grid-2">
        {{-- Đề xuất nhân sự chờ phê duyệt --}}
        <x-admin.content-card title="Phê duyệt nhân sự chờ xử lý" heading-id="heading-pending-approvals">
            <x-slot:headerActions>
                <x-admin.button variant="ghost" size="sm" :href="route('admin.staff.approvals.index')">Xem tất cả</x-admin.button>
            </x-slot:headerActions>
            @if ($pendingProposals->isEmpty())
                <div class="bs-ad-card-body">
                    <div class="bs-ex-empty">Không có đề xuất kích hoạt nhân sự nào đang chờ phê duyệt.</div>
                </div>
            @else
                <x-admin.data-table>
                    <x-slot:head>
                        <tr>
                            <th scope="col">Nhân sự</th>
                            <th scope="col">Chi nhánh</th>
                            <th scope="col">Ngày đề xuất</th>
                        </tr>
                    </x-slot:head>
                    @foreach ($pendingProposals as $proposal)
                        <tr>
                            <td>
                                <div class="font-semibold text-[#1D1D1F]">{{ $proposal->user?->name ?? 'Nhân sự' }}</div>
                                <div class="text-xs text-[#6E6E73]">{{ $proposal->user?->staffProfile?->position ?: 'Nhân viên' }}</div>
                            </td>
                            <td class="text-xs text-[#6E6E73]">{{ $proposal->branch?->name ?: 'Toàn hệ thống' }}</td>
                            <td class="text-xs text-[#6E6E73]">{{ $proposal->proposed_at ? format_date($proposal->proposed_at) : '—' }}</td>
                        </tr>
                    @endforeach
                </x-admin.data-table>
            @endif
        </x-admin.content-card>

        {{-- Nhật ký kiểm toán gần đây --}}
        <x-admin.content-card title="Nhật ký hoạt động gần đây" heading-id="heading-recent-audit">
            <x-slot:headerActions>
                <x-admin.button variant="ghost" size="sm" :href="route('admin.audit-logs.index')">Toàn bộ nhật ký</x-admin.button>
            </x-slot:headerActions>
            <div class="bs-ad-card-body">
                @if ($recentActivities->isEmpty())
                    <div class="bs-ex-empty">Chưa có sự kiện kiểm toán nào được ghi nhận gần đây.</div>
                @else
                    <div class="bs-ex-audit-list">
                        @foreach ($recentActivities as $log)
                            @php
                                $actionLabel = $log->action instanceof \App\Enums\AuditAction
                                    ? mb_strtolower($log->action->label())
                                    : (string) $log->action;
                                $timeDiff = $log->occurred_at ? $log->occurred_at->locale('vi')->diffForHumans(['parts' => 1]) : 'Vừa xong';
                            @endphp
                            <div class="bs-ex-audit-item">
                                <div class="min-w-0">
                                    <strong>{{ $log->actor?->name ?? 'Hệ thống' }}</strong>
                                    <span>{{ $actionLabel }}</span>
                                    @if ($log->targetUser)
                                        <span class="text-[#6E6E73]">· {{ $log->targetUser->name }}</span>
                                    @endif
                                    @if ($log->branch)
                                        <span class="text-[#6E6E73]">({{ $log->branch->code }})</span>
                                    @endif
                                </div>
                                <span class="text-xs text-[#6E6E73] whitespace-nowrap">{{ $timeDiff }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </x-admin.content-card>
    </div>
</div>
@endsection
