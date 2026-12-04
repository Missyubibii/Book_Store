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
use App\Services\Suppliers\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
        private readonly SupplierService $supplierService,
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
        if (is_array($rawOldItems) && $rawOldItems !== []) {
            $initialRows = array_values(array_map(static fn (mixed $item): array => [
                'book_edition_id' => (string) (is_array($item) ? ($item['book_edition_id'] ?? '') : ''),
                'ordered_quantity' => is_array($item) && isset($item['ordered_quantity']) && $item['ordered_quantity'] !== ''
                    ? (int) $item['ordered_quantity']
                    : 10,
                'unit_cost_vnd' => is_array($item) && isset($item['unit_cost_vnd']) && $item['unit_cost_vnd'] !== ''
                    ? (int) $item['unit_cost_vnd']
                    : 50000,
            ], $rawOldItems));
        } else {
            $validPrintedIds = array_flip($printedEditions->pluck('id')->map(static fn ($id): int => (int) $id)->all());
            $requestedEditionIds = [];

            $singleEditionId = $request->query('edition_id');
            if (is_numeric($singleEditionId) && (int) $singleEditionId > 0) {
                $requestedEditionIds[] = (int) $singleEditionId;
            }

            $multipleEditionIds = $request->query('edition_ids');
            if (is_array($multipleEditionIds)) {
                foreach ($multipleEditionIds as $candidateId) {
                    if (is_numeric($candidateId) && (int) $candidateId > 0) {
                        $requestedEditionIds[] = (int) $candidateId;
                    }
                }
            }

            $preselectedIds = array_values(array_unique(array_filter(
                $requestedEditionIds,
                static fn (int $id): bool => isset($validPrintedIds[$id]),
            )));

            $initialRows = $preselectedIds !== []
                ? array_map(static fn (int $editionId): array => [
                    'book_edition_id' => (string) $editionId,
                    'ordered_quantity' => 10,
                    'unit_cost_vnd' => 50000,
                ], $preselectedIds)
                : [
                    ['book_edition_id' => '', 'ordered_quantity' => 10, 'unit_cost_vnd' => 50000],
                ];
        }

        $supplierOffersMap = [];
        foreach ($suppliers as $supplier) {
            $offerEntries = [];
            foreach ($supplier->offers as $offer) {
                if ((int) $offer->quoted_unit_cost_vnd <= 0) {
                    continue;
                }
                $offerEntries[(string) $offer->book_edition_id] = [
                    'unit_cost_vnd' => (int) $offer->quoted_unit_cost_vnd,
                    'declared_available_qty' => (int) $offer->declared_available_qty,
                    'lead_time_days' => $offer->lead_time_days !== null ? (int) $offer->lead_time_days : null,
                ];
            }
            $supplierOffersMap[(string) $supplier->id] = $offerEntries;
        }

        return view('admin.procurement.create', [
            'centralWarehouse' => $centralWarehouse,
            'suppliers' => $suppliers,
            'printedEditions' => $printedEditions,
            'initialRows' => $initialRows,
            'supplierOffersMap' => $supplierOffersMap,
        ]);
    }

    /**
     * API JSON so sánh xếp hạng báo giá của các Nhà cung cấp đang hoạt động cho một phiên bản sách in.
     *
     * Entry point: GET /quan-tri/nhap-hang/so-sanh-nha-cung-cap (`admin.procurement.supplier-comparison`)
     * Next step: ProcurementService::compareSuppliersForEdition() -> JSON cho hộp thoại so sánh Top-3 tăng tiến.
     */
    public function supplierComparison(Request $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);

        $validated = $request->validate([
            'book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'requested_qty' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'selected_supplier_id' => ['nullable', 'integer', 'min:1'],
            'offset' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ], [
            'book_edition_id.required' => 'Vui lòng chọn phiên bản sách cần so sánh nhà cung cấp.',
            'book_edition_id.exists' => 'Phiên bản sách không tồn tại.',
        ]);

        try {
            $comparison = $this->procurementService->compareSuppliersForEdition(
                editionId: (int) $validated['book_edition_id'],
                requestedQty: (int) ($validated['requested_qty'] ?? 1),
                selectedSupplierId: isset($validated['selected_supplier_id'])
                    ? (int) $validated['selected_supplier_id']
                    : null,
                offset: (int) ($validated['offset'] ?? 0),
                limit: (int) ($validated['limit'] ?? 3),
            );
        } catch (DomainInvariantException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json([
            'ok' => true,
            'data' => $comparison,
        ]);
    }

    /**
     * API JSON tạo nhanh Nhà cung cấp ngay trong màn hình lập Đơn đặt mua hàng mà không làm mất dòng đã nhập.
     *
     * Entry point: POST /quan-tri/nhap-hang/nha-cung-cap-nhanh (`admin.procurement.quick-supplier`)
     * Next step: SupplierService::createSupplier() (ghi AuditLog, KHÔNG tự tạo tài khoản cổng NCC) -> JSON 201.
     */
    public function storeQuickSupplier(Request $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:32', Rule::unique('suppliers', 'code')],
            'name' => ['required', 'string', 'max:180'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'tax_code' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'code.unique' => 'Mã nhà cung cấp này đã tồn tại trong hệ thống.',
            'code.max' => 'Mã nhà cung cấp không được vượt quá 32 ký tự.',
            'name.required' => 'Vui lòng nhập tên nhà cung cấp.',
            'name.max' => 'Tên nhà cung cấp không được vượt quá 180 ký tự.',
            'contact_email.email' => 'Địa chỉ email liên hệ không đúng định dạng.',
            'contact_phone.max' => 'Số điện thoại liên hệ không được vượt quá 30 ký tự.',
            'tax_code.max' => 'Mã số thuế không được vượt quá 40 ký tự.',
            'address.max' => 'Địa chỉ không được vượt quá 500 ký tự.',
        ]);

        try {
            $supplier = $this->supplierService->createSupplier(
                actor: $request->user(),
                data: array_merge($validated, [
                    'status' => SupplierStatus::Active->value,
                ]),
            );
        } catch (DomainInvariantException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json([
            'ok' => true,
            'message' => sprintf('Đã tạo nhanh nhà cung cấp %s (%s).', $supplier->name, $supplier->code),
            'supplier' => [
                'id' => (int) $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'label' => sprintf('%s (%s)', $supplier->name, $supplier->code),
            ],
        ], 201);
    }

    /**
     * Ghi nhận nhanh báo giá nhà cung cấp ngay trong hộp thoại so sánh giá trên màn hình lập PO.
     * Tái sử dụng `SupplierService::upsertOffer()` với nguồn `staff_recorded` (ghi lịch sử báo giá & AuditLog).
     *
     * Entry point: POST /quan-tri/nhap-hang/ghi-nhan-bao-gia (`admin.procurement.quick-offer`)
     */
    public function storeQuickOffer(Request $request): JsonResponse
    {
        Gate::authorize('manage', Supplier::class);

        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'quoted_unit_cost_vnd' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'declared_available_qty' => ['required', 'integer', 'min:0', 'max:1000000'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'supplier_id.required' => 'Vui lòng chọn nhà cung cấp.',
            'supplier_id.exists' => 'Nhà cung cấp được chọn không tồn tại.',
            'book_edition_id.required' => 'Vui lòng chọn phiên bản sách in.',
            'book_edition_id.exists' => 'Phiên bản sách được chọn không tồn tại.',
            'quoted_unit_cost_vnd.required' => 'Vui lòng nhập đơn giá nhập báo giá (VNĐ).',
            'quoted_unit_cost_vnd.min' => 'Đơn giá nhập báo giá phải lớn hơn hoặc bằng 0.',
            'declared_available_qty.required' => 'Vui lòng nhập số lượng khai báo tại nhà cung cấp.',
            'declared_available_qty.min' => 'Số lượng khai báo tại nhà cung cấp không được âm.',
        ]);

        $supplier = Supplier::query()->findOrFail((int) $validated['supplier_id']);

        try {
            $offer = $this->supplierService->upsertOffer(
                supplier: $supplier,
                actor: $request->user(),
                data: [
                    'book_edition_id' => (int) $validated['book_edition_id'],
                    'quoted_unit_cost_vnd' => (int) $validated['quoted_unit_cost_vnd'],
                    'declared_available_qty' => (int) $validated['declared_available_qty'],
                    'lead_time_days' => isset($validated['lead_time_days']) && $validated['lead_time_days'] !== ''
                        ? (int) $validated['lead_time_days']
                        : null,
                    'notes' => $validated['notes'] ?? null,
                    'is_active' => true,
                    'source_type' => 'staff_recorded',
                ],
            );
        } catch (DomainInvariantException $exception) {
            return response()->json([
                'ok' => false,
                'message' => $exception->getMessage(),
            ], $exception->statusCode);
        }

        return response()->json([
            'ok' => true,
            'message' => sprintf('Đã ghi nhận báo giá từ %s (%s đ).', $supplier->name, number_format((int) $offer->quoted_unit_cost_vnd, 0, ',', '.')),
            'offer' => [
                'id' => (int) $offer->id,
                'supplier_id' => (int) $offer->supplier_id,
                'book_edition_id' => (int) $offer->book_edition_id,
                'unit_cost_vnd' => (int) $offer->quoted_unit_cost_vnd,
                'declared_available_qty' => (int) $offer->declared_available_qty,
                'lead_time_days' => $offer->lead_time_days !== null ? (int) $offer->lead_time_days : null,
                'source_type' => 'staff_recorded',
            ],
        ], 201);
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
