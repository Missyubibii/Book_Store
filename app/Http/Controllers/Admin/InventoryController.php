<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\InventoryDocumentStatus;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkInventoryReceiptRequest;
use App\Http\Requests\Admin\InventoryStockAdjustmentRequest;
use App\Http\Requests\Admin\InventoryStockIssueRequest;
use App\Http\Requests\Admin\InventoryStockReceiptRequest;
use App\Http\Requests\Admin\ReconcileOpeningStockRequest;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryDocument;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Inventory\WarehouseInventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP mỏng cho quản trị Tồn kho & Sổ cái biến động kho sách in.
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> Admin\InventoryController -> AuthorizationService + FormRequest -> OrderInventoryService
 * -> Blade View (`admin.inventory.index` / `admin.inventory.movements`) hoặc Redirect kèm thông báo tiếng Việt.
 */
class InventoryController extends Controller
{
    public function __construct(
        private readonly OrderInventoryService $inventoryService,
        private readonly AuthorizationService $authorization,
        private readonly WarehouseInventoryService $warehouseService,
    ) {}

    /**
     * Hiển thị màn hình tổng quan tồn kho sách in, bộ lọc, danh sách phiên bản,
     * phân bổ tồn theo Kho trung tâm / Chi nhánh / Hàng đang vận chuyển / Tồn đầu kỳ chưa phân bổ,
     * biểu mẫu nhập kho hàng loạt và 10 biến động kho gần nhất.
     *
     * Entry point: GET /quan-tri/kho-hang (`admin.inventory.index`)
     * Output: View `admin.inventory.index`
     */
    public function index(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceInventory($request);
        $canManageUnallocated = $this->authorization->isEffectiveSuperAdmin($request->user())
            || $this->authorization->canAccessCentralWarehouse($request->user());

        $rawBranchId = trim((string) $request->query('branch_id', ''));
        $selectedBranchId = null;
        if ($rawBranchId === 'unallocated') {
            abort_unless(
                $canManageUnallocated,
                403,
                'Bạn không có quyền xem tồn kho đầu kỳ chưa phân bổ.',
            );
            $selectedBranchId = 'unallocated';
        } elseif ($rawBranchId !== '' && is_numeric($rawBranchId) && (int) $rawBranchId > 0) {
            $branchIdInt = (int) $rawBranchId;
            if ($accessibleBranchIds !== null && ! in_array($branchIdInt, $accessibleBranchIds, true)) {
                abort(403, 'Bạn không có quyền xem tồn kho của chi nhánh này.');
            }
            $selectedBranchId = $branchIdInt;
        }

        $stockStatus = trim((string) $request->query('stock_status', 'all'));
        if (! in_array($stockStatus, ['all', 'in_stock', 'low_stock', 'out_of_stock'], true)) {
            $stockStatus = 'all';
        }

        $sort = trim((string) $request->query('sort', 'updated_desc'));
        if (! in_array($sort, ['updated_desc', 'stock_asc', 'stock_desc', 'title_asc'], true)) {
            $sort = 'updated_desc';
        }

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'stock_status' => $stockStatus,
            'branch_id' => $selectedBranchId,
            'sort' => $sort,
        ];

        $lotOrigin = trim((string) $request->query('lot_origin', ''));
        if ($lotOrigin !== '' && InventoryLotOrigin::tryFrom($lotOrigin) === null) {
            $lotOrigin = '';
        }

        $lotStatus = trim((string) $request->query('lot_status', 'all'));
        if (! in_array($lotStatus, ['all', 'available', 'reserved', 'depleted', 'active'], true)) {
            $lotStatus = 'all';
        }

        $lotSort = trim((string) $request->query('lot_sort', 'fifo_asc'));
        if (! in_array($lotSort, ['fifo_asc', 'newest'], true)) {
            $lotSort = 'fifo_asc';
        }

        $lotFilters = [
            'lot_search' => trim((string) $request->query('lot_search', '')),
            'lot_origin' => $lotOrigin,
            'lot_status' => $lotStatus,
            'lot_sort' => $lotSort,
            'branch_id' => $selectedBranchId,
        ];

        $physicalEditionOptions = BookEdition::query()
            ->with(['book:id,title'])
            ->where('format', BookFormat::Printed->value)
            ->orderBy('book_id')
            ->orderBy('id')
            ->get(['id', 'book_id', 'edition_label', 'sku', 'stock_quantity', 'price_vnd']);

        $editions = $this->inventoryService->paginatePhysicalEditions($filters, 7, 'stock_page');
        $fifoLots = $this->warehouseService->paginateFifoLots($lotFilters, 7, 'lot_page', $accessibleBranchIds);

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('id', $accessibleBranchIds))
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $branchStockSummary = [];
        $unallocatedLots = collect();
        $inTransitUnits = 0;
        $unallocatedUnits = 0;
        $branchEditionStockMap = [];
        $editionBranchBalances = [];

        if (Schema::hasTable('inventory_lots')) {
            $inTransitUnits = $this->warehouseService->getTotalInTransitUnits();
            $unallocatedUnits = $canManageUnallocated ? $this->warehouseService->getTotalUnallocatedOpeningUnits() : 0;

            $byBranch = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('branch_id', $accessibleBranchIds))
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('branch_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                ->groupBy('branch_id')
                ->pluck('available_qty', 'branch_id');

            foreach ($activeBranches as $branch) {
                $branchStockSummary[] = [
                    'branch' => $branch,
                    'available_qty' => (int) ($byBranch[$branch->id] ?? 0),
                ];
            }

            $pageEditionIds = $editions->getCollection()->pluck('id')->all();
            if ($pageEditionIds !== []) {
                $balanceRows = InventoryLot::query()
                    ->whereNotNull('branch_id')
                    ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('branch_id', $accessibleBranchIds))
                    ->whereIn('book_edition_id', $pageEditionIds)
                    ->where('remaining_quantity', '>', 0)
                    ->selectRaw('book_edition_id, branch_id, COALESCE(SUM(remaining_quantity), 0) as physical_qty, COALESCE(SUM(reserved_quantity), 0) as reserved_qty, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                    ->groupBy('book_edition_id', 'branch_id')
                    ->get();

                foreach ($balanceRows as $row) {
                    $edId = (int) $row->book_edition_id;
                    $brId = (int) $row->branch_id;
                    $editionBranchBalances[$edId][$brId] = [
                        'physical' => (int) $row->physical_qty,
                        'reserved' => (int) $row->reserved_qty,
                        'available' => (int) $row->available_qty,
                    ];
                }
            }

            if (is_int($selectedBranchId)) {
                $editionIds = $editions->getCollection()->pluck('id')->all();
                if ($editionIds !== []) {
                    $branchEditionStockMap = InventoryLot::query()
                        ->where('branch_id', $selectedBranchId)
                        ->whereIn('book_edition_id', $editionIds)
                        ->where('remaining_quantity', '>', 0)
                        ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                        ->groupBy('book_edition_id')
                        ->pluck('available_qty', 'book_edition_id')
                        ->map(static fn ($qty): int => (int) $qty)
                        ->all();
                }
            }

            if ($canManageUnallocated) {
                $unallocatedLots = InventoryLot::query()
                    ->with(['bookEdition.book:id,title'])
                    ->whereNull('branch_id')
                    ->where('origin_type', InventoryLotOrigin::OpeningBalanceUnallocated->value)
                    ->whereRaw('remaining_quantity > reserved_quantity')
                    ->orderBy('acquired_at', 'asc')
                    ->orderBy('id', 'asc')
                    ->limit(25)
                    ->get();
            }
        }

        $reservedUnits = $this->warehouseService->getTotalReservedUnits(
            $accessibleBranchIds,
            is_int($selectedBranchId) ? $selectedBranchId : null,
        );

        $recentMovements = $accessibleBranchIds !== null && Schema::hasColumn('inventory_movements', 'branch_id')
            ? InventoryMovement::query()
                ->with(['bookEdition.book:id,title', 'actor:id,name', 'order:id,order_code'])
                ->whereIn('branch_id', $accessibleBranchIds)
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->paginate(10)
            : $this->inventoryService->paginateMovements([], 10);

        $pendingInboundPoCount = Schema::hasTable('purchase_orders')
            ? (int) DB::table('purchase_orders')
                ->whereIn('status', [
                    PurchaseOrderStatus::SupplierConfirmed->value,
                    PurchaseOrderStatus::PartiallyReceived->value,
                ])
                ->count()
            : 0;

        $pendingInboundTransferCount = Schema::hasTable('stock_transfers')
            ? (int) DB::table('stock_transfers')
                ->whereIn('status', ['approved', 'in_transit'])
                ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('destination_branch_id', $accessibleBranchIds))
                ->count()
            : 0;

        $pendingDocumentsCount = Schema::hasTable('inventory_documents')
            ? (int) InventoryDocument::query()
                ->whereIn('status', [
                    InventoryDocumentStatus::PendingApproval->value,
                    InventoryDocumentStatus::Approved->value,
                ])
                ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('branch_id', $accessibleBranchIds))
                ->count()
            : 0;

        return view('admin.inventory.index', [
            'metrics' => $this->inventoryService->getOverviewMetrics(),
            'editions' => $editions,
            'recentMovements' => $recentMovements,
            'physicalEditionOptions' => $physicalEditionOptions,
            'filters' => $filters,
            'activeBranches' => $activeBranches,
            'branchStockSummary' => $branchStockSummary,
            'unallocatedLots' => $unallocatedLots,
            'inTransitUnits' => $inTransitUnits,
            'unallocatedUnits' => $unallocatedUnits,
            'selectedBranchId' => $selectedBranchId,
            'branchEditionStockMap' => $branchEditionStockMap,
            'editionBranchBalances' => $editionBranchBalances,
            'fifoLots' => $fifoLots,
            'lotFilters' => $lotFilters,
            'lotOrigins' => InventoryLotOrigin::cases(),
            'reservedUnits' => $reservedUnits,
            'canManageUnallocated' => $canManageUnallocated,
            'pendingInboundPoCount' => $pendingInboundPoCount,
            'pendingInboundTransferCount' => $pendingInboundTransferCount,
            'pendingDocumentsCount' => $pendingDocumentsCount,
        ]);
    }

    /**
     * Hiển thị sổ cái lịch sử biến động tồn kho đầy đủ kèm phân trang và bộ lọc.
     *
     * Entry point: GET /quan-tri/kho-hang/lich-su (`admin.inventory.movements`)
     * Output: View `admin.inventory.movements`
     */
    public function movements(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceInventory($request);

        $rawEditionId = $request->query('edition_id');
        $editionId = is_numeric($rawEditionId) && (int) $rawEditionId > 0 ? (int) $rawEditionId : null;

        $movementType = trim((string) $request->query('movement_type', ''));
        if ($movementType !== '' && ! in_array($movementType, InventoryMovementType::values(), true)) {
            $movementType = '';
        }

        $filters = [
            'edition_id' => $editionId,
            'movement_type' => $movementType,
            'search' => trim((string) $request->query('search', '')),
        ];

        $selectedEdition = $editionId !== null
            ? BookEdition::query()->with('book:id,title')->find($editionId)
            : null;

        $movements = $accessibleBranchIds !== null && Schema::hasColumn('inventory_movements', 'branch_id')
            ? InventoryMovement::query()
                ->with(['bookEdition.book:id,title', 'actor:id,name', 'order:id,order_code'])
                ->whereIn('branch_id', $accessibleBranchIds)
                ->when($editionId !== null, static fn ($q) => $q->where('book_edition_id', $editionId))
                ->when($movementType !== '', static fn ($q) => $q->where('movement_type', $movementType))
                ->when($filters['search'] !== '', static function ($q) use ($filters): void {
                    $like = '%'.$filters['search'].'%';
                    $q->where(static function ($nested) use ($like): void {
                        $nested->where('reason', 'like', $like)
                            ->orWhereHas('bookEdition', static fn ($eq) => $eq->where('sku', 'like', $like));
                    });
                })
                ->orderByDesc('occurred_at')
                ->orderByDesc('id')
                ->paginate(20)
                ->withQueryString()
            : $this->inventoryService->paginateMovements($filters, 20);

        return view('admin.inventory.movements', [
            'movements' => $movements,
            'filters' => $filters,
            'selectedEdition' => $selectedEdition,
            'movementTypes' => InventoryMovementType::cases(),
        ]);
    }

    /**
     * Nhập kho thủ công cho một phiên bản sách in.
     *
     * Entry point: POST /quan-tri/kho-hang/{edition}/nhap-kho (`admin.inventory.receive`)
     * Next step: OrderInventoryService::receiveStock
     */
    public function receive(Request $request, BookEdition $edition): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        return $this->blockLegacyDirectMutation($request);
    }

    /**
     * Xuất kho khác (phi thương mại) theo kho cụ thể cho một phiên bản sách in.
     *
     * Entry point: POST /quan-tri/kho-hang/{edition}/xuat-kho (`admin.inventory.issue`)
     * Quy tắc: Tuyến biến động trực tiếp cũ đã ngừng sử dụng và luôn đóng an toàn (fail-closed).
     */
    public function issue(Request $request, BookEdition $edition): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        return $this->blockLegacyDirectMutation($request);
    }

    /**
     * Điều chỉnh kiểm kê theo kho cụ thể cho một phiên bản sách in.
     *
     * Entry point: POST /quan-tri/kho-hang/{edition}/dieu-chinh (`admin.inventory.adjust`)
     * Quy tắc: Tuyến biến động trực tiếp cũ đã ngừng sử dụng và luôn đóng an toàn (fail-closed).
     */
    public function adjust(Request $request, BookEdition $edition): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        return $this->blockLegacyDirectMutation($request);
    }

    /**
     * Nhập kho bổ sung hàng loạt nhiều phiên bản sách in vào một kho cụ thể trong cùng giao dịch nguyên tử.
     *
     * Entry point: POST /quan-tri/kho-hang/nhap-hang-loat (`admin.inventory.bulk-receive`)
     * Quy tắc: Tuyến biến động trực tiếp cũ đã ngừng sử dụng và luôn đóng an toàn (fail-closed).
     */
    public function bulkReceive(Request $request): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        return $this->blockLegacyDirectMutation($request);
    }

    /**
     * Phân bổ lô tồn đầu kỳ chưa gán vị trí (`opening_balance_unallocated`) vào Kho trung tâm hoặc Chi nhánh thực tế.
     *
     * Entry point: POST /quan-tri/kho-hang/phan-bo-dau-ky/{lot} (`admin.inventory.reconcile-opening`)
     * Next step: WarehouseInventoryService::reconcileUnallocatedLot
     */
    public function reconcileOpening(ReconcileOpeningStockRequest $request, InventoryLot $lot): RedirectResponse
    {
        abort_unless(
            $this->authorization->isEffectiveSuperAdmin($request->user())
                || $this->authorization->canAccessCentralWarehouse($request->user()),
            403,
            'Chỉ Super Admin hoặc Quản lý Kho trung tâm mới được phân bổ tồn kho đầu kỳ chưa gán vị trí.',
        );

        try {
            $allocatedLot = $this->warehouseService->reconcileUnallocatedLot(
                lot: $lot,
                targetBranchId: (int) $request->validated('target_branch_id'),
                quantity: (int) $request->validated('quantity'),
                actor: $request->user(),
                reason: (string) $request->validated('reason'),
                idempotencyKey: $request->validated('idempotency_key'),
            );

            $allocatedLot->loadMissing('branch:id,name');

            return redirect()
                ->route('admin.inventory.index')
                ->with(
                    'success',
                    sprintf(
                        'Đã phân bổ %s cuốn tồn đầu kỳ vào %s (mã lô mới: %s).',
                        number_format((int) $allocatedLot->original_quantity, 0, ',', '.'),
                        $allocatedLot->branch?->name ?? 'kho đích',
                        $allocatedLot->lot_code,
                    ),
                );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Chặn các tuyến biến động tồn kho trực tiếp cũ sau khi quy trình Chứng từ kho có phê duyệt được kích hoạt.
     */
    private function blockLegacyDirectMutation(Request $request): RedirectResponse|JsonResponse
    {
        $tablesReady = Schema::hasTable('inventory_documents');
        $message = $tablesReady
            ? 'Thao tác biến động tồn kho trực tiếp đã được thay thế bằng quy trình Chứng từ kho có phê duyệt.'
            : 'Thao tác biến động tồn kho trực tiếp đã bị vô hiệu hóa. Quy trình Chứng từ kho có phê duyệt chưa được khởi tạo cơ sở dữ liệu.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'code' => $tablesReady
                    ? 'inventory.legacy_direct_mutation_retired'
                    : 'inventory.document_workflow_not_initialized',
            ], $tablesReady ? 422 : 503);
        }

        return redirect()
            ->route($tablesReady ? 'admin.inventory-documents.create' : 'admin.inventory.index')
            ->with('error', $message);
    }

    /**
     * Đảm bảo nhân sự có quyền vận hành tồn kho (`null` = Super Admin toàn hệ thống, `list<int>` = phạm vi chi nhánh/kho).
     *
     * @return list<int>|null
     */
    private function ensureCanAccessCommerceInventory(Request $request): ?array
    {
        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());

        abort_unless(
            $accessibleBranchIds === null || $accessibleBranchIds !== [],
            403,
            'Bạn không có quyền truy cập chức năng quản lý kho hàng.',
        );

        return $accessibleBranchIds;
    }

    /**
     * Kiểm tra quyền thao tác biến động kho trên đúng `branch_id` được gửi lên (chống giả mạo ID kho).
     *
     * @param  list<int>|null  $accessibleBranchIds
     */
    private function resolveAuthorizedMutationBranchId(mixed $rawBranchId, ?array $accessibleBranchIds): ?int
    {
        if (! Schema::hasTable('inventory_lots') || ! Schema::hasTable('branches')) {
            return null;
        }

        $branchId = is_numeric($rawBranchId) && (int) $rawBranchId > 0 ? (int) $rawBranchId : null;

        abort_if(
            $branchId === null,
            422,
            'Vui lòng chọn kho/chi nhánh cụ thể để thực hiện biến động tồn kho.',
        );

        if ($accessibleBranchIds !== null && ! in_array($branchId, $accessibleBranchIds, true)) {
            abort(403, 'Bạn không có quyền thực hiện biến động tồn kho tại kho/chi nhánh này.');
        }

        return $branchId;
    }

    /**
     * Tạo nhãn hiển thị ngắn gọn cho phiên bản sách in trong thông báo phản hồi.
     */
    private function formatEditionDisplayName(BookEdition $edition): string
    {
        $bookTitle = trim((string) ($edition->book?->title ?? ''));
        $sku = trim((string) $edition->sku);

        if ($bookTitle !== '' && $sku !== '') {
            return sprintf('"%s" (SKU: %s)', $bookTitle, $sku);
        }

        if ($bookTitle !== '') {
            return sprintf('"%s"', $bookTitle);
        }

        return $sku !== '' ? sprintf('SKU %s', $sku) : sprintf('phiên bản #%d', $edition->id);
    }
}
