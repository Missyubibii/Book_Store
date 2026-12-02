<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GoodsReceiptRequest;
use App\Http\Requests\Admin\PurchaseOrderRequest;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Procurement\ProcurementService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Điều phối HTTP mỏng cho quản trị Đơn đặt mua hàng (PO) và Phiếu nhập kho FIFO.
 *
 * Luồng xử lý:
 * Request -> PurchaseOrderController -> SupplierPolicy / FormRequest -> ProcurementService -> Blade View / Redirect
 */
class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly ProcurementService $procurementService,
    ) {}

    /**
     * Hiển thị danh sách đơn đặt mua hàng kèm 4 thẻ thống kê KPI thực tế và bộ lọc.
     *
     * Entry point: GET /quan-tri/thu-mua (`admin.procurement.index`)
     * Next step: Truy vấn tổng hợp PurchaseOrder + ProcurementService::paginatePurchaseOrders() -> `admin.procurement.index`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Supplier::class);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => trim((string) $request->query('status', '')),
            'supplier_id' => trim((string) $request->query('supplier_id', '')),
        ];

        $kpiRow = PurchaseOrder::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_supplier_count', [
                PurchaseOrderStatus::Submitted->value,
            ])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as receiving_ready_count', [
                PurchaseOrderStatus::SupplierConfirmed->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ])
            ->selectRaw('COALESCE(SUM(CASE WHEN status <> ? THEN total_amount_vnd ELSE 0 END), 0) as active_total_amount_vnd', [
                PurchaseOrderStatus::Cancelled->value,
            ])
            ->first();

        $kpiSummary = [
            'total_count' => (int) ($kpiRow?->total_count ?? 0),
            'pending_supplier_count' => (int) ($kpiRow?->pending_supplier_count ?? 0),
            'receiving_ready_count' => (int) ($kpiRow?->receiving_ready_count ?? 0),
            'total_amount_vnd' => (int) ($kpiRow?->active_total_amount_vnd ?? 0),
        ];

        return view('admin.procurement.index', [
            'purchaseOrders' => $this->procurementService->paginatePurchaseOrders($filters),
            'filters' => $filters,
            'kpiSummary' => $kpiSummary,
            'statusOptions' => PurchaseOrderStatus::cases(),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    /**
     * Hiển thị biểu mẫu lập Đơn đặt mua hàng mới về Kho trung tâm.
     *
     * Entry point: GET /quan-tri/thu-mua/tao-moi (`admin.procurement.create`)
     * Next step: Khôi phục `old('items')` thành `initialRows` cho Alpine `adminPurchaseOrderForm` -> `admin.procurement.create`
     */
    public function create(Request $request): View
    {
        Gate::authorize('manage', Supplier::class);

        $centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->where('status', BranchStatus::Active->value)
            ->first();

        $suppliers = Supplier::query()
            ->where('status', SupplierStatus::Active->value)
            ->with(['offers' => static fn ($query) => $query->where('is_active', true)])
            ->orderBy('name')
            ->get();

        $printedEditions = BookEdition::query()
            ->with('book:id,title')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('id')
            ->get();

        $rawOldItems = $request->old('items');
        $initialRows = is_array($rawOldItems) && $rawOldItems !== []
            ? array_values(array_map(static fn (mixed $item): array => [
                'book_edition_id' => (string) (is_array($item) ? ($item['book_edition_id'] ?? '') : ''),
                'ordered_quantity' => is_array($item) && isset($item['ordered_quantity']) && $item['ordered_quantity'] !== ''
                    ? (int) $item['ordered_quantity']
                    : 10,
                'unit_cost_vnd' => is_array($item) && isset($item['unit_cost_vnd']) && $item['unit_cost_vnd'] !== ''
                    ? (int) $item['unit_cost_vnd']
                    : 50000,
            ], $rawOldItems))
            : [
                ['book_edition_id' => '', 'ordered_quantity' => 10, 'unit_cost_vnd' => 50000],
            ];

        return view('admin.procurement.create', [
            'centralWarehouse' => $centralWarehouse,
            'suppliers' => $suppliers,
            'printedEditions' => $printedEditions,
            'initialRows' => $initialRows,
        ]);
    }

    /**
     * Tạo mới Đơn đặt mua hàng về Kho trung tâm.
     */
    public function store(PurchaseOrderRequest $request): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        try {
            $po = $this->procurementService->createPurchaseOrder(
                actor: $request->user(),
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.procurement.show', $po)
            ->with('success', sprintf('Đã tạo đơn đặt mua %s về Kho trung tâm.', $po->po_code));
    }

    /**
     * Hiển thị chi tiết Đơn đặt mua hàng, tiến độ nhập kho và các lô FIFO đã tạo.
     */
    public function show(PurchaseOrder $purchaseOrder): View
    {
        Gate::authorize('manage', Supplier::class);

        $purchaseOrder->load([
            'supplier',
            'warehouseBranch',
            'createdBy:id,name,email',
            'submittedBy:id,name,email',
            'supplierConfirmedBy:id,name,email',
            'cancelledBy:id,name,email',
            'items.bookEdition.book:id,title',
            'goodsReceipts.receivedBy:id,name,email',
            'goodsReceipts.inventoryLots',
        ]);

        return view('admin.procurement.show', [
            'purchaseOrder' => $purchaseOrder,
            'receiptIdempotencyKey' => (string) Str::uuid(),
        ]);
    }

    /**
     * Gửi đơn đặt mua từ Bản nháp sang Đã gửi nhà cung cấp.
     */
    public function submit(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        try {
            $po = $this->procurementService->submitPurchaseOrder($request->user(), $purchaseOrder);
        } catch (DomainInvariantException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.procurement.show', $po)
            ->with('success', sprintf('Đã gửi đơn đặt mua %s đến nhà cung cấp.', $po->po_code));
    }

    /**
     * Lập Phiếu nhập kho và tạo Lô tồn kho FIFO cho đơn đặt mua.
     */
    public function receive(GoodsReceiptRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        try {
            $receipt = $this->procurementService->receiveGoods(
                actor: $request->user(),
                po: $purchaseOrder,
                receivedItems: (array) $request->validated('items', []),
                idempotencyKey: $request->validated('idempotency_key'),
                notes: $request->validated('notes'),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.procurement.show', $purchaseOrder)
            ->with('success', sprintf(
                'Đã lập phiếu nhập kho %s (%d cuốn) và tạo lô tồn kho FIFO tại Kho trung tâm.',
                $receipt->receipt_code,
                $receipt->total_quantity_received,
            ));
    }

    /**
     * Hủy Đơn đặt mua hàng khi chưa phát sinh nhập kho.
     */
    public function cancel(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('manage', Supplier::class);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ], [
            'reason.max' => 'Lý do hủy không được vượt quá 500 ký tự.',
        ]);

        try {
            $po = $this->procurementService->cancelPurchaseOrder(
                actor: $request->user(),
                po: $purchaseOrder,
                reason: $validated['reason'] ?? null,
            );
        } catch (DomainInvariantException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.procurement.show', $po)
            ->with('success', sprintf('Đã hủy đơn đặt mua %s.', $po->po_code));
    }
}
