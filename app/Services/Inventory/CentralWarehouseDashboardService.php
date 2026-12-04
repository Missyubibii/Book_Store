<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\EditionStatus;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockTransferStatus;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferLotAllocation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ tổng hợp dữ liệu vận hành cho Bảng điều khiển Kho trung tâm Book_Store (`CENTRAL_WH`).
 *
 * Quy tắc toàn vẹn dữ liệu:
 * - Mọi chỉ số tồn kho vật lý tại Kho trung tâm được tính trực tiếp từ `inventory_lots`
 *   với `branch_id = $centralWarehouse->id` (tuyệt đối KHÔNG dùng `book_editions.stock_quantity`).
 * - Đơn mua hàng đang mở (`submitted`, `supplier_confirmed`, `partially_received`) và hàng đang vận chuyển
 *   (`in_transit`) được tách bạch hoàn toàn khỏi tồn kho vật lý hiện có.
 * - Các lô chưa xác định giá vốn (`unit_cost_vnd IS NULL`) được thống kê riêng thành `unknown_cost_units`,
 *   tuyệt đối không gán bằng 0 VNĐ.
 */
class CentralWarehouseDashboardService
{
    public const LOW_STOCK_THRESHOLD = 5;

    public const PER_PAGE = 7;

    /**
     * Tính bộ chỉ số KPI tồn kho và luồng hàng chuẩn xác cho riêng Kho trung tâm (`CENTRAL_WH`).
     *
     * @return array<string, int>
     */
    public function getInventoryKpis(Branch $centralWarehouse): array
    {
        $warehouseId = (int) $centralWarehouse->id;

        $onHandUnits = 0;
        $reservedUnits = 0;
        $availableUnits = 0;
        $distinctEditionsInStock = 0;
        $knownInventoryValueVnd = 0;
        $unknownCostUnits = 0;
        $activePhysicalEditionsCount = 0;
        $lowStockEditionsCount = 0;
        $outOfStockEditionsCount = 0;
        $expectedInboundProcurementUnits = 0;
        $pendingOutboundTransferUnits = 0;
        $inTransitOutboundUnits = 0;
        $inTransitInboundUnits = 0;

        if (Schema::hasTable('inventory_lots')) {
            $lotAggregate = InventoryLot::query()
                ->where('branch_id', $warehouseId)
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as on_hand_units')
                ->selectRaw('COALESCE(SUM(reserved_quantity), 0) as reserved_units')
                ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_units')
                ->selectRaw('COUNT(DISTINCT book_edition_id) as distinct_editions_in_stock')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NOT NULL THEN remaining_quantity * unit_cost_vnd ELSE 0 END), 0) as known_value_vnd')
                ->selectRaw('COALESCE(SUM(CASE WHEN unit_cost_vnd IS NULL THEN remaining_quantity ELSE 0 END), 0) as unknown_cost_units')
                ->first();

            $onHandUnits = (int) ($lotAggregate?->on_hand_units ?? 0);
            $reservedUnits = (int) ($lotAggregate?->reserved_units ?? 0);
            $availableUnits = (int) ($lotAggregate?->available_units ?? 0);
            $distinctEditionsInStock = (int) ($lotAggregate?->distinct_editions_in_stock ?? 0);
            $knownInventoryValueVnd = (int) ($lotAggregate?->known_value_vnd ?? 0);
            $unknownCostUnits = (int) ($lotAggregate?->unknown_cost_units ?? 0);

            if (Schema::hasTable('book_editions')) {
                $cwAvailabilitySub = DB::table('inventory_lots')
                    ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as cw_available')
                    ->where('branch_id', $warehouseId)
                    ->where('remaining_quantity', '>', 0)
                    ->groupBy('book_edition_id');

                $stockTierRow = DB::table('book_editions')
                    ->leftJoinSub($cwAvailabilitySub, 'cw_lots', static function ($join): void {
                        $join->on('cw_lots.book_edition_id', '=', 'book_editions.id');
                    })
                    ->where('book_editions.format', BookFormat::Printed->value)
                    ->where('book_editions.status', EditionStatus::Active->value)
                    ->selectRaw('COUNT(*) as total_active_physical')
                    ->selectRaw('SUM(CASE WHEN COALESCE(cw_lots.cw_available, 0) = 0 THEN 1 ELSE 0 END) as out_of_stock_count')
                    ->selectRaw('SUM(CASE WHEN COALESCE(cw_lots.cw_available, 0) BETWEEN 1 AND ? THEN 1 ELSE 0 END) as low_stock_count', [
                        self::LOW_STOCK_THRESHOLD,
                    ])
                    ->first();

                $activePhysicalEditionsCount = (int) ($stockTierRow?->total_active_physical ?? 0);
                $outOfStockEditionsCount = (int) ($stockTierRow?->out_of_stock_count ?? 0);
                $lowStockEditionsCount = (int) ($stockTierRow?->low_stock_count ?? 0);
            }
        }

        if (Schema::hasTable('purchase_orders') && Schema::hasTable('purchase_order_items')) {
            $expectedInboundProcurementUnits = (int) (PurchaseOrderItem::query()
                ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
                ->where('purchase_orders.warehouse_branch_id', $warehouseId)
                ->whereIn('purchase_orders.status', [
                    PurchaseOrderStatus::Submitted->value,
                    PurchaseOrderStatus::SupplierConfirmed->value,
                    PurchaseOrderStatus::PartiallyReceived->value,
                ])
                ->selectRaw('COALESCE(SUM(CASE WHEN purchase_order_items.ordered_quantity > purchase_order_items.received_quantity THEN purchase_order_items.ordered_quantity - purchase_order_items.received_quantity ELSE 0 END), 0) as pending_qty')
                ->value('pending_qty') ?? 0);
        }

        if (Schema::hasTable('stock_transfers') && Schema::hasTable('stock_transfer_items')) {
            $pendingOutboundTransferUnits = (int) (StockTransferItem::query()
                ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_items.stock_transfer_id')
                ->where('stock_transfers.source_branch_id', $warehouseId)
                ->whereIn('stock_transfers.status', [
                    StockTransferStatus::Draft->value,
                    StockTransferStatus::Approved->value,
                ])
                ->selectRaw('COALESCE(SUM(stock_transfer_items.requested_quantity), 0) as pending_outbound')
                ->value('pending_outbound') ?? 0);
        }

        if (Schema::hasTable('stock_transfers') && Schema::hasTable('stock_transfer_lot_allocations')) {
            $inTransitOutboundUnits = (int) (StockTransferLotAllocation::query()
                ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lot_allocations.stock_transfer_id')
                ->where('stock_transfers.source_branch_id', $warehouseId)
                ->where('stock_transfers.status', StockTransferStatus::InTransit->value)
                ->selectRaw('COALESCE(SUM(CASE WHEN stock_transfer_lot_allocations.quantity > stock_transfer_lot_allocations.received_quantity THEN stock_transfer_lot_allocations.quantity - stock_transfer_lot_allocations.received_quantity ELSE 0 END), 0) as in_transit_qty')
                ->value('in_transit_qty') ?? 0);

            $inTransitInboundUnits = (int) (StockTransferLotAllocation::query()
                ->join('stock_transfers', 'stock_transfers.id', '=', 'stock_transfer_lot_allocations.stock_transfer_id')
                ->where('stock_transfers.destination_branch_id', $warehouseId)
                ->where('stock_transfers.status', StockTransferStatus::InTransit->value)
                ->selectRaw('COALESCE(SUM(CASE WHEN stock_transfer_lot_allocations.quantity > stock_transfer_lot_allocations.received_quantity THEN stock_transfer_lot_allocations.quantity - stock_transfer_lot_allocations.received_quantity ELSE 0 END), 0) as in_transit_qty')
                ->value('in_transit_qty') ?? 0);
        }

        return [
            'on_hand_units' => $onHandUnits,
            'reserved_units' => $reservedUnits,
            'available_units' => $availableUnits,
            'distinct_editions_in_stock' => $distinctEditionsInStock,
            'active_physical_editions_count' => $activePhysicalEditionsCount,
            'low_stock_editions_count' => $lowStockEditionsCount,
            'out_of_stock_editions_count' => $outOfStockEditionsCount,
            'low_stock_threshold' => self::LOW_STOCK_THRESHOLD,
            'known_inventory_value_vnd' => $knownInventoryValueVnd,
            'unknown_cost_units' => $unknownCostUnits,
            'expected_inbound_procurement_units' => $expectedInboundProcurementUnits,
            'pending_outbound_transfer_units' => $pendingOutboundTransferUnits,
            'in_transit_outbound_units' => $inTransitOutboundUnits,
            'in_transit_inbound_units' => $inTransitInboundUnits,
        ];
    }

    /**
     * Xây dựng hàng đợi "Công việc cần xử lý" theo đúng dữ liệu thật và quyền truy cập của nhân sự.
     *
     * @param  array<string, int>  $kpis
     * @return list<array{
     *     key: string,
     *     title: string,
     *     description: string,
     *     count: int,
     *     unit_label: string,
     *     priority: string,
     *     priority_label: string,
     *     url: string,
     *     action_label: string
     * }>
     */
    public function getOperationalTaskQueue(
        Branch $centralWarehouse,
        bool $canViewProcurement,
        bool $canViewTransfers,
        bool $canViewInventory,
        array $kpis,
    ): array {
        $warehouseId = (int) $centralWarehouse->id;
        $tasks = [];

        if ($canViewProcurement && Schema::hasTable('purchase_orders') && Route::has('admin.procurement.index')) {
            $today = Carbon::today()->toDateString();

            $poCounts = PurchaseOrder::query()
                ->where('warehouse_branch_id', $warehouseId)
                ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count', [
                    PurchaseOrderStatus::SupplierConfirmed->value,
                ])
                ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as partial_count', [
                    PurchaseOrderStatus::PartiallyReceived->value,
                ])
                ->selectRaw('SUM(CASE WHEN expected_delivery_date IS NOT NULL AND expected_delivery_date < ? AND status IN (?, ?, ?) THEN 1 ELSE 0 END) as overdue_count', [
                    $today,
                    PurchaseOrderStatus::Submitted->value,
                    PurchaseOrderStatus::SupplierConfirmed->value,
                    PurchaseOrderStatus::PartiallyReceived->value,
                ])
                ->first();

            $overdueCount = (int) ($poCounts?->overdue_count ?? 0);
            $confirmedCount = (int) ($poCounts?->confirmed_count ?? 0);
            $partialCount = (int) ($poCounts?->partial_count ?? 0);

            $tasks[] = [
                'key' => 'po_overdue',
                'title' => 'Đơn nhập hàng quá hạn giao dự kiến',
                'description' => 'Đơn đặt mua về Kho trung tâm đã quá ngày giao dự kiến nhưng chưa nhận đủ hàng.',
                'count' => $overdueCount,
                'unit_label' => 'đơn',
                'priority' => $overdueCount > 0 ? 'urgent' : 'info',
                'priority_label' => $overdueCount > 0 ? 'Ưu tiên cao' : 'Ổn định',
                'url' => route('admin.procurement.index'),
                'action_label' => 'Kiểm tra đơn nhập',
            ];

            $tasks[] = [
                'key' => 'po_confirmed',
                'title' => 'Đơn nhập hàng NCC đã xác nhận chờ nhập kho',
                'description' => 'Nhà cung cấp đã xác nhận giao hàng, sẵn sàng lập phiếu nhập kho FIFO.',
                'count' => $confirmedCount,
                'unit_label' => 'đơn',
                'priority' => $confirmedCount > 0 ? 'normal' : 'info',
                'priority_label' => $confirmedCount > 0 ? 'Cần xử lý' : 'Ổn định',
                'url' => route('admin.procurement.index', ['status' => PurchaseOrderStatus::SupplierConfirmed->value]),
                'action_label' => 'Tiếp nhận hàng',
            ];

            $tasks[] = [
                'key' => 'po_partial',
                'title' => 'Đơn nhập hàng đang nhận dở',
                'description' => 'Đơn đặt mua mới nhập một phần, vẫn còn số lượng chờ nhận tiếp.',
                'count' => $partialCount,
                'unit_label' => 'đơn',
                'priority' => $partialCount > 0 ? 'normal' : 'info',
                'priority_label' => $partialCount > 0 ? 'Cần xử lý' : 'Ổn định',
                'url' => route('admin.procurement.index', ['status' => PurchaseOrderStatus::PartiallyReceived->value]),
                'action_label' => 'Nhận phần còn lại',
            ];
        }

        if ($canViewTransfers && Schema::hasTable('stock_transfers') && Route::has('admin.transfers.index')) {
            $transferCounts = StockTransfer::query()
                ->where(static function ($q) use ($warehouseId): void {
                    $q->where('source_branch_id', $warehouseId)
                        ->orWhere('destination_branch_id', $warehouseId);
                })
                ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as draft_count', [
                    StockTransferStatus::Draft->value,
                ])
                ->selectRaw('SUM(CASE WHEN status = ? AND source_branch_id = ? THEN 1 ELSE 0 END) as approved_outbound_count', [
                    StockTransferStatus::Approved->value,
                    $warehouseId,
                ])
                ->selectRaw('SUM(CASE WHEN status = ? AND destination_branch_id = ? THEN 1 ELSE 0 END) as in_transit_inbound_count', [
                    StockTransferStatus::InTransit->value,
                    $warehouseId,
                ])
                ->first();

            $inTransitInboundCount = (int) ($transferCounts?->in_transit_inbound_count ?? 0);
            $approvedOutboundCount = (int) ($transferCounts?->approved_outbound_count ?? 0);
            $draftCount = (int) ($transferCounts?->draft_count ?? 0);

            $tasks[] = [
                'key' => 'transfer_inbound',
                'title' => 'Phiếu điều chuyển đang về kho chờ xác nhận nhập',
                'description' => 'Hàng đã xuất từ chi nhánh đang trên đường về Kho trung tâm.',
                'count' => $inTransitInboundCount,
                'unit_label' => 'phiếu',
                'priority' => $inTransitInboundCount > 0 ? 'urgent' : 'info',
                'priority_label' => $inTransitInboundCount > 0 ? 'Ưu tiên cao' : 'Ổn định',
                'url' => route('admin.transfers.index', ['status' => StockTransferStatus::InTransit->value]),
                'action_label' => 'Xác nhận nhập',
            ];

            $tasks[] = [
                'key' => 'transfer_approved_outbound',
                'title' => 'Phiếu điều chuyển đã duyệt chờ xuất kho',
                'description' => 'Phiếu điều chuyển từ Kho trung tâm đã phê duyệt, chờ xuất lô FIFO.',
                'count' => $approvedOutboundCount,
                'unit_label' => 'phiếu',
                'priority' => $approvedOutboundCount > 0 ? 'normal' : 'info',
                'priority_label' => $approvedOutboundCount > 0 ? 'Cần xử lý' : 'Ổn định',
                'url' => route('admin.transfers.index', ['status' => StockTransferStatus::Approved->value]),
                'action_label' => 'Xuất điều chuyển',
            ];

            $tasks[] = [
                'key' => 'transfer_draft',
                'title' => 'Phiếu điều chuyển bản nháp chờ duyệt',
                'description' => 'Phiếu điều chuyển liên quan tới Kho trung tâm đang ở trạng thái nháp cần phê duyệt.',
                'count' => $draftCount,
                'unit_label' => 'phiếu',
                'priority' => $draftCount > 0 ? 'normal' : 'info',
                'priority_label' => $draftCount > 0 ? 'Cần xử lý' : 'Ổn định',
                'url' => route('admin.transfers.index', ['status' => StockTransferStatus::Draft->value]),
                'action_label' => 'Xem phiếu nháp',
            ];
        }

        if ($canViewInventory) {
            $outOfStockCount = (int) ($kpis['out_of_stock_editions_count'] ?? 0);
            $lowStockCount = (int) ($kpis['low_stock_editions_count'] ?? 0);

            $tasks[] = [
                'key' => 'cw_out_of_stock',
                'title' => 'Phiên bản sách in hết hàng tại Kho trung tâm',
                'description' => 'Phiên bản đang kinh doanh có tồn khả dụng bằng 0 tại CENTRAL_WH.',
                'count' => $outOfStockCount,
                'unit_label' => 'phiên bản',
                'priority' => $outOfStockCount > 0 ? 'urgent' : 'info',
                'priority_label' => $outOfStockCount > 0 ? 'Ưu tiên cao' : 'Ổn định',
                'url' => route('admin.central-warehouse.show', ['tab' => 'stock', 'cw_stock_status' => 'out_of_stock']),
                'action_label' => 'Xem danh sách',
            ];

            $tasks[] = [
                'key' => 'cw_low_stock',
                'title' => 'Phiên bản sắp hết hàng tại Kho trung tâm (1–'.self::LOW_STOCK_THRESHOLD.' cuốn)',
                'description' => 'Cần theo dõi đặt nhập bổ sung để tránh gián đoạn cung ứng cho chi nhánh.',
                'count' => $lowStockCount,
                'unit_label' => 'phiên bản',
                'priority' => $lowStockCount > 0 ? 'normal' : 'info',
                'priority_label' => $lowStockCount > 0 ? 'Cần xử lý' : 'Ổn định',
                'url' => route('admin.central-warehouse.show', ['tab' => 'stock', 'cw_stock_status' => 'low_stock']),
                'action_label' => 'Xem danh sách',
            ];
        }

        return $tasks;
    }

    /**
     * Thống kê lưu lượng nhập/xuất thực tế tại Kho trung tâm trong `$days` ngày gần nhất (7 hoặc 30 ngày).
     *
     * Dựa hoàn toàn vào sổ cái `inventory_movements` tại `branch_id = $centralWarehouse->id`,
     * không dựng giả ảnh chụp tồn kho lịch sử.
     *
     * @return array{
     *     days: int,
     *     series: list<array{
     *         date: string,
     *         label: string,
     *         inbound: int,
     *         outbound: int,
     *         procurement_receipt: int,
     *         transfer_receipt: int,
     *         order_return: int,
     *         transfer_dispatch: int,
     *         order_deduction: int,
     *         manual_in: int,
     *         manual_out: int
     *     }>,
     *     totals: array{
     *         inbound: int,
     *         outbound: int,
     *         procurement_receipt: int,
     *         transfer_receipt: int,
     *         order_return: int,
     *         transfer_dispatch: int,
     *         order_deduction: int,
     *         manual_in: int,
     *         manual_out: int
     *     },
     *     max_daily_value: int
     * }
     */
    public function getMovementAnalytics(Branch $centralWarehouse, int $days = 7): array
    {
        $days = $days === 30 ? 30 : 7;
        $endDate = Carbon::today();
        $startDate = $endDate->copy()->subDays($days - 1);

        $buckets = [];
        for ($i = 0; $i < $days; $i++) {
            $cursor = $startDate->copy()->addDays($i);
            $key = $cursor->toDateString();
            $buckets[$key] = [
                'date' => $key,
                'label' => $cursor->format('d/m'),
                'inbound' => 0,
                'outbound' => 0,
                'procurement_receipt' => 0,
                'transfer_receipt' => 0,
                'order_return' => 0,
                'transfer_dispatch' => 0,
                'order_deduction' => 0,
                'manual_in' => 0,
                'manual_out' => 0,
            ];
        }

        $totals = [
            'inbound' => 0,
            'outbound' => 0,
            'procurement_receipt' => 0,
            'transfer_receipt' => 0,
            'order_return' => 0,
            'transfer_dispatch' => 0,
            'order_deduction' => 0,
            'manual_in' => 0,
            'manual_out' => 0,
        ];

        if (Schema::hasTable('inventory_movements') && Schema::hasColumn('inventory_movements', 'branch_id')) {
            $hasRefType = Schema::hasColumn('inventory_movements', 'reference_type');

            $selectColumns = ['movement_type', 'quantity_delta', 'occurred_at'];
            if ($hasRefType) {
                $selectColumns[] = 'reference_type';
            }

            $rows = DB::table('inventory_movements')
                ->where('branch_id', (int) $centralWarehouse->id)
                ->where('occurred_at', '>=', $startDate->copy()->startOfDay())
                ->where('occurred_at', '<=', $endDate->copy()->endOfDay())
                ->get($selectColumns);

            foreach ($rows as $row) {
                $dateKey = Carbon::parse((string) $row->occurred_at)->toDateString();
                if (! isset($buckets[$dateKey])) {
                    continue;
                }

                $delta = (int) ($row->quantity_delta ?? 0);
                if ($delta === 0) {
                    continue;
                }

                $qty = abs($delta);
                $movementType = (string) ($row->movement_type ?? '');
                $refType = $hasRefType ? (string) ($row->reference_type ?? '') : '';

                if ($refType === 'goods_receipt' && $delta > 0) {
                    $buckets[$dateKey]['procurement_receipt'] += $qty;
                    $buckets[$dateKey]['inbound'] += $qty;
                    $totals['procurement_receipt'] += $qty;
                    $totals['inbound'] += $qty;
                } elseif ($refType === 'stock_transfer_receive' && $delta > 0) {
                    $buckets[$dateKey]['transfer_receipt'] += $qty;
                    $buckets[$dateKey]['inbound'] += $qty;
                    $totals['transfer_receipt'] += $qty;
                    $totals['inbound'] += $qty;
                } elseif ($refType === 'stock_transfer_dispatch' && $delta < 0) {
                    $buckets[$dateKey]['transfer_dispatch'] += $qty;
                    $buckets[$dateKey]['outbound'] += $qty;
                    $totals['transfer_dispatch'] += $qty;
                    $totals['outbound'] += $qty;
                } elseif ($movementType === InventoryMovementType::OrderDeduction->value && $delta < 0) {
                    $buckets[$dateKey]['order_deduction'] += $qty;
                    $buckets[$dateKey]['outbound'] += $qty;
                    $totals['order_deduction'] += $qty;
                    $totals['outbound'] += $qty;
                } elseif ($movementType === InventoryMovementType::OrderCancellationRestore->value && $delta > 0) {
                    $buckets[$dateKey]['order_return'] += $qty;
                    $buckets[$dateKey]['inbound'] += $qty;
                    $totals['order_return'] += $qty;
                    $totals['inbound'] += $qty;
                } elseif ($delta > 0) {
                    $buckets[$dateKey]['manual_in'] += $qty;
                    $buckets[$dateKey]['inbound'] += $qty;
                    $totals['manual_in'] += $qty;
                    $totals['inbound'] += $qty;
                } else {
                    $buckets[$dateKey]['manual_out'] += $qty;
                    $buckets[$dateKey]['outbound'] += $qty;
                    $totals['manual_out'] += $qty;
                    $totals['outbound'] += $qty;
                }
            }
        }

        $series = array_values($buckets);
        $maxDaily = 0;
        foreach ($series as $point) {
            $maxDaily = max($maxDaily, $point['inbound'], $point['outbound']);
        }

        return [
            'days' => $days,
            'series' => $series,
            'totals' => $totals,
            'max_daily_value' => $maxDaily,
        ];
    }

    /**
     * Phân bổ tồn kho toàn mạng lưới (Kho trung tâm so với từng chi nhánh bán lẻ đang hoạt động)
     * nếu nhân sự có quyền xem mạng lưới; ngược lại chỉ trả về cơ cấu tồn của riêng CENTRAL_WH.
     *
     * @param  array<string, int>  $kpis
     * @return array{
     *     scope: string,
     *     total_units: int,
     *     items: list<array{
     *         label: string,
     *         code: string,
     *         is_central: bool,
     *         on_hand_units: int,
     *         available_units: int,
     *         reserved_units: int,
     *         share_percent: float
     *     }>
     * }
     */
    public function getNetworkStockDistribution(Branch $centralWarehouse, bool $canViewNetwork, array $kpis): array
    {
        if (! $canViewNetwork) {
            $available = (int) ($kpis['available_units'] ?? 0);
            $reserved = (int) ($kpis['reserved_units'] ?? 0);
            $inTransitOut = (int) ($kpis['in_transit_outbound_units'] ?? 0);
            $total = $available + $reserved + $inTransitOut;

            $makeItem = static fn (string $label, string $code, bool $isCentral, int $qty): array => [
                'label' => $label,
                'code' => $code,
                'is_central' => $isCentral,
                'on_hand_units' => $qty,
                'available_units' => $qty,
                'reserved_units' => 0,
                'share_percent' => $total > 0 ? round(($qty / $total) * 100, 1) : 0.0,
            ];

            return [
                'scope' => 'central_only',
                'total_units' => $total,
                'items' => [
                    $makeItem('Khả dụng tại Kho trung tâm', $centralWarehouse->code, true, $available),
                    $makeItem('Đang giữ chỗ tại Kho trung tâm', 'RESERVED', false, $reserved),
                    $makeItem('Đang vận chuyển xuất từ Kho', 'IN_TRANSIT', false, $inTransitOut),
                ],
            ];
        }

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $byBranch = [];
        if (Schema::hasTable('inventory_lots')) {
            $rows = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('branch_id, COALESCE(SUM(remaining_quantity), 0) as on_hand_units, COALESCE(SUM(reserved_quantity), 0) as reserved_units, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_units')
                ->groupBy('branch_id')
                ->get();

            foreach ($rows as $row) {
                $byBranch[(int) $row->branch_id] = [
                    'on_hand_units' => (int) ($row->on_hand_units ?? 0),
                    'reserved_units' => (int) ($row->reserved_units ?? 0),
                    'available_units' => (int) ($row->available_units ?? 0),
                ];
            }
        }

        $totalUnits = 0;
        $rawItems = [];
        foreach ($activeBranches as $branch) {
            $stats = $byBranch[(int) $branch->id] ?? [
                'on_hand_units' => 0,
                'reserved_units' => 0,
                'available_units' => 0,
            ];
            $totalUnits += $stats['on_hand_units'];

            $rawItems[] = [
                'label' => $branch->name,
                'code' => $branch->code,
                'is_central' => $branch->isCentralWarehouse(),
                'on_hand_units' => $stats['on_hand_units'],
                'available_units' => $stats['available_units'],
                'reserved_units' => $stats['reserved_units'],
            ];
        }

        $items = array_map(static function (array $item) use ($totalUnits): array {
            $item['share_percent'] = $totalUnits > 0
                ? round(($item['on_hand_units'] / $totalUnits) * 100, 1)
                : 0.0;

            return $item;
        }, $rawItems);

        return [
            'scope' => 'network',
            'total_units' => $totalUnits,
            'items' => $items,
        ];
    }

    /**
     * Phân tích tuổi lô tồn kho FIFO tại Kho trung tâm dựa trên `acquired_at` (0–30, 31–90, >90 ngày).
     *
     * @return array{
     *     total_units: int,
     *     buckets: list<array{
     *         key: string,
     *         label: string,
     *         lot_count: int,
     *         units: int,
     *         known_value_vnd: int,
     *         unknown_cost_units: int,
     *         share_percent: float
     *     }>
     * }
     */
    public function getFifoAgingSummary(Branch $centralWarehouse): array
    {
        $cutoff30 = now()->subDays(30);
        $cutoff90 = now()->subDays(90);

        $buckets = [
            '0_30' => [
                'key' => '0_30',
                'label' => '0 – 30 ngày',
                'lot_count' => 0,
                'units' => 0,
                'known_value_vnd' => 0,
                'unknown_cost_units' => 0,
                'share_percent' => 0.0,
            ],
            '31_90' => [
                'key' => '31_90',
                'label' => '31 – 90 ngày',
                'lot_count' => 0,
                'units' => 0,
                'known_value_vnd' => 0,
                'unknown_cost_units' => 0,
                'share_percent' => 0.0,
            ],
            'over_90' => [
                'key' => 'over_90',
                'label' => 'Trên 90 ngày',
                'lot_count' => 0,
                'units' => 0,
                'known_value_vnd' => 0,
                'unknown_cost_units' => 0,
                'share_percent' => 0.0,
            ],
        ];

        $totalUnits = 0;

        if (Schema::hasTable('inventory_lots')) {
            $lots = InventoryLot::query()
                ->where('branch_id', (int) $centralWarehouse->id)
                ->where('remaining_quantity', '>', 0)
                ->get(['remaining_quantity', 'unit_cost_vnd', 'acquired_at']);

            foreach ($lots as $lot) {
                $qty = (int) $lot->remaining_quantity;
                $totalUnits += $qty;
                $acquiredAt = $lot->acquired_at ?? now();

                if ($acquiredAt->greaterThanOrEqualTo($cutoff30)) {
                    $key = '0_30';
                } elseif ($acquiredAt->greaterThanOrEqualTo($cutoff90)) {
                    $key = '31_90';
                } else {
                    $key = 'over_90';
                }

                $buckets[$key]['lot_count']++;
                $buckets[$key]['units'] += $qty;
                if ($lot->unit_cost_vnd === null) {
                    $buckets[$key]['unknown_cost_units'] += $qty;
                } else {
                    $buckets[$key]['known_value_vnd'] += $qty * (int) $lot->unit_cost_vnd;
                }
            }
        }

        foreach ($buckets as &$bucket) {
            $bucket['share_percent'] = $totalUnits > 0
                ? round(($bucket['units'] / $totalUnits) * 100, 1)
                : 0.0;
        }
        unset($bucket);

        return [
            'total_units' => $totalUnits,
            'buckets' => array_values($buckets),
        ];
    }

    /**
     * Phân trang 7 dòng/trang tồn kho hiện tại theo phiên bản sách in tại riêng Kho trung tâm.
     *
     * @param  array{search: string, status: string}  $filters
     */
    public function paginateCentralStock(
        Branch $centralWarehouse,
        array $filters,
        int $perPage = self::PER_PAGE,
        string $pageName = 'cw_stock_page',
    ): LengthAwarePaginator {
        if (! Schema::hasTable('book_editions') || ! Schema::hasTable('inventory_lots')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage, 1, ['pageName' => $pageName]);
        }

        $warehouseId = (int) $centralWarehouse->id;
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $cwLotsSub = DB::table('inventory_lots')
            ->selectRaw('book_edition_id')
            ->selectRaw('COALESCE(SUM(remaining_quantity), 0) as cw_on_hand_qty')
            ->selectRaw('COALESCE(SUM(reserved_quantity), 0) as cw_reserved_qty')
            ->selectRaw('COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as cw_available_qty')
            ->selectRaw('COUNT(*) as cw_active_lot_count')
            ->where('branch_id', $warehouseId)
            ->where('remaining_quantity', '>', 0)
            ->groupBy('book_edition_id');

        $query = BookEdition::query()
            ->with(['book:id,title,cover_image_path', 'book.authors:id,name'])
            ->leftJoinSub($cwLotsSub, 'cw_lots', static function ($join): void {
                $join->on('cw_lots.book_edition_id', '=', 'book_editions.id');
            })
            ->where('book_editions.format', BookFormat::Printed->value)
            ->where('book_editions.status', EditionStatus::Active->value)
            ->select('book_editions.*')
            ->selectRaw('COALESCE(cw_lots.cw_on_hand_qty, 0) as cw_on_hand_qty')
            ->selectRaw('COALESCE(cw_lots.cw_reserved_qty, 0) as cw_reserved_qty')
            ->selectRaw('COALESCE(cw_lots.cw_available_qty, 0) as cw_available_qty')
            ->selectRaw('COALESCE(cw_lots.cw_active_lot_count, 0) as cw_active_lot_count');

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->where('book_editions.sku', 'like', $like)
                    ->orWhere('book_editions.isbn', 'like', $like)
                    ->orWhere('book_editions.edition_label', 'like', $like)
                    ->orWhereHas('book', static function ($bookQuery) use ($like): void {
                        $bookQuery->where('title', 'like', $like);
                    });
            });
        }

        if ($status === 'in_stock') {
            $query->whereRaw('COALESCE(cw_lots.cw_available_qty, 0) > ?', [self::LOW_STOCK_THRESHOLD]);
        } elseif ($status === 'low_stock') {
            $query->whereRaw('COALESCE(cw_lots.cw_available_qty, 0) BETWEEN 1 AND ?', [self::LOW_STOCK_THRESHOLD]);
        } elseif ($status === 'out_of_stock') {
            $query->whereRaw('COALESCE(cw_lots.cw_available_qty, 0) = 0');
        }

        if (in_array($status, ['low_stock', 'out_of_stock'], true)) {
            $query->orderByRaw('COALESCE(cw_lots.cw_available_qty, 0) ASC');
        } else {
            $query->orderByRaw('COALESCE(cw_lots.cw_available_qty, 0) DESC');
        }

        return $query
            ->orderBy('book_editions.id')
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    /**
     * Phân trang 7 dòng/trang các đơn đặt mua hàng đang chờ nhập về Kho trung tâm.
     *
     * @param  array{search: string, status: string}  $filters
     */
    public function paginateInboundPurchaseOrders(
        Branch $centralWarehouse,
        array $filters,
        int $perPage = self::PER_PAGE,
        string $pageName = 'cw_inbound_page',
    ): LengthAwarePaginator {
        if (! Schema::hasTable('purchase_orders') || ! Schema::hasTable('purchase_order_items')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage, 1, ['pageName' => $pageName]);
        }

        $openStatuses = [
            PurchaseOrderStatus::Submitted->value,
            PurchaseOrderStatus::SupplierConfirmed->value,
            PurchaseOrderStatus::PartiallyReceived->value,
        ];

        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'all';

        $itemsSub = DB::table('purchase_order_items')
            ->selectRaw('purchase_order_id')
            ->selectRaw('COALESCE(SUM(ordered_quantity), 0) as ordered_total')
            ->selectRaw('COALESCE(SUM(received_quantity), 0) as received_total')
            ->selectRaw('COALESCE(SUM(CASE WHEN ordered_quantity > received_quantity THEN ordered_quantity - received_quantity ELSE 0 END), 0) as outstanding_total')
            ->groupBy('purchase_order_id');

        $query = PurchaseOrder::query()
            ->with(['supplier:id,code,name'])
            ->leftJoinSub($itemsSub, 'po_totals', static function ($join): void {
                $join->on('po_totals.purchase_order_id', '=', 'purchase_orders.id');
            })
            ->where('purchase_orders.warehouse_branch_id', (int) $centralWarehouse->id)
            ->select('purchase_orders.*')
            ->selectRaw('COALESCE(po_totals.ordered_total, 0) as ordered_total')
            ->selectRaw('COALESCE(po_totals.received_total, 0) as received_total')
            ->selectRaw('COALESCE(po_totals.outstanding_total, 0) as outstanding_total');

        if ($status !== 'all' && in_array($status, $openStatuses, true)) {
            $query->where('purchase_orders.status', $status);
        } else {
            $query->whereIn('purchase_orders.status', $openStatuses);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->where('purchase_orders.po_code', 'like', $like)
                    ->orWhereHas('supplier', static function ($sq) use ($like): void {
                        $sq->where('name', 'like', $like)
                            ->orWhere('code', 'like', $like);
                    });
            });
        }

        return $query
            ->orderByRaw('CASE WHEN purchase_orders.expected_delivery_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('purchase_orders.expected_delivery_date')
            ->orderByDesc('purchase_orders.id')
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    /**
     * Phân trang 7 dòng/trang phiếu điều chuyển liên quan tới Kho trung tâm.
     *
     * @param  array{search: string, status: string}  $filters
     */
    public function paginateTransfers(
        Branch $centralWarehouse,
        array $filters,
        int $perPage = self::PER_PAGE,
        string $pageName = 'cw_transfer_page',
    ): LengthAwarePaginator {
        if (! Schema::hasTable('stock_transfers') || ! Schema::hasTable('stock_transfer_items')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage, 1, ['pageName' => $pageName]);
        }

        $warehouseId = (int) $centralWarehouse->id;
        $search = trim($filters['search'] ?? '');
        $status = $filters['status'] ?? 'open';

        $itemsSub = DB::table('stock_transfer_items')
            ->selectRaw('stock_transfer_id')
            ->selectRaw('COALESCE(SUM(requested_quantity), 0) as requested_total')
            ->selectRaw('COALESCE(SUM(dispatched_quantity), 0) as dispatched_total')
            ->selectRaw('COALESCE(SUM(received_quantity), 0) as received_total')
            ->groupBy('stock_transfer_id');

        $query = StockTransfer::query()
            ->with([
                'sourceBranch:id,code,name,type',
                'destinationBranch:id,code,name,type',
                'linkedOrder:id,order_code',
            ])
            ->leftJoinSub($itemsSub, 'st_totals', static function ($join): void {
                $join->on('st_totals.stock_transfer_id', '=', 'stock_transfers.id');
            })
            ->where(static function ($nested) use ($warehouseId): void {
                $nested->where('stock_transfers.source_branch_id', $warehouseId)
                    ->orWhere('stock_transfers.destination_branch_id', $warehouseId);
            })
            ->select('stock_transfers.*')
            ->selectRaw('COALESCE(st_totals.requested_total, 0) as requested_total')
            ->selectRaw('COALESCE(st_totals.dispatched_total, 0) as dispatched_total')
            ->selectRaw('COALESCE(st_totals.received_total, 0) as received_total');

        if ($status === 'open') {
            $query->whereIn('stock_transfers.status', [
                StockTransferStatus::Draft->value,
                StockTransferStatus::Approved->value,
                StockTransferStatus::InTransit->value,
            ]);
        } elseif ($status !== 'all' && in_array($status, StockTransferStatus::values(), true)) {
            $query->where('stock_transfers.status', $status);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->where('stock_transfers.transfer_code', 'like', $like)
                    ->orWhereHas('linkedOrder', static function ($oq) use ($like): void {
                        $oq->where('order_code', 'like', $like);
                    });
            });
        }

        return $query
            ->orderByDesc('stock_transfers.created_at')
            ->orderByDesc('stock_transfers.id')
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }

    /**
     * Phân trang 7 dòng/trang các lô tồn kho FIFO đang thuộc Kho trung tâm (`branch_id = CENTRAL_WH`).
     *
     * @param  array{search: string, origin: string, status: string}  $filters
     */
    public function paginateFifoLots(
        Branch $centralWarehouse,
        array $filters,
        int $perPage = self::PER_PAGE,
        string $pageName = 'cw_lot_page',
    ): LengthAwarePaginator {
        if (! Schema::hasTable('inventory_lots')) {
            return new ConcreteLengthAwarePaginator([], 0, $perPage, 1, ['pageName' => $pageName]);
        }

        $search = trim($filters['search'] ?? '');
        $origin = trim($filters['origin'] ?? '');
        $status = $filters['status'] ?? 'active';

        $query = InventoryLot::query()
            ->with([
                'bookEdition.book:id,title',
                'supplier:id,code,name',
                'purchaseOrder:id,po_code',
                'goodsReceipt:id,receipt_code',
                'sourceLot:id,lot_code',
            ])
            ->where('branch_id', (int) $centralWarehouse->id);

        if ($origin !== '' && InventoryLotOrigin::tryFrom($origin) !== null) {
            $query->where('origin_type', $origin);
        }

        if ($status === 'active') {
            $query->where('remaining_quantity', '>', 0);
        } elseif ($status === 'available') {
            $query->whereRaw('remaining_quantity > reserved_quantity');
        } elseif ($status === 'reserved') {
            $query->where('reserved_quantity', '>', 0);
        } elseif ($status === 'depleted') {
            $query->where('remaining_quantity', '<=', 0);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(static function ($nested) use ($like): void {
                $nested->where('lot_code', 'like', $like)
                    ->orWhereHas('bookEdition', static function ($eq) use ($like): void {
                        $eq->where('sku', 'like', $like)
                            ->orWhereHas('book', static function ($bq) use ($like): void {
                                $bq->where('title', 'like', $like);
                            });
                    })
                    ->orWhereHas('supplier', static function ($sq) use ($like): void {
                        $sq->where('name', 'like', $like);
                    })
                    ->orWhereHas('purchaseOrder', static function ($pq) use ($like): void {
                        $pq->where('po_code', 'like', $like);
                    });
            });
        }

        return $query
            ->orderBy('acquired_at')
            ->orderBy('id')
            ->paginate($perPage, ['*'], $pageName)
            ->withQueryString();
    }
}
