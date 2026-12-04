<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\InventoryDocumentStatus;
use App\Enums\InventoryDocumentType;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryDocument;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\InventoryDocumentService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Điều phối HTTP mỏng cho phân hệ Chứng từ kho đặc biệt có kiểm soát phê duyệt (Maker-Checker)
 * và ghi sổ kho đúng một lần (Exactly-Once Posting).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\InventoryDocumentController -> AuthorizationService + InventoryDocumentService
 * -> Blade View (`admin.inventory-documents.{index,create,show}`) hoặc Redirect kèm thông báo tiếng Việt.
 */
class InventoryDocumentController extends Controller
{
    public function __construct(
        private readonly InventoryDocumentService $documentService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Danh sách chứng từ kho đặc biệt theo phạm vi kho được phân quyền.
     *
     * Entry point: GET /quan-tri/chung-tu-kho (`admin.inventory-documents.index`)
     */
    public function index(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceInventory($request);

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('id', $accessibleBranchIds))
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $status = trim((string) $request->query('status', ''));
        if ($status !== '' && InventoryDocumentStatus::tryFrom($status) === null) {
            $status = '';
        }

        $documentType = trim((string) $request->query('document_type', ''));
        if ($documentType !== '' && InventoryDocumentType::tryFrom($documentType) === null) {
            $documentType = '';
        }

        $rawBranchId = trim((string) $request->query('branch_id', ''));
        $branchId = is_numeric($rawBranchId) && (int) $rawBranchId > 0 ? (int) $rawBranchId : null;
        if ($branchId !== null && $accessibleBranchIds !== null && ! in_array($branchId, $accessibleBranchIds, true)) {
            abort(403, 'Bạn không có quyền xem chứng từ của chi nhánh/kho này.');
        }

        $search = trim((string) $request->query('search', ''));

        $filters = [
            'status' => $status,
            'document_type' => $documentType,
            'branch_id' => $branchId,
            'search' => $search,
        ];

        $tablesReady = $this->documentService->isAvailable();
        $documents = $tablesReady
            ? InventoryDocument::query()
                ->with(['branch:id,code,name,type', 'creator:id,name', 'approver:id,name', 'poster:id,name'])
                ->withCount('lines')
                ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('branch_id', $accessibleBranchIds))
                ->when($status !== '', static fn ($q) => $q->where('status', $status))
                ->when($documentType !== '', static fn ($q) => $q->where('document_type', $documentType))
                ->when($branchId !== null, static fn ($q) => $q->where('branch_id', $branchId))
                ->when($search !== '', static function ($q) use ($search): void {
                    $like = '%'.$search.'%';
                    $q->where(static function ($nested) use ($like): void {
                        $nested->where('document_code', 'like', $like)
                            ->orWhere('reference_code', 'like', $like)
                            ->orWhere('reason', 'like', $like);
                    });
                })
                ->orderByDesc('id')
                ->paginate(15)
                ->withQueryString()
            : null;

        return view('admin.inventory.documents.index', [
            'documents' => $documents,
            'tablesReady' => $tablesReady,
            'activeBranches' => $activeBranches,
            'filters' => $filters,
            'documentTypes' => InventoryDocumentType::cases(),
            'documentStatuses' => InventoryDocumentStatus::cases(),
        ]);
    }

    /**
     * Biểu mẫu lập chứng từ kho đặc biệt mới.
     *
     * Entry point: GET /quan-tri/chung-tu-kho/tao-moi (`admin.inventory-documents.create`)
     */
    public function create(Request $request): View
    {
        $accessibleBranchIds = $this->ensureCanAccessCommerceInventory($request);

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('id', $accessibleBranchIds))
            ->orderByRaw("CASE WHEN type = 'central_warehouse' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $physicalEditionOptions = BookEdition::query()
            ->with(['book:id,title'])
            ->where('format', BookFormat::Printed->value)
            ->orderBy('book_id')
            ->orderBy('id')
            ->get(['id', 'book_id', 'edition_label', 'sku', 'stock_quantity', 'price_vnd']);

        $rawType = trim((string) $request->query('type', ''));
        $preselectedType = InventoryDocumentType::tryFrom($rawType)?->value ?? InventoryDocumentType::ExceptionalReceipt->value;

        $editionBranchBalances = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('inventory_lots')) {
            $balanceRows = \App\Models\InventoryLot::query()
                ->whereNotNull('branch_id')
                ->when($accessibleBranchIds !== null, static fn ($q) => $q->whereIn('branch_id', $accessibleBranchIds))
                ->where('remaining_quantity', '>', 0)
                ->selectRaw('book_edition_id, branch_id, COALESCE(SUM(remaining_quantity), 0) as physical_qty, COALESCE(SUM(reserved_quantity), 0) as reserved_qty, COALESCE(SUM(CASE WHEN remaining_quantity > reserved_quantity THEN remaining_quantity - reserved_quantity ELSE 0 END), 0) as available_qty')
                ->groupBy('book_edition_id', 'branch_id')
                ->get();

            foreach ($balanceRows as $row) {
                $editionBranchBalances[(int) $row->book_edition_id][(int) $row->branch_id] = [
                    'physical' => (int) $row->physical_qty,
                    'reserved' => (int) $row->reserved_qty,
                    'available' => (int) $row->available_qty,
                ];
            }
        }

        return view('admin.inventory.documents.create', [
            'tablesReady' => $this->documentService->isAvailable(),
            'activeBranches' => $activeBranches,
            'physicalEditionOptions' => $physicalEditionOptions,
            'editionBranchBalances' => $editionBranchBalances,
            'documentTypes' => InventoryDocumentType::cases(),
            'preselectedType' => $preselectedType,
            'preselectedBranchId' => is_numeric($request->query('branch_id')) ? (int) $request->query('branch_id') : null,
            'preselectedEditionId' => is_numeric($request->query('edition_id')) ? (int) $request->query('edition_id') : null,
        ]);
    }

    /**
     * Lưu chứng từ kho mới ở trạng thái Phiếu nháp (hoặc gửi duyệt ngay).
     *
     * Entry point: POST /quan-tri/chung-tu-kho (`admin.inventory-documents.store`)
     * Next step: InventoryDocumentService::createDocument
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $submitImmediately = $request->boolean('submit_immediately')
                || $request->input('action_mode') === 'submit';

            $document = $this->documentService->createDocument(
                actor: $request->user(),
                data: $request->all(),
                submitImmediately: $submitImmediately,
            );

            $message = $document->status === InventoryDocumentStatus::PendingApproval
                ? sprintf('Đã lập và gửi phê duyệt chứng từ %s. Tồn kho chưa thay đổi cho đến khi được phê duyệt và ghi sổ.', $document->document_code)
                : sprintf('Đã lưu phiếu nháp chứng từ %s. Tồn kho chưa thay đổi.', $document->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $document, 'message' => $message], 201);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $document)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * Chi tiết chứng từ kho đặc biệt, lịch sử phê duyệt và các thao tác chuyển trạng thái.
     *
     * Entry point: GET /quan-tri/chung-tu-kho/{document} (`admin.inventory-documents.show`)
     */
    public function show(Request $request, InventoryDocument $document): View
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $this->documentService->assertActorAuthorizedForBranch($request->user(), (int) $document->branch_id);
        } catch (DomainInvariantException $exception) {
            abort($exception->statusCode, $exception->getMessage());
        }

        $document->load([
            'branch:id,code,name,type',
            'lines.bookEdition.book:id,title',
            'lines.inventoryMovement',
            'lines.inventoryLot',
            'creator:id,name',
            'approver:id,name',
            'rejector:id,name',
            'poster:id,name',
            'canceller:id,name',
        ]);

        $actorId = (int) $request->user()->id;
        $isMaker = (int) $document->created_by === $actorId;

        return view('admin.inventory.documents.show', [
            'document' => $document,
            'isMaker' => $isMaker,
            'canSubmit' => $document->status === InventoryDocumentStatus::Draft,
            'canApprove' => $document->status === InventoryDocumentStatus::PendingApproval && ! $isMaker,
            'canReject' => $document->status === InventoryDocumentStatus::PendingApproval && ! $isMaker,
            'canPost' => $document->status === InventoryDocumentStatus::Approved,
            'canCancel' => in_array($document->status, [
                InventoryDocumentStatus::Draft,
                InventoryDocumentStatus::PendingApproval,
                InventoryDocumentStatus::Approved,
            ], true),
        ]);
    }

    /**
     * Gửi chứng từ nháp lên trạng thái Chờ phê duyệt.
     *
     * Entry point: POST /quan-tri/chung-tu-kho/{document}/gui-duyet (`admin.inventory-documents.submit`)
     */
    public function submit(Request $request, InventoryDocument $document): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $updated = $this->documentService->submitForApproval($document, $request->user());
            $message = sprintf('Đã gửi chứng từ %s lên trạng thái Chờ phê duyệt.', $updated->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $updated, 'message' => $message]);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $updated)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * Phê duyệt chứng từ kho theo nguyên tắc Maker-Checker nghiêm ngặt.
     *
     * Entry point: POST /quan-tri/chung-tu-kho/{document}/phe-duyet (`admin.inventory-documents.approve`)
     */
    public function approve(Request $request, InventoryDocument $document): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $updated = $this->documentService->approveDocument($document, $request->user());
            $message = sprintf('Đã phê duyệt chứng từ %s. Chứng từ sẵn sàng để ghi sổ kho.', $updated->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $updated, 'message' => $message]);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $updated)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * Từ chối chứng từ kho đang chờ phê duyệt.
     *
     * Entry point: POST /quan-tri/chung-tu-kho/{document}/tu-choi (`admin.inventory-documents.reject`)
     */
    public function reject(Request $request, InventoryDocument $document): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $updated = $this->documentService->rejectDocument(
                document: $document,
                actor: $request->user(),
                reason: (string) $request->input('rejection_reason', ''),
            );
            $message = sprintf('Đã từ chối chứng từ %s.', $updated->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $updated, 'message' => $message]);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $updated)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * Ghi sổ kho đúng một lần cho chứng từ đã được phê duyệt.
     *
     * Entry point: POST /quan-tri/chung-tu-kho/{document}/ghi-so (`admin.inventory-documents.post`)
     */
    public function post(Request $request, InventoryDocument $document): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $updated = $this->documentService->postDocument($document, $request->user());
            $message = sprintf('Đã ghi sổ kho thành công chứng từ %s. Tồn kho và sổ cái đã được cập nhật.', $updated->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $updated, 'message' => $message]);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $updated)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * Hủy chứng từ chưa ghi sổ.
     *
     * Entry point: POST /quan-tri/chung-tu-kho/{document}/huy (`admin.inventory-documents.cancel`)
     */
    public function cancel(Request $request, InventoryDocument $document): RedirectResponse|JsonResponse
    {
        $this->ensureCanAccessCommerceInventory($request);

        try {
            $updated = $this->documentService->cancelDocument($document, $request->user());
            $message = sprintf('Đã hủy chứng từ %s.', $updated->document_code);

            if ($request->expectsJson()) {
                return response()->json(['document' => $updated, 'message' => $message]);
            }

            return redirect()
                ->route('admin.inventory-documents.show', $updated)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return $this->handleInvariantException($request, $exception);
        }
    }

    /**
     * @return list<int>|null
     */
    private function ensureCanAccessCommerceInventory(Request $request): ?array
    {
        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());

        abort_unless(
            $accessibleBranchIds === null || $accessibleBranchIds !== [],
            403,
            'Bạn không có quyền truy cập chức năng chứng từ kho.',
        );

        return $accessibleBranchIds;
    }

    private function handleInvariantException(Request $request, DomainInvariantException $exception): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $exception->getMessage(),
                'code' => $exception->invariantCode,
            ], $exception->statusCode);
        }

        if ($exception->statusCode === 403) {
            abort(403, $exception->getMessage());
        }

        return redirect()
            ->back()
            ->withInput()
            ->with('error', $exception->getMessage());
    }
}
