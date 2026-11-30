<?php

declare(strict_types=1);

namespace App\Http\Controllers\Supplier;

use App\Enums\BookFormat;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupplierOfferRequest;
use App\Models\BookEdition;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\Procurement\ProcurementService;
use App\Services\Suppliers\SupplierService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Cổng Nhà cung cấp (Supplier Portal) với cách ly dữ liệu nghiêm ngặt theo `supplier_users`.
 *
 * Quy tắc bảo mật:
 * - Tài khoản đăng nhập chỉ thấy và thao tác trên duy nhất Nhà cung cấp mà mình được liên kết hoạt động.
 * - Mọi thao tác cập nhật báo giá hoặc xác nhận đơn đặt mua đều kiểm tra quyền sở hữu ở tầng Policy và Service.
 */
class SupplierPortalController extends Controller
{
    public function __construct(
        private readonly SupplierService $supplierService,
        private readonly ProcurementService $procurementService,
    ) {}

    /**
     * Trang tổng quan Cổng Nhà cung cấp: xem báo giá của mình và xác nhận các đơn đặt mua được gửi tới.
     */
    public function index(Request $request): View
    {
        Gate::authorize('accessPortal', Supplier::class);

        $supplier = $this->supplierService->resolveActiveSupplierForUser($request->user());
        abort_if($supplier === null, 403, 'Tài khoản của bạn chưa được liên kết với nhà cung cấp đang hoạt động.');

        $printedEditions = BookEdition::query()
            ->with('book:id,title')
            ->where('format', BookFormat::Printed->value)
            ->orderBy('id')
            ->get();

        return view('supplier.portal.index', [
            'supplier' => $supplier,
            'offers' => $this->supplierService->getSupplierOffers($supplier),
            'purchaseOrders' => $this->supplierService->getSupplierPurchaseOrders($supplier),
            'printedEditions' => $printedEditions,
        ]);
    }

    /**
     * Nhà cung cấp cập nhật báo giá và số lượng khai báo cho chính mình.
     */
    public function updateOffer(SupplierOfferRequest $request): RedirectResponse
    {
        Gate::authorize('accessPortal', Supplier::class);

        $supplier = $this->supplierService->resolveActiveSupplierForUser($request->user());
        abort_if($supplier === null, 403, 'Tài khoản của bạn chưa được liên kết với nhà cung cấp đang hoạt động.');

        try {
            $this->supplierService->upsertOffer(
                actor: $request->user(),
                supplier: $supplier,
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('supplier.portal.index')
            ->with('success', 'Đã cập nhật báo giá và số lượng sẵn có khai báo của nhà cung cấp.');
    }

    /**
     * Nhà cung cấp xác nhận đơn đặt mua được gửi tới nhà cung cấp của mình.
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

        return redirect()
            ->route('supplier.portal.index')
            ->with('success', sprintf('Đã xác nhận đơn đặt mua %s. Kho trung tâm Book_Store sẽ tiếp nhận khi hàng giao tới.', $po->po_code));
    }
}
