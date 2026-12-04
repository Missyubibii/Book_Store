<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Order;
use App\Services\Authorization\AuthorizationService;
use App\Services\Invoices\InvoiceService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP quản trị Hóa đơn thương mại nội bộ (`invoices`).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\InvoiceController -> InvoicePolicy + AuthorizationService -> InvoiceService -> Blade View / Redirect
 */
class InvoiceController extends Controller
{
    public function __construct(
        private readonly InvoiceService $invoiceService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Danh sách hóa đơn thương mại nội bộ kèm chỉ số tổng hợp thực tế từ DB,
     * tìm kiếm, lọc trạng thái hóa đơn, trạng thái thanh toán, khoảng ngày và chi nhánh được phép.
     *
     * Entry point: GET /quan-tri/hoa-don (`admin.invoices.index`)
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Invoice::class);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));
        $paymentStatus = trim((string) $request->query('payment_status', ''));
        $rawBranchId = (int) $request->query('branch_id', 0);
        $dateFrom = $this->normalizeDateInput((string) $request->query('date_from', ''));
        $dateTo = $this->normalizeDateInput((string) $request->query('date_to', ''));

        $authorizedBranches = Branch::query()
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->whereIn('id', $accessibleBranchIds);
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type']);

        $selectedBranchId = null;
        if ($rawBranchId > 0) {
            $isAllowed = $accessibleBranchIds === null || in_array($rawBranchId, $accessibleBranchIds, true);
            if ($isAllowed && $authorizedBranches->contains('id', $rawBranchId)) {
                $selectedBranchId = $rawBranchId;
            }
        }

        $validStatus = $status !== '' && InvoiceStatus::tryFrom($status) !== null ? $status : '';
        $validPaymentStatus = $paymentStatus !== '' && PaymentStatus::tryFrom($paymentStatus) !== null ? $paymentStatus : '';

        $filteredQuery = Invoice::query()
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                $query->whereHas('order', static function (Builder $orderQuery) use ($accessibleBranchIds): void {
                    $orderQuery->where(static function (Builder $branchQuery) use ($accessibleBranchIds): void {
                        $branchQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                            ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                    });
                });
            })
            ->when($selectedBranchId !== null, static function (Builder $query) use ($selectedBranchId): void {
                $query->whereHas('order', static function (Builder $orderQuery) use ($selectedBranchId): void {
                    $orderQuery->where(static function (Builder $branchQuery) use ($selectedBranchId): void {
                        $branchQuery->where('fulfillment_branch_id', $selectedBranchId)
                            ->orWhere('pickup_branch_id', $selectedBranchId);
                    });
                });
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(static function (Builder $nested) use ($like): void {
                    $nested->where('invoices.invoice_number', 'like', $like)
                        ->orWhere('invoices.customer_name_snapshot', 'like', $like)
                        ->orWhere('invoices.customer_phone_snapshot', 'like', $like)
                        ->orWhereHas('order', static function (Builder $orderQuery) use ($like): void {
                            $orderQuery->where('order_code', 'like', $like);
                        });
                });
            })
            ->when($validStatus !== '', static function (Builder $query) use ($validStatus): void {
                $query->where('invoices.status', $validStatus);
            })
            ->when($validPaymentStatus !== '', static function (Builder $query) use ($validPaymentStatus): void {
                $query->whereHas('order', static function (Builder $orderQuery) use ($validPaymentStatus): void {
                    $orderQuery->where('payment_status', $validPaymentStatus);
                });
            })
            ->when($dateFrom !== '', static function (Builder $query) use ($dateFrom): void {
                $query->where('invoices.issued_at', '>=', Carbon::createFromFormat('Y-m-d', $dateFrom)->startOfDay());
            })
            ->when($dateTo !== '', static function (Builder $query) use ($dateTo): void {
                $query->where('invoices.issued_at', '<=', Carbon::createFromFormat('Y-m-d', $dateTo)->endOfDay());
            });

        // Tổng hợp KPI trực tiếp từ DB trong đúng phạm vi chi nhánh & bộ lọc hiện hành.
        // Lưu ý: Loại trừ hóa đơn đã hủy khỏi tổng giá trị hợp lệ; trạng thái thanh toán tách biệt hoàn toàn với trạng thái hóa đơn.
        $summaryRow = (clone $filteredQuery)
            ->leftJoin('orders as inv_orders', 'inv_orders.id', '=', 'invoices.order_id')
            ->selectRaw('
                SUM(CASE WHEN invoices.status = ? THEN 1 ELSE 0 END) as issued_count,
                SUM(CASE WHEN invoices.status = ? THEN 1 ELSE 0 END) as cancelled_count,
                COALESCE(SUM(CASE WHEN invoices.status != ? THEN invoices.grand_total_vnd ELSE 0 END), 0) as valid_total_vnd,
                SUM(CASE WHEN invoices.status != ? AND inv_orders.payment_status = ? THEN 1 ELSE 0 END) as paid_count,
                COALESCE(SUM(CASE WHEN invoices.status != ? AND inv_orders.payment_status = ? THEN invoices.grand_total_vnd ELSE 0 END), 0) as paid_total_vnd,
                SUM(CASE WHEN invoices.status != ? AND inv_orders.payment_status = ? THEN 1 ELSE 0 END) as unpaid_count,
                COALESCE(SUM(CASE WHEN invoices.status != ? AND inv_orders.payment_status = ? THEN invoices.grand_total_vnd ELSE 0 END), 0) as unpaid_total_vnd
            ', [
                InvoiceStatus::Issued->value,
                InvoiceStatus::Cancelled->value,
                InvoiceStatus::Cancelled->value,
                InvoiceStatus::Cancelled->value,
                PaymentStatus::Paid->value,
                InvoiceStatus::Cancelled->value,
                PaymentStatus::Paid->value,
                InvoiceStatus::Cancelled->value,
                PaymentStatus::Unpaid->value,
                InvoiceStatus::Cancelled->value,
                PaymentStatus::Unpaid->value,
            ])
            ->first();

        $kpiSummary = [
            'issued_count' => (int) ($summaryRow->issued_count ?? 0),
            'cancelled_count' => (int) ($summaryRow->cancelled_count ?? 0),
            'valid_total_vnd' => (int) ($summaryRow->valid_total_vnd ?? 0),
            'paid_count' => (int) ($summaryRow->paid_count ?? 0),
            'paid_total_vnd' => (int) ($summaryRow->paid_total_vnd ?? 0),
            'unpaid_count' => (int) ($summaryRow->unpaid_count ?? 0),
            'unpaid_total_vnd' => (int) ($summaryRow->unpaid_total_vnd ?? 0),
        ];

        $invoices = (clone $filteredQuery)
            ->with([
                'order:id,order_code,status,payment_status,payment_method,fulfillment_branch_id,pickup_branch_id',
                'order.fulfillmentBranch:id,code,name',
                'order.pickupBranch:id,code,name',
                'issuedBy:id,name',
            ])
            ->orderByDesc('invoices.issued_at')
            ->orderByDesc('invoices.id')
            ->paginate(15)
            ->withQueryString();

        return view('admin.invoices.index', [
            'invoices' => $invoices,
            'kpiSummary' => $kpiSummary,
            'authorizedBranches' => $authorizedBranches,
            'filters' => [
                'search' => $search,
                'status' => $validStatus,
                'payment_status' => $validPaymentStatus,
                'branch_id' => $selectedBranchId !== null ? (string) $selectedBranchId : '',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'statusOptions' => InvoiceStatus::cases(),
            'paymentStatusOptions' => PaymentStatus::cases(),
        ]);
    }

    /**
     * Chi tiết hóa đơn thương mại nội bộ có hỗ trợ in ấn chuẩn A4 từ ảnh chụp lịch sử bất biến.
     *
     * Entry point: GET /quan-tri/hoa-don/{invoice} (`admin.invoices.show`)
     */
    public function show(Request $request, Invoice $invoice): View
    {
        Gate::authorize('manage', $invoice);

        $invoice->load([
            'order.user:id,name,email',
            'order.fulfillmentBranch:id,code,name,address,phone',
            'order.pickupBranch:id,code,name,address,phone',
            'order.latestPayment.confirmedBy:id,name',
            'issuedBy:id,name,email',
            'cancelledBy:id,name,email',
        ]);

        return view('admin.invoices.show', [
            'invoice' => $invoice,
            'autoPrint' => $request->boolean('print'),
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

    /**
     * Chuẩn hóa chuỗi ngày định dạng `Y-m-d`; trả về chuỗi rỗng nếu không hợp lệ.
     */
    private function normalizeDateInput(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $trimmed);

        return $parsed !== false && $parsed->format('Y-m-d') === $trimmed ? $trimmed : '';
    }
}
