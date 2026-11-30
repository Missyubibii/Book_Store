<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\StockTransferStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StockTransferRequest;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\StockTransfer;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\WarehouseInventoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        $this->ensureCanAccessCommerceTransfers($request);

        $branches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get();

        $editions = BookEdition::query()
            ->with('book:id,title')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('book_id')
            ->orderBy('id')
            ->get(['id', 'book_id', 'edition_label', 'sku', 'stock_quantity']);

        return view('admin.transfers.create', [
            'branches' => $branches,
            'retailBranches' => $branches->filter(static fn (Branch $b): bool => ! $b->isCentralWarehouse())->values(),
            'centralWarehouse' => $branches->first(static fn (Branch $b): bool => $b->isCentralWarehouse()),
            'editions' => $editions,
            'defaultLinkedOrderId' => $request->query('linked_order_id'),
        ]);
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
