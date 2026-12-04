<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\InventoryLotOrigin;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockTransferStatus;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Supplier;
use App\Services\Audit\AuditLogQueryService;
use App\Services\Authorization\AuthorizationService;
use App\Services\Branches\BranchAdministrationService;
use App\Services\Inventory\CentralWarehouseDashboardService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/**
 * Bảng điều khiển vận hành Kho trung tâm Book_Store (`CENTRAL_WH`).
 *
 * Flow:
 * GET /quan-tri/kho-trung-tam (`admin.central-warehouse.show`)
 * -> Gate::authorize('viewCentralWarehouse', [Branch::class, $centralWarehouse])
 * -> CentralWarehouseDashboardService (KPIs từ `inventory_lots`, hàng đợi công việc, phân tích nhập/xuất, tuổi lô FIFO & 4 bảng phân trang 7 dòng)
 * -> View `admin.central-warehouse.show` (hồ sơ kho bất biến chỉ đọc; không có form sửa/xóa/ngừng hoạt động kho).
 */
class CentralWarehouseController extends Controller
{
    public function __invoke(
        Request $request,
        BranchAdministrationService $branchAdmin,
        AuthorizationService $authorization,
        AuditLogQueryService $auditQuery,
        CentralWarehouseDashboardService $dashboardService,
    ): View {
        $centralWarehouse = $branchAdmin->getCentralWarehouse();
        Gate::authorize('viewCentralWarehouse', [Branch::class, $centralWarehouse]);

        $actor = $request->user();
        $isGlobalBranchViewer = $authorization->hasGlobalPermission($actor, 'branches.view');
        $canViewGlobalAuditLogs = $authorization->isEffectiveSuperAdmin($actor);
        $canViewProcurement = Gate::forUser($actor)->allows('viewAny', Supplier::class);

        $accessibleCommerceBranchIds = $authorization->accessibleCommerceBranchIds($actor);
        $canViewInventory = $accessibleCommerceBranchIds === null
            || ($centralWarehouse !== null && in_array((int) $centralWarehouse->id, $accessibleCommerceBranchIds, true));
        $canViewTransfers = $canViewInventory;
        $canViewNetworkStock = $isGlobalBranchViewer || $canViewGlobalAuditLogs;

        $retailSummary = $branchAdmin->retailBranchSummary();

        // Bộ lọc cho 4 bảng vận hành độc lập (mỗi bảng 7 dòng/trang)
        $stockStatus = trim((string) $request->query('cw_stock_status', 'all'));
        if (! in_array($stockStatus, ['all', 'in_stock', 'low_stock', 'out_of_stock'], true)) {
            $stockStatus = 'all';
        }
        $stockFilters = [
            'search' => trim((string) $request->query('cw_stock_search', '')),
            'status' => $stockStatus,
        ];

        $inboundStatus = trim((string) $request->query('cw_inbound_status', 'all'));
        if (! in_array($inboundStatus, [
            'all',
            PurchaseOrderStatus::Submitted->value,
            PurchaseOrderStatus::SupplierConfirmed->value,
            PurchaseOrderStatus::PartiallyReceived->value,
        ], true)) {
            $inboundStatus = 'all';
        }
        $inboundFilters = [
            'search' => trim((string) $request->query('cw_inbound_search', '')),
            'status' => $inboundStatus,
        ];

        $transferStatus = trim((string) $request->query('cw_transfer_status', 'open'));
        if ($transferStatus !== 'open' && $transferStatus !== 'all' && ! in_array($transferStatus, StockTransferStatus::values(), true)) {
            $transferStatus = 'open';
        }
        $transferFilters = [
            'search' => trim((string) $request->query('cw_transfer_search', '')),
            'status' => $transferStatus,
        ];

        $lotOrigin = trim((string) $request->query('cw_lot_origin', ''));
        if ($lotOrigin !== '' && InventoryLotOrigin::tryFrom($lotOrigin) === null) {
            $lotOrigin = '';
        }
        $lotStatus = trim((string) $request->query('cw_lot_status', 'active'));
        if (! in_array($lotStatus, ['active', 'available', 'reserved', 'depleted', 'all'], true)) {
            $lotStatus = 'active';
        }
        $lotFilters = [
            'search' => trim((string) $request->query('cw_lot_search', '')),
            'origin' => $lotOrigin,
            'status' => $lotStatus,
        ];

        $movementRange = (int) $request->query('range', 7) === 30 ? 30 : 7;

        // Xác định tab đang mở (hỗ trợ deep link & fallback khi phân trang/lọc không truyền ?tab=)
        $allowedTabs = ['stock', 'inbound', 'transfers', 'lots', 'profile'];
        if ($canViewGlobalAuditLogs) {
            $allowedTabs[] = 'audit';
        }
        $requestedTab = trim((string) $request->query('tab', ''));
        if ($requestedTab !== '' && in_array($requestedTab, $allowedTabs, true)) {
            $activeTab = $requestedTab;
        } elseif ($request->hasAny(['cw_inbound_page', 'cw_inbound_search', 'cw_inbound_status'])) {
            $activeTab = 'inbound';
        } elseif ($request->hasAny(['cw_transfer_page', 'cw_transfer_search', 'cw_transfer_status'])) {
            $activeTab = 'transfers';
        } elseif ($request->hasAny(['cw_lot_page', 'cw_lot_search', 'cw_lot_origin', 'cw_lot_status'])) {
            $activeTab = 'lots';
        } else {
            $activeTab = 'stock';
        }

        if ($centralWarehouse !== null) {
            $kpis = $dashboardService->getInventoryKpis($centralWarehouse);
            $taskQueue = $dashboardService->getOperationalTaskQueue(
                $centralWarehouse,
                $canViewProcurement,
                $canViewTransfers,
                $canViewInventory,
                $kpis,
            );
            $movement7d = $dashboardService->getMovementAnalytics($centralWarehouse, 7);
            $movement30d = $dashboardService->getMovementAnalytics($centralWarehouse, 30);
            $networkDistribution = $dashboardService->getNetworkStockDistribution($centralWarehouse, $canViewNetworkStock, $kpis);
            $fifoAging = $dashboardService->getFifoAgingSummary($centralWarehouse);

            $stockPaginator = $dashboardService->paginateCentralStock($centralWarehouse, $stockFilters);
            $inboundPaginator = $dashboardService->paginateInboundPurchaseOrders($centralWarehouse, $inboundFilters);
            $transferPaginator = $dashboardService->paginateTransfers($centralWarehouse, $transferFilters);
            $lotPaginator = $dashboardService->paginateFifoLots($centralWarehouse, $lotFilters);

            $auditPage = $canViewGlobalAuditLogs
                ? $auditQuery->cursorPaginateForBranch($centralWarehouse, null, 10, $actor)
                : ['items' => collect(), 'next_cursor' => null, 'has_more' => false];
        } else {
            $kpis = [
                'on_hand_units' => 0,
                'reserved_units' => 0,
                'available_units' => 0,
                'distinct_editions_in_stock' => 0,
                'active_physical_editions_count' => 0,
                'low_stock_editions_count' => 0,
                'out_of_stock_editions_count' => 0,
                'low_stock_threshold' => CentralWarehouseDashboardService::LOW_STOCK_THRESHOLD,
                'known_inventory_value_vnd' => 0,
                'unknown_cost_units' => 0,
                'expected_inbound_procurement_units' => 0,
                'pending_outbound_transfer_units' => 0,
                'in_transit_outbound_units' => 0,
                'in_transit_inbound_units' => 0,
            ];
            $taskQueue = [];
            $movement7d = ['days' => 7, 'series' => [], 'totals' => [], 'max_daily_value' => 0];
            $movement30d = ['days' => 30, 'series' => [], 'totals' => [], 'max_daily_value' => 0];
            $networkDistribution = ['scope' => 'central_only', 'total_units' => 0, 'items' => []];
            $fifoAging = ['total_units' => 0, 'buckets' => []];

            $stockPaginator = new LengthAwarePaginator([], 0, CentralWarehouseDashboardService::PER_PAGE, 1, ['pageName' => 'cw_stock_page']);
            $inboundPaginator = new LengthAwarePaginator([], 0, CentralWarehouseDashboardService::PER_PAGE, 1, ['pageName' => 'cw_inbound_page']);
            $transferPaginator = new LengthAwarePaginator([], 0, CentralWarehouseDashboardService::PER_PAGE, 1, ['pageName' => 'cw_transfer_page']);
            $lotPaginator = new LengthAwarePaginator([], 0, CentralWarehouseDashboardService::PER_PAGE, 1, ['pageName' => 'cw_lot_page']);
            $auditPage = ['items' => collect(), 'next_cursor' => null, 'has_more' => false];
        }

        return view('admin.central-warehouse.show', [
            'centralWarehouse' => $centralWarehouse,
            'isGlobalBranchViewer' => $isGlobalBranchViewer,
            'canViewGlobalAuditLogs' => $canViewGlobalAuditLogs,
            'canViewProcurement' => $canViewProcurement,
            'canViewInventory' => $canViewInventory,
            'canViewTransfers' => $canViewTransfers,
            'canViewNetworkStock' => $canViewNetworkStock,
            'canonicalCode' => BranchAdministrationService::CENTRAL_WAREHOUSE_CODE,
            'canonicalName' => BranchAdministrationService::CENTRAL_WAREHOUSE_NAME,
            'retailSummary' => $retailSummary,
            'kpis' => $kpis,
            'taskQueue' => $taskQueue,
            'movementRange' => $movementRange,
            'movement7d' => $movement7d,
            'movement30d' => $movement30d,
            'networkDistribution' => $networkDistribution,
            'fifoAging' => $fifoAging,
            'activeTab' => $activeTab,
            'stockPaginator' => $stockPaginator,
            'stockFilters' => $stockFilters,
            'inboundPaginator' => $inboundPaginator,
            'inboundFilters' => $inboundFilters,
            'transferPaginator' => $transferPaginator,
            'transferFilters' => $transferFilters,
            'lotPaginator' => $lotPaginator,
            'lotFilters' => $lotFilters,
            'lotOrigins' => InventoryLotOrigin::cases(),
            'transferStatuses' => StockTransferStatus::cases(),
            'recentAudits' => $auditPage['items'],
            'nextAuditCursor' => $auditPage['next_cursor'],
            'hasMoreAudits' => $auditPage['has_more'],
            'invariantRules' => [
                'Hệ thống chỉ tồn tại tối đa một Kho trung tâm duy nhất (ràng buộc cơ sở dữ liệu + nghiệp vụ).',
                'Mã kho (CENTRAL_WH), tên chuẩn và loại kho trung tâm là bất biến — không thể đổi sang chi nhánh bán lẻ.',
                'Kho trung tâm luôn duy trì trạng thái đang hoạt động; không thể ngừng hoạt động hoặc xóa khỏi hệ thống.',
                'Mọi điều chuyển hàng giữa các chi nhánh bán lẻ trong các giai đoạn sau đều đi qua Kho trung tâm.',
            ],
        ]);
    }
}
