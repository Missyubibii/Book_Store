<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\InvoiceStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Order;
use App\Services\Authorization\AuthorizationService;
use App\Services\Invoices\InvoiceService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP quản trị Hóa đơn thương mại nội bộ (`invoices`).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\InvoiceController -> InvoicePolicy -> InvoiceService -> Blade View / Redirect
 */
class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Danh sách hóa đơn thương mại nội bộ có tìm kiếm, lọc trạng thái và giới hạn phạm vi chi nhánh.
     *
     * Entry point: GET /quan-tri/hoa-don (`admin.invoices.index`)
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Invoice::class);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $invoices = Invoice::query()
            ->with(['order:id,order_code,status,payment_status,fulfillment_branch_id,pickup_branch_id', 'issuedBy:id,name'])
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->whereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds): void {
                    $orderQuery->where(static function (Builder $branchQuery) use ($accessibleBranchIds): void {
                        $branchQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                            ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                    });
                });
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $nested) use ($like): void {
                    $nested->where('invoice_number', 'like', $like)
                        ->orWhere('customer_name_snapshot', 'like', $like)
                        ->orWhere('customer_phone_snapshot', 'like', $like)
                        ->orWhereHas('order', static function (Builder $orderQuery) use ($like): void {
                            $orderQuery->where('order_code', 'like', $like);
                        });
                });
            })
            ->when($status !== '' && InvoiceStatus::tryFrom($status) !== null, static function (Builder $query) use ($status): void {
                $query->where('status', $status);
            })
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.invoices.index', [
            'invoices' => $invoices,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
            'statusOptions' => InvoiceStatus::cases(),
        ]);
    }

    /**
     * Chi tiết hóa đơn thương mại nội bộ có hỗ trợ in ấn.
     *
     * Entry point: GET /quan-tri/hoa-don/{invoice} (`admin.invoices.show`)
     */
    public function show(Invoice $invoice): View
    {
        Gate::authorize('manage', $invoice);

        $invoice->load([
            'order.user:id,name,email',
            'order.latestPayment',
            'issuedBy:id,name,email',
            'cancelledBy:id,name,email',
        ]);

        return view('admin.invoices.show', [
            'invoice' => $invoice,
        ]);
    }

    /**
     * Phát hành (lũy đẳng) hóa đơn thương mại nội bộ cho một đơn hàng thuộc phạm vi chi nhánh được phép.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/phat-hanh-hoa-don (`admin.invoices.issue`)
     */
    public function issue(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('manage', $order);

        try {
            $invoice = $this->invoiceService->issueForOrder($order, $request->user());

            return redirect()
                ->route('admin.invoices.show', $invoice)
                ->with('success', "Đã phát hành hóa đơn thương mại nội bộ {$invoice->invoice_number} cho đơn hàng {$order->order_code}.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Hủy hóa đơn thương mại nội bộ (giữ nguyên bản ghi lịch sử, không xóa).
     *
     * Entry point: POST /quan-tri/hoa-don/{invoice}/huy (`admin.invoices.cancel`)
     */
    public function cancel(Request $request, Invoice $invoice): RedirectResponse
    {
        Gate::authorize('manage', $invoice);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Vui lòng nhập lý do hủy hóa đơn.',
            'reason.max' => 'Lý do hủy hóa đơn không được vượt quá 500 ký tự.',
        ]);

        try {
            $this->invoiceService->cancelInvoice($invoice, $request->user(), (string) $validated['reason']);

            return redirect()
                ->route('admin.invoices.show', $invoice)
                ->with('success', "Đã hủy hóa đơn {$invoice->invoice_number}. Bản ghi lịch sử vẫn được lưu giữ để đối soát.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.invoices.show', $invoice)
                ->with('error', $exception->getMessage());
        }
    }
}
