<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\InventoryLotOrigin;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockTransferStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\StockTransfer;
use App\Models\StockTransferLotAllocation;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Báo cáo kinh doanh, tồn kho theo kho/chi nhánh, nhập hàng và giá vốn FIFO thực tế.
 *
 * Luồng xử lý:
 * GET /quan-tri/bao-cao-kinh-doanh (`admin.reports.commerce`)
 * -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> CommercialReportController::index -> Truy vấn tổng hợp chỉ từ dữ liệu thực đã lưu trong CSDL
 * -> View `admin.reports.commerce`.
 *
 * Quy tắc trung thực số liệu:
 * - Tuyệt đối không tạo dữ liệu giả lập; điều chuyển nội bộ không bao giờ tính là doanh thu.
 * - Giá vốn FIFO & Lợi nhuận gộp chỉ tính trên các đơn hàng đã thanh toán/hoàn tất có `has_unknown_cost = false`.
 * - Các đơn hàng có `has_unknown_cost = true` (ví dụ từ tồn đầu kỳ chưa xác định giá vốn) được tách riêng
 *   rõ ràng để không bao giờ biến giá vốn không xác định thành lợi nhuận 0 đồng vốn.
 */
class CommercialReportController extends Controller
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Hiển thị báo cáo kinh doanh tổng hợp toàn hệ thống Book_Store.
     */
    public function index(Request $request): View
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

        $stockReport = $this->buildStockReport($accessibleBranchIds, $canViewProcurement);
        $procurementReport = $canViewProcurement
            ? $this->buildProcurementReport()
            : [
                'total_po_count' => 0,
                'received_po_count' => 0,
                'received_po_value_vnd' => 0,
                'supplier_rows' => collect(),
            ];
        $commerceSummary = $this->buildCommerceAndCogsSummary($accessibleBranchIds);

        return view('admin.reports.commerce', [
            'stockReport' => $stockReport,
            'procurementReport' => $procurementReport,
            'commerceSummary' => $commerceSummary,
            'canViewProcurement' => $canViewProcurement,
        ]);
    }

    /**
     * Tổng hợp tồn kho thực tế theo Kho trung tâm, từng Chi nhánh bán lẻ, Tồn đầu kỳ chưa phân bổ và Hàng đang điều chuyển.
     *
     * @param  list<int>|null  $accessibleBranchIds
     * @return array<string, mixed>
     */
    private function buildStockReport(?array $accessibleBranchIds = null, bool $includeUnallocated = true): array
    {
        $branchesQuery = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name');

        if ($accessibleBranchIds !== null) {
            $branchesQuery->whereIn('id', $accessibleBranchIds);
        }

        $branches = $branchesQuery->get(['id', 'code', 'name', 'type']);

        $centralUnits = 0;
        $retailUnitsTotal = 0;
        $unallocatedOpeningUnits = 0;
        $inTransitUnits = 0;
        $knownInventoryValueVnd = 0;
        $unknownCostUnits = 0;
        $branchRows = [];

        if (Schema::hasTable('inventory_lots')) {
            $branchAggregatesQuery = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->where('remaining_quantity', '>', 0);

            if ($accessibleBranchIds !== null) {
                $branchAggregatesQuery->whereIn('branch_id', $accessibleBranchIds);
            }

            $branchAggregates = $branchAggregatesQuery
                ->selectRaw('branch_id')
                ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_units')
                ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as on_hand_units')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN remaining_quantity * unit_cost_vnd ELSE 0 END), 0) as known_value_vnd')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NULL THEN remaining_quantity ELSE 0 END), 0) as unknown_cost_units')
                ->groupBy('branch_id')
                ->get()
                ->keyBy('branch_id');

            foreach ($branches as $branch) {
                $agg = $branchAggregates->get($branch->id);
                $available = (int) ($agg->available_units ?? 0);
                $onHand = (int) ($agg->on_hand_units ?? 0);
                $knownVal = (int) ($agg->known_value_vnd ?? 0);
                $unknownQty = (int) ($agg->unknown_cost_units ?? 0);

                if ($branch->type === BranchType::CentralWarehouse) {
                    $centralUnits += $available;
                } else {
                    $retailUnitsTotal += $available;
                }

                $knownInventoryValueVnd += $knownVal;
                $unknownCostUnits += $unknownQty;

                $branchRows[] = [
                    'branch' => $branch,
                    'available_units' => $available,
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
                    ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NULL THEN remaining_quantity ELSE 0 END), 0) as unknown_cost_units')
                    ->first();

                $unallocatedOpeningUnits = (int) ($unallocatedAgg->available_units ?? 0);
                $unknownCostUnits += (int) ($unallocatedAgg->unknown_cost_units ?? 0);
            }
        }

        if (Schema::hasTable('stock_transfers') && Schema::hasTable('stock_transfer_lot_allocations')) {
            $inTransitUnits = (int) StockTransferLotAllocation::query()
                ->whereHas('stockTransfer', static function ($query) use ($accessibleBranchIds): void {
                    $query->where('status', StockTransferStatus::InTransit->value);
                    if ($accessibleBranchIds !== null) {
                        $query->where(static function ($branchQuery) use ($accessibleBranchIds): void {
                            $branchQuery->whereIn('source_branch_id', $accessibleBranchIds)
                                ->orWhereIn('destination_branch_id', $accessibleBranchIds);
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
            if ($accessibleBranchIds !== null) {
                $completedTransfersQuery->where(static function ($branchQuery) use ($accessibleBranchIds): void {
                    $branchQuery->whereIn('source_branch_id', $accessibleBranchIds)
                        ->orWhereIn('destination_branch_id', $accessibleBranchIds);
                });
            }
            $completedTransferCount = $completedTransfersQuery->count();
        }

        return [
            'central_units' => $centralUnits,
            'retail_units_total' => $retailUnitsTotal,
            'unallocated_opening_units' => $unallocatedOpeningUnits,
            'in_transit_units' => $inTransitUnits,
            'total_owned_units' => $centralUnits + $retailUnitsTotal + $unallocatedOpeningUnits + $inTransitUnits,
            'known_inventory_value_vnd' => $knownInventoryValueVnd,
            'unknown_cost_units' => $unknownCostUnits,
            'completed_transfer_count' => $completedTransferCount,
            'branch_rows' => $branchRows,
        ];
    }

    /**
     * Tổng hợp hoạt động mua hàng & giá trị nhập kho theo từng nhà cung cấp.
     *
     * @return array<string, mixed>
     */
    private function buildProcurementReport(): array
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

        // Giá trị hàng thực nhận tính từ tổng (received_quantity * unit_cost_vnd) trên purchase_order_items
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
                DB::raw('COALESCE(SUM(CASE WHEN purchase_orders.status != \'cancelled\' THEN purchase_order_items.received_quantity ELSE 0 END), 0) as received_units'),
                DB::raw('COALESCE(SUM(CASE WHEN purchase_orders.status != \'cancelled\' THEN purchase_order_items.received_quantity * purchase_order_items.unit_cost_vnd ELSE 0 END), 0) as received_value_vnd'),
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
     * Tổng hợp đơn hàng, hóa đơn, COD đã thu/đối soát, hàng hoàn, giá vốn FIFO và lợi nhuận gộp trung thực.
     *
     * @param  list<int>|null  $accessibleBranchIds
     * @return array<string, mixed>
     */
    private function buildCommerceAndCogsSummary(?array $accessibleBranchIds = null): array
    {
        $orderQuery = static function () use ($accessibleBranchIds) {
            $query = Order::query();

            if ($accessibleBranchIds !== null) {
                $query->where(static function ($branchQuery) use ($accessibleBranchIds): void {
                    $branchQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                });
            }

            return $query;
        };

        $totalOrders = $orderQuery()->count();
        $cancelledOrdersCount = $orderQuery()
            ->where('status', OrderStatus::Cancelled->value)
            ->count();

        $grossOrderValueVnd = (int) $orderQuery()
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->where('payment_status', '!=', PaymentStatus::Refunded->value)
            ->sum('grand_total_vnd');

        $unpaidCodValueVnd = (int) $orderQuery()
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->where('payment_status', PaymentStatus::Unpaid->value)
            ->sum('grand_total_vnd');

        $collectedRevenueVnd = (int) $orderQuery()
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->sum('grand_total_vnd');

        $reconciledCodVnd = 0;
        $reconciledCodCount = 0;
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'reconciliation_status')) {
            $reconciledQuery = Payment::query()
                ->where('status', PaymentStatus::Paid->value)
                ->where('reconciliation_status', 'reconciled');

            if ($accessibleBranchIds !== null) {
                $reconciledQuery->whereHas('order', static function ($query) use ($accessibleBranchIds): void {
                    $query->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                });
            }

            $reconciledAgg = $reconciledQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(COALESCE(paid_amount_vnd, expected_amount_vnd)), 0) as total_vnd')
                ->first();
            $reconciledCodCount = (int) ($reconciledAgg->cnt ?? 0);
            $reconciledCodVnd = (int) ($reconciledAgg->total_vnd ?? 0);
        }

        $issuedInvoicesCount = 0;
        if (Schema::hasTable('invoices')) {
            $invoicesQuery = Invoice::query()->where('status', InvoiceStatus::Issued->value);
            if ($accessibleBranchIds !== null) {
                $invoicesQuery->whereHas('order', static function ($query) use ($accessibleBranchIds): void {
                    $query->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                });
            }
            $issuedInvoicesCount = $invoicesQuery->count();
        }

        $returnsCount = 0;
        $returnSellableUnits = 0;
        $returnDamagedUnits = 0;
        if (Schema::hasTable('order_returns')) {
            $returnsQuery = OrderReturn::query();
            if ($accessibleBranchIds !== null) {
                $returnsQuery->where(static function ($query) use ($accessibleBranchIds): void {
                    $query->whereIn('receiving_branch_id', $accessibleBranchIds)
                        ->orWhereHas('order', static function ($orderSubQuery) use ($accessibleBranchIds): void {
                            $orderSubQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                                ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                        });
                });
            }
            $retAgg = $returnsQuery
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(sellable_quantity), 0) as sellable_qty, COALESCE(SUM(damaged_quantity), 0) as damaged_qty')
                ->first();
            $returnsCount = (int) ($retAgg->cnt ?? 0);
            $returnSellableUnits = (int) ($retAgg->sellable_qty ?? 0);
            $returnDamagedUnits = (int) ($retAgg->damaged_qty ?? 0);
        }

        // Giá vốn FIFO & Lợi nhuận gộp: CHỈ tính trên đơn đã thanh toán hoặc hoàn tất có giá vốn xác định (`has_unknown_cost = false` VÀ `cogs_vnd IS NOT NULL`), loại trừ đơn hủy/thất bại/đã hoàn tiền
        $knownCostOrdersCount = 0;
        $knownCostRevenueVnd = 0;
        $knownCostSubtotalVnd = 0;
        $knownCostCogsVnd = 0;
        $unknownCostOrdersCount = 0;
        $unknownCostRevenueVnd = 0;

        if (Schema::hasColumn('orders', 'cogs_vnd') && Schema::hasColumn('orders', 'has_unknown_cost')) {
            $paidCompletedQuery = $orderQuery()
                ->where(static function ($query): void {
                    $query->where('payment_status', PaymentStatus::Paid->value)
                        ->orWhere('status', OrderStatus::Completed->value);
                })
                ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
                ->where('payment_status', '!=', PaymentStatus::Refunded->value);

            $knownAgg = (clone $paidCompletedQuery)
                ->where('has_unknown_cost', false)
                ->whereNotNull('cogs_vnd')
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total_vnd), 0) as revenue_vnd, COALESCE(SUM(subtotal_vnd - discount_vnd), 0) as net_product_revenue_vnd, COALESCE(SUM(cogs_vnd), 0) as cogs_vnd')
                ->first();

            $knownCostOrdersCount = (int) ($knownAgg->cnt ?? 0);
            $knownCostRevenueVnd = (int) ($knownAgg->revenue_vnd ?? 0);
            $knownCostSubtotalVnd = (int) ($knownAgg->net_product_revenue_vnd ?? 0);
            $knownCostCogsVnd = (int) ($knownAgg->cogs_vnd ?? 0);

            $unknownAgg = (clone $paidCompletedQuery)
                ->where(static function ($query): void {
                    $query->where('has_unknown_cost', true)
                        ->orWhereNull('cogs_vnd');
                })
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total_vnd), 0) as revenue_vnd')
                ->first();

            $unknownCostOrdersCount = (int) ($unknownAgg->cnt ?? 0);
            $unknownCostRevenueVnd = (int) ($unknownAgg->revenue_vnd ?? 0);
        }

        return [
            'total_orders' => $totalOrders,
            'issued_invoices_count' => $issuedInvoicesCount,
            'gross_order_value_vnd' => $grossOrderValueVnd,
            'unpaid_cod_value_vnd' => $unpaidCodValueVnd,
            'collected_revenue_vnd' => $collectedRevenueVnd,
            'reconciled_cod_count' => $reconciledCodCount,
            'reconciled_cod_vnd' => $reconciledCodVnd,
            'cancelled_orders_count' => $cancelledOrdersCount,
            'returns_count' => $returnsCount,
            'return_sellable_units' => $returnSellableUnits,
            'return_damaged_units' => $returnDamagedUnits,
            'known_cost_orders_count' => $knownCostOrdersCount,
            'known_cost_revenue_vnd' => $knownCostRevenueVnd,
            'known_cost_subtotal_vnd' => $knownCostSubtotalVnd,
            'known_cost_cogs_vnd' => $knownCostCogsVnd,
            'gross_profit_vnd' => $knownCostSubtotalVnd - $knownCostCogsVnd,
            'unknown_cost_orders_count' => $unknownCostOrdersCount,
            'unknown_cost_revenue_vnd' => $unknownCostRevenueVnd,
        ];
    }
}
