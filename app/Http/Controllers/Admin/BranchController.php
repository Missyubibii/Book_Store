<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListBranchesRequest;
use App\Http\Requests\Admin\StoreBranchRequest;
use App\Http\Requests\Admin\UpdateBranchRequest;
use App\Http\Requests\Admin\UpdateBranchStatusRequest;
use App\Models\Branch;
use App\Models\BranchRoleAssignment;
use App\Models\StockTransfer;
use App\Services\Audit\AuditLogQueryService;
use App\Services\Authorization\AuthorizationService;
use App\Services\Branches\BranchAdministrationService;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Staff\StaffAdministrationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Controller HTTP quản trị danh sách, tạo mới, cập nhật và trạng thái chi nhánh bán lẻ.
 *
 * Flow:
 * GET  /quan-tri/chi-nhanh                  (`admin.branches.index`)         -> index()
 * GET  /quan-tri/chi-nhanh/tao-moi          (`admin.branches.create`)        -> create()
 * POST /quan-tri/chi-nhanh                  (`admin.branches.store`)         -> store()
 * GET  /quan-tri/chi-nhanh/{branch}         (`admin.branches.show`)          -> show()
 * PATCH /quan-tri/chi-nhanh/{branch}        (`admin.branches.update`)        -> update()
 * PATCH /quan-tri/chi-nhanh/{branch}/trang-thai (`admin.branches.status.update`) -> updateStatus()
 */
class BranchController extends Controller
{
    public function __construct(
        private readonly BranchAdministrationService $branchAdmin,
        private readonly AuditLogQueryService $auditQuery,
        private readonly AuthorizationService $authorization,
        private readonly StaffAdministrationService $staffAdmin,
        private readonly WarehouseInventoryService $warehouseInventory,
        private readonly OrderInventoryService $orderInventory,
    ) {}

    public function index(ListBranchesRequest $request): View
    {
        Gate::authorize('viewAny', Branch::class);

        $actor = $request->user();
        $search = $request->searchTerm();
        $statusFilter = $request->statusFilter();

        $branches = $this->branchAdmin->paginateRetailBranches(
            actor: $actor,
            search: $search,
            status: $statusFilter,
            perPage: 12,
        );

        return view('admin.branches.index', [
            'branches' => $branches,
            'summary' => $this->branchAdmin->retailBranchSummary(),
            'centralWarehouse' => $this->branchAdmin->getCentralWarehouse(),
            'search' => $search ?? '',
            'statusFilter' => $statusFilter?->value ?? '',
            'statusOptions' => BranchStatus::cases(),
            'canCreateBranch' => $actor->can('create', Branch::class),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('create', Branch::class);

        return view('admin.branches.create', [
            'statusOptions' => BranchStatus::cases(),
            'centralWarehouse' => $this->branchAdmin->getCentralWarehouse(),
            'provinceOptions' => (array) config('vietnam_provinces', []),
        ]);
    }

    public function store(StoreBranchRequest $request): RedirectResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('create', Branch::class);

        try {
            $branch = $this->branchAdmin->createRetailBranch(
                actor: $request->user(),
                input: $request->validated(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            );
        } catch (DomainInvariantException $exception) {
            abort($exception->statusCode, $exception->getMessage());
        }

        return redirect()
            ->route('admin.branches.show', $branch)
            ->with('success', "Đã tạo mới chi nhánh bán lẻ {$branch->name} ({$branch->code}).");
    }

    public function show(Request $request, Branch $branch): View|RedirectResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('view', $branch);

        if ($branch->isCentralWarehouse()) {
            return redirect()
                ->route('admin.central-warehouse.show')
                ->with('info', 'Kho trung tâm Book_Store (CENTRAL_WH) được hiển thị tại chế độ chỉ đọc riêng.');
        }

        $actor = $request->user();
        $auditPage = $this->auditQuery->cursorPaginateForBranch($branch, null, 10, $actor);

        $branchAssignments = $branch->branchAssignments()
            ->with(['user.staffProfile'])
            ->orderByDesc('status')
            ->orderByDesc('is_primary')
            ->latest('assigned_at')
            ->get();

        $roleAssignmentsByUser = BranchRoleAssignment::query()
            ->with('role')
            ->where('branch_id', $branch->id)
            ->get()
            ->groupBy('user_id');

        $activeTab = trim((string) $request->query('tab', 'overview'));
        if (! in_array($activeTab, ['overview', 'inventory', 'replenishment', 'staff', 'audit'], true)) {
            $activeTab = 'overview';
        }

        $invSearch = trim((string) $request->query('inv_search', ''));
        $invStatus = trim((string) $request->query('inv_status', 'all'));
        if (! in_array($invStatus, ['all', 'out_of_stock', 'low_stock', 'in_stock'], true)) {
            $invStatus = 'all';
        }
        $invSort = trim((string) $request->query('inv_sort', 'stock_asc'));
        if (! in_array($invSort, ['stock_asc', 'stock_desc', 'updated_desc', 'title_asc'], true)) {
            $invSort = 'stock_asc';
        }

        $branchInventorySummary = $this->warehouseInventory->getBranchInventorySummary((int) $branch->id);
        $branchInventoryEditions = Schema::hasTable('book_editions')
            ? $this->orderInventory->paginatePhysicalEditions(
                filters: [
                    'branch_id' => (int) $branch->id,
                    'search' => $invSearch,
                    'stock_status' => $invStatus,
                    'sort' => $invSort,
                ],
                perPage: 10,
                pageName: 'inv_page',
            )
            : new \Illuminate\Pagination\LengthAwarePaginator([], 0, 10, 1, [
                'path' => $request->url(),
                'pageName' => 'inv_page',
            ]);

        $branchIncomingByEdition = $this->warehouseInventory->getCommittedIncomingUnitsByEdition(
            (int) $branch->id,
            $branchInventoryEditions->getCollection()->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
        );

        $branchTransfers = collect();
        if (Schema::hasTable('stock_transfers')) {
            $branchTransfers = StockTransfer::query()
                ->with(['sourceBranch:id,code,name', 'destinationBranch:id,code,name'])
                ->withCount('items')
                ->where(static function ($q) use ($branch): void {
                    $q->where('destination_branch_id', $branch->id)
                        ->orWhere('source_branch_id', $branch->id);
                })
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit(15)
                ->get();
        }

        $centralWarehouseId = $this->warehouseInventory->findActiveCentralWarehouseId();
        $isAssignedCentralWarehouse = $centralWarehouseId !== null
            && $actor->branchAssignments()
                ->where('branch_id', $centralWarehouseId)
                ->where('status', BranchAssignmentStatus::Active->value)
                ->exists();
        $canCreateTransfer = $branch->isActive()
            && $centralWarehouseId !== null
            && (
                $this->authorization->isEffectiveSuperAdmin($actor)
                || in_array((int) $branch->id, $this->authorization->managedRetailBranchIds($actor), true)
                || $isAssignedCentralWarehouse
            );

        $replenishmentThreshold = (int) ($branchInventorySummary['low_stock_threshold'] ?? 5);
        $replenishmentTarget = 20;
        $replenishmentCandidates = collect();

        if ($branch->isActive() && Schema::hasTable('inventory_lots')) {
            $needsReplenishPaginator = $this->orderInventory->paginatePhysicalEditions(
                filters: [
                    'branch_id' => (int) $branch->id,
                    'search' => '',
                    'stock_status' => 'all',
                    'sort' => 'stock_asc',
                ],
                perPage: 15,
                pageName: 'replenish_preview_page',
            );

            $candidateRows = $needsReplenishPaginator->getCollection()
                ->filter(static fn ($row): bool => (int) ($row->branch_available_qty ?? 0) <= $replenishmentThreshold)
                ->take(7)
                ->values();
            $candidateIds = $candidateRows->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            $candidateIncoming = $candidateIds !== []
                ? $this->warehouseInventory->getCommittedIncomingUnitsByEdition((int) $branch->id, $candidateIds)
                : [];

            $centralAvailableMap = [];
            if ($centralWarehouseId !== null && $candidateIds !== []) {
                $centralAvailableMap = \App\Models\InventoryLot::query()
                    ->where('branch_id', $centralWarehouseId)
                    ->whereIn('book_edition_id', $candidateIds)
                    ->where('remaining_quantity', '>', 0)
                    ->selectRaw('book_edition_id, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                    ->groupBy('book_edition_id')
                    ->pluck('available_qty', 'book_edition_id')
                    ->map(static fn ($qty): int => (int) $qty)
                    ->all();
            }

            $replenishmentCandidates = $candidateRows->map(static function ($row) use ($candidateIncoming, $centralAvailableMap, $replenishmentTarget): array {
                $editionId = (int) $row->id;
                $branchAvail = (int) ($row->branch_available_qty ?? 0);
                $incoming = (int) ($candidateIncoming[$editionId] ?? 0);
                $centralAvail = (int) ($centralAvailableMap[$editionId] ?? 0);
                $needed = max(0, $replenishmentTarget - $branchAvail - $incoming);
                $suggested = $centralAvail > 0 ? min($needed, $centralAvail) : $needed;

                return [
                    'edition' => $row,
                    'branch_available' => $branchAvail,
                    'central_available' => $centralAvail,
                    'incoming_qty' => $incoming,
                    'suggested_qty' => $suggested,
                ];
            });
        }

        return view('admin.branches.show', [
            'branch' => $branch,
            'statusOptions' => BranchStatus::cases(),
            'canUpdateBranch' => $actor->can('update', $branch),
            'branchAssignments' => $branchAssignments,
            'roleAssignmentsByUser' => $roleAssignmentsByUser,
            'canViewStaffDirectory' => $this->staffAdmin->canViewStaffDirectory($actor),
            'recentAudits' => $auditPage['items'],
            'nextAuditCursor' => $auditPage['next_cursor'],
            'hasMoreAudits' => $auditPage['has_more'],
            'canViewGlobalAuditLogs' => $this->authorization->isEffectiveSuperAdmin($actor),
            'activeTab' => $activeTab,
            'branchInventorySummary' => $branchInventorySummary,
            'branchInventoryEditions' => $branchInventoryEditions,
            'branchIncomingByEdition' => $branchIncomingByEdition,
            'branchTransfers' => $branchTransfers,
            'centralWarehouseId' => $centralWarehouseId,
            'canCreateTransfer' => $canCreateTransfer,
            'replenishmentCandidates' => $replenishmentCandidates,
            'invFilters' => [
                'inv_search' => $invSearch,
                'inv_status' => $invStatus,
                'inv_sort' => $invSort,
            ],
        ]);
    }

    /**
     * API tải thêm sự kiện nhật ký kiểm toán cho chi nhánh theo cơ chế phân trang con trỏ (cursor pagination).
     */
    public function auditLogs(Request $request, Branch $branch): JsonResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('view', $branch);

        $actor = $request->user();
        $cursor = $request->query('cursor');
        $perPage = max(5, min(50, (int) $request->query('per_page', 10)));

        $result = $this->auditQuery->cursorPaginateForBranch(
            branch: $branch,
            cursor: is_string($cursor) ? $cursor : null,
            perPage: $perPage,
            actor: $actor,
        );

        return response()->json([
            'data' => $result['formatted'],
            'next_cursor' => $result['next_cursor'],
            'has_more' => $result['has_more'],
        ]);
    }

    public function update(UpdateBranchRequest $request, Branch $branch): RedirectResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('update', $branch);

        try {
            $updated = $this->branchAdmin->updateRetailBranch(
                actor: $request->user(),
                branch: $branch,
                input: $request->validated(),
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            );
        } catch (DomainInvariantException $exception) {
            abort($exception->statusCode, $exception->getMessage());
        }

        return redirect()
            ->route('admin.branches.show', $updated)
            ->with('success', "Đã cập nhật thông tin chi nhánh {$updated->name} ({$updated->code}).");
    }

    public function updateStatus(UpdateBranchStatusRequest $request, Branch $branch): RedirectResponse
    {
        Gate::authorize('viewAny', Branch::class);
        Gate::authorize('update', $branch);

        $validated = $request->validated();
        $targetStatus = BranchStatus::from((string) $validated['status']);

        try {
            $updated = $this->branchAdmin->setRetailBranchStatus(
                actor: $request->user(),
                branch: $branch,
                targetStatus: $targetStatus,
                reason: $validated['reason'] ?? null,
                ipAddress: $request->ip(),
                userAgent: $request->userAgent(),
            );
        } catch (DomainInvariantException $exception) {
            abort($exception->statusCode, $exception->getMessage());
        }

        $actionLabel = $targetStatus === BranchStatus::Active
            ? 'kích hoạt hoạt động trở lại'
            : 'chuyển sang ngừng hoạt động';

        return redirect()
            ->route('admin.branches.show', $updated)
            ->with('success', "Đã {$actionLabel} chi nhánh {$updated->name} ({$updated->code}).");
    }
}
