<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Authorization\AuthorizationService;
use App\Services\Reporting\CommercialReportingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Báo cáo kinh doanh chuyên sâu, phân tích chi nhánh, thanh toán COD, tồn kho FIFO, thu mua và giao vận.
 *
 * Luồng xử lý:
 * - GET /quan-tri/bao-cao-kinh-doanh (`admin.reports.commerce`)
 *   -> Middleware (`auth`, `account.active`, `staff.active`)
 *   -> CommercialReportController::index -> CommercialReportingService (nguồn chuẩn duy nhất)
 *   -> View `admin.reports.commerce` (7 phân hệ báo cáo theo tab, bộ lọc kỳ & chi nhánh).
 * - GET /quan-tri/bao-cao-kinh-doanh/xuat-csv (`admin.reports.commerce.export`)
 *   -> CommercialReportController::exportCsv -> StreamedResponse UTF-8 BOM + chống tiêm công thức CSV.
 *
 * Quy tắc trung thực số liệu:
 * - Dùng chung định nghĩa chỉ số với Bảng điều khiển Quản trị (`CommercialReportingService`).
 * - Doanh thu thực thu neo theo thời điểm xác nhận thu tiền (`payments.confirmed_at / reconciled_at`).
 * - Doanh số đơn hàng & giá vốn FIFO neo theo ngày đặt đơn (`orders.placed_at / created_at`).
 * - Tồn kho là ảnh chụp hiện tại (không phụ thuộc bộ lọc ngày).
 * - Điều chuyển nội bộ không bao giờ tính là doanh thu; đơn chưa rõ giá vốn được tách riêng khỏi lợi nhuận gộp.
 */
class CommercialReportController extends Controller
{
    /**
     * Danh sách 7 phân hệ báo cáo kinh doanh chuẩn.
     *
     * @var array<string, string>
     */
    private const REPORT_TABS = [
        'overview' => 'Tổng hợp kinh doanh',
        'sales' => 'Bán hàng và sản phẩm',
        'branches' => 'Hiệu quả chi nhánh',
        'payments' => 'Thanh toán và đối soát COD',
        'inventory' => 'Tồn kho và giá vốn',
        'procurement' => 'Thu mua và nhà cung cấp',
        'suppliers' => 'Lợi nhuận nhà cung cấp (FIFO)',
        'fulfillment' => 'Giao nhận và hoàn hàng',
    ];

    public function __construct(
        private readonly AuthorizationService $authorization,
        private readonly CommercialReportingService $reporting,
    ) {}

    /**
     * Hiển thị báo cáo kinh doanh tổng hợp và chi tiết theo 7 phân hệ trong phạm vi chi nhánh được phân quyền.
     */
    public function index(Request $request): View
    {
        [$accessibleBranchIds, $canViewProcurement] = $this->authorizeReportAccess($request);

        $periodData = $this->reporting->resolvePeriod($request);
        $branchScope = $this->reporting->resolveBranchScope($request, $accessibleBranchIds);
        $scopedBranchIds = $branchScope['scoped_branch_ids'];

        $tabs = $this->availableTabs($canViewProcurement);
        $activeTab = $this->resolveTab($request, $tabs);
        $selectedSupplierId = $this->parsePositiveIntQuery($request, 'supplier_id');
        $selectedEditionId = $this->parsePositiveIntQuery($request, 'edition_id');

        // 1. Chỉ số thương mại & giá vốn FIFO kỳ hiện tại + kỳ so sánh liền kề
        $commerceSummary = $this->reporting->getCommerceAndCogsSummary(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );
        $previousCommerceSummary = $this->reporting->getCommerceAndCogsSummary(
            $scopedBranchIds,
            $periodData['prev_start_utc'],
            $periodData['prev_end_utc'],
        );

        // 2. Xu hướng theo ngày / tuần / tháng
        $trendSeries = $this->reporting->getTrendSeries(
            $scopedBranchIds,
            $periodData['start_local'],
            $periodData['end_local'],
            $periodData['granularity'],
        );

        // 3. Bán hàng & Sản phẩm + Danh mục
        $salesAnalytics = $this->reporting->getSalesAndProductAnalytics(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
            15,
        );

        // 4. Hiệu quả chi nhánh
        $branchPerformance = $this->reporting->getBranchPerformance(
            $scopedBranchIds,
            $branchScope['branches'],
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        // 5. Thanh toán & Đối soát COD + Hóa đơn
        $paymentBreakdown = $this->reporting->getPaymentAndCodBreakdown(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        // 6. Tồn kho hiện tại (ảnh chụp thời điểm hiện tại, không phụ thuộc bộ lọc ngày)
        $stockReport = $this->reporting->getInventorySnapshot(
            $scopedBranchIds,
            $canViewProcurement && $branchScope['selected_branch_id'] === null,
        );
        $inventoryHealth = $this->reporting->getInventoryHealthDetails($scopedBranchIds, 15);

        // 7. Thu mua & Nhà cung cấp (chỉ Super Admin / Kho trung tâm)
        $procurementReport = $canViewProcurement
            ? $this->reporting->getProcurementReport()
            : [
                'total_po_count' => 0,
                'received_po_count' => 0,
                'received_po_value_vnd' => 0,
                'supplier_rows' => collect(),
            ];
        $procurementAnalytics = $canViewProcurement
            ? $this->reporting->getProcurementAnalytics($periodData['start_utc'], $periodData['end_utc'])
            : [
                'period_po_count' => 0,
                'period_po_value_vnd' => 0,
                'goods_receipts_count' => 0,
                'received_units' => 0,
                'received_value_vnd' => 0,
                'status_breakdown' => [],
                'supplier_rows' => [],
                'recent_receipts' => [],
            ];

        $supplierProfitability = $canViewProcurement
            ? $this->reporting->getSupplierProfitabilityReport(
                $scopedBranchIds,
                $periodData['start_utc'],
                $periodData['end_utc'],
                $selectedSupplierId,
                $selectedEditionId,
            )
            : [
                'summary' => [
                    'total_net_sold_quantity' => 0,
                    'total_allocated_merchandise_sales_vnd' => 0,
                    'total_known_cost_sales_vnd' => 0,
                    'total_known_fifo_cogs_vnd' => 0,
                    'total_matched_gross_profit_vnd' => 0,
                    'gross_margin_percent' => null,
                    'total_unknown_cost_sold_quantity' => 0,
                    'total_remaining_stock_qty' => 0,
                    'total_remaining_stock_value_vnd' => 0,
                    'total_received_quantity' => 0,
                    'total_received_value_vnd' => 0,
                    'suppliers_count' => 0,
                    'has_unknown_supplier_data' => false,
                ],
                'suppliers' => [],
                'unknown_supplier' => null,
                'estimated_basis_label' => 'Ước tính từ báo giá hiện tại',
                'estimated_offers' => [],
                'filter_options' => [
                    'suppliers' => [],
                    'editions' => [],
                ],
            ];

        // 8. Giao nhận & Hàng hoàn
        $fulfillmentAnalytics = $this->reporting->getFulfillmentAndReturnAnalytics(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        $kpiDeltas = [
            'collected_revenue' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['collected_revenue_vnd'],
                $previousCommerceSummary['collected_revenue_vnd'],
            ),
            'net_completed_sales' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['net_completed_sales_vnd'],
                $previousCommerceSummary['net_completed_sales_vnd'],
            ),
            'known_cost_cogs' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['known_cost_cogs_vnd'],
                $previousCommerceSummary['known_cost_cogs_vnd'],
            ),
            'gross_profit' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['gross_profit_vnd'],
                $previousCommerceSummary['gross_profit_vnd'],
            ),
            'unpaid_cod' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['unpaid_cod_value_vnd'],
                $previousCommerceSummary['unpaid_cod_value_vnd'],
            ),
            'refunded_amount' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['refunded_amount_vnd'],
                $previousCommerceSummary['refunded_amount_vnd'],
            ),
            'total_orders' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['total_orders'],
                $previousCommerceSummary['total_orders'],
            ),
            'average_completed_order' => $this->reporting->calculateDeltaPercent(
                $commerceSummary['average_completed_order_value_vnd'],
                $previousCommerceSummary['average_completed_order_value_vnd'],
            ),
        ];

        return view('admin.reports.commerce', [
            'periodData' => $periodData,
            'periodPresets' => $this->reporting->periodPresets(),
            'branchScope' => $branchScope,
            'tabs' => $tabs,
            'activeTab' => $activeTab,
            'commerceSummary' => $commerceSummary,
            'previousCommerceSummary' => $previousCommerceSummary,
            'kpiDeltas' => $kpiDeltas,
            'trendSeries' => $trendSeries,
            'salesAnalytics' => $salesAnalytics,
            'branchPerformance' => $branchPerformance,
            'paymentBreakdown' => $paymentBreakdown,
            'stockReport' => $stockReport,
            'inventoryHealth' => $inventoryHealth,
            'procurementReport' => $procurementReport,
            'procurementAnalytics' => $procurementAnalytics,
            'supplierProfitability' => $supplierProfitability,
            'selectedSupplierId' => $selectedSupplierId,
            'selectedEditionId' => $selectedEditionId,
            'fulfillmentAnalytics' => $fulfillmentAnalytics,
            'canViewProcurement' => $canViewProcurement,
        ]);
    }

    /**
     * Xuất tệp CSV (UTF-8 BOM, chống tiêm công thức) đúng phạm vi phân quyền, kỳ báo cáo và tab đang chọn.
     *
     * Entry point: GET /quan-tri/bao-cao-kinh-doanh/xuat-csv (`admin.reports.commerce.export`)
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        [$accessibleBranchIds, $canViewProcurement] = $this->authorizeReportAccess($request);

        $requestedTab = trim((string) $request->query('tab', 'overview'));
        if (in_array($requestedTab, ['procurement', 'suppliers'], true) && ! $canViewProcurement) {
            abort(403, 'Bạn không có quyền xuất báo cáo Thu mua và lợi nhuận nhà cung cấp.');
        }

        $periodData = $this->reporting->resolvePeriod($request);
        $branchScope = $this->reporting->resolveBranchScope($request, $accessibleBranchIds);
        $scopedBranchIds = $branchScope['scoped_branch_ids'];

        $tabs = $this->availableTabs($canViewProcurement);
        $activeTab = $this->resolveTab($request, $tabs);
        $selectedSupplierId = $this->parsePositiveIntQuery($request, 'supplier_id');
        $selectedEditionId = $this->parsePositiveIntQuery($request, 'edition_id');

        [$headers, $rows] = $this->buildCsvPayload(
            $activeTab,
            $scopedBranchIds,
            $branchScope,
            $periodData,
            $canViewProcurement,
            $selectedSupplierId,
            $selectedEditionId,
        );

        $dateSuffix = $periodData['start_local']->format('Ymd').'-'.$periodData['end_local']->format('Ymd');
        $filename = "bao-cao-kinh-doanh-{$activeTab}-{$dateSuffix}.csv";

        return response()->streamDownload(function () use ($headers, $rows): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM để Excel trên Windows hiển thị chuẩn tiếng Việt có dấu
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, array_map([$this, 'sanitizeCsvCell'], $headers));

            foreach ($rows as $row) {
                fputcsv($handle, array_map([$this, 'sanitizeCsvCell'], $row));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * Kiểm tra quyền truy cập Báo cáo kinh doanh và xác định phạm vi chi nhánh / quyền xem thu mua.
     *
     * @return array{0: list<int>|null, 1: bool}
     */
    private function authorizeReportAccess(Request $request): array
    {
        $user = $request->user();
        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($user);

        abort_if(
            $accessibleBranchIds !== null && $accessibleBranchIds === [],
            403,
            'Bạn không có quyền truy cập Báo cáo kinh doanh.',
        );

        $canViewProcurement = $this->authorization->isEffectiveSuperAdmin($user)
            || $this->authorization->canAccessCentralWarehouse($user);

        return [$accessibleBranchIds, $canViewProcurement];
    }

    /**
     * Danh sách tab được phép hiển thị cho người dùng hiện tại.
     *
     * @return array<string, string>
     */
    private function availableTabs(bool $canViewProcurement): array
    {
        $tabs = self::REPORT_TABS;
        if (! $canViewProcurement) {
            unset($tabs['procurement'], $tabs['suppliers']);
        }

        return $tabs;
    }

    /**
     * Phân giải tab báo cáo hợp lệ từ query string.
     *
     * @param  array<string, string>  $availableTabs
     */
    private function resolveTab(Request $request, array $availableTabs): string
    {
        $tab = trim((string) $request->query('tab', 'overview'));

        return array_key_exists($tab, $availableTabs) ? $tab : 'overview';
    }

    /**
     * Xây dựng tiêu đề cột và dòng dữ liệu CSV tương ứng với từng phân hệ báo cáo.
     *
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $branchScope
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildCsvPayload(
        string $tab,
        ?array $scopedBranchIds,
        array $branchScope,
        array $periodData,
        bool $canViewProcurement,
        ?int $supplierId = null,
        ?int $editionId = null,
    ): array {
        return match ($tab) {
            'sales' => $this->buildSalesCsv($scopedBranchIds, $periodData),
            'branches' => $this->buildBranchesCsv($scopedBranchIds, $branchScope, $periodData),
            'payments' => $this->buildPaymentsCsv($scopedBranchIds, $periodData),
            'inventory' => $this->buildInventoryCsv($scopedBranchIds, $canViewProcurement && $branchScope['selected_branch_id'] === null),
            'procurement' => $this->buildProcurementCsv($periodData),
            'suppliers' => $this->buildSuppliersProfitabilityCsv($scopedBranchIds, $periodData, $supplierId, $editionId),
            'fulfillment' => $this->buildFulfillmentCsv($scopedBranchIds, $periodData),
            default => $this->buildOverviewCsv($scopedBranchIds, $periodData),
        };
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildOverviewCsv(?array $scopedBranchIds, array $periodData): array
    {
        $summary = $this->reporting->getCommerceAndCogsSummary(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );
        $trend = $this->reporting->getTrendSeries(
            $scopedBranchIds,
            $periodData['start_local'],
            $periodData['end_local'],
            $periodData['granularity'],
        );

        $headers = [
            'Mốc thời gian',
            'Số đơn hàng (theo ngày đặt)',
            'Doanh thu thực thu (VNĐ - theo ngày thu tiền)',
            'Giá trị bán hoàn tất (VNĐ)',
            'Giá vốn FIFO xác định (VNĐ)',
            'Lợi nhuận gộp xác định (VNĐ)',
        ];

        $rows = [];
        foreach ($trend['points'] as $point) {
            $rows[] = [
                (string) $point['full_label'],
                (int) $point['orders_count'],
                (int) $point['collected_revenue_vnd'],
                (int) $point['completed_sales_vnd'],
                (int) $point['known_cogs_vnd'],
                (int) $point['known_gross_profit_vnd'],
            ];
        }

        $rows[] = [
            'TỔNG KỲ ('.$periodData['label'].')',
            (int) $summary['total_orders'],
            (int) $summary['collected_revenue_vnd'],
            (int) $summary['net_completed_sales_vnd'],
            (int) $summary['known_cost_cogs_vnd'],
            (int) $summary['gross_profit_vnd'],
        ];

        return [$headers, $rows];
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildSalesCsv(?array $scopedBranchIds, array $periodData): array
    {
        $sales = $this->reporting->getSalesAndProductAnalytics(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
            100,
        );

        $headers = [
            'Tên sách',
            'Phiên bản',
            'Mã SKU',
            'Số lượng bán',
            'Số đơn',
            'Doanh thu (VNĐ)',
            'Giá vốn FIFO (VNĐ)',
            'Lợi nhuận gộp (VNĐ)',
            'Tồn khả dụng hiện tại',
        ];

        $rows = [];
        foreach ($sales['products'] as $item) {
            $rows[] = [
                (string) $item['title'],
                (string) $item['edition_label'],
                (string) ($item['sku'] !== '' ? $item['sku'] : '—'),
                (int) $item['units_sold'],
                (int) $item['orders_count'],
                (int) $item['revenue_vnd'],
                $item['known_cogs_vnd'] !== null ? (int) $item['known_cogs_vnd'] : 'Chưa rõ giá vốn',
                $item['gross_profit_vnd'] !== null ? (int) $item['gross_profit_vnd'] : 'Chưa rõ giá vốn',
                (int) $item['available_stock'],
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $branchScope
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildBranchesCsv(?array $scopedBranchIds, array $branchScope, array $periodData): array
    {
        $branches = $this->reporting->getBranchPerformance(
            $scopedBranchIds,
            $branchScope['branches'],
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        $headers = [
            'Mã chi nhánh',
            'Tên chi nhánh',
            'Loại hình',
            'Tổng số đơn',
            'Đơn hoàn tất',
            'Tỷ lệ hoàn tất (%)',
            'Giá trị bán hoàn tất (VNĐ)',
            'Doanh thu thực thu (VNĐ)',
            'COD chưa thu (VNĐ)',
            'Tồn kho khả dụng hiện tại',
        ];

        $rows = [];
        foreach ($branches as $row) {
            $rows[] = [
                (string) $row['branch_code'],
                (string) $row['branch_name'],
                (string) $row['branch_type_label'],
                (int) $row['orders_count'],
                (int) $row['completed_orders'],
                $row['completion_rate_percent'] !== null ? (string) $row['completion_rate_percent'] : '—',
                (int) $row['net_completed_sales_vnd'],
                (int) $row['collected_revenue_vnd'],
                (int) $row['unpaid_cod_vnd'],
                (int) $row['current_available_units'],
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildPaymentsCsv(?array $scopedBranchIds, array $periodData): array
    {
        $payments = $this->reporting->getPaymentAndCodBreakdown(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        $headers = [
            'Nhóm chỉ tiêu',
            'Chi tiết',
            'Số lượng giao dịch / chứng từ',
            'Giá trị (VNĐ)',
        ];

        $rows = [];
        foreach ($payments['by_method'] as $m) {
            $rows[] = ['Phương thức thanh toán', (string) $m['label'], (int) $m['tx_count'], (int) $m['paid_vnd']];
        }
        foreach ($payments['by_status'] as $s) {
            $rows[] = ['Trạng thái thanh toán', (string) $s['label'], (int) $s['tx_count'], (int) $s['amount_vnd']];
        }
        $rows[] = ['Đối soát COD', 'COD đã thu trong kỳ', (int) $payments['cod']['collected_count'], (int) $payments['cod']['collected_vnd']];
        $rows[] = ['Đối soát COD', 'COD đã đối soát', (int) $payments['cod']['reconciled_count'], (int) $payments['cod']['reconciled_vnd']];
        $rows[] = ['Đối soát COD', 'COD chờ đối soát', (int) $payments['cod']['unreconciled_count'], (int) $payments['cod']['unreconciled_vnd']];
        $rows[] = ['Đối soát COD', 'COD chưa thu (đơn đang mở)', (int) $payments['cod']['pending_count'], (int) $payments['cod']['pending_vnd']];
        $rows[] = ['Hoàn tiền', 'Đơn đã hoàn tiền', (int) $payments['refunds']['count'], (int) $payments['refunds']['amount_vnd']];
        $rows[] = ['Hóa đơn thương mại', 'Hóa đơn đã phát hành', (int) $payments['invoices']['issued_count'], (int) $payments['invoices']['issued_value_vnd']];
        $rows[] = ['Hóa đơn thương mại', 'Hóa đơn đã hủy', (int) $payments['invoices']['cancelled_count'], (int) $payments['invoices']['cancelled_value_vnd']];

        return [$headers, $rows];
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildInventoryCsv(?array $scopedBranchIds, bool $includeUnallocated): array
    {
        $stock = $this->reporting->getInventorySnapshot($scopedBranchIds, $includeUnallocated);

        $headers = [
            'Mã địa điểm',
            'Tên kho / chi nhánh',
            'Loại hình',
            'Khả dụng hiện tại',
            'Đang giữ chỗ',
            'Tổng tồn lô',
            'Giá trị tồn xác định giá vốn (VNĐ)',
            'Số lượng chưa rõ giá vốn',
        ];

        $rows = [];
        foreach ($stock['branch_rows'] as $row) {
            $rows[] = [
                (string) $row['branch']->code,
                (string) $row['branch']->name,
                (string) $row['branch']->type->label(),
                (int) $row['available_units'],
                (int) $row['reserved_units'],
                (int) $row['on_hand_units'],
                (int) $row['known_value_vnd'],
                (int) $row['unknown_cost_units'],
            ];
        }

        return [$headers, $rows];
    }

    /**
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildProcurementCsv(array $periodData): array
    {
        $procurement = $this->reporting->getProcurementAnalytics(
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        $headers = [
            'Mã nhà cung cấp',
            'Tên nhà cung cấp',
            'Số đơn đặt mua (PO) trong kỳ',
            'Số cuốn đặt mua',
            'Số cuốn thực nhập',
            'Tổng giá trị thực nhập (VNĐ)',
        ];

        $rows = [];
        foreach ($procurement['supplier_rows'] as $row) {
            $rows[] = [
                (string) $row['code'],
                (string) $row['name'],
                (int) $row['po_count'],
                (int) $row['ordered_units'],
                (int) $row['received_units'],
                (int) $row['received_value_vnd'],
            ];
        }

        return [$headers, $rows];
    }

    /**
     * Xuất CSV cho tab Lợi nhuận thực tế theo Nhà cung cấp (FIFO) kèm nhóm chưa gắn nhà cung cấp nếu có.
     *
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildSuppliersProfitabilityCsv(
        ?array $scopedBranchIds,
        array $periodData,
        ?int $supplierId,
        ?int $editionId,
    ): array {
        $report = $this->reporting->getSupplierProfitabilityReport(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
            $supplierId,
            $editionId,
        );

        $headers = [
            'Mã nhà cung cấp',
            'Tên nhà cung cấp',
            'Số ấn bản cung ứng',
            'SL nhập trong kỳ',
            'Giá trị nhập trong kỳ (VNĐ)',
            'Giá nhập TB gia quyền (VNĐ)',
            'Giá nhập gần nhất (VNĐ)',
            'SL bán ròng (FIFO)',
            'Doanh thu hàng hóa phân bổ (VNĐ)',
            'Giá vốn FIFO xác định (VNĐ)',
            'Lợi nhuận gộp thực tế (VNĐ)',
            'Biên lợi nhuận gộp (%)',
            'SL bán chưa rõ giá vốn',
            'Tồn kho còn lại (cuốn)',
            'Giá trị tồn còn lại (VNĐ)',
        ];

        $allRows = $report['suppliers'];
        if ($report['unknown_supplier'] !== null) {
            $allRows[] = $report['unknown_supplier'];
        }

        $rows = [];
        foreach ($allRows as $row) {
            $rows[] = [
                (string) $row['supplier_code'],
                (string) $row['supplier_name'],
                (int) $row['supplied_editions_count'],
                (int) $row['received_quantity'],
                (int) $row['received_value_vnd'],
                $row['weighted_avg_acquisition_cost_vnd'] !== null ? (int) $row['weighted_avg_acquisition_cost_vnd'] : '—',
                $row['latest_acquisition_cost_vnd'] !== null ? (int) $row['latest_acquisition_cost_vnd'] : '—',
                (int) $row['net_sold_quantity'],
                (int) $row['allocated_merchandise_sales_vnd'],
                (int) $row['known_fifo_cogs_vnd'],
                (int) $row['matched_gross_profit_vnd'],
                $row['gross_margin_percent'] !== null ? (string) $row['gross_margin_percent'] : '—',
                (int) $row['unknown_cost_sold_quantity'],
                (int) $row['remaining_stock_qty'],
                (int) $row['remaining_stock_value_vnd'],
            ];
        }

        return [$headers, $rows];
    }

    /**
     * Phân giải tham số query số nguyên dương an toàn (bỏ qua giá trị không hợp lệ).
     */
    private function parsePositiveIntQuery(Request $request, string $key): ?int
    {
        $raw = trim((string) $request->query($key, ''));
        if ($raw === '' || ! ctype_digit($raw)) {
            return null;
        }

        $value = (int) $raw;

        return $value > 0 ? $value : null;
    }

    /**
     * @param  list<int>|null  $scopedBranchIds
     * @param  array<string, mixed>  $periodData
     * @return array{0: list<string>, 1: list<list<string|int|float>>}
     */
    private function buildFulfillmentCsv(?array $scopedBranchIds, array $periodData): array
    {
        $fulfillment = $this->reporting->getFulfillmentAndReturnAnalytics(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        $headers = [
            'Trạng thái vận đơn',
            'Số lượng vận đơn trong kỳ',
            'Tổng giá trị COD trên vận đơn (VNĐ)',
        ];

        $rows = [];
        foreach ($fulfillment['status_breakdown'] as $row) {
            $rows[] = [
                (string) $row['label'],
                (int) $row['count'],
                (int) $row['cod_vnd'],
            ];
        }

        $rows[] = [
            'Phiếu tiếp nhận hàng hoàn (Bán lại: '.$fulfillment['sellable_units'].' / Hư hỏng: '.$fulfillment['damaged_units'].')',
            (int) $fulfillment['returns_count'],
            0,
        ];

        return [$headers, $rows];
    }

    /**
     * Trung hòa nguy cơ CSV Formula Injection (tiền tố `'` khi ô bắt đầu bằng `=`, `+`, `-`, `@`, `\t`, `\r`).
     */
    private function sanitizeCsvCell(string|int|float $value): string
    {
        $text = (string) $value;
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$text;
        }

        return $text;
    }
}
