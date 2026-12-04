<?php

declare(strict_types=1);

namespace App\Http\Controllers\Supplier;

use App\Enums\BookFormat;
use App\Enums\PurchaseOrderStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupplierOfferRequest;
use App\Models\BookEdition;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Procurement\ProcurementService;
use App\Services\Suppliers\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * Cổng Nhà cung cấp (Supplier Portal) với cách ly dữ liệu nghiêm ngặt theo `supplier_users`.
 *
 * Luồng vận hành:
 * User Action -> Route (`supplier.portal.*`) -> SupplierPortalController
 * -> SupplierPolicy + SupplierService / ProcurementService -> Blade View (`supplier.portal.*`)
 *
 * Quy tắc bảo mật & cách ly đa nhà cung cấp:
 * - Tài khoản đăng nhập chỉ thấy và thao tác trên đúng Nhà cung cấp đang hoạt động được liên kết qua `supplier_users`.
 * - Khi tài khoản đại diện cho nhiều nhà cung cấp, ngữ cảnh đang chọn lưu tại session `supplier_portal.active_supplier_id`
 *   và LUÔN được xác thực lại ở máy chủ trên mỗi yêu cầu.
 * - Đơn đặt mua ở trạng thái Bản nháp (`draft`) tuyệt đối không hiển thị hoặc cho phép xem tại cổng nhà cung cấp.
 */
class SupplierPortalController extends Controller
{
    public const SESSION_ACTIVE_SUPPLIER_KEY = 'supplier_portal.active_supplier_id';

    public function __construct(
        private readonly SupplierService $supplierService,
        private readonly ProcurementService $procurementService,
    ) {}

    /**
     * Trang Tổng quan Cổng Nhà cung cấp: KPI vận hành thực tế, việc cần xử lý và hoạt động gần đây.
     *
     * Entry point: GET /nha-cung-cap (`supplier.portal.index`)
     */
    public function index(Request $request): View
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);
        $overview = $this->supplierService->getPortalOverviewData($supplier);

        return view('supplier.portal.index', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
            'kpis' => $overview['kpis'],
            'pendingActionPos' => $overview['pending_action_pos'],
            'recentPos' => $overview['recent_pos'],
            'upcomingDeliveries' => $overview['upcoming_deliveries'],
            'recentOffers' => $overview['recent_offers'],
            'monthlySummary' => $overview['monthly_summary'],
        ]);
    }

    /**
     * Chuyển đổi ngữ cảnh Nhà cung cấp đang làm việc cho tài khoản đại diện nhiều đối tác.
     *
     * Entry point: POST /nha-cung-cap/chuyen-nha-cung-cap (`supplier.portal.switch-supplier`)
     * Bảo mật: Từ chối 403 nếu `supplier_id` không thuộc danh sách liên kết đang hoạt động của người dùng.
     */
    public function switchSupplier(Request $request): RedirectResponse
    {
        Gate::authorize('accessPortal', Supplier::class);

        $validated = $request->validate([
            'supplier_id' => ['required', 'integer', 'min:1'],
        ], [
            'supplier_id.required' => 'Vui lòng chọn nhà cung cấp cần chuyển ngữ cảnh.',
            'supplier_id.integer' => 'Mã nhà cung cấp không hợp lệ.',
        ]);

        $activeSuppliers = $this->supplierService->resolveActiveSuppliersForUser($request->user());
        $target = $activeSuppliers->firstWhere('id', (int) $validated['supplier_id']);

        abort_if(
            ! $target instanceof Supplier,
            403,
            'Bạn không có quyền chuyển sang nhà cung cấp này hoặc nhà cung cấp đã ngừng hoạt động.',
        );

        $request->session()->put(self::SESSION_ACTIVE_SUPPLIER_KEY, (int) $target->id);

        return redirect()
            ->route('supplier.portal.index')
            ->with('success', sprintf('Đã chuyển ngữ cảnh làm việc sang nhà cung cấp %s (%s).', $target->name, $target->code));
    }

    /**
     * Danh sách Đơn đặt mua gửi tới nhà cung cấp đang chọn (loại trừ Bản nháp).
     *
     * Entry point: GET /nha-cung-cap/don-dat-mua (`supplier.portal.purchase-orders`)
     */
    public function purchaseOrders(Request $request): View|RedirectResponse
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);

        $validator = Validator::make($request->query(), [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:40'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ], [
            'date_from.date' => 'Ngày bắt đầu không đúng định dạng ngày hợp lệ.',
            'date_to.date' => 'Ngày kết thúc không đúng định dạng ngày hợp lệ.',
            'date_to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('supplier.portal.purchase-orders')
                ->withErrors($validator)
                ->withInput();
        }

        $filters = $validator->validated();
        $purchaseOrders = $this->supplierService->paginateSupplierPurchaseOrders($supplier, $filters, 12);

        $statusOptions = array_values(array_filter(
            PurchaseOrderStatus::cases(),
            static fn (PurchaseOrderStatus $case): bool => $case !== PurchaseOrderStatus::Draft,
        ));

        return view('supplier.portal.purchase-orders', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
            'purchaseOrders' => $purchaseOrders,
            'statusOptions' => $statusOptions,
            'filters' => [
                'search' => (string) ($filters['search'] ?? ''),
                'status' => (string) ($filters['status'] ?? ''),
                'date_from' => (string) ($filters['date_from'] ?? ''),
                'date_to' => (string) ($filters['date_to'] ?? ''),
            ],
        ]);
    }

    /**
     * Chi tiết một Đơn đặt mua của nhà cung cấp đang chọn.
     *
     * Entry point: GET /nha-cung-cap/don-dat-mua/{purchaseOrder} (`supplier.portal.purchase-orders.show`)
     * Bảo mật: Trả 403 nếu đơn thuộc nhà cung cấp khác hoặc đang ở trạng thái Bản nháp (`draft`).
     */
    public function showPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): View
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);

        abort_if(
            (int) $purchaseOrder->supplier_id !== (int) $supplier->id,
            403,
            'Bạn không có quyền xem đơn đặt mua thuộc nhà cung cấp khác.',
        );

        abort_if(
            $purchaseOrder->status === PurchaseOrderStatus::Draft,
            403,
            'Đơn đặt mua ở trạng thái bản nháp chưa được gửi cho nhà cung cấp.',
        );

        $purchaseOrder->load([
            'warehouseBranch:id,code,name,address',
            'items.bookEdition.book:id,title,cover_path',
            'goodsReceipts' => static fn ($query) => $query
                ->with(['warehouseBranch:id,code,name'])
                ->orderByDesc('received_at')
                ->orderByDesc('id'),
            'supplierConfirmedBy:id,name',
        ]);

        $totalOrderedQty = (int) $purchaseOrder->items->sum('ordered_quantity');
        $totalReceivedQty = (int) $purchaseOrder->items->sum('received_quantity');
        $totalOutstandingQty = max(0, $totalOrderedQty - $totalReceivedQty);
        $totalReceivedValueVnd = (int) $purchaseOrder->goodsReceipts->sum('total_cost_vnd');

        return view('supplier.portal.purchase-order-show', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
            'purchaseOrder' => $purchaseOrder,
            'totalOrderedQty' => $totalOrderedQty,
            'totalReceivedQty' => $totalReceivedQty,
            'totalOutstandingQty' => $totalOutstandingQty,
            'totalReceivedValueVnd' => $totalReceivedValueVnd,
        ]);
    }

    /**
     * Danh sách Báo giá & Số lượng sẵn có khai báo của nhà cung cấp đang chọn.
     *
     * Entry point: GET /nha-cung-cap/bao-gia (`supplier.portal.offers`)
     */
    public function offers(Request $request): View
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => trim((string) $request->query('status', '')),
        ];

        $offers = $this->supplierService->paginateSupplierOffers($supplier, $filters, 12);

        $printedEditions = BookEdition::query()
            ->with('book:id,title,cover_path')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('id')
            ->get();

        return view('supplier.portal.offers', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
            'offers' => $offers,
            'printedEditions' => $printedEditions,
            'filters' => $filters,
        ]);
    }

    /**
     * Nhà cung cấp tạo mới hoặc cập nhật báo giá và số lượng khai báo cho chính mình.
     *
     * Entry point: POST /nha-cung-cap/bao-gia (`supplier.portal.offers.update`)
     * Bất biến: Không thay đổi giá bán lẻ, tồn kho Book_Store hoặc đơn giá của các PO đã lập.
     */
    public function updateOffer(SupplierOfferRequest $request): RedirectResponse
    {
        [$supplier] = $this->resolvePortalContext($request);

        try {
            $this->supplierService->upsertOffer(
                actor: $request->user(),
                supplier: $supplier,
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        $redirectTo = $request->input('redirect_to') === 'offers'
            ? route('supplier.portal.offers')
            : route('supplier.portal.index');

        return redirect()
            ->to($redirectTo)
            ->with('success', 'Đã cập nhật báo giá và số lượng sẵn có khai báo của nhà cung cấp.');
    }

    /**
     * Nhà cung cấp xác nhận đơn đặt mua được gửi tới nhà cung cấp của mình (`submitted` -> `supplier_confirmed`).
     *
     * Entry point: POST /nha-cung-cap/don-nhap-hang/{purchaseOrder}/xac-nhan (`supplier.portal.purchase-orders.confirm`)
     * Bất biến: Thao tác xác nhận không làm tăng tồn kho vật lý cho đến khi Kho trung tâm lập phiếu nhập kho.
     */
    public function confirmPurchaseOrder(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        Gate::authorize('confirmPurchaseOrder', [Supplier::class, $purchaseOrder]);

        $validated = $request->validate([
            'supplier_note' => ['nullable', 'string', 'max:500'],
        ], [
            'supplier_note.max' => 'Ghi chú xác nhận không được vượt quá 500 ký tự.',
        ]);

        try {
            $po = $this->procurementService->confirmBySupplier(
                supplierUser: $request->user(),
                po: $purchaseOrder,
                note: $validated['supplier_note'] ?? null,
            );
        } catch (DomainInvariantException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $redirectTo = match ($request->input('redirect_to')) {
            'show' => route('supplier.portal.purchase-orders.show', $po),
            'purchase-orders' => route('supplier.portal.purchase-orders'),
            default => route('supplier.portal.index'),
        };

        return redirect()
            ->to($redirectTo)
            ->with('success', sprintf('Đã xác nhận đơn đặt mua %s. Kho trung tâm Book_Store sẽ tiếp nhận khi hàng giao tới.', $po->po_code));
    }

    /**
     * Lịch sử giao dịch: Phiếu nhập kho đã xác nhận & các đơn đặt mua hoàn tất của nhà cung cấp đang chọn.
     *
     * Entry point: GET /nha-cung-cap/lich-su-giao-dich (`supplier.portal.transactions`)
     */
    public function transactions(Request $request): View|RedirectResponse
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);

        $validator = Validator::make($request->query(), [
            'search' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ], [
            'date_from.date' => 'Ngày bắt đầu không đúng định dạng ngày hợp lệ.',
            'date_to.date' => 'Ngày kết thúc không đúng định dạng ngày hợp lệ.',
            'date_to.after_or_equal' => 'Ngày kết thúc phải lớn hơn hoặc bằng ngày bắt đầu.',
        ]);

        if ($validator->fails()) {
            return redirect()
                ->route('supplier.portal.transactions')
                ->withErrors($validator)
                ->withInput();
        }

        $filters = $validator->validated();
        $receipts = $this->supplierService->paginateSupplierTransactions($supplier, $filters, 15);

        $summaryBase = GoodsReceipt::query()->where('supplier_id', $supplier->id);
        $totalReceiptsCount = (int) (clone $summaryBase)->count();
        $totalReceivedQty = (int) (clone $summaryBase)->sum('total_quantity_received');
        $totalReceivedValueVnd = (int) (clone $summaryBase)->sum('total_cost_vnd');

        $completedOrdersCount = (int) PurchaseOrder::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', PurchaseOrderStatus::Received->value)
            ->count();

        return view('supplier.portal.transactions', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
            'receipts' => $receipts,
            'summary' => [
                'total_receipts_count' => $totalReceiptsCount,
                'total_received_qty' => $totalReceivedQty,
                'total_received_value_vnd' => $totalReceivedValueVnd,
                'completed_orders_count' => $completedOrdersCount,
            ],
            'filters' => [
                'search' => (string) ($filters['search'] ?? ''),
                'date_from' => (string) ($filters['date_from'] ?? ''),
                'date_to' => (string) ($filters['date_to'] ?? ''),
            ],
        ]);
    }

    /**
     * Hồ sơ đối tác nhà cung cấp (chế độ chỉ đọc) và danh sách tài khoản đại diện được ủy quyền.
     *
     * Entry point: GET /nha-cung-cap/ho-so (`supplier.portal.profile`)
     */
    public function profile(Request $request): View
    {
        [$supplier, $activeSuppliers] = $this->resolvePortalContext($request);

        $supplier->load([
            'supplierUsers' => static fn ($query) => $query
                ->with('user:id,name,email')
                ->orderByDesc('is_active')
                ->orderBy('id'),
        ]);

        return view('supplier.portal.profile', [
            'supplier' => $supplier,
            'activeSuppliers' => $activeSuppliers,
        ]);
    }

    /**
     * Xác thực quyền truy cập Cổng nhà cung cấp và giải quyết ngữ cảnh nhà cung cấp hợp lệ từ phiên làm việc.
     *
     * @return array{0: Supplier, 1: Collection<int, Supplier>}
     */
    private function resolvePortalContext(Request $request): array
    {
        Gate::authorize('accessPortal', Supplier::class);

        $user = $request->user();
        $activeSuppliers = $this->supplierService->resolveActiveSuppliersForUser($user);
        $rawSessionSupplierId = $request->session()->get(self::SESSION_ACTIVE_SUPPLIER_KEY);
        $selectedSupplierId = is_numeric($rawSessionSupplierId) ? (int) $rawSessionSupplierId : null;

        $supplier = $this->supplierService->resolveActiveSupplierForUser($user, $selectedSupplierId);
        abort_if($supplier === null, 403, 'Tài khoản của bạn chưa được liên kết với nhà cung cấp đang hoạt động.');

        if ($selectedSupplierId !== (int) $supplier->id) {
            $request->session()->put(self::SESSION_ACTIVE_SUPPLIER_KEY, (int) $supplier->id);
        }

        return [$supplier, $activeSuppliers];
    }
}
