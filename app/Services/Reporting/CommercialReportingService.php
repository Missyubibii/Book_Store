<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\InventoryLotOrigin;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StockTransferStatus;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\StockTransfer;
use App\Models\StockTransferLotAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/**
 * Dịch vụ báo cáo thương mại, tài chính, tồn kho FIFO và vận hành chuẩn hóa duy nhất cho Book_Store.
 *
 * Dùng chung cho cả `AdminDashboardController` (`/quan-tri`) và `CommercialReportController`
 * (`/quan-tri/bao-cao-kinh-doanh`) để đảm bảo một định nghĩa nhất quán duy nhất cho:
 * - Kỳ báo cáo & kỳ so sánh liền kề (`Asia/Ho_Chi_Minh`).
 * - Doanh thu thực thu, giá trị bán hoàn tất, COD chưa thu, hoàn tiền, giá vốn FIFO và lợi nhuận gộp.
 * - Tồn kho hiện tại (tách biệt hoàn toàn khỏi bộ lọc ngày doanh số).
 * - Tóm tắt thu mua, điều chuyển, giao vận và cảnh báo quản trị ưu tiên.
 *
 * Quy tắc trung thực số liệu:
 * - Điều chuyển nội bộ không bao giờ được tính là doanh thu.
 * - Lợi nhuận gộp chỉ tính trên đơn đã thanh toán / hoàn tất có `has_unknown_cost = false` và `cogs_vnd IS NOT NULL`.
 * - Không bao giờ chia cho 0 hoặc tự suy diễn % tăng trưởng khi kỳ trước bằng 0.
 * - Mọi tổng hợp số liệu lớn thực hiện trực tiếp tại tầng CSDL.
 */
class CommercialReportingService
{
    public const LOW_STOCK_THRESHOLD = 5;

    /**
     * Danh sách preset kỳ báo cáo chuẩn cho giao diện quản trị.
     *
     * @return list<array{key: string, label: string}>
     */
    public function periodPresets(): array
    {
        return [
            ['key' => 'today', 'label' => 'Hôm nay'],
            ['key' => '7_days', 'label' => '7 ngày'],
            ['key' => '30_days', 'label' => '30 ngày'],
            ['key' => 'this_month', 'label' => 'Tháng này'],
            ['key' => 'last_month', 'label' => 'Tháng trước'],
            ['key' => 'this_year', 'label' => 'Năm nay'],
        ];
    }

    /**
     * Phân giải và kiểm định kỳ báo cáo cùng kỳ so sánh tương đương liền kề theo múi giờ Việt Nam.
     *
     * @return array{
     *     period: string,
     *     label: string,
     *     previous_label: string,
     *     start_local: CarbonImmutable,
     *     end_local: CarbonImmutable,
     *     start_utc: CarbonImmutable,
     *     end_utc: CarbonImmutable,
     *     prev_start_local: CarbonImmutable,
     *     prev_end_local: CarbonImmutable,
     *     prev_start_utc: CarbonImmutable,
     *     prev_end_utc: CarbonImmutable,
     *     start_date_input: string,
     *     end_date_input: string,
     *     span_days: int,
     *     granularity: string,
     *     timezone: string,
     *     error: string|null
     * }
     */
    public function resolvePeriod(Request $request): array
    {
        $tz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        $nowLocal = CarbonImmutable::now($tz);
        $allowedPeriods = ['today', '7_days', '30_days', 'this_month', 'last_month', 'this_year', 'custom'];

        $period = (string) $request->query('period', '30_days');
        if (! in_array($period, $allowedPeriods, true)) {
            $period = '30_days';
        }

        $startDateInput = trim((string) $request->query('start_date', ''));
        $endDateInput = trim((string) $request->query('end_date', ''));
        $periodError = null;

        if ($period === 'custom') {
            $validator = Validator::make(
                ['start_date' => $startDateInput, 'end_date' => $endDateInput],
                [
                    'start_date' => ['required', 'date', 'before_or_equal:end_date', 'before_or_equal:'.$nowLocal->toDateString()],
                    'end_date' => ['required', 'date', 'after_or_equal:start_date', 'before_or_equal:'.$nowLocal->toDateString()],
                ],
                [
                    'start_date.required' => 'Vui lòng chọn ngày bắt đầu.',
                    'start_date.date' => 'Ngày bắt đầu không hợp lệ.',
                    'start_date.before_or_equal' => 'Ngày bắt đầu phải trước hoặc bằng ngày kết thúc và không vượt quá hôm nay.',
                    'end_date.required' => 'Vui lòng chọn ngày kết thúc.',
                    'end_date.date' => 'Ngày kết thúc không hợp lệ.',
                    'end_date.after_or_equal' => 'Ngày kết thúc phải sau hoặc bằng ngày bắt đầu.',
                    'end_date.before_or_equal' => 'Ngày kết thúc không được vượt quá hôm nay.',
                ]
            );

            if ($validator->fails()) {
                $periodError = $validator->errors()->first();
                $period = '30_days';
                $startLocal = $nowLocal->subDays(29)->startOfDay();
                $endLocal = $nowLocal->endOfDay();
                $label = '30 ngày qua';
            } else {
                $startLocal = CarbonImmutable::parse($startDateInput, $tz)->startOfDay();
                $endLocal = CarbonImmutable::parse($endDateInput, $tz)->endOfDay();
                $label = 'Từ '.$startLocal->format('d/m/Y').' đến '.$endLocal->format('d/m/Y');
            }
        } else {
            [$startLocal, $endLocal, $label] = match ($period) {
                'today' => [
                    $nowLocal->startOfDay(),
                    $nowLocal->endOfDay(),
                    'Hôm nay ('.$nowLocal->format('d/m/Y').')',
                ],
                '7_days' => [
                    $nowLocal->subDays(6)->startOfDay(),
                    $nowLocal->endOfDay(),
                    '7 ngày qua',
                ],
                'this_month' => [
                    $nowLocal->startOfMonth()->startOfDay(),
                    $nowLocal->endOfDay(),
                    'Tháng này ('.$nowLocal->format('m/Y').')',
                ],
                'last_month' => [
                    $nowLocal->subMonthNoOverflow()->startOfMonth()->startOfDay(),
                    $nowLocal->subMonthNoOverflow()->endOfMonth()->endOfDay(),
                    'Tháng trước ('.$nowLocal->subMonthNoOverflow()->format('m/Y').')',
                ],
                'this_year' => [
                    $nowLocal->startOfYear()->startOfDay(),
                    $nowLocal->endOfDay(),
                    'Năm nay ('.$nowLocal->year.')',
                ],
                default => [
                    $nowLocal->subDays(29)->startOfDay(),
                    $nowLocal->endOfDay(),
                    '30 ngày qua',
                ],
            };
        }

        $spanDays = max(1, (int) $startLocal->startOfDay()->diffInDays($endLocal->startOfDay()) + 1);

        if ($period === 'last_month') {
            $prevMonth = $startLocal->subMonthNoOverflow();
            $prevStartLocal = $prevMonth->startOfMonth()->startOfDay();
            $prevEndLocal = $prevMonth->endOfMonth()->endOfDay();
        } else {
            $prevEndLocal = $startLocal->subDay()->endOfDay();
            $prevStartLocal = $prevEndLocal->subDays($spanDays - 1)->startOfDay();
        }

        $granularity = match (true) {
            $spanDays <= 31 => 'day',
            $spanDays <= 90 => 'week',
            default => 'month',
        };

        $previousLabel = $prevStartLocal->isSameDay($prevEndLocal)
            ? $prevStartLocal->format('d/m/Y')
            : $prevStartLocal->format('d/m/Y').' – '.$prevEndLocal->format('d/m/Y');

        return [
            'period' => $period,
            'label' => $label,
            'previous_label' => $previousLabel,
            'start_local' => $startLocal,
            'end_local' => $endLocal,
            'start_utc' => $startLocal->utc(),
            'end_utc' => $endLocal->utc(),
            'prev_start_local' => $prevStartLocal,
            'prev_end_local' => $prevEndLocal,
            'prev_start_utc' => $prevStartLocal->utc(),
            'prev_end_utc' => $prevEndLocal->utc(),
            'start_date_input' => $startDateInput !== '' ? $startDateInput : $startLocal->toDateString(),
            'end_date_input' => $endDateInput !== '' ? $endDateInput : $endLocal->toDateString(),
            'span_days' => $spanDays,
            'granularity' => $granularity,
            'timezone' => $tz,
            'error' => $periodError,
        ];
    }

    /**
     * Tính tỷ lệ biến động (%) so với kỳ trước một cách trung thực.
     * Trả về `null` khi kỳ trước <= 0 để tránh chia cho 0 hoặc bịa đặt phần trăm tăng trưởng.
     */
    public function calculateDeltaPercent(int|float $current, int|float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * Phân giải và kiểm định bộ lọc phạm vi chi nhánh (toàn hệ thống hoặc một chi nhánh đang hoạt động).
     *
     * @param  list<int>|null  $authorizedBranchIds
     * @return array{
     *     branches: Collection<int, Branch>,
     *     selected_branch_id: int|null,
     *     selected_branch: Branch|null,
     *     scoped_branch_ids: list<int>|null,
     *     scope_label: string
     * }
     */
    public function resolveBranchScope(Request $request, ?array $authorizedBranchIds = null): array
    {
        $branchesQuery = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name');

        if ($authorizedBranchIds !== null) {
            $branchesQuery->whereIn('id', $authorizedBranchIds);
        }

        /** @var Collection<int, Branch> $branches */
        $branches = $branchesQuery->get(['id', 'code', 'name', 'type', 'status']);

        $rawBranchId = trim((string) $request->query('branch_id', 'all'));
        $selectedBranch = null;

        if ($rawBranchId !== '' && $rawBranchId !== 'all' && ctype_digit($rawBranchId)) {
            $candidateId = (int) $rawBranchId;
            $selectedBranch = $branches->firstWhere('id', $candidateId);
        }

        $scopedBranchIds = $selectedBranch !== null
            ? [$selectedBranch->id]
            : $authorizedBranchIds;

        $scopeLabel = $selectedBranch !== null
            ? $selectedBranch->name.' ('.$selectedBranch->code.')'
            : ($authorizedBranchIds === null ? 'Toàn hệ thống' : 'Các chi nhánh được phân quyền');

        return [
            'branches' => $branches,
            'selected_branch_id' => $selectedBranch?->id,
            'selected_branch' => $selectedBranch,
            'scoped_branch_ids' => $scopedBranchIds,
            'scope_label' => $scopeLabel,
        ];
    }

    /**
     * Tổng hợp chỉ số thương mại, trạng thái đơn hàng, hóa đơn, COD, hàng hoàn, giá vốn FIFO và lợi nhuận gộp.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    public function getCommerceAndCogsSummary(
        ?array $branchIds = null,
        ?CarbonImmutable $startUtc = null,
        ?CarbonImmutable $endUtc = null,
    ): array {
        if (! Schema::hasTable('orders')) {
            return $this->emptyCommerceSummary();
        }

        $baseOrderQuery = function () use ($branchIds, $startUtc, $endUtc): Builder {
            $query = Order::query();
            $this->applyOrderBranchScope($query, $branchIds);
            $this->applyOrderDateRange($query, $startUtc, $endUtc);

            return $query;
        };

        $agg = $baseOrderQuery()
            ->selectRaw('COUNT(*) as total_orders')
            ->selectRaw("SUM(CASE WHEN status = 'pending_confirmation' THEN 1 ELSE 0 END) as pending_orders")
            ->selectRaw("SUM(CASE WHEN status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_orders")
            ->selectRaw("SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing_orders")
            ->selectRaw("SUM(CASE WHEN status = 'shipping' THEN 1 ELSE 0 END) as shipping_orders")
            ->selectRaw("SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered_orders")
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_orders")
            ->selectRaw("SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_orders")
            ->selectRaw("SUM(CASE WHEN status = 'delivery_failed' THEN 1 ELSE 0 END) as delivery_failed_orders")
            ->selectRaw("COALESCE(SUM(CASE WHEN status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' THEN grand_total_vnd ELSE 0 END), 0) as gross_order_value_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'completed' AND payment_status != 'refunded' THEN grand_total_vnd ELSE 0 END), 0) as net_completed_sales_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'paid' AND status NOT IN ('cancelled', 'delivery_failed') THEN grand_total_vnd ELSE 0 END), 0) as collected_revenue_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'unpaid' AND status NOT IN ('cancelled', 'delivery_failed') THEN grand_total_vnd ELSE 0 END), 0) as unpaid_cod_value_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'refunded' THEN grand_total_vnd ELSE 0 END), 0) as refunded_amount_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN status IN ('cancelled', 'delivery_failed') THEN grand_total_vnd ELSE 0 END), 0) as cancelled_value_vnd")
            ->first();

        $totalOrders = (int) ($agg->total_orders ?? 0);
        $statusCounts = [
            OrderStatus::PendingConfirmation->value => (int) ($agg->pending_orders ?? 0),
            OrderStatus::Confirmed->value => (int) ($agg->confirmed_orders ?? 0),
            OrderStatus::Processing->value => (int) ($agg->processing_orders ?? 0),
            OrderStatus::Shipping->value => (int) ($agg->shipping_orders ?? 0),
            OrderStatus::Delivered->value => (int) ($agg->delivered_orders ?? 0),
            OrderStatus::Completed->value => (int) ($agg->completed_orders ?? 0),
            OrderStatus::Cancelled->value => (int) ($agg->cancelled_orders ?? 0),
            OrderStatus::DeliveryFailed->value => (int) ($agg->delivery_failed_orders ?? 0),
        ];

        $statusDistribution = [];
        foreach (OrderStatus::cases() as $statusCase) {
            $count = $statusCounts[$statusCase->value] ?? 0;
            $statusDistribution[] = [
                'status' => $statusCase->value,
                'label' => $statusCase->label(),
                'variant' => $statusCase->badgeVariant(),
                'count' => $count,
                'share_percent' => $totalOrders > 0 ? round(($count / $totalOrders) * 100, 1) : 0.0,
            ];
        }

        $completedOrders = $statusCounts[OrderStatus::Completed->value];
        $netCompletedSalesVnd = (int) ($agg->net_completed_sales_vnd ?? 0);
        $averageCompletedOrderValueVnd = $completedOrders > 0
            ? (int) round($netCompletedSalesVnd / $completedOrders)
            : 0;

        // Đối soát COD & Doanh thu thực thu theo thời điểm xác nhận thu tiền thực tế (`payments.confirmed_at / reconciled_at`)
        $reconciledCodCount = 0;
        $reconciledCodVnd = 0;
        $unreconciledCodCount = 0;
        $unreconciledCodVnd = 0;
        $collectedRevenueVnd = $this->calculateCollectedRevenueInPeriod($branchIds, $startUtc, $endUtc);

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'reconciliation_status')) {
            $paymentQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.status', PaymentStatus::Paid->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value);

            $this->applyOrderBranchScope($paymentQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($paymentQuery, $startUtc, $endUtc);

            $payAgg = $paymentQuery
                ->selectRaw("SUM(CASE WHEN payments.reconciliation_status = 'reconciled' THEN 1 ELSE 0 END) as reconciled_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN payments.reconciliation_status = 'reconciled' THEN COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd) ELSE 0 END), 0) as reconciled_vnd")
                ->selectRaw("SUM(CASE WHEN payments.reconciliation_status IS NULL OR payments.reconciliation_status != 'reconciled' THEN 1 ELSE 0 END) as unreconciled_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN payments.reconciliation_status IS NULL OR payments.reconciliation_status != 'reconciled' THEN COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd) ELSE 0 END), 0) as unreconciled_vnd")
                ->first();

            $reconciledCodCount = (int) ($payAgg->reconciled_cnt ?? 0);
            $reconciledCodVnd = (int) ($payAgg->reconciled_vnd ?? 0);
            $unreconciledCodCount = (int) ($payAgg->unreconciled_cnt ?? 0);
            $unreconciledCodVnd = (int) ($payAgg->unreconciled_vnd ?? 0);
        }

        // Hóa đơn thương mại đã phát hành (neo theo ngày phát hành hóa đơn)
        $issuedInvoicesCount = 0;
        if (Schema::hasTable('invoices')) {
            $invoicesQuery = Invoice::query()
                ->join('orders', 'orders.id', '=', 'invoices.order_id')
                ->where('invoices.status', InvoiceStatus::Issued->value);

            $this->applyOrderBranchScope($invoicesQuery, $branchIds);
            if ($startUtc !== null && $endUtc !== null) {
                $invoicesQuery->whereRaw(
                    'COALESCE(invoices.issued_at, invoices.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );
            }

            $issuedInvoicesCount = $invoicesQuery->count();
        }

        // Phiếu tiếp nhận hàng hoàn
        $returnsCount = 0;
        $returnSellableUnits = 0;
        $returnDamagedUnits = 0;
        if (Schema::hasTable('order_returns')) {
            $returnsQuery = OrderReturn::query();
            if ($branchIds !== null) {
                $returnsQuery->where(static function ($query) use ($branchIds): void {
                    $query->whereIn('receiving_branch_id', $branchIds)
                        ->orWhereHas('order', static function ($orderSubQuery) use ($branchIds): void {
                            $orderSubQuery->whereIn('fulfillment_branch_id', $branchIds)
                                ->orWhereIn('pickup_branch_id', $branchIds);
                        });
                });
            }
            if ($startUtc !== null && $endUtc !== null) {
                $returnsQuery->whereRaw(
                    'COALESCE(order_returns.received_at, order_returns.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );
            }

            $retAgg = $returnsQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(sellable_quantity), 0) as sellable_qty, COALESCE(SUM(damaged_quantity), 0) as damaged_qty')
                ->first();

            $returnsCount = (int) ($retAgg->cnt ?? 0);
            $returnSellableUnits = (int) ($retAgg->sellable_qty ?? 0);
            $returnDamagedUnits = (int) ($retAgg->damaged_qty ?? 0);
        }

        // Giá vốn FIFO & Lợi nhuận gộp: CHỈ tính trên đơn đã thanh toán hoặc hoàn tất có giá vốn xác định
        $knownCostOrdersCount = 0;
        $knownCostRevenueVnd = 0;
        $knownCostSubtotalVnd = 0;
        $knownCostCogsVnd = 0;
        $unknownCostOrdersCount = 0;
        $unknownCostRevenueVnd = 0;

        if (Schema::hasColumn('orders', 'cogs_vnd') && Schema::hasColumn('orders', 'has_unknown_cost')) {
            $eligibleCogsAgg = $baseOrderQuery()
                ->where(static function (Builder $query): void {
                    $query->where('orders.payment_status', PaymentStatus::Paid->value)
                        ->orWhere('orders.status', OrderStatus::Completed->value);
                })
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
                ->selectRaw('SUM(CASE WHEN has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN 1 ELSE 0 END) as known_cnt')
                ->selectRaw('COALESCE(SUM(CASE WHEN has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN grand_total_vnd ELSE 0 END), 0) as known_rev')
                ->selectRaw('COALESCE(SUM(CASE WHEN has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN (subtotal_vnd - discount_vnd) ELSE 0 END), 0) as known_net_product_rev')
                ->selectRaw('COALESCE(SUM(CASE WHEN has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN cogs_vnd ELSE 0 END), 0) as known_cogs')
                ->selectRaw('SUM(CASE WHEN has_unknown_cost = 1 OR cogs_vnd IS NULL THEN 1 ELSE 0 END) as unknown_cnt')
                ->selectRaw('COALESCE(SUM(CASE WHEN has_unknown_cost = 1 OR cogs_vnd IS NULL THEN grand_total_vnd ELSE 0 END), 0) as unknown_rev')
                ->first();

            $knownCostOrdersCount = (int) ($eligibleCogsAgg->known_cnt ?? 0);
            $knownCostRevenueVnd = (int) ($eligibleCogsAgg->known_rev ?? 0);
            $knownCostSubtotalVnd = (int) ($eligibleCogsAgg->known_net_product_rev ?? 0);
            $knownCostCogsVnd = (int) ($eligibleCogsAgg->known_cogs ?? 0);
            $unknownCostOrdersCount = (int) ($eligibleCogsAgg->unknown_cnt ?? 0);
            $unknownCostRevenueVnd = (int) ($eligibleCogsAgg->unknown_rev ?? 0);
        }

        $grossProfitVnd = $knownCostSubtotalVnd - $knownCostCogsVnd;
        $grossMarginPercent = $knownCostSubtotalVnd > 0
            ? round(($grossProfitVnd / $knownCostSubtotalVnd) * 100, 1)
            : null;

        return [
            'total_orders' => $totalOrders,
            'pending_orders' => $statusCounts[OrderStatus::PendingConfirmation->value],
            'confirmed_orders' => $statusCounts[OrderStatus::Confirmed->value],
            'processing_orders' => $statusCounts[OrderStatus::Processing->value],
            'shipping_orders' => $statusCounts[OrderStatus::Shipping->value],
            'delivered_orders' => $statusCounts[OrderStatus::Delivered->value],
            'completed_orders' => $completedOrders,
            'cancelled_orders' => $statusCounts[OrderStatus::Cancelled->value],
            'cancelled_orders_count' => $statusCounts[OrderStatus::Cancelled->value],
            'delivery_failed_orders' => $statusCounts[OrderStatus::DeliveryFailed->value],
            'status_distribution' => $statusDistribution,
            'issued_invoices_count' => $issuedInvoicesCount,
            'gross_order_value_vnd' => (int) ($agg->gross_order_value_vnd ?? 0),
            'net_completed_sales_vnd' => $netCompletedSalesVnd,
            'collected_revenue_vnd' => $collectedRevenueVnd,
            'unpaid_cod_value_vnd' => (int) ($agg->unpaid_cod_value_vnd ?? 0),
            'refunded_amount_vnd' => (int) ($agg->refunded_amount_vnd ?? 0),
            'cancelled_value_vnd' => (int) ($agg->cancelled_value_vnd ?? 0),
            'average_completed_order_value_vnd' => $averageCompletedOrderValueVnd,
            'reconciled_cod_count' => $reconciledCodCount,
            'reconciled_cod_vnd' => $reconciledCodVnd,
            'unreconciled_cod_count' => $unreconciledCodCount,
            'unreconciled_cod_vnd' => $unreconciledCodVnd,
            'returns_count' => $returnsCount,
            'return_sellable_units' => $returnSellableUnits,
            'return_damaged_units' => $returnDamagedUnits,
            'known_cost_orders_count' => $knownCostOrdersCount,
            'known_cost_revenue_vnd' => $knownCostRevenueVnd,
            'known_cost_subtotal_vnd' => $knownCostSubtotalVnd,
            'known_cost_cogs_vnd' => $knownCostCogsVnd,
            'gross_profit_vnd' => $grossProfitVnd,
            'gross_margin_percent' => $grossMarginPercent,
            'unknown_cost_orders_count' => $unknownCostOrdersCount,
            'unknown_cost_revenue_vnd' => $unknownCostRevenueVnd,
        ];
    }

    /**
     * Tổng hợp chuỗi xu hướng doanh thu thực thu, giá trị bán hoàn tất, giá vốn FIFO và lợi nhuận gộp theo kỳ.
     *
     * @param  list<int>|null  $branchIds
     * @return array{
     *     granularity: string,
     *     granularity_label: string,
     *     points: list<array<string, mixed>>,
     *     max_revenue_vnd: int,
     *     max_profit_cogs_vnd: int,
     *     has_data: bool
     * }
     */
    public function getTrendSeries(
        ?array $branchIds,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
        string $granularity,
    ): array {
        $granularityLabel = match ($granularity) {
            'week' => 'Theo tuần',
            'month' => 'Theo tháng',
            default => 'Theo ngày',
        };

        $buckets = $this->initializeTrendBuckets($startLocal, $endLocal, $granularity);

        if (! Schema::hasTable('orders')) {
            return [
                'granularity' => $granularity,
                'granularity_label' => $granularityLabel,
                'points' => array_values($buckets),
                'max_revenue_vnd' => 0,
                'max_profit_cogs_vnd' => 0,
                'has_data' => false,
                'has_financial_data' => false,
                'y_axis' => $this->buildTrendYAxis(0, 0),
            ];
        }

        $startUtc = $startLocal->utc();
        $endUtc = $endLocal->utc();
        $hasCogs = Schema::hasColumn('orders', 'cogs_vnd') && Schema::hasColumn('orders', 'has_unknown_cost');

        // Tính offset múi giờ hiện tại (+7 hours cho Asia/Ho_Chi_Minh) tương thích SQLite & MySQL
        $offsetMinutes = (int) round($startLocal->utcOffset() / 60);
        $driver = DB::connection()->getDriverName();
        $dateExpr = $driver === 'sqlite'
            ? sprintf("date(datetime(COALESCE(orders.placed_at, orders.created_at), '%+d minutes'))", $offsetMinutes)
            : sprintf("DATE(DATE_ADD(COALESCE(orders.placed_at, orders.created_at), INTERVAL %d MINUTE))", $offsetMinutes);

        $query = Order::query();
        $this->applyOrderBranchScope($query, $branchIds);
        $this->applyOrderDateRange($query, $startUtc, $endUtc);

        $query->selectRaw("{$dateExpr} as bucket_date")
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'completed' AND payment_status != 'refunded' THEN grand_total_vnd ELSE 0 END), 0) as completed_sales_vnd");

        if ($hasCogs) {
            $query->selectRaw("COALESCE(SUM(CASE WHEN (payment_status = 'paid' OR status = 'completed') AND status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' AND has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN cogs_vnd ELSE 0 END), 0) as known_cogs_vnd")
                ->selectRaw("COALESCE(SUM(CASE WHEN (payment_status = 'paid' OR status = 'completed') AND status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' AND has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN (subtotal_vnd - discount_vnd) - cogs_vnd ELSE 0 END), 0) as known_gross_profit_vnd");
        } else {
            $query->selectRaw('0 as known_cogs_vnd, 0 as known_gross_profit_vnd');
        }

        $dailyRows = $query
            ->groupByRaw($dateExpr)
            ->orderByRaw($dateExpr)
            ->get();

        $tz = $startLocal->getTimezone();

        foreach ($dailyRows as $row) {
            $dayStr = (string) ($row->bucket_date ?? '');
            if ($dayStr === '') {
                continue;
            }

            $dayDate = CarbonImmutable::parse($dayStr, $tz)->startOfDay();
            $bucketKey = $this->trendBucketKey($dayDate, $granularity);

            if (! isset($buckets[$bucketKey])) {
                continue;
            }

            $buckets[$bucketKey]['orders_count'] += (int) ($row->orders_count ?? 0);
            $buckets[$bucketKey]['completed_sales_vnd'] += (int) ($row->completed_sales_vnd ?? 0);
            $buckets[$bucketKey]['known_cogs_vnd'] += (int) ($row->known_cogs_vnd ?? 0);
            $buckets[$bucketKey]['known_gross_profit_vnd'] += (int) ($row->known_gross_profit_vnd ?? 0);
        }

        // Doanh thu thực thu theo ngày xác nhận thu tiền (`payments.confirmed_at / reconciled_at`)
        $paidDailyMap = $this->getDailyCollectedRevenueMap($branchIds, $startUtc, $endUtc, $offsetMinutes, $driver);
        foreach ($paidDailyMap as $dayStr => $amountVnd) {
            $dayDate = CarbonImmutable::parse($dayStr, $tz)->startOfDay();
            $bucketKey = $this->trendBucketKey($dayDate, $granularity);
            if (isset($buckets[$bucketKey])) {
                $buckets[$bucketKey]['collected_revenue_vnd'] += $amountVnd;
            }
        }

        $points = array_values($buckets);
        $maxRevenue = 0;
        $maxProfitCogs = 0;
        $minFinancial = 0;
        $maxFinancial = 0;
        $hasData = false;
        $hasFinancialData = false;

        foreach ($points as $point) {
            $revVal = (int) $point['collected_revenue_vnd'];
            $profVal = (int) $point['known_gross_profit_vnd'];

            $maxRevenue = max($maxRevenue, $revVal, (int) $point['completed_sales_vnd']);
            $maxProfitCogs = max($maxProfitCogs, (int) $point['known_cogs_vnd'], abs($profVal));
            $minFinancial = min($minFinancial, $revVal, $profVal);
            $maxFinancial = max($maxFinancial, $revVal, $profVal);

            if ($revVal !== 0 || $profVal !== 0) {
                $hasFinancialData = true;
            }

            if (
                $point['orders_count'] > 0
                || $revVal > 0
                || $point['completed_sales_vnd'] > 0
                || $point['known_cogs_vnd'] > 0
                || $profVal !== 0
            ) {
                $hasData = true;
            }
        }

        return [
            'granularity' => $granularity,
            'granularity_label' => $granularityLabel,
            'points' => $points,
            'max_revenue_vnd' => $maxRevenue,
            'max_profit_cogs_vnd' => $maxProfitCogs,
            'has_data' => $hasData,
            'has_financial_data' => $hasFinancialData,
            'y_axis' => $this->buildTrendYAxis($minFinancial, $maxFinancial),
        ];
    }

    /**
     * Phân tích hiệu quả kinh doanh theo từng chi nhánh được phân quyền (và nhóm "Chưa gắn chi nhánh" nếu phát sinh).
     *
     * @param  list<int>|null  $branchIds
     * @param  Collection<int, Branch>  $authorizedBranches
     * @return list<array<string, mixed>>
     */
    public function getBranchPerformance(
        ?array $branchIds,
        Collection $authorizedBranches,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
    ): array {
        if (! Schema::hasTable('orders')) {
            return [];
        }

        $hasFulfillmentBranch = Schema::hasColumn('orders', 'fulfillment_branch_id');
        $hasCogs = Schema::hasColumn('orders', 'cogs_vnd') && Schema::hasColumn('orders', 'has_unknown_cost');
        $branchExpr = $hasFulfillmentBranch
            ? 'COALESCE(orders.fulfillment_branch_id, orders.pickup_branch_id)'
            : 'orders.pickup_branch_id';

        $query = Order::query();
        $this->applyOrderBranchScope($query, $branchIds);
        $this->applyOrderDateRange($query, $startUtc, $endUtc);

        $query->selectRaw("{$branchExpr} as resolved_branch_id")
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_orders")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'completed' AND payment_status != 'refunded' THEN grand_total_vnd ELSE 0 END), 0) as net_completed_sales_vnd")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_status = 'unpaid' AND status NOT IN ('cancelled', 'delivery_failed') THEN grand_total_vnd ELSE 0 END), 0) as unpaid_cod_vnd");

        if ($hasCogs) {
            $query->selectRaw("COALESCE(SUM(CASE WHEN (payment_status = 'paid' OR status = 'completed') AND status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' AND has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN cogs_vnd ELSE 0 END), 0) as known_cogs_vnd")
                ->selectRaw("COALESCE(SUM(CASE WHEN (payment_status = 'paid' OR status = 'completed') AND status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' AND has_unknown_cost = 0 AND cogs_vnd IS NOT NULL THEN (subtotal_vnd - discount_vnd) - cogs_vnd ELSE 0 END), 0) as gross_profit_vnd")
                ->selectRaw("SUM(CASE WHEN (payment_status = 'paid' OR status = 'completed') AND status NOT IN ('cancelled', 'delivery_failed') AND payment_status != 'refunded' AND (has_unknown_cost = 1 OR cogs_vnd IS NULL) THEN 1 ELSE 0 END) as unknown_cost_orders_count");
        } else {
            $query->selectRaw('0 as known_cogs_vnd, 0 as gross_profit_vnd, 0 as unknown_cost_orders_count');
        }

        $grouped = $query
            ->groupByRaw($branchExpr)
            ->get();

        $collectedByBranch = $this->getCollectedRevenueByBranch($branchIds, $startUtc, $endUtc);
        $stockByBranch = [];
        if (Schema::hasTable('inventory_lots')) {
            $stockQuery = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->where('remaining_quantity', '>', 0);
            if ($branchIds !== null) {
                $stockQuery->whereIn('branch_id', $branchIds);
            }
            $stockByBranch = $stockQuery
                ->groupBy('branch_id')
                ->selectRaw('branch_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as avail_qty')
                ->pluck('avail_qty', 'branch_id')
                ->map(static fn ($val): int => (int) $val)
                ->all();
        }

        $byBranchId = [];
        $unassignedRow = null;
        $totalCollected = array_sum($collectedByBranch);

        foreach ($grouped as $row) {
            if ($row->resolved_branch_id === null) {
                $unassignedRow = $row;
            } else {
                $byBranchId[(int) $row->resolved_branch_id] = $row;
            }
        }

        $rows = [];
        $targetBranches = $branchIds !== null
            ? $authorizedBranches->whereIn('id', $branchIds)
            : $authorizedBranches;

        foreach ($targetBranches as $branch) {
            $agg = $byBranchId[$branch->id] ?? null;
            $ordersCount = (int) ($agg->orders_count ?? 0);
            $completedOrders = (int) ($agg->completed_orders ?? 0);
            $collected = $collectedByBranch[$branch->id] ?? 0;

            $rows[] = [
                'branch_id' => $branch->id,
                'branch_code' => $branch->code,
                'branch_name' => $branch->name,
                'branch_type' => $branch->type->value,
                'branch_type_label' => $branch->type->label(),
                'is_unassigned' => false,
                'orders_count' => $ordersCount,
                'completed_orders' => $completedOrders,
                'completion_rate_percent' => $ordersCount > 0 ? round(($completedOrders / $ordersCount) * 100, 1) : null,
                'net_completed_sales_vnd' => (int) ($agg->net_completed_sales_vnd ?? 0),
                'collected_revenue_vnd' => $collected,
                'unpaid_cod_vnd' => (int) ($agg->unpaid_cod_vnd ?? 0),
                'known_cogs_vnd' => (int) ($agg->known_cogs_vnd ?? 0),
                'gross_profit_vnd' => (int) ($agg->gross_profit_vnd ?? 0),
                'unknown_cost_orders_count' => (int) ($agg->unknown_cost_orders_count ?? 0),
                'current_available_units' => $stockByBranch[$branch->id] ?? 0,
                'revenue_share_percent' => $totalCollected > 0 ? round(($collected / $totalCollected) * 100, 1) : 0.0,
            ];
        }

        $unassignedCollected = $collectedByBranch['unassigned'] ?? 0;
        if (($unassignedRow !== null || $unassignedCollected > 0) && $branchIds === null && ((int) ($unassignedRow->orders_count ?? 0) > 0 || $unassignedCollected > 0)) {
            $ordersCount = (int) ($unassignedRow->orders_count ?? 0);
            $completedOrders = (int) ($unassignedRow->completed_orders ?? 0);
            $rows[] = [
                'branch_id' => null,
                'branch_code' => 'UNASSIGNED',
                'branch_name' => 'Chưa gắn chi nhánh',
                'branch_type' => 'unassigned',
                'branch_type_label' => 'Chưa phân bổ',
                'is_unassigned' => true,
                'orders_count' => $ordersCount,
                'completed_orders' => $completedOrders,
                'completion_rate_percent' => $ordersCount > 0 ? round(($completedOrders / $ordersCount) * 100, 1) : null,
                'net_completed_sales_vnd' => (int) ($unassignedRow->net_completed_sales_vnd ?? 0),
                'collected_revenue_vnd' => $unassignedCollected,
                'unpaid_cod_vnd' => (int) ($unassignedRow->unpaid_cod_vnd ?? 0),
                'known_cogs_vnd' => (int) ($unassignedRow->known_cogs_vnd ?? 0),
                'gross_profit_vnd' => (int) ($unassignedRow->gross_profit_vnd ?? 0),
                'unknown_cost_orders_count' => (int) ($unassignedRow->unknown_cost_orders_count ?? 0),
                'current_available_units' => 0,
                'revenue_share_percent' => $totalCollected > 0 ? round(($unassignedCollected / $totalCollected) * 100, 1) : 0.0,
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            if ($b['collected_revenue_vnd'] !== $a['collected_revenue_vnd']) {
                return $b['collected_revenue_vnd'] <=> $a['collected_revenue_vnd'];
            }
            if ($b['orders_count'] !== $a['orders_count']) {
                return $b['orders_count'] <=> $a['orders_count'];
            }

            return strcmp($a['branch_name'], $b['branch_name']);
        });

        return $rows;
    }

    /**
     * Danh sách sách in bán chạy nhất trong kỳ (chỉ tính đơn hoàn tất / đã thanh toán, loại trừ đơn hủy/thất bại/hoàn tiền).
     *
     * @param  list<int>|null  $branchIds
     * @return list<array<string, mixed>>
     */
    public function getTopSellingBooks(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        int $limit = 6,
    ): array {
        if (! Schema::hasTable('order_items') || ! Schema::hasTable('orders')) {
            return [];
        }

        $query = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.format_snapshot', BookFormat::Printed->value)
            ->where(static function ($q): void {
                $q->where('orders.payment_status', PaymentStatus::Paid->value)
                    ->orWhere('orders.status', OrderStatus::Completed->value);
            })
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
            ->whereRaw(
                'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );

        if ($branchIds !== null) {
            $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
            $query->where(static function ($q) use ($branchIds, $hasFulfillment): void {
                if ($hasFulfillment) {
                    $q->whereIn('orders.fulfillment_branch_id', $branchIds)
                        ->orWhereIn('orders.pickup_branch_id', $branchIds);
                } else {
                    $q->whereIn('orders.pickup_branch_id', $branchIds);
                }
            });
        }

        $rows = $query
            ->groupBy(
                'order_items.book_id',
                'order_items.book_edition_id',
                'order_items.book_title_snapshot',
                'order_items.edition_label_snapshot',
                'order_items.sku_snapshot',
                'order_items.cover_path_snapshot'
            )
            ->select([
                'order_items.book_id',
                'order_items.book_edition_id',
                'order_items.book_title_snapshot',
                'order_items.edition_label_snapshot',
                'order_items.sku_snapshot',
                'order_items.cover_path_snapshot',
                DB::raw('COALESCE(SUM(order_items.quantity), 0) as units_sold'),
                DB::raw('COALESCE(SUM(order_items.line_total_vnd), 0) as revenue_vnd'),
                DB::raw('COUNT(DISTINCT order_items.order_id) as orders_count'),
            ])
            ->orderByDesc('units_sold')
            ->orderByDesc('revenue_vnd')
            ->limit($limit)
            ->get();

        $results = [];
        foreach ($rows as $row) {
            $bookId = $row->book_id !== null ? (int) $row->book_id : null;
            $coverUrl = ($bookId !== null && ! empty($row->cover_path_snapshot))
                ? route('storefront.books.cover', ['book' => $bookId], false)
                : null;

            $results[] = [
                'book_id' => $bookId,
                'book_edition_id' => $row->book_edition_id !== null ? (int) $row->book_edition_id : null,
                'title' => (string) $row->book_title_snapshot,
                'edition_label' => (string) $row->edition_label_snapshot,
                'sku' => (string) ($row->sku_snapshot ?? ''),
                'units_sold' => (int) $row->units_sold,
                'revenue_vnd' => (int) $row->revenue_vnd,
                'orders_count' => (int) $row->orders_count,
                'cover_url' => $coverUrl,
                'admin_url' => $bookId !== null
                    ? route('admin.books.show', ['book' => $bookId])
                    : route('admin.inventory.index'),
            ];
        }

        return $results;
    }

    /**
     * Ảnh chụp tồn kho HIỆN TẠI (không chịu ảnh hưởng bởi bộ lọc ngày doanh số).
     * Dùng chung cho cả Dashboard điều hành và Báo cáo kinh doanh.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    public function getInventorySnapshot(?array $branchIds = null, bool $includeUnallocated = true): array
    {
        $branchesQuery = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name');

        if ($branchIds !== null) {
            $branchesQuery->whereIn('id', $branchIds);
        }

        $branches = $branchesQuery->get(['id', 'code', 'name', 'type']);

        $centralUnits = 0;
        $retailUnitsTotal = 0;
        $reservedUnits = 0;
        $unallocatedOpeningUnits = 0;
        $inTransitUnits = 0;
        $knownInventoryValueVnd = 0;
        $unknownCostUnits = 0;
        $branchRows = [];

        if (Schema::hasTable('inventory_lots')) {
            $branchAggregatesQuery = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->where('remaining_quantity', '>', 0);

            if ($branchIds !== null) {
                $branchAggregatesQuery->whereIn('branch_id', $branchIds);
            }

            $branchAggregates = $branchAggregatesQuery
                ->selectRaw('branch_id')
                ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_units')
                ->selectRaw('COALESCE(SUM(reserved_quantity), 0) as reserved_units')
                ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as on_hand_units')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN remaining_quantity * unit_cost_vnd ELSE 0 END), 0) as known_value_vnd')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NULL THEN remaining_quantity ELSE 0 END), 0) as unknown_cost_units')
                ->groupBy('branch_id')
                ->get()
                ->keyBy('branch_id');

            foreach ($branches as $branch) {
                $agg = $branchAggregates->get($branch->id);
                $available = (int) ($agg->available_units ?? 0);
                $reserved = (int) ($agg->reserved_units ?? 0);
                $onHand = (int) ($agg->on_hand_units ?? 0);
                $knownVal = (int) ($agg->known_value_vnd ?? 0);
                $unknownQty = (int) ($agg->unknown_cost_units ?? 0);

                if ($branch->type === BranchType::CentralWarehouse) {
                    $centralUnits += $available;
                } else {
                    $retailUnitsTotal += $available;
                }

                $reservedUnits += $reserved;
                $knownInventoryValueVnd += $knownVal;
                $unknownCostUnits += $unknownQty;

                $branchRows[] = [
                    'branch' => $branch,
                    'available_units' => $available,
                    'reserved_units' => $reserved,
                    'on_hand_units' => $onHand,
                    'known_value_vnd' => $knownVal,
                    'unknown_cost_units' => $unknownQty,
                ];
            }

            if ($includeUnallocated) {
                $unallocatedAgg = InventoryLot::query()
                    ->whereNull('branch_id')
                    ->where('origin_type', InventoryLotOrigin::OpeningBalanceUnallocated->value)
                    ->where('remaining_quantity', '>', 0)
                    ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_units')
                    ->selectRaw('COALESCE(SUM(reserved_quantity), 0) as reserved_units')
                    ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NULL THEN remaining_quantity ELSE 0 END), 0) as unknown_cost_units')
                    ->first();

                $unallocatedOpeningUnits = (int) ($unallocatedAgg->available_units ?? 0);
                $reservedUnits += (int) ($unallocatedAgg->reserved_units ?? 0);
                $unknownCostUnits += (int) ($unallocatedAgg->unknown_cost_units ?? 0);
            }
        }

        if (Schema::hasTable('stock_transfers') && Schema::hasTable('stock_transfer_lot_allocations')) {
            $inTransitUnits = (int) StockTransferLotAllocation::query()
                ->whereHas('stockTransfer', static function ($query) use ($branchIds): void {
                    $query->where('status', StockTransferStatus::InTransit->value);
                    if ($branchIds !== null) {
                        $query->where(static function ($branchQuery) use ($branchIds): void {
                            $branchQuery->whereIn('source_branch_id', $branchIds)
                                ->orWhereIn('destination_branch_id', $branchIds);
                        });
                    }
                })
                ->selectRaw('COALESCE(SUM(CASE WHEN quantity > received_quantity THEN quantity - received_quantity ELSE 0 END), 0) as in_transit')
                ->value('in_transit');
        }

        $completedTransferCount = 0;
        if (Schema::hasTable('stock_transfers')) {
            $completedTransfersQuery = StockTransfer::query()
                ->where('status', StockTransferStatus::Received->value);
            if ($branchIds !== null) {
                $completedTransfersQuery->where(static function ($branchQuery) use ($branchIds): void {
                    $branchQuery->whereIn('source_branch_id', $branchIds)
                        ->orWhereIn('destination_branch_id', $branchIds);
                });
            }
            $completedTransferCount = $completedTransfersQuery->count();
        }

        // Đếm phiên bản sách in đang hoạt động bị tồn thấp (1..5) hoặc hết hàng (= 0)
        $lowStockEditionsCount = 0;
        $outOfStockEditionsCount = 0;

        if (Schema::hasTable('book_editions')) {
            if (Schema::hasTable('inventory_lots') && $branchIds !== null) {
                $lotSubQuery = DB::table('inventory_lots')
                    ->whereIn('branch_id', $branchIds)
                    ->where('remaining_quantity', '>', 0)
                    ->groupBy('book_edition_id')
                    ->select([
                        'book_edition_id',
                        DB::raw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as avail_qty'),
                    ]);

                $stockHealthAgg = DB::table('book_editions')
                    ->leftJoinSub($lotSubQuery, 'lot_avail', static function ($join): void {
                        $join->on('lot_avail.book_edition_id', '=', 'book_editions.id');
                    })
                    ->where('book_editions.format', BookFormat::Printed->value)
                    ->where('book_editions.status', EditionStatus::Active->value)
                    ->selectRaw('SUM(CASE WHEN COALESCE(lot_avail.avail_qty, 0) <= 0 THEN 1 ELSE 0 END) as out_of_stock_cnt')
                    ->selectRaw('SUM(CASE WHEN COALESCE(lot_avail.avail_qty, 0) > 0 AND COALESCE(lot_avail.avail_qty, 0) <= ? THEN 1 ELSE 0 END) as low_stock_cnt', [self::LOW_STOCK_THRESHOLD])
                    ->first();

                $outOfStockEditionsCount = (int) ($stockHealthAgg->out_of_stock_cnt ?? 0);
                $lowStockEditionsCount = (int) ($stockHealthAgg->low_stock_cnt ?? 0);
            } else {
                $stockHealthAgg = BookEdition::query()
                    ->where('format', BookFormat::Printed->value)
                    ->where('status', EditionStatus::Active->value)
                    ->selectRaw('SUM(CASE WHEN stock_quantity <= 0 THEN 1 ELSE 0 END) as out_of_stock_cnt')
                    ->selectRaw('SUM(CASE WHEN stock_quantity > 0 AND stock_quantity <= ? THEN 1 ELSE 0 END) as low_stock_cnt', [self::LOW_STOCK_THRESHOLD])
                    ->first();

                $outOfStockEditionsCount = (int) ($stockHealthAgg->out_of_stock_cnt ?? 0);
                $lowStockEditionsCount = (int) ($stockHealthAgg->low_stock_cnt ?? 0);
            }
        }

        return [
            'available_units' => $centralUnits + $retailUnitsTotal,
            'central_units' => $centralUnits,
            'retail_units_total' => $retailUnitsTotal,
            'reserved_units' => $reservedUnits,
            'unallocated_opening_units' => $unallocatedOpeningUnits,
            'in_transit_units' => $inTransitUnits,
            'total_owned_units' => $centralUnits + $retailUnitsTotal + $unallocatedOpeningUnits + $inTransitUnits,
            'known_inventory_value_vnd' => $knownInventoryValueVnd,
            'unknown_cost_units' => $unknownCostUnits,
            'completed_transfer_count' => $completedTransferCount,
            'low_stock_editions_count' => $lowStockEditionsCount,
            'out_of_stock_editions_count' => $outOfStockEditionsCount,
            'branch_rows' => $branchRows,
        ];
    }

    /**
     * Tổng hợp hoạt động mua hàng & giá trị thực nhập theo từng nhà cung cấp (dùng cho Báo cáo kinh doanh).
     *
     * @return array<string, mixed>
     */
    public function getProcurementReport(): array
    {
        if (! Schema::hasTable('purchase_orders')) {
            return [
                'total_po_count' => 0,
                'received_po_count' => 0,
                'received_po_value_vnd' => 0,
                'supplier_rows' => collect(),
            ];
        }

        $totalPoCount = PurchaseOrder::query()->count();
        $receivedStatuses = [
            PurchaseOrderStatus::PartiallyReceived->value,
            PurchaseOrderStatus::Received->value,
        ];

        $receivedPoCount = PurchaseOrder::query()
            ->whereIn('status', $receivedStatuses)
            ->count();

        $receivedPoValueVnd = (int) DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->selectRaw('COALESCE(SUM(purchase_order_items.received_quantity * purchase_order_items.unit_cost_vnd), 0) as total')
            ->value('total');

        $supplierRows = DB::table('suppliers')
            ->leftJoin('purchase_orders', 'purchase_orders.supplier_id', '=', 'suppliers.id')
            ->leftJoin('purchase_order_items', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->groupBy('suppliers.id', 'suppliers.code', 'suppliers.name', 'suppliers.status')
            ->orderByDesc(DB::raw('COALESCE(SUM(purchase_order_items.received_quantity * purchase_order_items.unit_cost_vnd), 0)'))
            ->orderBy('suppliers.name')
            ->select([
                'suppliers.id',
                'suppliers.code',
                'suppliers.name',
                'suppliers.status',
                DB::raw('COUNT(DISTINCT purchase_orders.id) as po_count'),
                DB::raw("COALESCE(SUM(CASE WHEN purchase_orders.status != 'cancelled' THEN purchase_order_items.received_quantity ELSE 0 END), 0) as received_units"),
                DB::raw("COALESCE(SUM(CASE WHEN purchase_orders.status != 'cancelled' THEN purchase_order_items.received_quantity * purchase_order_items.unit_cost_vnd ELSE 0 END), 0) as received_value_vnd"),
            ])
            ->get();

        return [
            'total_po_count' => $totalPoCount,
            'received_po_count' => $receivedPoCount,
            'received_po_value_vnd' => $receivedPoValueVnd,
            'supplier_rows' => $supplierRows,
        ];
    }

    /**
     * Tóm tắt vận hành Thu mua, Điều chuyển & Giao vận (trạng thái hiện tại + giá trị PO tạo trong kỳ).
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, int>
     */
    public function getOperationalSummary(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
    ): array {
        $poPeriodCount = 0;
        $poPeriodValueVnd = 0;
        $poAwaitingSupplierConfirmation = 0;
        $poAwaitingReceipt = 0;
        $poPartiallyReceived = 0;
        $poExpectedInboundUnits = 0;

        if (Schema::hasTable('purchase_orders')) {
            $periodPoAgg = PurchaseOrder::query()
                ->where('status', '!=', PurchaseOrderStatus::Cancelled->value)
                ->whereBetween('created_at', [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')])
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount_vnd), 0) as total_vnd')
                ->first();

            $poPeriodCount = (int) ($periodPoAgg->cnt ?? 0);
            $poPeriodValueVnd = (int) ($periodPoAgg->total_vnd ?? 0);

            $poStateAgg = PurchaseOrder::query()
                ->selectRaw("SUM(CASE WHEN status = 'submitted' THEN 1 ELSE 0 END) as awaiting_confirm")
                ->selectRaw("SUM(CASE WHEN status = 'supplier_confirmed' THEN 1 ELSE 0 END) as awaiting_receipt")
                ->selectRaw("SUM(CASE WHEN status = 'partially_received' THEN 1 ELSE 0 END) as partially_received")
                ->first();

            $poAwaitingSupplierConfirmation = (int) ($poStateAgg->awaiting_confirm ?? 0);
            $poAwaitingReceipt = (int) ($poStateAgg->awaiting_receipt ?? 0);
            $poPartiallyReceived = (int) ($poStateAgg->partially_received ?? 0);

            if (Schema::hasTable('purchase_order_items')) {
                $poExpectedInboundUnits = (int) DB::table('purchase_order_items')
                    ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                    ->whereIn('purchase_orders.status', [
                        PurchaseOrderStatus::Submitted->value,
                        PurchaseOrderStatus::SupplierConfirmed->value,
                        PurchaseOrderStatus::PartiallyReceived->value,
                    ])
                    ->selectRaw('COALESCE(SUM(CASE WHEN ordered_quantity > received_quantity THEN ordered_quantity - received_quantity ELSE 0 END), 0) as expected_units')
                    ->value('expected_units');
            }
        }

        $transfersAwaitingApproval = 0;
        $transfersAwaitingDispatch = 0;
        $transfersInTransit = 0;

        if (Schema::hasTable('stock_transfers')) {
            $transferQuery = StockTransfer::query();
            if ($branchIds !== null) {
                $transferQuery->where(static function ($q) use ($branchIds): void {
                    $q->whereIn('source_branch_id', $branchIds)
                        ->orWhereIn('destination_branch_id', $branchIds);
                });
            }

            $transferAgg = $transferQuery
                ->selectRaw("SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as awaiting_approval")
                ->selectRaw("SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as awaiting_dispatch")
                ->selectRaw("SUM(CASE WHEN status = 'in_transit' THEN 1 ELSE 0 END) as in_transit")
                ->first();

            $transfersAwaitingApproval = (int) ($transferAgg->awaiting_approval ?? 0);
            $transfersAwaitingDispatch = (int) ($transferAgg->awaiting_dispatch ?? 0);
            $transfersInTransit = (int) ($transferAgg->in_transit ?? 0);
        }

        $ordersAwaitingConfirmation = 0;
        $ordersAwaitingConsolidation = 0;

        if (Schema::hasTable('orders')) {
            $orderOpsQuery = Order::query();
            $this->applyOrderBranchScope($orderOpsQuery, $branchIds);

            $hasConsolidation = Schema::hasColumn('orders', 'consolidation_status');
            $orderOpsQuery->selectRaw("SUM(CASE WHEN status = 'pending_confirmation' THEN 1 ELSE 0 END) as awaiting_confirmation");
            if ($hasConsolidation) {
                $orderOpsQuery->selectRaw("SUM(CASE WHEN consolidation_status = 'pending_consolidation' AND status NOT IN ('cancelled', 'delivery_failed', 'completed') THEN 1 ELSE 0 END) as awaiting_consolidation");
            } else {
                $orderOpsQuery->selectRaw('0 as awaiting_consolidation');
            }

            $orderOpsAgg = $orderOpsQuery->first();
            $ordersAwaitingConfirmation = (int) ($orderOpsAgg->awaiting_confirmation ?? 0);
            $ordersAwaitingConsolidation = (int) ($orderOpsAgg->awaiting_consolidation ?? 0);
        }

        $shipmentsAwaitingDispatch = 0;
        $shipmentsFailedDelivery = 0;

        if (Schema::hasTable('shipments')) {
            $shipmentQuery = Shipment::query();
            if ($branchIds !== null) {
                $shipmentQuery->whereIn('branch_id', $branchIds);
            }

            $shipmentAgg = $shipmentQuery
                ->selectRaw("SUM(CASE WHEN status = 'preparing' THEN 1 ELSE 0 END) as awaiting_dispatch")
                ->selectRaw("SUM(CASE WHEN status = 'delivery_failed' THEN 1 ELSE 0 END) as failed_delivery")
                ->first();

            $shipmentsAwaitingDispatch = (int) ($shipmentAgg->awaiting_dispatch ?? 0);
            $shipmentsFailedDelivery = (int) ($shipmentAgg->failed_delivery ?? 0);
        }

        $unreconciledCodCount = 0;
        $unreconciledCodVnd = 0;

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'reconciliation_status')) {
            $codQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.status', PaymentStatus::Paid->value)
                ->where(static function ($q): void {
                    $q->whereNull('payments.reconciliation_status')
                        ->orWhere('payments.reconciliation_status', '!=', 'reconciled');
                });

            $this->applyOrderBranchScope($codQuery, $branchIds);

            $codAgg = $codQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as total_vnd')
                ->first();

            $unreconciledCodCount = (int) ($codAgg->cnt ?? 0);
            $unreconciledCodVnd = (int) ($codAgg->total_vnd ?? 0);
        }

        return [
            'po_period_count' => $poPeriodCount,
            'po_period_value_vnd' => $poPeriodValueVnd,
            'po_awaiting_supplier_confirmation' => $poAwaitingSupplierConfirmation,
            'po_awaiting_receipt' => $poAwaitingReceipt,
            'po_partially_received' => $poPartiallyReceived,
            'po_expected_inbound_units' => $poExpectedInboundUnits,
            'transfers_awaiting_approval' => $transfersAwaitingApproval,
            'transfers_awaiting_dispatch' => $transfersAwaitingDispatch,
            'transfers_in_transit' => $transfersInTransit,
            'orders_awaiting_confirmation' => $ordersAwaitingConfirmation,
            'orders_awaiting_consolidation' => $ordersAwaitingConsolidation,
            'shipments_awaiting_dispatch' => $shipmentsAwaitingDispatch,
            'shipments_failed_delivery' => $shipmentsFailedDelivery,
            'unreconciled_cod_count' => $unreconciledCodCount,
            'unreconciled_cod_vnd' => $unreconciledCodVnd,
        ];
    }

    /**
     * Xây dựng danh sách cảnh báo và công việc quản trị theo mức ưu tiên thực tế (không tạo cảnh báo giả).
     *
     * @param  array<string, int>  $operational
     * @param  array<string, mixed>  $inventory
     * @param  array<string, mixed>  $commerce
     * @return list<array<string, mixed>>
     */
    public function buildManagementAlerts(
        array $operational,
        array $inventory,
        array $commerce,
        int $pendingStaffApprovals,
        int $branchesNeedingAttention,
    ): array {
        $alerts = [];

        if (($operational['orders_awaiting_consolidation'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'urgent',
                'severity_label' => 'Khẩn cấp',
                'title' => 'Đơn hàng đang chờ gom hàng liên kho',
                'description' => 'Cần hoàn tất điều chuyển nội bộ và xác nhận gom hàng trước khi tạo vận đơn giao khách.',
                'count' => (int) $operational['orders_awaiting_consolidation'],
                'unit' => 'đơn',
                'url' => route('admin.orders.index'),
                'action_label' => 'Xử lý đơn hàng',
            ];
        }

        if (($operational['shipments_failed_delivery'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'urgent',
                'severity_label' => 'Khẩn cấp',
                'title' => 'Vận đơn giao hàng thất bại cần xử lý hoàn kho',
                'description' => 'Tồn kho chỉ được hoàn trả sau khi kho xác nhận tiếp nhận hàng hoàn thực tế.',
                'count' => (int) $operational['shipments_failed_delivery'],
                'unit' => 'vận đơn',
                'url' => route('admin.shipments.index'),
                'action_label' => 'Mở vận đơn',
            ];
        }

        if (($operational['unreconciled_cod_count'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'urgent',
                'severity_label' => 'Khẩn cấp',
                'title' => 'Giao dịch COD đã thu chưa đối soát',
                'description' => 'Cần đối chiếu và chốt sổ đối soát COD cho các đơn hàng đã xác nhận thu tiền.',
                'count' => (int) $operational['unreconciled_cod_count'],
                'unit' => 'giao dịch',
                'url' => route('admin.orders.index'),
                'action_label' => 'Đối soát COD',
            ];
        }

        if (($inventory['out_of_stock_editions_count'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'urgent',
                'severity_label' => 'Khẩn cấp',
                'title' => 'Phiên bản sách in đang hết hàng khả dụng',
                'description' => 'Các ấn bản đang mở bán đã hết tồn kho khả dụng trong phạm vi hiện tại.',
                'count' => (int) $inventory['out_of_stock_editions_count'],
                'unit' => 'ấn bản',
                'url' => route('admin.inventory.index'),
                'action_label' => 'Kiểm tra kho',
            ];
        }

        if (($operational['orders_awaiting_confirmation'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'normal',
                'severity_label' => 'Cần xử lý',
                'title' => 'Đơn hàng mới đang chờ xác nhận',
                'description' => 'Kiểm tra phân bổ kho và xác nhận để đưa đơn vào quy trình chuẩn bị hàng.',
                'count' => (int) $operational['orders_awaiting_confirmation'],
                'unit' => 'đơn',
                'url' => route('admin.orders.index', ['status' => OrderStatus::PendingConfirmation->value]),
                'action_label' => 'Xem đơn chờ duyệt',
            ];
        }

        if ($pendingStaffApprovals > 0) {
            $alerts[] = [
                'severity' => 'normal',
                'severity_label' => 'Cần xử lý',
                'title' => 'Đề xuất kích hoạt nhân sự chờ phê duyệt',
                'description' => 'Yêu cầu xem xét phân quyền chi nhánh và quyết định kích hoạt từ Super Admin.',
                'count' => $pendingStaffApprovals,
                'unit' => 'đề xuất',
                'url' => route('admin.staff.approvals.index'),
                'action_label' => 'Duyệt nhân sự',
            ];
        }

        if (($operational['po_awaiting_receipt'] ?? 0) > 0 || ($operational['po_partially_received'] ?? 0) > 0) {
            $poCount = (int) ($operational['po_awaiting_receipt'] ?? 0) + (int) ($operational['po_partially_received'] ?? 0);
            $alerts[] = [
                'severity' => 'normal',
                'severity_label' => 'Cần xử lý',
                'title' => 'Đơn đặt mua (PO) đang chờ nhập kho',
                'description' => 'Nhà cung cấp đã xác nhận hoặc giao một phần; cần lập phiếu nhập kho FIFO khi hàng về.',
                'count' => $poCount,
                'unit' => 'đơn PO',
                'url' => route('admin.procurement.index'),
                'action_label' => 'Mở nhập hàng',
            ];
        }

        if (($operational['transfers_awaiting_approval'] ?? 0) > 0 || ($operational['transfers_awaiting_dispatch'] ?? 0) > 0) {
            $transferCount = (int) ($operational['transfers_awaiting_approval'] ?? 0) + (int) ($operational['transfers_awaiting_dispatch'] ?? 0);
            $alerts[] = [
                'severity' => 'normal',
                'severity_label' => 'Cần xử lý',
                'title' => 'Phiếu điều chuyển nội bộ chờ duyệt / xuất kho',
                'description' => 'Các phiếu điều chuyển qua Kho trung tâm cần được phê duyệt hoặc xác nhận xuất kho.',
                'count' => $transferCount,
                'unit' => 'phiếu',
                'url' => route('admin.transfers.index'),
                'action_label' => 'Mở điều chuyển',
            ];
        }

        if (($inventory['low_stock_editions_count'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'normal',
                'severity_label' => 'Cần xử lý',
                'title' => 'Phiên bản sách in sắp hết hàng (≤ '.self::LOW_STOCK_THRESHOLD.' cuốn)',
                'description' => 'Nên lập kế hoạch đặt hàng nhà cung cấp hoặc điều chuyển bổ sung từ Kho trung tâm.',
                'count' => (int) $inventory['low_stock_editions_count'],
                'unit' => 'ấn bản',
                'url' => route('admin.inventory.index'),
                'action_label' => 'Xem tồn thấp',
            ];
        }

        if (($commerce['unknown_cost_orders_count'] ?? 0) > 0) {
            $alerts[] = [
                'severity' => 'info',
                'severity_label' => 'Thông tin',
                'title' => 'Đơn hàng có lô chưa xác định giá vốn FIFO',
                'description' => 'Các đơn này đã được tách riêng khỏi lợi nhuận gộp để đảm bảo minh bạch tài chính.',
                'count' => (int) $commerce['unknown_cost_orders_count'],
                'unit' => 'đơn',
                'url' => route('admin.reports.commerce'),
                'action_label' => 'Xem báo cáo vốn',
            ];
        }

        if ($branchesNeedingAttention > 0) {
            $alerts[] = [
                'severity' => 'info',
                'severity_label' => 'Thông tin',
                'title' => 'Chi nhánh đang mở nhưng chưa có nhân sự phân công',
                'description' => 'Cần phân công nhân sự phụ trách để chi nhánh vận hành đơn hàng và kho bãi.',
                'count' => $branchesNeedingAttention,
                'unit' => 'chi nhánh',
                'url' => route('admin.branches.index'),
                'action_label' => 'Quản lý chi nhánh',
            ];
        }

        $priorityOrder = ['urgent' => 0, 'normal' => 1, 'info' => 2];
        usort($alerts, static function (array $a, array $b) use ($priorityOrder): int {
            $pDiff = ($priorityOrder[$a['severity']] ?? 9) <=> ($priorityOrder[$b['severity']] ?? 9);
            if ($pDiff !== 0) {
                return $pDiff;
            }

            return $b['count'] <=> $a['count'];
        });

        return $alerts;
    }

    /**
     * Phân tích bán hàng theo phiên bản sách in (kèm giá vốn FIFO, lợi nhuận gộp trung thực và tồn khả dụng)
     * và phân bổ doanh số theo danh mục sách trong kỳ báo cáo.
     *
     * @param  list<int>|null  $branchIds
     * @return array{
     *     products: list<array<string, mixed>>,
     *     categories: list<array<string, mixed>>,
     *     total_units_sold: int,
     *     total_product_revenue_vnd: int
     * }
     */
    public function getSalesAndProductAnalytics(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        int $limit = 15,
    ): array {
        if (! Schema::hasTable('order_items') || ! Schema::hasTable('orders')) {
            return [
                'products' => [],
                'categories' => [],
                'total_units_sold' => 0,
                'total_product_revenue_vnd' => 0,
            ];
        }

        $baseItems = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.format_snapshot', BookFormat::Printed->value)
            ->where(static function ($q): void {
                $q->where('orders.payment_status', PaymentStatus::Paid->value)
                    ->orWhere('orders.status', OrderStatus::Completed->value);
            })
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
            ->whereRaw(
                'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );

        if ($branchIds !== null) {
            $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
            $baseItems->where(static function ($q) use ($branchIds, $hasFulfillment): void {
                if ($hasFulfillment) {
                    $q->whereIn('orders.fulfillment_branch_id', $branchIds)
                        ->orWhereIn('orders.pickup_branch_id', $branchIds);
                } else {
                    $q->whereIn('orders.pickup_branch_id', $branchIds);
                }
            });
        }

        $totals = (clone $baseItems)
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as total_units, COALESCE(SUM(order_items.line_total_vnd), 0) as total_rev')
            ->first();

        $rows = (clone $baseItems)
            ->groupBy(
                'order_items.book_id',
                'order_items.book_edition_id',
                'order_items.book_title_snapshot',
                'order_items.edition_label_snapshot',
                'order_items.sku_snapshot',
            )
            ->select([
                'order_items.book_id',
                'order_items.book_edition_id',
                'order_items.book_title_snapshot',
                'order_items.edition_label_snapshot',
                'order_items.sku_snapshot',
                DB::raw('COALESCE(SUM(order_items.quantity), 0) as units_sold'),
                DB::raw('COALESCE(SUM(order_items.line_total_vnd), 0) as revenue_vnd'),
                DB::raw('COUNT(DISTINCT order_items.order_id) as orders_count'),
            ])
            ->orderByDesc('revenue_vnd')
            ->orderByDesc('units_sold')
            ->limit($limit)
            ->get();

        $editionIds = $rows->pluck('book_edition_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values()->all();

        // Giá vốn FIFO theo từng phiên bản từ `order_item_lot_allocations` trong cùng phạm vi & kỳ
        $cogsByEdition = [];
        if ($editionIds !== [] && Schema::hasTable('order_item_lot_allocations')) {
            $allocQuery = DB::table('order_item_lot_allocations')
                ->join('orders', 'orders.id', '=', 'order_item_lot_allocations.order_id')
                ->whereIn('order_item_lot_allocations.book_edition_id', $editionIds)
                ->where(static function ($q): void {
                    $q->where('orders.payment_status', PaymentStatus::Paid->value)
                        ->orWhere('orders.status', OrderStatus::Completed->value);
                })
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
                ->whereRaw(
                    'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );

            if ($branchIds !== null) {
                $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
                $allocQuery->where(static function ($q) use ($branchIds, $hasFulfillment): void {
                    if ($hasFulfillment) {
                        $q->whereIn('orders.fulfillment_branch_id', $branchIds)
                            ->orWhereIn('orders.pickup_branch_id', $branchIds);
                    } else {
                        $q->whereIn('orders.pickup_branch_id', $branchIds);
                    }
                });
            }

            $allocRows = $allocQuery
                ->groupBy('order_item_lot_allocations.book_edition_id')
                ->selectRaw('order_item_lot_allocations.book_edition_id')
                ->selectRaw('COALESCE(SUM(CASE WHEN order_item_lot_allocations.unit_cost_vnd IS NOT NULL THEN (order_item_lot_allocations.quantity - order_item_lot_allocations.restored_quantity) * order_item_lot_allocations.unit_cost_vnd ELSE 0 END), 0) as known_cogs_vnd')
                ->selectRaw('COALESCE(SUM(CASE WHEN order_item_lot_allocations.unit_cost_vnd IS NOT NULL THEN (order_item_lot_allocations.quantity - order_item_lot_allocations.restored_quantity) ELSE 0 END), 0) as known_units')
                ->selectRaw('COALESCE(SUM(CASE WHEN order_item_lot_allocations.unit_cost_vnd IS NULL THEN (order_item_lot_allocations.quantity - order_item_lot_allocations.restored_quantity) ELSE 0 END), 0) as unknown_units')
                ->get();

            foreach ($allocRows as $alloc) {
                $cogsByEdition[(int) $alloc->book_edition_id] = [
                    'known_cogs_vnd' => (int) $alloc->known_cogs_vnd,
                    'known_units' => (int) $alloc->known_units,
                    'unknown_units' => (int) $alloc->unknown_units,
                ];
            }
        }

        // Tồn kho khả dụng hiện tại cho từng phiên bản trong phạm vi chi nhánh
        $stockByEdition = [];
        if ($editionIds !== [] && Schema::hasTable('inventory_lots')) {
            $stockQuery = DB::table('inventory_lots')
                ->whereIn('book_edition_id', $editionIds)
                ->where('remaining_quantity', '>', 0);

            if ($branchIds !== null) {
                $stockQuery->whereIn('branch_id', $branchIds);
            } else {
                $stockQuery->whereNotNull('branch_id');
            }

            $stockByEdition = $stockQuery
                ->groupBy('book_edition_id')
                ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as avail_qty')
                ->pluck('avail_qty', 'book_edition_id')
                ->map(static fn ($val): int => (int) $val)
                ->all();
        } elseif ($editionIds !== [] && Schema::hasTable('book_editions')) {
            $stockByEdition = BookEdition::query()
                ->whereIn('id', $editionIds)
                ->pluck('stock_quantity', 'id')
                ->map(static fn ($val): int => (int) $val)
                ->all();
        }

        $products = [];
        foreach ($rows as $row) {
            $editionId = $row->book_edition_id !== null ? (int) $row->book_edition_id : null;
            $bookId = $row->book_id !== null ? (int) $row->book_id : null;
            $unitsSold = (int) $row->units_sold;
            $revenueVnd = (int) $row->revenue_vnd;
            $cogsInfo = $editionId !== null ? ($cogsByEdition[$editionId] ?? null) : null;

            $knownCogsVnd = $cogsInfo !== null ? $cogsInfo['known_cogs_vnd'] : null;
            $hasUnknownCost = $cogsInfo === null || $cogsInfo['unknown_units'] > 0 || $cogsInfo['known_units'] < $unitsSold;
            $grossProfitVnd = (! $hasUnknownCost && $knownCogsVnd !== null)
                ? ($revenueVnd - $knownCogsVnd)
                : null;

            $products[] = [
                'book_id' => $bookId,
                'book_edition_id' => $editionId,
                'title' => (string) $row->book_title_snapshot,
                'edition_label' => (string) $row->edition_label_snapshot,
                'sku' => (string) ($row->sku_snapshot ?? ''),
                'units_sold' => $unitsSold,
                'orders_count' => (int) $row->orders_count,
                'revenue_vnd' => $revenueVnd,
                'known_cogs_vnd' => $hasUnknownCost ? null : $knownCogsVnd,
                'gross_profit_vnd' => $grossProfitVnd,
                'has_unknown_cost' => $hasUnknownCost,
                'available_stock' => $editionId !== null ? ($stockByEdition[$editionId] ?? 0) : 0,
                'admin_url' => $bookId !== null ? route('admin.books.show', ['book' => $bookId]) : route('admin.inventory.index'),
            ];
        }

        // Phân bổ doanh số theo danh mục sách (gộp theo danh mục gốc / gắn trực tiếp)
        $categories = [];
        if (Schema::hasTable('book_category') && Schema::hasTable('book_categories')) {
            $catQuery = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->join('book_category', 'book_category.book_id', '=', 'order_items.book_id')
                ->join('book_categories', 'book_categories.id', '=', 'book_category.book_category_id')
                ->where('order_items.format_snapshot', BookFormat::Printed->value)
                ->where(static function ($q): void {
                    $q->where('orders.payment_status', PaymentStatus::Paid->value)
                        ->orWhere('orders.status', OrderStatus::Completed->value);
                })
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
                ->whereRaw(
                    'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );

            if ($branchIds !== null) {
                $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
                $catQuery->where(static function ($q) use ($branchIds, $hasFulfillment): void {
                    if ($hasFulfillment) {
                        $q->whereIn('orders.fulfillment_branch_id', $branchIds)
                            ->orWhereIn('orders.pickup_branch_id', $branchIds);
                    } else {
                        $q->whereIn('orders.pickup_branch_id', $branchIds);
                    }
                });
            }

            $catRows = $catQuery
                ->groupBy('book_categories.id', 'book_categories.name')
                ->select([
                    'book_categories.id',
                    'book_categories.name',
                    DB::raw('COUNT(DISTINCT order_items.order_id) as orders_count'),
                    DB::raw('COUNT(DISTINCT order_items.book_id) as books_count'),
                    DB::raw('COALESCE(SUM(order_items.quantity), 0) as units_sold'),
                    DB::raw('COALESCE(SUM(order_items.line_total_vnd), 0) as revenue_vnd'),
                ])
                ->orderByDesc('revenue_vnd')
                ->orderByDesc('units_sold')
                ->limit(12)
                ->get();

            $totalProductRevenue = (int) ($totals->total_rev ?? 0);
            foreach ($catRows as $cat) {
                $rev = (int) $cat->revenue_vnd;
                $categories[] = [
                    'category_id' => (int) $cat->id,
                    'category_name' => (string) $cat->name,
                    'orders_count' => (int) $cat->orders_count,
                    'books_count' => (int) $cat->books_count,
                    'units_sold' => (int) $cat->units_sold,
                    'revenue_vnd' => $rev,
                    'share_percent' => $totalProductRevenue > 0 ? round(($rev / $totalProductRevenue) * 100, 1) : 0.0,
                ];
            }
        }

        return [
            'products' => $products,
            'categories' => $categories,
            'total_units_sold' => (int) ($totals->total_units ?? 0),
            'total_product_revenue_vnd' => (int) ($totals->total_rev ?? 0),
        ];
    }

    /**
     * Phân tích chi tiết Thanh toán, Đối soát COD, Hoàn tiền và Hóa đơn thương mại trong kỳ.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    public function getPaymentAndCodBreakdown(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
    ): array {
        $byMethod = [];
        $byStatus = [];
        $codSummary = [
            'collected_count' => 0,
            'collected_vnd' => 0,
            'reconciled_count' => 0,
            'reconciled_vnd' => 0,
            'unreconciled_count' => 0,
            'unreconciled_vnd' => 0,
            'pending_count' => 0,
            'pending_vnd' => 0,
        ];

        if (Schema::hasTable('payments') && Schema::hasTable('orders')) {
            $methodQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id');
            $this->applyOrderBranchScope($methodQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($methodQuery, $startUtc, $endUtc);

            $methodRows = $methodQuery
                ->groupBy('payments.method')
                ->selectRaw('payments.method')
                ->selectRaw('COUNT(*) as tx_count')
                ->selectRaw('COALESCE(SUM(payments.expected_amount_vnd), 0) as expected_vnd')
                ->selectRaw("COALESCE(SUM(CASE WHEN payments.status = 'paid' THEN COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd) ELSE 0 END), 0) as paid_vnd")
                ->get()
                ->keyBy(static fn ($row): string => $row->method instanceof PaymentMethod ? $row->method->value : (string) $row->method);

            foreach (PaymentMethod::cases() as $methodCase) {
                $row = $methodRows->get($methodCase->value);
                $byMethod[] = [
                    'method' => $methodCase->value,
                    'label' => $methodCase->label(),
                    'tx_count' => (int) ($row->tx_count ?? 0),
                    'expected_vnd' => (int) ($row->expected_vnd ?? 0),
                    'paid_vnd' => (int) ($row->paid_vnd ?? 0),
                ];
            }

            $statusQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id');
            $this->applyOrderBranchScope($statusQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($statusQuery, $startUtc, $endUtc);

            $statusRows = $statusQuery
                ->groupBy('payments.status')
                ->selectRaw('payments.status')
                ->selectRaw('COUNT(*) as tx_count')
                ->selectRaw('COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as amount_vnd')
                ->get()
                ->keyBy(static fn ($row): string => $row->status instanceof PaymentStatus ? $row->status->value : (string) $row->status);

            foreach (PaymentStatus::cases() as $statusCase) {
                $row = $statusRows->get($statusCase->value);
                $byStatus[] = [
                    'status' => $statusCase->value,
                    'label' => $statusCase->label(),
                    'variant' => $statusCase->badgeVariant(),
                    'tx_count' => (int) ($row->tx_count ?? 0),
                    'amount_vnd' => (int) ($row->amount_vnd ?? 0),
                ];
            }

            // Chi tiết COD đã thu & đối soát theo ngày xác nhận thu tiền
            $codPaidQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.method', PaymentMethod::Cod->value)
                ->where('payments.status', PaymentStatus::Paid->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value);
            $this->applyOrderBranchScope($codPaidQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($codPaidQuery, $startUtc, $endUtc);

            $codAgg = $codPaidQuery
                ->selectRaw('COUNT(*) as collected_cnt')
                ->selectRaw('COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as collected_vnd')
                ->selectRaw("SUM(CASE WHEN payments.reconciliation_status = 'reconciled' THEN 1 ELSE 0 END) as reconciled_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN payments.reconciliation_status = 'reconciled' THEN COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd) ELSE 0 END), 0) as reconciled_vnd")
                ->selectRaw("SUM(CASE WHEN payments.reconciliation_status IS NULL OR payments.reconciliation_status != 'reconciled' THEN 1 ELSE 0 END) as unreconciled_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN payments.reconciliation_status IS NULL OR payments.reconciliation_status != 'reconciled' THEN COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd) ELSE 0 END), 0) as unreconciled_vnd")
                ->first();

            $codSummary['collected_count'] = (int) ($codAgg->collected_cnt ?? 0);
            $codSummary['collected_vnd'] = (int) ($codAgg->collected_vnd ?? 0);
            $codSummary['reconciled_count'] = (int) ($codAgg->reconciled_cnt ?? 0);
            $codSummary['reconciled_vnd'] = (int) ($codAgg->reconciled_vnd ?? 0);
            $codSummary['unreconciled_count'] = (int) ($codAgg->unreconciled_cnt ?? 0);
            $codSummary['unreconciled_vnd'] = (int) ($codAgg->unreconciled_vnd ?? 0);
        }

        // COD chưa thu (đơn COD đang mở trong kỳ)
        $refundedCount = 0;
        $refundedVnd = 0;
        if (Schema::hasTable('orders')) {
            $pendingCodQuery = Order::query()
                ->where('payment_method', PaymentMethod::Cod->value)
                ->where('payment_status', PaymentStatus::Unpaid->value)
                ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value]);
            $this->applyOrderBranchScope($pendingCodQuery, $branchIds);
            $this->applyOrderDateRange($pendingCodQuery, $startUtc, $endUtc);
            $pendingCodAgg = $pendingCodQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total_vnd), 0) as total_vnd')
                ->first();

            $codSummary['pending_count'] = (int) ($pendingCodAgg->cnt ?? 0);
            $codSummary['pending_vnd'] = (int) ($pendingCodAgg->total_vnd ?? 0);

            $refundQuery = Order::query()->where('payment_status', PaymentStatus::Refunded->value);
            $this->applyOrderBranchScope($refundQuery, $branchIds);
            $this->applyOrderDateRange($refundQuery, $startUtc, $endUtc);
            $refundAgg = $refundQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total_vnd), 0) as total_vnd')
                ->first();
            $refundedCount = (int) ($refundAgg->cnt ?? 0);
            $refundedVnd = (int) ($refundAgg->total_vnd ?? 0);
        }

        // Hóa đơn thương mại đã phát hành vs đã hủy trong kỳ
        $invoices = [
            'issued_count' => 0,
            'issued_value_vnd' => 0,
            'cancelled_count' => 0,
            'cancelled_value_vnd' => 0,
        ];
        if (Schema::hasTable('invoices') && Schema::hasTable('orders')) {
            $invQuery = Invoice::query()->join('orders', 'orders.id', '=', 'invoices.order_id');
            $this->applyOrderBranchScope($invQuery, $branchIds);
            $invQuery->whereRaw(
                'COALESCE(invoices.issued_at, invoices.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );

            $invAgg = $invQuery
                ->selectRaw("SUM(CASE WHEN invoices.status = 'issued' THEN 1 ELSE 0 END) as issued_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN invoices.status = 'issued' THEN invoices.grand_total_vnd ELSE 0 END), 0) as issued_vnd")
                ->selectRaw("SUM(CASE WHEN invoices.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_cnt")
                ->selectRaw("COALESCE(SUM(CASE WHEN invoices.status = 'cancelled' THEN invoices.grand_total_vnd ELSE 0 END), 0) as cancelled_vnd")
                ->first();

            $invoices['issued_count'] = (int) ($invAgg->issued_cnt ?? 0);
            $invoices['issued_value_vnd'] = (int) ($invAgg->issued_vnd ?? 0);
            $invoices['cancelled_count'] = (int) ($invAgg->cancelled_cnt ?? 0);
            $invoices['cancelled_value_vnd'] = (int) ($invAgg->cancelled_vnd ?? 0);
        }

        return [
            'by_method' => $byMethod,
            'by_status' => $byStatus,
            'cod' => $codSummary,
            'refunds' => [
                'count' => $refundedCount,
                'amount_vnd' => $refundedVnd,
            ],
            'invoices' => $invoices,
        ];
    }

    /**
     * Danh sách chi tiết phiên bản sách in tồn thấp / hết hàng tại thời điểm hiện tại (không phụ thuộc ngày).
     *
     * @param  list<int>|null  $branchIds
     * @return list<array<string, mixed>>
     */
    public function getInventoryHealthDetails(?array $branchIds = null, int $limit = 15): array
    {
        if (! Schema::hasTable('book_editions') || ! Schema::hasTable('books')) {
            return [];
        }

        if (Schema::hasTable('inventory_lots')) {
            $lotSubQuery = DB::table('inventory_lots')
                ->where('remaining_quantity', '>', 0);

            if ($branchIds !== null) {
                $lotSubQuery->whereIn('branch_id', $branchIds);
            } else {
                $lotSubQuery->whereNotNull('branch_id');
            }

            $lotSubQuery->groupBy('book_edition_id')
                ->select([
                    'book_edition_id',
                    DB::raw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as avail_qty'),
                    DB::raw('COALESCE(SUM(reserved_quantity), 0) as reserved_qty'),
                ]);

            $rows = DB::table('book_editions')
                ->join('books', 'books.id', '=', 'book_editions.book_id')
                ->leftJoinSub($lotSubQuery, 'lot_avail', static function ($join): void {
                    $join->on('lot_avail.book_edition_id', '=', 'book_editions.id');
                })
                ->where('book_editions.format', BookFormat::Printed->value)
                ->where('book_editions.status', EditionStatus::Active->value)
                ->whereRaw('COALESCE(lot_avail.avail_qty, 0) <= ?', [self::LOW_STOCK_THRESHOLD])
                ->orderByRaw('COALESCE(lot_avail.avail_qty, 0) ASC')
                ->orderBy('books.title')
                ->select([
                    'book_editions.id as book_edition_id',
                    'book_editions.book_id',
                    'books.title as book_title',
                    'book_editions.edition_label',
                    'book_editions.sku',
                    DB::raw('COALESCE(lot_avail.avail_qty, 0) as available_units'),
                    DB::raw('COALESCE(lot_avail.reserved_qty, 0) as reserved_units'),
                ])
                ->limit($limit)
                ->get();
        } else {
            $rows = DB::table('book_editions')
                ->join('books', 'books.id', '=', 'book_editions.book_id')
                ->where('book_editions.format', BookFormat::Printed->value)
                ->where('book_editions.status', EditionStatus::Active->value)
                ->where('book_editions.stock_quantity', '<=', self::LOW_STOCK_THRESHOLD)
                ->orderBy('book_editions.stock_quantity')
                ->orderBy('books.title')
                ->select([
                    'book_editions.id as book_edition_id',
                    'book_editions.book_id',
                    'books.title as book_title',
                    'book_editions.edition_label',
                    'book_editions.sku',
                    'book_editions.stock_quantity as available_units',
                    DB::raw('0 as reserved_units'),
                ])
                ->limit($limit)
                ->get();
        }

        $items = [];
        foreach ($rows as $row) {
            $avail = (int) $row->available_units;
            $items[] = [
                'book_id' => (int) $row->book_id,
                'book_edition_id' => (int) $row->book_edition_id,
                'title' => (string) $row->book_title,
                'edition_label' => (string) $row->edition_label,
                'sku' => (string) ($row->sku ?? ''),
                'available_units' => $avail,
                'reserved_units' => (int) $row->reserved_units,
                'is_out_of_stock' => $avail <= 0,
                'admin_url' => route('admin.books.show', ['book' => (int) $row->book_id]),
            ];
        }

        return $items;
    }

    /**
     * Phân tích Thu mua & Nhà cung cấp theo kỳ báo cáo (PO theo trạng thái, phiếu nhập kho, nhà cung cấp nổi bật).
     *
     * @return array<string, mixed>
     */
    public function getProcurementAnalytics(CarbonImmutable $startUtc, CarbonImmutable $endUtc): array
    {
        $statusBreakdown = [];
        $totalPeriodPoCount = 0;
        $totalPeriodPoValueVnd = 0;
        $receivedInPeriodValueVnd = 0;
        $receivedInPeriodUnits = 0;
        $goodsReceiptsCount = 0;
        $recentReceipts = [];
        $supplierRows = [];

        if (Schema::hasTable('purchase_orders')) {
            $statusRows = PurchaseOrder::query()
                ->whereBetween('created_at', [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')])
                ->groupBy('status')
                ->selectRaw('status, COUNT(*) as po_count, COALESCE(SUM(total_amount_vnd), 0) as total_vnd')
                ->get()
                ->keyBy(static fn ($row): string => $row->status instanceof PurchaseOrderStatus ? $row->status->value : (string) $row->status);

            foreach (PurchaseOrderStatus::cases() as $statusCase) {
                $row = $statusRows->get($statusCase->value);
                $cnt = (int) ($row->po_count ?? 0);
                $val = (int) ($row->total_vnd ?? 0);
                $totalPeriodPoCount += $cnt;
                if ($statusCase !== PurchaseOrderStatus::Cancelled) {
                    $totalPeriodPoValueVnd += $val;
                }
                $statusBreakdown[] = [
                    'status' => $statusCase->value,
                    'label' => $statusCase->label(),
                    'variant' => $statusCase->badgeVariant(),
                    'count' => $cnt,
                    'value_vnd' => $val,
                ];
            }
        }

        if (Schema::hasTable('goods_receipts')) {
            $grQuery = GoodsReceipt::query()
                ->whereRaw(
                    'COALESCE(received_at, created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );

            $grAgg = (clone $grQuery)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_quantity_received), 0) as units, COALESCE(SUM(total_cost_vnd), 0) as cost_vnd')
                ->first();

            $goodsReceiptsCount = (int) ($grAgg->cnt ?? 0);
            $receivedInPeriodUnits = (int) ($grAgg->units ?? 0);
            $receivedInPeriodValueVnd = (int) ($grAgg->cost_vnd ?? 0);

            $recentReceipts = (clone $grQuery)
                ->with(['supplier:id,code,name', 'purchaseOrder:id,po_code'])
                ->orderByRaw('COALESCE(received_at, created_at) DESC')
                ->limit(10)
                ->get()
                ->map(static fn (GoodsReceipt $gr): array => [
                    'id' => $gr->id,
                    'receipt_code' => $gr->receipt_code,
                    'po_code' => $gr->purchaseOrder?->po_code ?? '—',
                    'supplier_name' => $gr->supplier?->name ?? '—',
                    'received_at' => ($gr->received_at ?? $gr->created_at)?->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->format('d/m/Y H:i') ?? '—',
                    'quantity' => (int) $gr->total_quantity_received,
                    'total_cost_vnd' => (int) $gr->total_cost_vnd,
                ])
                ->all();
        }

        if (Schema::hasTable('suppliers') && Schema::hasTable('purchase_orders')) {
            $supplierAgg = DB::table('suppliers')
                ->leftJoin('purchase_orders', static function ($join) use ($startUtc, $endUtc): void {
                    $join->on('purchase_orders.supplier_id', '=', 'suppliers.id')
                        ->whereBetween('purchase_orders.created_at', [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]);
                })
                ->leftJoin('purchase_order_items', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
                ->groupBy('suppliers.id', 'suppliers.code', 'suppliers.name', 'suppliers.status')
                ->select([
                    'suppliers.id',
                    'suppliers.code',
                    'suppliers.name',
                    'suppliers.status',
                    DB::raw('COUNT(DISTINCT purchase_orders.id) as po_count'),
                    DB::raw("COALESCE(SUM(CASE WHEN purchase_orders.status != 'cancelled' THEN purchase_order_items.ordered_quantity ELSE 0 END), 0) as ordered_units"),
                    DB::raw("COALESCE(SUM(CASE WHEN purchase_orders.status != 'cancelled' THEN purchase_order_items.received_quantity ELSE 0 END), 0) as received_units"),
                    DB::raw("COALESCE(SUM(CASE WHEN purchase_orders.status != 'cancelled' THEN purchase_order_items.received_quantity * purchase_order_items.unit_cost_vnd ELSE 0 END), 0) as received_value_vnd"),
                ])
                ->orderByDesc('received_value_vnd')
                ->orderByDesc('po_count')
                ->orderBy('suppliers.name')
                ->limit(15)
                ->get();

            foreach ($supplierAgg as $row) {
                $supplierRows[] = [
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                    'po_count' => (int) $row->po_count,
                    'ordered_units' => (int) $row->ordered_units,
                    'received_units' => (int) $row->received_units,
                    'received_value_vnd' => (int) $row->received_value_vnd,
                ];
            }
        }

        return [
            'period_po_count' => $totalPeriodPoCount,
            'period_po_value_vnd' => $totalPeriodPoValueVnd,
            'goods_receipts_count' => $goodsReceiptsCount,
            'received_units' => $receivedInPeriodUnits,
            'received_value_vnd' => $receivedInPeriodValueVnd,
            'status_breakdown' => $statusBreakdown,
            'supplier_rows' => $supplierRows,
            'recent_receipts' => $recentReceipts,
        ];
    }

    /**
     * Phân tích Hiệu quả Lợi nhuận Thực tế theo Nhà cung cấp (dựa trên lô FIFO đã tiêu thụ)
     * và tách bạch hoàn toàn với Ước tính Lợi nhuận từ Báo giá hiện tại (`supplier_offers`).
     *
     * Quy tắc bất biến tài chính:
     * - Lợi nhuận thực tế chỉ tính từ các đơn thương mại hợp lệ (`paid` hoặc `completed`, loại trừ `cancelled`,
     *   `delivery_failed`, `refunded`) qua `order_item_lot_allocations` kết hợp nguồn gốc `inventory_lots.supplier_id`.
     * - Không bao giờ cộng `shipping_fee_vnd` vào doanh thu hàng hóa phân bổ cho nhà cung cấp.
     * - Phân bổ chiết khấu cấp đơn hàng (`orders.discount_vnd`) và phân bổ doanh thu giữa các lô của cùng một dòng
     *   hàng bằng thuật toán phân bổ số nguyên VNĐ xác định (largest remainder) — tổng luôn khớp tuyệt đối, sai số 0đ.
     * - Trừ chính xác số lượng hoàn trả (`restored_quantity`) trước khi tính số lượng bán ròng, doanh thu và giá vốn.
     * - Tách riêng hoàn toàn các lô thiếu `unit_cost_vnd` (không đưa vào lợi nhuận gộp) và các lô thiếu `supplier_id`
     *   (nhóm riêng `Chưa gắn nhà cung cấp`).
     * - Tồn kho còn lại là ảnh chụp hiện tại; điều chuyển nội bộ không tạo doanh thu và không đếm trùng lượng nhập kho.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    public function getSupplierProfitabilityReport(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        ?int $supplierId = null,
        ?int $editionId = null,
    ): array {
        $estimatedBasisLabel = 'Ước tính từ báo giá hiện tại';

        $emptySummary = [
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
        ];

        $filterSuppliers = [];
        if (Schema::hasTable('suppliers')) {
            $filterSuppliers = DB::table('suppliers')
                ->orderBy('name')
                ->get(['id', 'code', 'name'])
                ->map(static fn ($row): array => [
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->name,
                ])
                ->all();
        }

        $filterEditions = [];
        if (Schema::hasTable('book_editions') && Schema::hasTable('books')) {
            $filterEditions = DB::table('book_editions')
                ->join('books', 'books.id', '=', 'book_editions.book_id')
                ->where('book_editions.format', BookFormat::Printed->value)
                ->orderBy('books.title')
                ->orderBy('book_editions.edition_label')
                ->limit(200)
                ->get([
                    'book_editions.id',
                    'books.title as book_title',
                    'book_editions.edition_label',
                    'book_editions.sku',
                ])
                ->map(static fn ($row): array => [
                    'id' => (int) $row->id,
                    'label' => trim((string) $row->book_title.' — '.(string) $row->edition_label),
                    'sku' => (string) ($row->sku ?? ''),
                ])
                ->all();
        }

        // 1. Ước tính lợi nhuận theo báo giá hiện tại (`supplier_offers` active vs `book_editions.price_vnd`)
        $estimatedOffers = [];
        if (
            Schema::hasTable('supplier_offers')
            && Schema::hasTable('suppliers')
            && Schema::hasTable('book_editions')
            && Schema::hasTable('books')
        ) {
            $offersQuery = DB::table('supplier_offers')
                ->join('suppliers', 'suppliers.id', '=', 'supplier_offers.supplier_id')
                ->join('book_editions', 'book_editions.id', '=', 'supplier_offers.book_edition_id')
                ->join('books', 'books.id', '=', 'book_editions.book_id')
                ->where('supplier_offers.is_active', true)
                ->where('book_editions.format', BookFormat::Printed->value);

            if ($supplierId !== null) {
                $offersQuery->where('supplier_offers.supplier_id', $supplierId);
            }
            if ($editionId !== null) {
                $offersQuery->where('supplier_offers.book_edition_id', $editionId);
            }

            $tz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
            $offerRows = $offersQuery
                ->orderBy('suppliers.name')
                ->orderBy('books.title')
                ->orderBy('book_editions.edition_label')
                ->limit(100)
                ->get([
                    'supplier_offers.id as offer_id',
                    'supplier_offers.supplier_id',
                    'suppliers.code as supplier_code',
                    'suppliers.name as supplier_name',
                    'books.id as book_id',
                    'book_editions.id as book_edition_id',
                    'books.title as book_title',
                    'book_editions.edition_label',
                    'book_editions.sku',
                    'supplier_offers.quoted_unit_cost_vnd',
                    'book_editions.price_vnd as current_retail_price_vnd',
                    'supplier_offers.declared_available_qty',
                    'supplier_offers.lead_time_days',
                    'supplier_offers.last_quoted_at',
                    'supplier_offers.updated_at',
                ]);

            foreach ($offerRows as $row) {
                $quotedCost = max(0, (int) $row->quoted_unit_cost_vnd);
                $retailPrice = max(0, (int) $row->current_retail_price_vnd);
                $estProfit = $retailPrice - $quotedCost;
                $estMargin = $retailPrice > 0
                    ? round(($estProfit / $retailPrice) * 100, 1)
                    : null;

                $quotedAtRaw = $row->last_quoted_at ?? $row->updated_at;
                $quotedAtFormatted = $quotedAtRaw !== null
                    ? CarbonImmutable::parse((string) $quotedAtRaw, 'UTC')->timezone($tz)->format('d/m/Y H:i')
                    : '—';

                $estimatedOffers[] = [
                    'offer_id' => (int) $row->offer_id,
                    'supplier_id' => (int) $row->supplier_id,
                    'supplier_code' => (string) $row->supplier_code,
                    'supplier_name' => (string) $row->supplier_name,
                    'book_id' => (int) $row->book_id,
                    'book_edition_id' => (int) $row->book_edition_id,
                    'book_title' => (string) $row->book_title,
                    'edition_label' => (string) $row->edition_label,
                    'sku' => (string) ($row->sku ?? ''),
                    'quoted_unit_cost_vnd' => $quotedCost,
                    'current_retail_price_vnd' => $retailPrice,
                    'estimated_unit_profit_vnd' => $estProfit,
                    'estimated_margin_percent' => $estMargin,
                    'declared_available_qty' => max(0, (int) $row->declared_available_qty),
                    'lead_time_days' => $row->lead_time_days !== null ? (int) $row->lead_time_days : null,
                    'last_quoted_at' => $quotedAtFormatted,
                    'basis_label' => $estimatedBasisLabel,
                    'admin_url' => route('admin.suppliers.show', ['supplier' => (int) $row->supplier_id]),
                ];
            }
        }

        if (! Schema::hasTable('inventory_lots')) {
            return [
                'summary' => $emptySummary,
                'suppliers' => [],
                'unknown_supplier' => null,
                'estimated_basis_label' => $estimatedBasisLabel,
                'estimated_offers' => $estimatedOffers,
                'filter_options' => [
                    'suppliers' => $filterSuppliers,
                    'editions' => $filterEditions,
                ],
            ];
        }

        $startStr = $startUtc->format('Y-m-d H:i:s');
        $endStr = $endUtc->format('Y-m-d H:i:s');

        // 2. Doanh số hàng hóa phân bổ & Giá vốn FIFO thực tế theo Nhà cung cấp gốc từ `order_item_lot_allocations`
        $salesByBucket = [];
        if (
            Schema::hasTable('orders')
            && Schema::hasTable('order_items')
            && Schema::hasTable('order_item_lot_allocations')
        ) {
            $eligibleOrderIdsQuery = DB::table('order_item_lot_allocations')
                ->join('orders', 'orders.id', '=', 'order_item_lot_allocations.order_id')
                ->join('inventory_lots', 'inventory_lots.id', '=', 'order_item_lot_allocations.inventory_lot_id')
                ->where(static function ($q): void {
                    $q->where('orders.payment_status', PaymentStatus::Paid->value)
                        ->orWhere('orders.status', OrderStatus::Completed->value);
                })
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value)
                ->whereRaw('COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?', [$startStr, $endStr]);

            if ($branchIds !== null) {
                $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
                $eligibleOrderIdsQuery->where(static function ($q) use ($branchIds, $hasFulfillment): void {
                    if ($hasFulfillment) {
                        $q->whereIn('orders.fulfillment_branch_id', $branchIds)
                            ->orWhereIn('orders.pickup_branch_id', $branchIds);
                    } else {
                        $q->whereIn('orders.pickup_branch_id', $branchIds);
                    }
                });
            }

            if ($supplierId !== null) {
                $eligibleOrderIdsQuery->where('inventory_lots.supplier_id', $supplierId);
            }
            if ($editionId !== null) {
                $eligibleOrderIdsQuery->where('order_item_lot_allocations.book_edition_id', $editionId);
            }

            $eligibleOrderIds = $eligibleOrderIdsQuery
                ->distinct()
                ->pluck('orders.id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if ($eligibleOrderIds !== []) {
                $ordersById = DB::table('orders')
                    ->whereIn('id', $eligibleOrderIds)
                    ->get(['id', 'subtotal_vnd', 'discount_vnd'])
                    ->keyBy('id');

                $itemsByOrder = DB::table('order_items')
                    ->whereIn('order_id', $eligibleOrderIds)
                    ->orderBy('id')
                    ->get(['id', 'order_id', 'book_edition_id', 'quantity', 'discount_vnd', 'line_total_vnd'])
                    ->groupBy('order_id');

                $allocsByItem = DB::table('order_item_lot_allocations')
                    ->join('inventory_lots', 'inventory_lots.id', '=', 'order_item_lot_allocations.inventory_lot_id')
                    ->whereIn('order_item_lot_allocations.order_id', $eligibleOrderIds)
                    ->orderBy('order_item_lot_allocations.id')
                    ->get([
                        'order_item_lot_allocations.id',
                        'order_item_lot_allocations.order_id',
                        'order_item_lot_allocations.order_item_id',
                        'order_item_lot_allocations.book_edition_id',
                        'order_item_lot_allocations.quantity',
                        'order_item_lot_allocations.restored_quantity',
                        'order_item_lot_allocations.unit_cost_vnd',
                        'inventory_lots.supplier_id as lot_supplier_id',
                    ])
                    ->groupBy('order_item_id');

                foreach ($eligibleOrderIds as $orderId) {
                    $orderRow = $ordersById->get($orderId);
                    $orderItems = $itemsByOrder->get($orderId);
                    if ($orderRow === null || $orderItems === null || $orderItems->isEmpty()) {
                        continue;
                    }

                    // Phân bổ phần chiết khấu cấp đơn hàng (phần chênh vượt quá chiết khấu đã trừ trực tiếp trên dòng hàng)
                    $sumItemDiscounts = 0;
                    $itemWeights = [];
                    foreach ($orderItems as $item) {
                        $sumItemDiscounts += max(0, (int) ($item->discount_vnd ?? 0));
                        $itemWeights[(int) $item->id] = max(0, (int) $item->line_total_vnd);
                    }

                    $orderExtraDiscount = max(0, (int) ($orderRow->discount_vnd ?? 0) - $sumItemDiscounts);
                    $itemExtraDiscounts = $this->allocateProportionalIntegerVnd($orderExtraDiscount, $itemWeights);

                    foreach ($orderItems as $item) {
                        $itemId = (int) $item->id;
                        $itemAllocations = $allocsByItem->get($itemId);
                        if ($itemAllocations === null || $itemAllocations->isEmpty()) {
                            continue;
                        }

                        $itemNetRevenue = max(0, (int) $item->line_total_vnd - ($itemExtraDiscounts[$itemId] ?? 0));
                        $allocWeights = [];
                        $totalAllocatedQty = 0;
                        $totalRestoredQty = 0;

                        foreach ($itemAllocations as $alloc) {
                            $allocQty = max(0, (int) $alloc->quantity);
                            $restoredQty = min($allocQty, max(0, (int) $alloc->restored_quantity));
                            $netQty = $allocQty - $restoredQty;

                            $allocWeights['a_'.$alloc->id] = $netQty;
                            $totalAllocatedQty += $allocQty;
                            $totalRestoredQty += $restoredQty;
                        }

                        $nonRealizedQty = $totalRestoredQty + max(0, (int) $item->quantity - $totalAllocatedQty);
                        if ($nonRealizedQty > 0) {
                            $allocWeights['__excluded__'] = $nonRealizedQty;
                        }

                        $allocatedRevenues = $this->allocateProportionalIntegerVnd($itemNetRevenue, $allocWeights);

                        foreach ($itemAllocations as $alloc) {
                            if ($editionId !== null && (int) $alloc->book_edition_id !== $editionId) {
                                continue;
                            }

                            $lotSupplierId = $alloc->lot_supplier_id !== null ? (int) $alloc->lot_supplier_id : null;
                            if ($supplierId !== null && $lotSupplierId !== $supplierId) {
                                continue;
                            }

                            $allocQty = max(0, (int) $alloc->quantity);
                            $restoredQty = min($allocQty, max(0, (int) $alloc->restored_quantity));
                            $netQty = $allocQty - $restoredQty;
                            if ($netQty <= 0) {
                                continue;
                            }

                            $bucketKey = $lotSupplierId !== null ? (string) $lotSupplierId : 'unknown_supplier';
                            if (! isset($salesByBucket[$bucketKey])) {
                                $salesByBucket[$bucketKey] = [
                                    'net_sold_quantity' => 0,
                                    'allocated_merchandise_sales_vnd' => 0,
                                    'known_cost_sales_vnd' => 0,
                                    'known_fifo_cogs_vnd' => 0,
                                    'unknown_cost_sold_quantity' => 0,
                                ];
                            }

                            $rev = $allocatedRevenues['a_'.$alloc->id] ?? 0;
                            $salesByBucket[$bucketKey]['net_sold_quantity'] += $netQty;
                            $salesByBucket[$bucketKey]['allocated_merchandise_sales_vnd'] += $rev;

                            if ($alloc->unit_cost_vnd !== null) {
                                $salesByBucket[$bucketKey]['known_cost_sales_vnd'] += $rev;
                                $salesByBucket[$bucketKey]['known_fifo_cogs_vnd'] += $netQty * (int) $alloc->unit_cost_vnd;
                            } else {
                                $salesByBucket[$bucketKey]['unknown_cost_sold_quantity'] += $netQty;
                            }
                        }
                    }
                }
            }
        }

        // 3. Thống kê nhập kho gốc trong kỳ (loại trừ lô điều chuyển nội bộ `transfer_in` / `source_lot_id IS NOT NULL`)
        $receivedQuery = DB::table('inventory_lots')
            ->whereNull('source_lot_id')
            ->where('origin_type', '!=', InventoryLotOrigin::Transfer->value)
            ->whereRaw('COALESCE(acquired_at, created_at) BETWEEN ? AND ?', [$startStr, $endStr]);

        if ($branchIds !== null) {
            $receivedQuery->whereIn('branch_id', $branchIds);
        }
        if ($supplierId !== null) {
            $receivedQuery->where('supplier_id', $supplierId);
        }
        if ($editionId !== null) {
            $receivedQuery->where('book_edition_id', $editionId);
        }

        $receivedAggRows = $receivedQuery
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id')
            ->selectRaw('COALESCE(SUM(original_quantity), 0) as received_quantity')
            ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN original_quantity * unit_cost_vnd ELSE 0 END), 0) as received_value_vnd')
            ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN original_quantity ELSE 0 END), 0) as known_received_quantity')
            ->selectRaw('MIN(unit_cost_vnd) as min_unit_cost_vnd')
            ->selectRaw('MAX(unit_cost_vnd) as max_unit_cost_vnd')
            ->get();

        $receivedByBucket = [];
        foreach ($receivedAggRows as $row) {
            $bucketKey = $row->supplier_id !== null ? (string) ((int) $row->supplier_id) : 'unknown_supplier';
            $knownQty = (int) ($row->known_received_quantity ?? 0);
            $receivedVal = (int) ($row->received_value_vnd ?? 0);

            $receivedByBucket[$bucketKey] = [
                'received_quantity' => (int) ($row->received_quantity ?? 0),
                'received_value_vnd' => $receivedVal,
                'weighted_avg_acquisition_cost_vnd' => $knownQty > 0 ? (int) round($receivedVal / $knownQty) : null,
                'min_acquisition_cost_vnd' => $row->min_unit_cost_vnd !== null ? (int) $row->min_unit_cost_vnd : null,
                'max_acquisition_cost_vnd' => $row->max_unit_cost_vnd !== null ? (int) $row->max_unit_cost_vnd : null,
            ];
        }

        // Đơn giá nhập gần nhất của từng nhà cung cấp (từ lô gốc có giá vốn)
        $latestCostQuery = DB::table('inventory_lots')
            ->whereNull('source_lot_id')
            ->where('origin_type', '!=', InventoryLotOrigin::Transfer->value)
            ->whereNotNull('unit_cost_vnd');

        if ($branchIds !== null) {
            $latestCostQuery->whereIn('branch_id', $branchIds);
        }
        if ($supplierId !== null) {
            $latestCostQuery->where('supplier_id', $supplierId);
        }
        if ($editionId !== null) {
            $latestCostQuery->where('book_edition_id', $editionId);
        }

        $latestCostByBucket = [];
        foreach (
            $latestCostQuery
                ->orderByRaw('COALESCE(acquired_at, created_at) DESC')
                ->orderByDesc('id')
                ->get(['supplier_id', 'unit_cost_vnd']) as $lotRow
        ) {
            $bucketKey = $lotRow->supplier_id !== null ? (string) ((int) $lotRow->supplier_id) : 'unknown_supplier';
            if (! array_key_exists($bucketKey, $latestCostByBucket)) {
                $latestCostByBucket[$bucketKey] = (int) $lotRow->unit_cost_vnd;
            }
        }

        // Số phiên bản sách từng cung ứng theo nhà cung cấp (từ lịch sử lô tồn)
        $editionsCountQuery = DB::table('inventory_lots');
        if ($supplierId !== null) {
            $editionsCountQuery->where('supplier_id', $supplierId);
        }
        if ($editionId !== null) {
            $editionsCountQuery->where('book_edition_id', $editionId);
        }
        $editionsCountByBucket = [];
        foreach (
            $editionsCountQuery
                ->groupBy('supplier_id')
                ->selectRaw('supplier_id, COUNT(DISTINCT book_edition_id) as editions_cnt')
                ->get() as $edRow
        ) {
            $bucketKey = $edRow->supplier_id !== null ? (string) ((int) $edRow->supplier_id) : 'unknown_supplier';
            $editionsCountByBucket[$bucketKey] = (int) ($edRow->editions_cnt ?? 0);
        }

        // 4. Ảnh chụp tồn kho hiện tại theo nhà cung cấp gốc (không phụ thuộc bộ lọc ngày)
        $remainingQuery = DB::table('inventory_lots')
            ->where('remaining_quantity', '>', 0);

        if ($branchIds !== null) {
            $remainingQuery->whereIn('branch_id', $branchIds);
        }
        if ($supplierId !== null) {
            $remainingQuery->where('supplier_id', $supplierId);
        }
        if ($editionId !== null) {
            $remainingQuery->where('book_edition_id', $editionId);
        }

        $remainingByBucket = [];
        foreach (
            $remainingQuery
                ->groupBy('supplier_id')
                ->selectRaw('supplier_id')
                ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as remaining_qty')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN remaining_quantity * unit_cost_vnd ELSE 0 END), 0) as remaining_value_vnd')
                ->get() as $remRow
        ) {
            $bucketKey = $remRow->supplier_id !== null ? (string) ((int) $remRow->supplier_id) : 'unknown_supplier';
            $remainingByBucket[$bucketKey] = [
                'remaining_stock_qty' => (int) ($remRow->remaining_qty ?? 0),
                'remaining_stock_value_vnd' => (int) ($remRow->remaining_value_vnd ?? 0),
            ];
        }

        // 5. Hợp nhất toàn bộ nhà cung cấp có phát sinh bán hàng, nhập kho hoặc còn tồn kho
        $allBucketKeys = array_values(array_unique(array_merge(
            array_keys($salesByBucket),
            array_keys($receivedByBucket),
            array_keys($remainingByBucket),
        )));

        $numericSupplierIds = array_values(array_map(
            static fn (string $k): int => (int) $k,
            array_filter($allBucketKeys, static fn (string $k): bool => $k !== 'unknown_supplier'),
        ));

        $suppliersMap = [];
        if ($numericSupplierIds !== [] && Schema::hasTable('suppliers')) {
            $suppliersMap = DB::table('suppliers')
                ->whereIn('id', $numericSupplierIds)
                ->get(['id', 'code', 'name'])
                ->keyBy('id')
                ->all();
        }

        $supplierRows = [];
        $unknownSupplierRow = null;
        $summary = $emptySummary;

        foreach ($allBucketKeys as $bucketKey) {
            $isUnknown = $bucketKey === 'unknown_supplier';
            $supId = $isUnknown ? null : (int) $bucketKey;
            $supMeta = $supId !== null ? ($suppliersMap[$supId] ?? null) : null;

            $sales = $salesByBucket[$bucketKey] ?? [
                'net_sold_quantity' => 0,
                'allocated_merchandise_sales_vnd' => 0,
                'known_cost_sales_vnd' => 0,
                'known_fifo_cogs_vnd' => 0,
                'unknown_cost_sold_quantity' => 0,
            ];
            $received = $receivedByBucket[$bucketKey] ?? [
                'received_quantity' => 0,
                'received_value_vnd' => 0,
                'weighted_avg_acquisition_cost_vnd' => null,
                'min_acquisition_cost_vnd' => null,
                'max_acquisition_cost_vnd' => null,
            ];
            $remaining = $remainingByBucket[$bucketKey] ?? [
                'remaining_stock_qty' => 0,
                'remaining_stock_value_vnd' => 0,
            ];

            $knownCostSales = (int) $sales['known_cost_sales_vnd'];
            $knownCogs = (int) $sales['known_fifo_cogs_vnd'];
            $matchedGrossProfit = $knownCostSales - $knownCogs;
            $grossMarginPercent = $knownCostSales > 0
                ? round(($matchedGrossProfit / $knownCostSales) * 100, 1)
                : null;

            $rowPayload = [
                'supplier_id' => $supId,
                'supplier_code' => $isUnknown ? 'UNKNOWN' : (string) ($supMeta->code ?? ('NCC-'.$supId)),
                'supplier_name' => $isUnknown ? 'Chưa gắn nhà cung cấp' : (string) ($supMeta->name ?? ('Nhà cung cấp #'.$supId)),
                'is_unknown_supplier' => $isUnknown,
                'supplied_editions_count' => (int) ($editionsCountByBucket[$bucketKey] ?? 0),
                'received_quantity' => (int) $received['received_quantity'],
                'received_value_vnd' => (int) $received['received_value_vnd'],
                'weighted_avg_acquisition_cost_vnd' => $received['weighted_avg_acquisition_cost_vnd'],
                'latest_acquisition_cost_vnd' => $latestCostByBucket[$bucketKey] ?? null,
                'min_acquisition_cost_vnd' => $received['min_acquisition_cost_vnd'],
                'max_acquisition_cost_vnd' => $received['max_acquisition_cost_vnd'],
                'remaining_stock_qty' => (int) $remaining['remaining_stock_qty'],
                'remaining_stock_value_vnd' => (int) $remaining['remaining_stock_value_vnd'],
                'net_sold_quantity' => (int) $sales['net_sold_quantity'],
                'allocated_merchandise_sales_vnd' => (int) $sales['allocated_merchandise_sales_vnd'],
                'known_cost_sales_vnd' => $knownCostSales,
                'known_fifo_cogs_vnd' => $knownCogs,
                'matched_gross_profit_vnd' => $matchedGrossProfit,
                'gross_margin_percent' => $grossMarginPercent,
                'unknown_cost_sold_quantity' => (int) $sales['unknown_cost_sold_quantity'],
                'admin_url' => $supId !== null ? route('admin.suppliers.show', ['supplier' => $supId]) : null,
            ];

            $summary['total_net_sold_quantity'] += $rowPayload['net_sold_quantity'];
            $summary['total_allocated_merchandise_sales_vnd'] += $rowPayload['allocated_merchandise_sales_vnd'];
            $summary['total_known_cost_sales_vnd'] += $rowPayload['known_cost_sales_vnd'];
            $summary['total_known_fifo_cogs_vnd'] += $rowPayload['known_fifo_cogs_vnd'];
            $summary['total_matched_gross_profit_vnd'] += $rowPayload['matched_gross_profit_vnd'];
            $summary['total_unknown_cost_sold_quantity'] += $rowPayload['unknown_cost_sold_quantity'];
            $summary['total_remaining_stock_qty'] += $rowPayload['remaining_stock_qty'];
            $summary['total_remaining_stock_value_vnd'] += $rowPayload['remaining_stock_value_vnd'];
            $summary['total_received_quantity'] += $rowPayload['received_quantity'];
            $summary['total_received_value_vnd'] += $rowPayload['received_value_vnd'];

            if ($isUnknown) {
                $unknownSupplierRow = $rowPayload;
                $summary['has_unknown_supplier_data'] = true;
            } else {
                $supplierRows[] = $rowPayload;
            }
        }

        usort($supplierRows, static function (array $a, array $b): int {
            if ($b['matched_gross_profit_vnd'] !== $a['matched_gross_profit_vnd']) {
                return $b['matched_gross_profit_vnd'] <=> $a['matched_gross_profit_vnd'];
            }
            if ($b['allocated_merchandise_sales_vnd'] !== $a['allocated_merchandise_sales_vnd']) {
                return $b['allocated_merchandise_sales_vnd'] <=> $a['allocated_merchandise_sales_vnd'];
            }

            return strcmp($a['supplier_name'], $b['supplier_name']);
        });

        $summary['suppliers_count'] = count($supplierRows);
        $summary['gross_margin_percent'] = $summary['total_known_cost_sales_vnd'] > 0
            ? round(($summary['total_matched_gross_profit_vnd'] / $summary['total_known_cost_sales_vnd']) * 100, 1)
            : null;

        return [
            'summary' => $summary,
            'suppliers' => $supplierRows,
            'unknown_supplier' => $unknownSupplierRow,
            'estimated_basis_label' => $estimatedBasisLabel,
            'estimated_offers' => $estimatedOffers,
            'filter_options' => [
                'suppliers' => $filterSuppliers,
                'editions' => $filterEditions,
            ],
        ];
    }

    /**
     * Phân bổ một khoản tiền nguyên VNĐ theo tỷ trọng xác định (Largest Remainder / Hamilton method).
     *
     * Đảm bảo: tổng các phần phân bổ luôn bằng chính xác `$totalAmount` (sai số làm tròn = 0đ),
     * hoàn toàn xác định khi hòa số dư (sắp xếp theo khóa tăng dần).
     *
     * @param  array<int|string, int>  $weights
     * @return array<int|string, int>
     */
    private function allocateProportionalIntegerVnd(int $totalAmount, array $weights): array
    {
        $allocated = [];
        foreach ($weights as $key => $_) {
            $allocated[$key] = 0;
        }

        if ($totalAmount <= 0 || $weights === []) {
            return $allocated;
        }

        $sumWeights = 0;
        foreach ($weights as $w) {
            if ($w > 0) {
                $sumWeights += $w;
            }
        }

        if ($sumWeights <= 0) {
            return $allocated;
        }

        $remainders = [];
        $positiveKeys = [];
        $distributed = 0;

        foreach ($weights as $key => $weight) {
            if ($weight <= 0) {
                continue;
            }

            $numerator = $totalAmount * $weight;
            $share = intdiv($numerator, $sumWeights);
            $allocated[$key] = $share;
            $remainders[$key] = $numerator % $sumWeights;
            $positiveKeys[] = $key;
            $distributed += $share;
        }

        $leftover = $totalAmount - $distributed;
        if ($leftover > 0 && $positiveKeys !== []) {
            usort($positiveKeys, static function (int|string $a, int|string $b) use ($remainders): int {
                $remDiff = ($remainders[$b] ?? 0) <=> ($remainders[$a] ?? 0);
                if ($remDiff !== 0) {
                    return $remDiff;
                }

                return strcmp((string) $a, (string) $b);
            });

            for ($i = 0; $i < $leftover; $i++) {
                $targetKey = $positiveKeys[$i % count($positiveKeys)];
                $allocated[$targetKey]++;
            }
        }

        return $allocated;
    }

    /**
     * Phân tích Giao nhận vận đơn & Hàng hoàn trong kỳ báo cáo.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, mixed>
     */
    public function getFulfillmentAndReturnAnalytics(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
    ): array {
        $statusBreakdown = [];
        $totalShipments = 0;
        $deliveredCount = 0;
        $failedOutcomeCount = 0;

        if (Schema::hasTable('shipments')) {
            $shipQuery = Shipment::query()
                ->whereRaw(
                    'COALESCE(shipments.dispatched_at, shipments.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );

            if ($branchIds !== null) {
                $shipQuery->whereIn('shipments.branch_id', $branchIds);
            }

            $shipRows = $shipQuery
                ->groupBy('shipments.status')
                ->selectRaw('shipments.status, COUNT(*) as cnt, COALESCE(SUM(shipments.cod_amount_vnd), 0) as cod_vnd')
                ->get()
                ->keyBy(static fn ($row): string => $row->status instanceof ShipmentStatus ? $row->status->value : (string) $row->status);

            foreach (ShipmentStatus::cases() as $statusCase) {
                $row = $shipRows->get($statusCase->value);
                $cnt = (int) ($row->cnt ?? 0);
                $totalShipments += $cnt;
                if ($statusCase === ShipmentStatus::Delivered) {
                    $deliveredCount += $cnt;
                }
                if (in_array($statusCase, [ShipmentStatus::DeliveryFailed, ShipmentStatus::ReturnInTransit, ShipmentStatus::Returned], true)) {
                    $failedOutcomeCount += $cnt;
                }
                $statusBreakdown[] = [
                    'status' => $statusCase->value,
                    'label' => $statusCase->label(),
                    'variant' => $statusCase->badgeVariant(),
                    'count' => $cnt,
                    'cod_vnd' => (int) ($row->cod_vnd ?? 0),
                ];
            }
        }

        $outcomeDenominator = $deliveredCount + $failedOutcomeCount;
        $deliverySuccessRate = $outcomeDenominator > 0 ? round(($deliveredCount / $outcomeDenominator) * 100, 1) : null;
        $deliveryFailureRate = $outcomeDenominator > 0 ? round(($failedOutcomeCount / $outcomeDenominator) * 100, 1) : null;

        $returnsCount = 0;
        $sellableUnits = 0;
        $damagedUnits = 0;
        $recentReturns = [];

        if (Schema::hasTable('order_returns')) {
            $retQuery = OrderReturn::query()
                ->whereRaw(
                    'COALESCE(order_returns.received_at, order_returns.created_at) BETWEEN ? AND ?',
                    [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
                );

            if ($branchIds !== null) {
                $retQuery->where(static function ($query) use ($branchIds): void {
                    $query->whereIn('receiving_branch_id', $branchIds)
                        ->orWhereHas('order', static function ($orderSubQuery) use ($branchIds): void {
                            $orderSubQuery->whereIn('fulfillment_branch_id', $branchIds)
                                ->orWhereIn('pickup_branch_id', $branchIds);
                        });
                });
            }

            $retAgg = (clone $retQuery)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(sellable_quantity), 0) as sellable_qty, COALESCE(SUM(damaged_quantity), 0) as damaged_qty')
                ->first();

            $returnsCount = (int) ($retAgg->cnt ?? 0);
            $sellableUnits = (int) ($retAgg->sellable_qty ?? 0);
            $damagedUnits = (int) ($retAgg->damaged_qty ?? 0);

            $recentReturns = (clone $retQuery)
                ->with(['order:id,order_code', 'receivingBranch:id,code,name'])
                ->orderByRaw('COALESCE(order_returns.received_at, order_returns.created_at) DESC')
                ->limit(10)
                ->get()
                ->map(static fn (OrderReturn $ret): array => [
                    'id' => $ret->id,
                    'return_code' => $ret->return_code ?? ('RT-'.$ret->id),
                    'order_code' => $ret->order?->order_code ?? '—',
                    'branch_name' => $ret->receivingBranch?->name ?? '—',
                    'sellable_quantity' => (int) $ret->sellable_quantity,
                    'damaged_quantity' => (int) $ret->damaged_quantity,
                    'received_at' => ($ret->received_at ?? $ret->created_at)?->timezone(config('app.timezone', 'Asia/Ho_Chi_Minh'))->format('d/m/Y H:i') ?? '—',
                ])
                ->all();
        }

        return [
            'total_shipments' => $totalShipments,
            'delivered_count' => $deliveredCount,
            'failed_outcome_count' => $failedOutcomeCount,
            'delivery_success_rate' => $deliverySuccessRate,
            'delivery_failure_rate' => $deliveryFailureRate,
            'status_breakdown' => $statusBreakdown,
            'returns_count' => $returnsCount,
            'sellable_units' => $sellableUnits,
            'damaged_units' => $damagedUnits,
            'recent_returns' => $recentReturns,
        ];
    }

    /**
     * Tính tổng doanh thu thực thu trong kỳ theo thời điểm xác nhận thu tiền thực tế trên bảng `payments`
     * (`COALESCE(payments.confirmed_at, payments.reconciled_at, payments.updated_at, payments.created_at)`),
     * kết hợp dự phòng cho các đơn `payment_status = paid` không có dòng `payments` tương ứng.
     *
     * @param  list<int>|null  $branchIds
     */
    private function calculateCollectedRevenueInPeriod(
        ?array $branchIds,
        ?CarbonImmutable $startUtc,
        ?CarbonImmutable $endUtc,
    ): int {
        $fromPayments = 0;

        if (Schema::hasTable('payments')) {
            $paidPaymentsQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.status', PaymentStatus::Paid->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value);

            $this->applyOrderBranchScope($paidPaymentsQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($paidPaymentsQuery, $startUtc, $endUtc);

            $fromPayments = (int) $paidPaymentsQuery
                ->selectRaw('COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as total_vnd')
                ->value('total_vnd');
        }

        // Dự phòng cho các đơn đã ghi nhận `payment_status = paid` nhưng chưa phát sinh bản ghi `payments`
        $fallbackQuery = Order::query()
            ->where('orders.payment_status', PaymentStatus::Paid->value)
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value]);

        $this->applyOrderBranchScope($fallbackQuery, $branchIds);

        if (Schema::hasTable('payments')) {
            $fallbackQuery->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->selectRaw('1')
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', PaymentStatus::Paid->value);
            });
        }

        if ($startUtc !== null && $endUtc !== null) {
            $fallbackQuery->whereRaw(
                'COALESCE(orders.completed_at, orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );
        }

        $fromFallback = (int) $fallbackQuery
            ->selectRaw('COALESCE(SUM(orders.grand_total_vnd), 0) as total_vnd')
            ->value('total_vnd');

        return $fromPayments + $fromFallback;
    }

    /**
     * Tổng hợp doanh thu thực thu theo ngày địa phương dựa trên mốc xác nhận thu tiền.
     *
     * @param  list<int>|null  $branchIds
     * @return array<string, int>
     */
    private function getDailyCollectedRevenueMap(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
        int $offsetMinutes,
        string $driver,
    ): array {
        $map = [];

        if (Schema::hasTable('payments')) {
            $payDateExpr = $driver === 'sqlite'
                ? sprintf("date(datetime(COALESCE(payments.confirmed_at, payments.reconciled_at, payments.updated_at, payments.created_at), '%+d minutes'))", $offsetMinutes)
                : sprintf("DATE(DATE_ADD(COALESCE(payments.confirmed_at, payments.reconciled_at, payments.updated_at, payments.created_at), INTERVAL %d MINUTE))", $offsetMinutes);

            $payQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.status', PaymentStatus::Paid->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value);

            $this->applyOrderBranchScope($payQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($payQuery, $startUtc, $endUtc);

            $rows = $payQuery
                ->selectRaw("{$payDateExpr} as bucket_date")
                ->selectRaw('COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as amount_vnd')
                ->groupByRaw($payDateExpr)
                ->get();

            foreach ($rows as $row) {
                $day = (string) ($row->bucket_date ?? '');
                if ($day !== '') {
                    $map[$day] = ($map[$day] ?? 0) + (int) ($row->amount_vnd ?? 0);
                }
            }
        }

        $fallbackDateExpr = $driver === 'sqlite'
            ? sprintf("date(datetime(COALESCE(orders.completed_at, orders.placed_at, orders.created_at), '%+d minutes'))", $offsetMinutes)
            : sprintf("DATE(DATE_ADD(COALESCE(orders.completed_at, orders.placed_at, orders.created_at), INTERVAL %d MINUTE))", $offsetMinutes);

        $fallbackQuery = Order::query()
            ->where('orders.payment_status', PaymentStatus::Paid->value)
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->whereRaw(
                'COALESCE(orders.completed_at, orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );

        $this->applyOrderBranchScope($fallbackQuery, $branchIds);

        if (Schema::hasTable('payments')) {
            $fallbackQuery->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->selectRaw('1')
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', PaymentStatus::Paid->value);
            });
        }

        $fallbackRows = $fallbackQuery
            ->selectRaw("{$fallbackDateExpr} as bucket_date")
            ->selectRaw('COALESCE(SUM(orders.grand_total_vnd), 0) as amount_vnd')
            ->groupByRaw($fallbackDateExpr)
            ->get();

        foreach ($fallbackRows as $row) {
            $day = (string) ($row->bucket_date ?? '');
            if ($day !== '') {
                $map[$day] = ($map[$day] ?? 0) + (int) ($row->amount_vnd ?? 0);
            }
        }

        return $map;
    }

    /**
     * Tổng hợp doanh thu thực thu theo chi nhánh dựa trên mốc xác nhận thu tiền.
     *
     * @param  list<int>|null  $branchIds
     * @return array<int|string, int>
     */
    private function getCollectedRevenueByBranch(
        ?array $branchIds,
        CarbonImmutable $startUtc,
        CarbonImmutable $endUtc,
    ): array {
        $hasFulfillmentBranch = Schema::hasColumn('orders', 'fulfillment_branch_id');
        $branchExpr = $hasFulfillmentBranch
            ? 'COALESCE(orders.fulfillment_branch_id, orders.pickup_branch_id)'
            : 'orders.pickup_branch_id';

        $map = [];

        if (Schema::hasTable('payments')) {
            $payQuery = Payment::query()
                ->join('orders', 'orders.id', '=', 'payments.order_id')
                ->where('payments.status', PaymentStatus::Paid->value)
                ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('orders.payment_status', '!=', PaymentStatus::Refunded->value);

            $this->applyOrderBranchScope($payQuery, $branchIds);
            $this->applyPaymentCollectionDateRange($payQuery, $startUtc, $endUtc);

            $rows = $payQuery
                ->selectRaw("{$branchExpr} as resolved_branch_id")
                ->selectRaw('COALESCE(SUM(COALESCE(payments.paid_amount_vnd, payments.expected_amount_vnd)), 0) as amount_vnd')
                ->groupByRaw($branchExpr)
                ->get();

            foreach ($rows as $row) {
                $key = $row->resolved_branch_id === null ? 'unassigned' : (int) $row->resolved_branch_id;
                $map[$key] = ($map[$key] ?? 0) + (int) ($row->amount_vnd ?? 0);
            }
        }

        $fallbackQuery = Order::query()
            ->where('orders.payment_status', PaymentStatus::Paid->value)
            ->whereNotIn('orders.status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->whereRaw(
                'COALESCE(orders.completed_at, orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
            );

        $this->applyOrderBranchScope($fallbackQuery, $branchIds);

        if (Schema::hasTable('payments')) {
            $fallbackQuery->whereNotExists(static function (QueryBuilder $sub): void {
                $sub->selectRaw('1')
                    ->from('payments')
                    ->whereColumn('payments.order_id', 'orders.id')
                    ->where('payments.status', PaymentStatus::Paid->value);
            });
        }

        $fallbackRows = $fallbackQuery
            ->selectRaw("{$branchExpr} as resolved_branch_id")
            ->selectRaw('COALESCE(SUM(orders.grand_total_vnd), 0) as amount_vnd')
            ->groupByRaw($branchExpr)
            ->get();

        foreach ($fallbackRows as $row) {
            $key = $row->resolved_branch_id === null ? 'unassigned' : (int) $row->resolved_branch_id;
            $map[$key] = ($map[$key] ?? 0) + (int) ($row->amount_vnd ?? 0);
        }

        return $map;
    }

    /**
     * Áp dụng khoảng ngày theo mốc xác nhận thu tiền thực tế trên bảng `payments`.
     */
    private function applyPaymentCollectionDateRange(Builder $query, ?CarbonImmutable $startUtc, ?CarbonImmutable $endUtc): void
    {
        if ($startUtc === null || $endUtc === null) {
            return;
        }

        $query->whereRaw(
            'COALESCE(payments.confirmed_at, payments.reconciled_at, payments.updated_at, payments.created_at) BETWEEN ? AND ?',
            [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
        );
    }

    /**
     * Áp dụng phạm vi chi nhánh lên truy vấn bảng `orders`.
     *
     * @param  list<int>|null  $branchIds
     */
    private function applyOrderBranchScope(Builder $query, ?array $branchIds): void
    {
        if ($branchIds === null) {
            return;
        }

        $hasFulfillmentBranch = Schema::hasColumn('orders', 'fulfillment_branch_id');

        $query->where(static function (Builder $branchQuery) use ($branchIds, $hasFulfillmentBranch): void {
            if ($hasFulfillmentBranch) {
                $branchQuery->whereIn('orders.fulfillment_branch_id', $branchIds)
                    ->orWhereIn('orders.pickup_branch_id', $branchIds);
            } else {
                $branchQuery->whereIn('orders.pickup_branch_id', $branchIds);
            }
        });
    }

    /**
     * Áp dụng khoảng ngày báo cáo theo `COALESCE(orders.placed_at, orders.created_at)`.
     */
    private function applyOrderDateRange(Builder $query, ?CarbonImmutable $startUtc, ?CarbonImmutable $endUtc): void
    {
        if ($startUtc === null || $endUtc === null) {
            return;
        }

        $query->whereRaw(
            'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
            [$startUtc->format('Y-m-d H:i:s'), $endUtc->format('Y-m-d H:i:s')]
        );
    }

    /**
     * Khởi tạo các mốc thời gian liên tục cho biểu đồ xu hướng.
     *
     * @return array<string, array<string, mixed>>
     */
    private function initializeTrendBuckets(
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
        string $granularity,
    ): array {
        $buckets = [];
        $cursor = $startLocal->startOfDay();
        $endDay = $endLocal->startOfDay();

        while ($cursor->lessThanOrEqualTo($endDay)) {
            $key = $this->trendBucketKey($cursor, $granularity);

            if (! isset($buckets[$key])) {
                [$label, $fullLabel] = $this->formatTrendBucketLabels($cursor, $startLocal->startOfDay(), $endDay, $granularity);

                $buckets[$key] = [
                    'key' => $key,
                    'label' => $label,
                    'full_label' => $fullLabel,
                    'orders_count' => 0,
                    'collected_revenue_vnd' => 0,
                    'completed_sales_vnd' => 0,
                    'known_cogs_vnd' => 0,
                    'known_gross_profit_vnd' => 0,
                ];
            }

            $cursor = match ($granularity) {
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonthNoOverflow()->startOfMonth(),
                default => $cursor->addDay(),
            };
        }

        // Đảm bảo mốc cuối cùng luôn xuất hiện nếu nhảy bước tuần/tháng vượt qua ngày kết thúc
        $endKey = $this->trendBucketKey($endDay, $granularity);
        if (! isset($buckets[$endKey])) {
            [$label, $fullLabel] = $this->formatTrendBucketLabels($endDay, $startLocal->startOfDay(), $endDay, $granularity);

            $buckets[$endKey] = [
                'key' => $endKey,
                'label' => $label,
                'full_label' => $fullLabel,
                'orders_count' => 0,
                'collected_revenue_vnd' => 0,
                'completed_sales_vnd' => 0,
                'known_cogs_vnd' => 0,
                'known_gross_profit_vnd' => 0,
            ];
        }

        return $buckets;
    }

    /**
     * Tạo nhãn trục X và nhãn khoảng ngày thực tế cho từng nhóm (kẹp chặt trong biên kỳ báo cáo đối với tuần/tháng không trọn vẹn).
     *
     * @return array{0: string, 1: string}
     */
    private function formatTrendBucketLabels(
        CarbonImmutable $anchor,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        string $granularity,
    ): array {
        if ($granularity === 'week') {
            $weekStart = $anchor->startOfWeek();
            $weekEnd = $anchor->endOfWeek()->startOfDay();
            $clampedStart = $weekStart->lessThan($periodStart) ? $periodStart : $weekStart;
            $clampedEnd = $weekEnd->greaterThan($periodEnd) ? $periodEnd : $weekEnd;

            return [
                $clampedStart->format('d/m'),
                'Tuần '.$clampedStart->format('d/m/Y').' – '.$clampedEnd->format('d/m/Y'),
            ];
        }

        if ($granularity === 'month') {
            $monthStart = $anchor->startOfMonth();
            $monthEnd = $anchor->endOfMonth()->startOfDay();
            $clampedStart = $monthStart->lessThan($periodStart) ? $periodStart : $monthStart;
            $clampedEnd = $monthEnd->greaterThan($periodEnd) ? $periodEnd : $monthEnd;
            $isPartial = ! $clampedStart->isSameDay($monthStart) || ! $clampedEnd->isSameDay($monthEnd);

            return [
                'Thg '.$anchor->format('m/y'),
                $isPartial
                    ? 'Tháng '.$anchor->format('m/Y').' ('.$clampedStart->format('d/m').' – '.$clampedEnd->format('d/m').')'
                    : 'Tháng '.$anchor->format('m/Y'),
            ];
        }

        return [
            $anchor->format('d/m'),
            $anchor->format('d/m/Y'),
        ];
    }

    /**
     * Tính toán thang trục Y với các mốc tròn, phân biệt rõ ràng (hỗ trợ cả giá trị âm và số tiền lớn/nhỏ).
     *
     * @return array{
     *     min: int,
     *     max: int,
     *     span: int,
     *     ticks: list<array{value: int, label: string}>
     * }
     */
    private function buildTrendYAxis(int $minVal, int $maxVal): array
    {
        if ($minVal === 0 && $maxVal === 0) {
            return [
                'min' => 0,
                'max' => 0,
                'span' => 0,
                'ticks' => [],
            ];
        }

        $low = min(0, $minVal);
        $high = max(0, $maxVal);
        $rawRange = max(1, $high - $low);
        $roughStep = $rawRange / 4;
        $magnitude = (float) pow(10, floor(log10($roughStep)));
        $residual = $roughStep / $magnitude;

        $niceFactor = match (true) {
            $residual <= 1.0 => 1.0,
            $residual <= 2.0 => 2.0,
            $residual <= 2.5 => 2.5,
            $residual <= 5.0 => 5.0,
            default => 10.0,
        };

        $step = max(1, (int) round($niceFactor * $magnitude));
        $axisMin = $low < 0 ? (int) (floor($low / $step) * $step) : 0;
        $axisMax = $high > 0 ? (int) (ceil($high / $step) * $step) : 0;

        if ($axisMax === $axisMin) {
            $axisMax = $axisMin + $step;
        }

        $ticks = [];
        for ($v = $axisMax; $v >= $axisMin; $v -= $step) {
            $ticks[] = [
                'value' => $v,
                'label' => $this->formatCompactVndTick($v),
            ];
            if (count($ticks) >= 8) {
                break;
            }
        }

        return [
            'min' => $axisMin,
            'max' => $axisMax,
            'span' => max(1, $axisMax - $axisMin),
            'ticks' => $ticks,
        ];
    }

    /**
     * Định dạng nhãn trục Y gọn theo đơn vị tiền tệ Việt Nam.
     */
    private function formatCompactVndTick(int $value): string
    {
        if ($value === 0) {
            return '0đ';
        }

        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);

        if ($abs >= 1_000_000_000) {
            $num = round($abs / 1_000_000_000, 1);

            return $sign.rtrim(rtrim(number_format($num, 1, ',', ''), '0'), ',').' tỷ';
        }

        if ($abs >= 1_000_000) {
            $num = round($abs / 1_000_000, 1);

            return $sign.rtrim(rtrim(number_format($num, 1, ',', ''), '0'), ',').' tr';
        }

        if ($abs >= 1_000) {
            $num = round($abs / 1_000, 1);

            return $sign.rtrim(rtrim(number_format($num, 1, ',', ''), '0'), ',').'k';
        }

        return $sign.number_format($abs, 0, ',', '.').'đ';
    }

    private function trendBucketKey(CarbonImmutable $date, string $granularity): string
    {
        return match ($granularity) {
            'week' => $date->startOfWeek()->format('Y-m-d'),
            'month' => $date->format('Y-m'),
            default => $date->format('Y-m-d'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCommerceSummary(): array
    {
        $distribution = [];
        foreach (OrderStatus::cases() as $statusCase) {
            $distribution[] = [
                'status' => $statusCase->value,
                'label' => $statusCase->label(),
                'variant' => $statusCase->badgeVariant(),
                'count' => 0,
                'share_percent' => 0.0,
            ];
        }

        return [
            'total_orders' => 0,
            'pending_orders' => 0,
            'confirmed_orders' => 0,
            'processing_orders' => 0,
            'shipping_orders' => 0,
            'delivered_orders' => 0,
            'completed_orders' => 0,
            'cancelled_orders' => 0,
            'cancelled_orders_count' => 0,
            'delivery_failed_orders' => 0,
            'status_distribution' => $distribution,
            'issued_invoices_count' => 0,
            'gross_order_value_vnd' => 0,
            'net_completed_sales_vnd' => 0,
            'collected_revenue_vnd' => 0,
            'unpaid_cod_value_vnd' => 0,
            'refunded_amount_vnd' => 0,
            'cancelled_value_vnd' => 0,
            'average_completed_order_value_vnd' => 0,
            'reconciled_cod_count' => 0,
            'reconciled_cod_vnd' => 0,
            'unreconciled_cod_count' => 0,
            'unreconciled_cod_vnd' => 0,
            'returns_count' => 0,
            'return_sellable_units' => 0,
            'return_damaged_units' => 0,
            'known_cost_orders_count' => 0,
            'known_cost_revenue_vnd' => 0,
            'known_cost_subtotal_vnd' => 0,
            'known_cost_cogs_vnd' => 0,
            'gross_profit_vnd' => 0,
            'gross_margin_percent' => null,
            'unknown_cost_orders_count' => 0,
            'unknown_cost_revenue_vnd' => 0,
        ];
    }
}
