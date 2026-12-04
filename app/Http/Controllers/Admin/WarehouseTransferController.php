<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\StockTransferStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StockTransferRequest;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\StockTransfer;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Inventory\WarehouseInventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Điều phối HTTP cho quản trị Điều chuyển tồn kho nội bộ qua Kho trung tâm (Module 08).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> Admin\WarehouseTransferController -> WarehouseInventoryService -> Blade View / Redirect tiếng Việt.
 */
class WarehouseTransferController extends Controller
{
    public function __construct(
        private readonly WarehouseInventoryService $warehouseService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Danh sách phiếu điều chuyển nội bộ kèm bộ lọc trạng thái và tìm kiếm theo mã phiếu.
     *
     * Entry point: GET /quan-tri/dieu-chuyen-kho (`admin.transfers.index`)
     */
    public function index(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceTransfers($request);

        $status = trim((string) $request->query('status', ''));
        if ($status !== '' && ! in_array($status, StockTransferStatus::values(), true)) {
            $status = '';
        }

        $search = trim((string) $request->query('search', ''));

        $transfers = StockTransfer::query()
            ->with(['sourceBranch:id,name,code,type', 'destinationBranch:id,name,code,type', 'parentTransfer:id,transfer_code', 'linkedOrder:id,order_code', 'creator:id,name'])
            ->withCount('items')
            ->when($accessibleBranchIds !== null, static function ($query) use ($accessibleBranchIds): void {
                $query->where(static function ($nested) use ($accessibleBranchIds): void {
                    $nested->whereIn('source_branch_id', $accessibleBranchIds)
                        ->orWhereIn('destination_branch_id', $accessibleBranchIds);
                });
            })
            ->when($status !== '', static fn ($q) => $q->where('status', $status))
            ->when($search !== '', static fn ($q) => $q->where('transfer_code', 'like', '%'.$search.'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.transfers.index', [
            'transfers' => $transfers,
            'statuses' => StockTransferStatus::cases(),
            'filters' => [
                'status' => $status,
                'search' => $search,
            ],
            'inTransitUnits' => $this->warehouseService->getTotalInTransitUnits(),
        ]);
    }

    /**
     * Biểu mẫu tạo phiếu điều chuyển 1 chặng (qua Kho trung tâm) hoặc 2 chặng liên chi nhánh.
     *
     * Entry point: GET /quan-tri/dieu-chuyen-kho/tao-moi (`admin.transfers.create`)
     */
    public function create(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceTransfers($request);
        $hasNetworkScope = $accessibleBranchIds === null
            || $this->authorization->isEffectiveSuperAdmin($request->user())
            || $this->authorization->canAccessCentralWarehouse($request->user());

        $branches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $centralWarehouse = $branches->first(static fn (Branch $b): bool => $b->isCentralWarehouse());
        $retailBranches = $branches
            ->filter(static function (Branch $b) use ($hasNetworkScope, $accessibleBranchIds): bool {
                if ($b->isCentralWarehouse()) {
                    return false;
                }

                return $hasNetworkScope || in_array((int) $b->id, $accessibleBranchIds ?? [], true);
            })
            ->values();

        $editions = BookEdition::query()
            ->with('book')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('book_id')
            ->orderBy('id')
            ->get(['id', 'book_id', 'edition_label', 'sku', 'stock_quantity']);

        $editionCatalog = $editions->map(static fn (BookEdition $ed): array => [
            'id' => (int) $ed->id,
            'title' => $ed->book?->title ?? 'Tác phẩm #'.$ed->book_id,
            'edition_label' => (string) $ed->edition_label,
            'sku' => (string) $ed->sku,
            'cover_url' => $ed->book?->coverUrl(),
        ])->values()->all();

        $branchStockMap = [];
        if (Schema::hasTable('inventory_lots')) {
            $lotRows = InventoryLot::query()
                ->whereNotNull('branch_id')
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('branch_id, book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                ->groupBy('branch_id', 'book_edition_id')
                ->get();

            foreach ($lotRows as $row) {
                $qty = (int) ($row->available_qty ?? 0);
                if ($qty <= 0) {
                    continue;
                }
                $branchStockMap[(int) $row->branch_id][(int) $row->book_edition_id] = $qty;
            }
        }

        $centralId = $centralWarehouse !== null ? (int) $centralWarehouse->id : null;
        $canUseTwoLeg = $centralWarehouse !== null && $retailBranches->count() >= 2;
        $allowedRetailIds = $retailBranches->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $oldSourceRaw = $request->old('source_branch_id', $request->query('source_branch_id'));
        $oldDestRaw = $request->old('destination_branch_id', $request->query('destination_branch_id'));
        $oldSourceId = is_numeric($oldSourceRaw) && (int) $oldSourceRaw > 0 ? (int) $oldSourceRaw : null;
        $oldDestId = is_numeric($oldDestRaw) && (int) $oldDestRaw > 0 ? (int) $oldDestRaw : null;

        if ($oldSourceId !== null && $oldSourceId !== $centralId && ! in_array($oldSourceId, $allowedRetailIds, true)) {
            $oldSourceId = null;
        }
        if ($oldDestId !== null && $oldDestId !== $centralId && ! in_array($oldDestId, $allowedRetailIds, true)) {
            $oldDestId = null;
        }

        $oldMode = $request->old('transfer_mode', $request->query('transfer_mode'));
        if ($canUseTwoLeg && $oldMode === 'two_leg') {
            $initialMode = 'two_leg';
        } elseif ($canUseTwoLeg && $oldMode !== 'single' && $oldSourceId !== null && $oldDestId !== null && $oldSourceId !== $centralId && $oldDestId !== $centralId) {
            $initialMode = 'two_leg';
        } else {
            $initialMode = 'single';
        }

        $oldDirection = $request->old('transfer_direction', $request->query('transfer_direction'));
        if (in_array($oldDirection, ['central_to_branch', 'branch_to_central'], true)) {
            $initialDirection = $oldDirection;
        } elseif ($centralId !== null && $oldDestId === $centralId && $oldSourceId !== null && $oldSourceId !== $centralId) {
            $initialDirection = 'branch_to_central';
        } else {
            $initialDirection = 'central_to_branch';
        }

        $initialRetailBranchId = '';
        $initialTwoLegSourceId = '';
        $initialTwoLegDestId = '';

        if ($initialMode === 'two_leg') {
            if ($oldSourceId !== null && $oldSourceId !== $centralId) {
                $initialTwoLegSourceId = (string) $oldSourceId;
            }
            if ($oldDestId !== null && $oldDestId !== $centralId) {
                $initialTwoLegDestId = (string) $oldDestId;
            }
        } else {
            $candidateRetail = $initialDirection === 'branch_to_central' ? $oldSourceId : $oldDestId;
            if ($candidateRetail !== null && $candidateRetail !== $centralId) {
                $initialRetailBranchId = (string) $candidateRetail;
            }
        }

        $initialEffectiveSourceId = $initialMode === 'two_leg'
            ? $initialTwoLegSourceId
            : ($initialDirection === 'central_to_branch' ? (string) ($centralId ?? '') : $initialRetailBranchId);

        $initialEffectiveDestId = $initialMode === 'two_leg'
            ? $initialTwoLegDestId
            : ($initialDirection === 'central_to_branch' ? $initialRetailBranchId : (string) ($centralId ?? ''));

        $oldItems = $request->old('items');
        $initialSelectedItems = [];
        $editionsById = $editions->keyBy('id');
        if (is_array($oldItems)) {
            foreach ($oldItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $eid = (int) ($item['book_edition_id'] ?? 0);
                $qty = max(1, (int) ($item['quantity'] ?? 1));
                if ($eid <= 0) {
                    continue;
                }
                /** @var BookEdition|null $ed */
                $ed = $editionsById->get($eid);
                $sourceAvail = $initialEffectiveSourceId !== ''
                    ? (int) ($branchStockMap[(int) $initialEffectiveSourceId][$eid] ?? 0)
                    : 0;
                $destAvail = $initialEffectiveDestId !== ''
                    ? (int) ($branchStockMap[(int) $initialEffectiveDestId][$eid] ?? 0)
                    : 0;

                $initialSelectedItems[] = [
                    'book_edition_id' => $eid,
                    'quantity' => $qty,
                    'title' => $ed?->book?->title ?? 'Phiên bản #'.$eid,
                    'edition_label' => (string) ($ed?->edition_label ?? ''),
                    'sku' => (string) ($ed?->sku ?? ''),
                    'cover_url' => $ed?->book?->coverUrl(),
                    'source_available' => $sourceAvail,
                    'dest_available' => $destAvail,
                ];
            }
        } elseif (($preselectedEditionId = $request->integer('edition_id')) > 0 && $editionsById->has($preselectedEditionId)) {
            /** @var BookEdition $ed */
            $ed = $editionsById->get($preselectedEditionId);
            $sourceAvail = $initialEffectiveSourceId !== ''
                ? (int) ($branchStockMap[(int) $initialEffectiveSourceId][$preselectedEditionId] ?? 0)
                : 0;
            $destAvail = $initialEffectiveDestId !== ''
                ? (int) ($branchStockMap[(int) $initialEffectiveDestId][$preselectedEditionId] ?? 0)
                : 0;

            $initialSelectedItems[] = [
                'book_edition_id' => $preselectedEditionId,
                'quantity' => 1,
                'title' => $ed->book?->title ?? 'Phiên bản #'.$preselectedEditionId,
                'edition_label' => (string) $ed->edition_label,
                'sku' => (string) $ed->sku,
                'cover_url' => $ed->book?->coverUrl(),
                'source_available' => $sourceAvail,
                'dest_available' => $destAvail,
            ];
        }

        $categories = Schema::hasTable('book_categories')
            ? BookCategory::query()
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        $initialGridData = $this->buildInventoryGridPayload(
            sourceBranchId: $initialEffectiveSourceId !== '' ? (int) $initialEffectiveSourceId : null,
            destBranchId: $initialEffectiveDestId !== '' ? (int) $initialEffectiveDestId : null,
            search: '',
            filter: 'all',
            categoryId: null,
            lowStockThreshold: OrderInventoryService::LOW_STOCK_THRESHOLD,
            targetStock: 10,
            sort: 'dest_asc',
            view: 'grid',
            page: 1,
        );

        $transferFormConfig = [
            'initialMode' => $initialMode,
            'initialDirection' => $initialDirection,
            'centralBranchId' => $centralId !== null ? (string) $centralId : '',
            'centralBranchName' => $centralWarehouse?->name ?? 'Kho Trung tâm Book_Store',
            'centralBranchCode' => $centralWarehouse?->code ?? '',
            'canUseTwoLeg' => $canUseTwoLeg,
            'retailBranches' => $retailBranches->map(static fn (Branch $b): array => [
                'id' => (int) $b->id,
                'name' => (string) $b->name,
                'code' => (string) $b->code,
            ])->values()->all(),
            'initialRetailBranchId' => $initialRetailBranchId,
            'initialTwoLegSourceId' => $initialTwoLegSourceId,
            'initialTwoLegDestId' => $initialTwoLegDestId,
            'singleAction' => route('admin.transfers.store'),
            'twoLegAction' => route('admin.transfers.store-branch-to-branch'),
            'inventoryGridUrl' => route('admin.transfers.inventory-grid'),
            'defaultLowStockThreshold' => OrderInventoryService::LOW_STOCK_THRESHOLD,
            'defaultTargetStock' => 10,
            'initialSelectedItems' => $initialSelectedItems,
            'initialGridData' => $initialGridData,
        ];

        return view('admin.transfers.create', [
            'branches' => $branches,
            'retailBranches' => $retailBranches,
            'centralWarehouse' => $centralWarehouse,
            'categories' => $categories,
            'editions' => $editions,
            'editionCatalog' => $editionCatalog,
            'canUseTwoLeg' => $canUseTwoLeg,
            'initialMode' => $initialMode,
            'initialDirection' => $initialDirection,
            'initialRetailBranchId' => $initialRetailBranchId,
            'initialTwoLegSourceId' => $initialTwoLegSourceId,
            'initialTwoLegDestId' => $initialTwoLegDestId,
            'initialEffectiveSourceId' => $initialEffectiveSourceId,
            'initialEffectiveDestId' => $initialEffectiveDestId,
            'initialSelectedItems' => $initialSelectedItems,
            'initialGridData' => $initialGridData,
            'branchStockMap' => $branchStockMap,
            'transferFormConfig' => $transferFormConfig,
            'defaultLinkedOrderId' => $request->query('linked_order_id'),
        ]);
    }

    /**
     * API JSON phục vụ lưới so sánh tồn kho kho xuất ↔ kho nhận trên trang lập phiếu điều chuyển.
     *
     * Entry point: GET /quan-tri/dieu-chuyen/ton-kho (`admin.transfers.inventory-grid`)
     */
    public function inventoryGrid(Request $request): JsonResponse
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceTransfers($request);
        $hasNetworkScope = $accessibleBranchIds === null
            || $this->authorization->isEffectiveSuperAdmin($request->user())
            || $this->authorization->canAccessCentralWarehouse($request->user());

        $sourceRaw = $request->query('source_branch_id');
        $destRaw = $request->query('destination_branch_id');
        $sourceBranchId = is_numeric($sourceRaw) && (int) $sourceRaw > 0 ? (int) $sourceRaw : null;
        $destBranchId = is_numeric($destRaw) && (int) $destRaw > 0 ? (int) $destRaw : null;

        if (! $hasNetworkScope && $accessibleBranchIds !== null) {
            $centralId = $this->warehouseService->findActiveCentralWarehouseId();
            $allowed = array_values(array_unique(array_filter(array_merge($accessibleBranchIds, [$centralId]))));
            if ($sourceBranchId !== null && ! in_array($sourceBranchId, $allowed, true)) {
                abort(403, 'Bạn không có quyền truy vấn tồn kho của kho xuất này.');
            }
            if ($destBranchId !== null && ! in_array($destBranchId, $allowed, true)) {
                abort(403, 'Bạn không có quyền truy vấn tồn kho của kho nhận này.');
            }
        }

        $search = trim((string) $request->query('search', ''));
        $filter = trim((string) $request->query('filter', 'all'));
        if (! in_array($filter, ['all', 'out_of_stock', 'low_stock', 'in_stock', 'can_replenish'], true)) {
            $filter = 'all';
        }

        $categoryRaw = $request->query('category_id');
        $categoryId = is_numeric($categoryRaw) && (int) $categoryRaw > 0 ? (int) $categoryRaw : null;

        $lowStockThreshold = max(1, min(1000, (int) $request->query('low_stock_threshold', OrderInventoryService::LOW_STOCK_THRESHOLD)));
        $targetStock = max(1, min(10000, (int) $request->query('target_stock', 10)));

        $sort = trim((string) $request->query('sort', 'dest_asc'));
        if (! in_array($sort, ['dest_asc', 'dest_desc', 'source_desc', 'source_asc', 'title_asc', 'title_desc', 'shortage_desc'], true)) {
            $sort = 'dest_asc';
        }

        $view = trim((string) $request->query('view', 'grid'));
        if (! in_array($view, ['grid', 'table'], true)) {
            $view = 'grid';
        }

        $page = max(1, (int) $request->query('page', 1));

        return response()->json(
            $this->buildInventoryGridPayload(
                sourceBranchId: $sourceBranchId,
                destBranchId: $destBranchId,
                search: $search,
                filter: $filter,
                categoryId: $categoryId,
                lowStockThreshold: $lowStockThreshold,
                targetStock: $targetStock,
                sort: $sort,
                view: $view,
                page: $page,
            ),
        );
    }

    /**
     * Tạo phiếu điều chuyển 1 chặng (Kho trung tâm <-> Chi nhánh bán lẻ).
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho (`admin.transfers.store`)
     */
    public function store(StockTransferRequest $request): RedirectResponse
    {
        $this->ensureCanAccessCommerceTransfers($request);

        $sourceId = (int) $request->validated('source_branch_id');
        $destId = (int) $request->validated('destination_branch_id');
        abort_unless(
            $this->authorization->isEffectiveSuperAdmin($request->user())
                || $this->authorization->canAccessCentralWarehouse($request->user())
                || $this->authorization->canManageBranchCommerce($request->user(), $sourceId)
                || $this->authorization->canManageBranchCommerce($request->user(), $destId),
            403,
            'Bạn không có quyền tạo phiếu điều chuyển cho cặp kho/chi nhánh này.',
        );

        try {
            $transfer = $this->warehouseService->createTransfer(
                actor: $request->user(),
                sourceBranchId: $sourceId,
                destBranchId: $destId,
                items: $request->validated('items'),
                linkedOrderId: $request->validated('linked_order_id') !== null ? (int) $request->validated('linked_order_id') : null,
                parentTransferId: null,
                notes: $request->validated('notes'),
            );

            return redirect()
                ->route('admin.transfers.show', $transfer)
                ->with('success', sprintf('Đã tạo phiếu điều chuyển nội bộ %s thành công.', $transfer->transfer_code));
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Tạo chuỗi 2 phiếu điều chuyển liên kết giữa 2 chi nhánh bán lẻ đi qua Kho trung tâm.
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho/lien-chi-nhanh (`admin.transfers.store-branch-to-branch`)
     */
    public function storeBranchToBranch(StockTransferRequest $request): RedirectResponse
    {
        $this->ensureCanAccessCommerceTransfers($request);

        $sourceId = (int) $request->validated('source_branch_id');
        $destId = (int) $request->validated('destination_branch_id');
        abort_unless(
            $this->authorization->isEffectiveSuperAdmin($request->user())
                || $this->authorization->canAccessCentralWarehouse($request->user())
                || $this->authorization->canManageBranchCommerce($request->user(), $sourceId)
                || $this->authorization->canManageBranchCommerce($request->user(), $destId),
            403,
            'Bạn không có quyền tạo chuỗi điều chuyển cho cặp chi nhánh này.',
        );

        try {
            $result = $this->warehouseService->createLinkedBranchToBranchTransfer(
                actor: $request->user(),
                sourceRetailBranchId: $sourceId,
                destRetailBranchId: $destId,
                items: $request->validated('items'),
                linkedOrderId: $request->validated('linked_order_id') !== null ? (int) $request->validated('linked_order_id') : null,
                notes: $request->validated('notes'),
            );

            return redirect()
                ->route('admin.transfers.show', $result['leg1'])
                ->with(
                    'success',
                    sprintf(
                        'Đã tạo chuỗi điều chuyển 2 chặng qua Kho trung tâm: Chặng 1 (%s) và Chặng 2 (%s).',
                        $result['leg1']->transfer_code,
                        $result['leg2']->transfer_code,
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
     * Chi tiết một phiếu điều chuyển nội bộ, danh sách dòng sách và phân bổ lô FIFO.
     *
     * Entry point: GET /quan-tri/dieu-chuyen-kho/{transfer} (`admin.transfers.show`)
     */
    public function show(Request $request, StockTransfer $transfer): View
    {
        abort_unless(
            $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->source_branch_id)
                || $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->destination_branch_id),
            403,
            'Bạn không có quyền xem phiếu điều chuyển không thuộc kho/chi nhánh của mình.',
        );

        $transfer->load([
            'sourceBranch',
            'destinationBranch',
            'parentTransfer',
            'childTransfers.destinationBranch',
            'linkedOrder',
            'items.bookEdition.book',
            'lotAllocations.sourceLot',
            'lotAllocations.destinationLot',
            'lotAllocations.bookEdition.book',
            'creator',
            'approver',
            'dispatcher',
            'receiver',
            'canceller',
        ]);

        return view('admin.transfers.show', [
            'transfer' => $transfer,
        ]);
    }

    /**
     * Phê duyệt phiếu điều chuyển (`draft` -> `approved`).
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho/{transfer}/phe-duyet (`admin.transfers.approve`)
     */
    public function approve(Request $request, StockTransfer $transfer): RedirectResponse
    {
        abort_unless(
            $this->authorization->isEffectiveSuperAdmin($request->user())
                || $this->authorization->canAccessCentralWarehouse($request->user())
                || $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->source_branch_id),
            403,
            'Bạn không có quyền phê duyệt phiếu điều chuyển này.',
        );

        try {
            $updated = $this->warehouseService->approveTransfer($request->user(), $transfer);

            return redirect()
                ->route('admin.transfers.show', $updated)
                ->with('success', sprintf('Đã phê duyệt phiếu điều chuyển %s.', $updated->transfer_code));
        } catch (DomainInvariantException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }
    }

    /**
     * Xuất kho phiếu điều chuyển (`approved` -> `in_transit`), trừ lô FIFO tại kho xuất.
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho/{transfer}/xuat-kho (`admin.transfers.dispatch`)
     */
    public function dispatch(Request $request, StockTransfer $transfer): RedirectResponse
    {
        abort_unless(
            $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->source_branch_id),
            403,
            'Bạn chỉ được xuất kho cho các phiếu điều chuyển xuất phát từ kho/chi nhánh thuộc phạm vi quản lý.',
        );

        try {
            $idempotencyKey = is_string($request->input('idempotency_key')) ? $request->input('idempotency_key') : null;
            $updated = $this->warehouseService->dispatchTransfer($request->user(), $transfer, $idempotencyKey);

            return redirect()
                ->route('admin.transfers.show', $updated)
                ->with('success', sprintf('Đã xuất kho phiếu điều chuyển %s. Hàng hiện đang ở trạng thái Đang vận chuyển.', $updated->transfer_code));
        } catch (DomainInvariantException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }
    }

    /**
     * Xác nhận nhận hàng tại kho đích (`in_transit` -> `received`), tạo lô FIFO mới tại kho đích.
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho/{transfer}/nhan-hang (`admin.transfers.receive`)
     */
    public function receive(Request $request, StockTransfer $transfer): RedirectResponse
    {
        abort_unless(
            $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->destination_branch_id),
            403,
            'Bạn chỉ được xác nhận nhận hàng cho các phiếu điều chuyển đến kho/chi nhánh thuộc phạm vi quản lý.',
        );

        try {
            $idempotencyKey = is_string($request->input('idempotency_key')) ? $request->input('idempotency_key') : null;
            $updated = $this->warehouseService->receiveTransfer($request->user(), $transfer, null, $idempotencyKey);

            return redirect()
                ->route('admin.transfers.show', $updated)
                ->with('success', sprintf('Đã xác nhận nhận đủ hàng cho phiếu điều chuyển %s vào kho đích.', $updated->transfer_code));
        } catch (DomainInvariantException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }
    }

    /**
     * Hủy phiếu điều chuyển (`draft`/`approved` -> `cancelled`).
     *
     * Entry point: POST /quan-tri/dieu-chuyen-kho/{transfer}/huy (`admin.transfers.cancel`)
     */
    public function cancel(Request $request, StockTransfer $transfer): RedirectResponse
    {
        abort_unless(
            $this->authorization->isEffectiveSuperAdmin($request->user())
                || $this->authorization->canAccessCentralWarehouse($request->user())
                || ($transfer->status === StockTransferStatus::Draft && $this->authorization->canManageBranchCommerce($request->user(), (int) $transfer->source_branch_id)),
            403,
            'Bạn không có quyền hủy phiếu điều chuyển này.',
        );

        try {
            $reason = is_string($request->input('reason')) ? $request->input('reason') : null;
            $updated = $this->warehouseService->cancelTransfer($request->user(), $transfer, $reason);

            return redirect()
                ->route('admin.transfers.show', $updated)
                ->with('success', sprintf('Đã hủy phiếu điều chuyển %s.', $updated->transfer_code));
        } catch (DomainInvariantException $exception) {
            return redirect()->back()->with('error', $exception->getMessage());
        }
    }

    /**
     * Tổng hợp dữ liệu lưới tồn kho kho xuất ↔ kho nhận, tìm kiếm tiếng Việt có/không dấu,
     * lọc trạng thái tồn, tính hàng đang nhập về (không đếm trùng 2 chặng) và gợi ý bổ sung tất định.
     *
     * @return array{
     *     meta: array<string, mixed>,
     *     items: list<array<string, mixed>>,
     *     replenish_suggestions: list<array<string, mixed>>
     * }
     */
    private function buildInventoryGridPayload(
        ?int $sourceBranchId,
        ?int $destBranchId,
        string $search,
        string $filter,
        ?int $categoryId,
        int $lowStockThreshold,
        int $targetStock,
        string $sort,
        string $view,
        int $page,
    ): array {
        $perPage = $view === 'table' ? 7 : 12;

        $editionsQuery = BookEdition::query()
            ->with(['book.authors:id,name', 'book.categories:id,name'])
            ->where('format', BookFormat::Printed->value);

        if ($categoryId !== null && Schema::hasTable('book_category')) {
            $editionsQuery->whereHas('book.categories', static fn ($q) => $q->where('book_categories.id', $categoryId));
        }

        $editions = $editionsQuery
            ->orderBy('book_id')
            ->orderBy('id')
            ->get(['id', 'book_id', 'edition_label', 'sku', 'isbn', 'stock_quantity']);

        $sourceStats = [];
        $destStats = [];

        if (Schema::hasTable('inventory_lots') && $editions->isNotEmpty()) {
            $branchIds = array_values(array_unique(array_filter([$sourceBranchId, $destBranchId])));
            if ($branchIds !== []) {
                $lotRows = InventoryLot::query()
                    ->whereIn('branch_id', $branchIds)
                    ->where('remaining_quantity', '>', 0)
                    ->selectRaw(
                        'branch_id, book_edition_id, '
                        .'COALESCE(SUM(remaining_quantity), 0) as on_hand_qty, '
                        .'COALESCE(SUM(reserved_quantity), 0) as reserved_qty, '
                        .'COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty'
                    )
                    ->groupBy('branch_id', 'book_edition_id')
                    ->get();

                foreach ($lotRows as $row) {
                    $bid = (int) $row->branch_id;
                    $eid = (int) $row->book_edition_id;
                    $entry = [
                        'on_hand' => (int) ($row->on_hand_qty ?? 0),
                        'reserved' => (int) ($row->reserved_qty ?? 0),
                        'available' => (int) ($row->available_qty ?? 0),
                    ];
                    if ($sourceBranchId !== null && $bid === $sourceBranchId) {
                        $sourceStats[$eid] = $entry;
                    }
                    if ($destBranchId !== null && $bid === $destBranchId) {
                        $destStats[$eid] = $entry;
                    }
                }
            }
        }

        $incomingByEdition = $destBranchId !== null
            ? $this->warehouseService->getCommittedIncomingUnitsByEdition($destBranchId)
            : [];

        $needleLower = mb_strtolower($search, 'UTF-8');
        $needleAscii = $search !== '' ? strtolower(Str::ascii($search)) : '';

        $records = [];
        foreach ($editions as $edition) {
            $eid = (int) $edition->id;
            $book = $edition->book;
            $title = (string) ($book?->title ?? 'Tác phẩm #'.$edition->book_id);
            $authors = $book && $book->authors->isNotEmpty()
                ? $book->authors->pluck('name')->implode(', ')
                : '';
            $editionLabel = (string) $edition->edition_label;
            $sku = (string) $edition->sku;
            $isbn = (string) ($edition->isbn ?? '');

            if ($search !== '') {
                $haystack = $title.' '.$authors.' '.$editionLabel.' '.$sku.' '.$isbn;
                $haystackLower = mb_strtolower($haystack, 'UTF-8');
                $haystackAscii = strtolower(Str::ascii($haystack));
                if (
                    ! str_contains($haystackLower, $needleLower)
                    && ($needleAscii === '' || ! str_contains($haystackAscii, $needleAscii))
                ) {
                    continue;
                }
            }

            $sourceAvail = (int) ($sourceStats[$eid]['available'] ?? 0);
            $destAvail = (int) ($destStats[$eid]['available'] ?? 0);
            $destOnHand = (int) ($destStats[$eid]['on_hand'] ?? 0);
            $destReserved = (int) ($destStats[$eid]['reserved'] ?? 0);
            $committedIncoming = (int) ($incomingByEdition[$eid] ?? 0);

            $destStatus = match (true) {
                $destAvail <= 0 => 'out_of_stock',
                $destAvail <= $lowStockThreshold => 'low_stock',
                default => 'in_stock',
            };
            $destStatusLabel = match ($destStatus) {
                'out_of_stock' => 'Hết hàng',
                'low_stock' => 'Sắp hết',
                default => 'Còn hàng',
            };

            $shortage = max(0, $targetStock - $destAvail - $committedIncoming);
            $suggestedQty = min($sourceAvail, $shortage);

            $passesFilter = match ($filter) {
                'out_of_stock' => $destAvail <= 0,
                'low_stock' => $destAvail > 0 && $destAvail <= $lowStockThreshold,
                'in_stock' => $destAvail > $lowStockThreshold,
                'can_replenish' => $suggestedQty > 0,
                default => true,
            };

            if (! $passesFilter) {
                continue;
            }

            $records[] = [
                'id' => $eid,
                'book_id' => (int) $edition->book_id,
                'title' => $title,
                'authors' => $authors,
                'edition_label' => $editionLabel,
                'sku' => $sku,
                'isbn' => $isbn,
                'cover_url' => $book?->coverUrl(),
                'source_available' => $sourceAvail,
                'dest_available' => $destAvail,
                'dest_on_hand' => $destOnHand,
                'dest_reserved' => $destReserved,
                'committed_incoming' => $committedIncoming,
                'dest_status' => $destStatus,
                'dest_status_label' => $destStatusLabel,
                'shortage' => $shortage,
                'suggested_qty' => $suggestedQty,
                'title_sort' => mb_strtolower($title, 'UTF-8'),
            ];
        }

        usort($records, static function (array $a, array $b) use ($sort): int {
            $cmp = match ($sort) {
                'dest_desc' => $b['dest_available'] <=> $a['dest_available'],
                'source_desc' => $b['source_available'] <=> $a['source_available'],
                'source_asc' => $a['source_available'] <=> $b['source_available'],
                'title_asc' => strcmp($a['title_sort'], $b['title_sort']),
                'title_desc' => strcmp($b['title_sort'], $a['title_sort']),
                'shortage_desc' => ($b['suggested_qty'] <=> $a['suggested_qty']) ?: ($b['shortage'] <=> $a['shortage']),
                default => ($a['dest_available'] <=> $b['dest_available']) ?: ($b['source_available'] <=> $a['source_available']),
            };

            return $cmp !== 0 ? $cmp : ($a['id'] <=> $b['id']);
        });

        $replenishSuggestions = [];
        foreach ($records as $rec) {
            if ($rec['suggested_qty'] > 0) {
                $replenishSuggestions[] = [
                    'book_edition_id' => $rec['id'],
                    'quantity' => $rec['suggested_qty'],
                    'title' => $rec['title'],
                    'edition_label' => $rec['edition_label'],
                    'sku' => $rec['sku'],
                    'cover_url' => $rec['cover_url'],
                    'source_available' => $rec['source_available'],
                    'dest_available' => $rec['dest_available'],
                ];
                if (count($replenishSuggestions) >= 200) {
                    break;
                }
            }
        }

        $total = count($records);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $currentPage = min($page, $lastPage);
        $offset = ($currentPage - 1) * $perPage;
        $pageItems = array_map(
            static function (array $rec): array {
                unset($rec['title_sort']);

                return $rec;
            },
            array_slice($records, $offset, $perPage),
        );

        return [
            'meta' => [
                'page' => $currentPage,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'view' => $view,
                'low_stock_threshold' => $lowStockThreshold,
                'target_stock' => $targetStock,
                'source_branch_id' => $sourceBranchId,
                'destination_branch_id' => $destBranchId,
                'suggestions_count' => count($replenishSuggestions),
            ],
            'items' => array_values($pageItems),
            'replenish_suggestions' => $replenishSuggestions,
        ];
    }

    /**
     * Kiểm tra quyền truy cập phân hệ điều chuyển tồn kho và trả về phạm vi chi nhánh/kho (`null` = toàn hệ thống).
     *
     * @return list<int>|null
     */
    private function ensureCanAccessCommerceTransfers(Request $request): ?array
    {
        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());

        abort_unless(
            $accessibleBranchIds === null || $accessibleBranchIds !== [],
            403,
            'Bạn không có quyền truy cập chức năng điều chuyển tồn kho.',
        );

        return $accessibleBranchIds;
    }
}
