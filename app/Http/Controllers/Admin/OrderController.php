<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BranchStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderActionRequest;
use App\Models\Branch;
use App\Models\Order;
use App\Models\StockTransfer;
use App\Services\Authorization\AuthorizationService;
use App\Services\Orders\OrderService;
use App\Services\Payments\OrderPaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP mỏng cho quản trị Đơn hàng và xác nhận thanh toán COD.
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`)
 * -> Admin\OrderController -> OrderPolicy / OrderActionRequest -> OrderService -> Blade View / Redirect
 */
class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderPaymentService $paymentService,
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Hiển thị danh sách đơn hàng kèm bộ lọc tìm kiếm, trạng thái đơn, trạng thái thanh toán và khoảng ngày.
     *
     * Entry point: GET /quan-tri/don-hang (`admin.orders.index`)
     * Output: View `admin.orders.index`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Order::class);

        $accessibleBranchIds = $this->authorization->accessibleCommerceBranchIds($request->user());

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => trim((string) $request->query('status', '')),
            'payment_status' => trim((string) $request->query('payment_status', '')),
            'date_from' => trim((string) $request->query('date_from', '')),
            'date_to' => trim((string) $request->query('date_to', '')),
        ];

        return view('admin.orders.index', [
            'orders' => $this->orderService->paginateAdminOrders($filters, 15, $accessibleBranchIds),
            'summary' => $this->orderService->getCommercialSummary($accessibleBranchIds),
            'filters' => $filters,
            'statusOptions' => OrderStatus::cases(),
            'paymentStatusOptions' => PaymentStatus::cases(),
        ]);
    }

    /**
     * Hiển thị chi tiết đơn hàng gồm sản phẩm đã chụp, thông tin giao hàng, thanh toán, lịch sử trạng thái và nhật ký kiểm toán.
     *
     * Entry point: GET /quan-tri/don-hang/{order} (`admin.orders.show`)
     * Output: View `admin.orders.show`
     */
    public function show(Order $order): View
    {
        Gate::authorize('manage', $order);

        $relations = [
            'user:id,name,email',
            'items.book',
            'statusHistories.actor:id,name,email',
            'payments.confirmedBy:id,name,email',
            'payments.reconciledBy:id,name,email',
            'latestPayment.confirmedBy:id,name,email',
            'latestPayment.reconciledBy:id,name,email',
            'pickupBranch',
            'inventoryMovements.bookEdition:id,edition_label,sku',
            'inventoryMovements.actor:id,name',
        ];

        if (Schema::hasColumn('orders', 'fulfillment_branch_id')) {
            $relations[] = 'fulfillmentBranch';
        }
        if (Schema::hasTable('invoices')) {
            $relations[] = 'invoices.issuedBy:id,name,email';
            $relations[] = 'latestInvoice';
        }
        if (Schema::hasTable('shipments')) {
            $relations[] = 'shipments.branch:id,name';
            $relations[] = 'shipments.dispatchedBy:id,name';
        }
        if (Schema::hasTable('order_returns')) {
            $relations[] = 'returns.receivingBranch:id,name';
            $relations[] = 'returns.receivedBy:id,name';
        }

        $order->load($relations);

        $activeBranches = Branch::query()
            ->where('status', BranchStatus::Active->value)
            ->orderBy('type')
            ->orderBy('name')
            ->get(['id', 'name', 'type']);

        $auditLogs = $this->orderService->getOrderAuditLogs($order);

        $linkedTransfers = collect();
        if (Schema::hasTable('stock_transfers')) {
            $linkedTransfers = StockTransfer::query()
                ->with(['sourceBranch:id,code,name,type', 'destinationBranch:id,code,name,type'])
                ->where('linked_order_id', $order->id)
                ->orderBy('id')
                ->get();
        }

        $allocationReason = null;
        foreach ($auditLogs as $log) {
            $newValues = is_array($log->new_values) ? $log->new_values : [];
            if (! empty($newValues['allocation_reason']) && is_string($newValues['allocation_reason'])) {
                $allocationReason = $newValues['allocation_reason'];
                break;
            }
        }

        return view('admin.orders.show', [
            'order' => $order,
            'auditLogs' => $auditLogs,
            'activeBranches' => $activeBranches,
            'linkedTransfers' => $linkedTransfers,
            'allocationReason' => $allocationReason,
        ]);
    }

    /**
     * Xác nhận đơn hàng (`pending_confirmation` -> `confirmed`).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/xac-nhan (`admin.orders.confirm`)
     */
    public function confirm(OrderActionRequest $request, Order $order): RedirectResponse
    {
        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->confirmOrder(
                actor: $request->user(),
                order: $order,
                note: $request->validated('note'),
            ),
            successMessage: "Đã xác nhận đơn hàng {$order->order_code}.",
        );
    }

    /**
     * Chuyển đơn hàng sang Đang chuẩn bị hàng (`confirmed` -> `processing`).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/xu-ly (`admin.orders.process`)
     */
    public function process(OrderActionRequest $request, Order $order): RedirectResponse
    {
        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->markProcessing(
                actor: $request->user(),
                order: $order,
                note: $request->validated('note'),
            ),
            successMessage: "Đã chuyển đơn hàng {$order->order_code} sang trạng thái Đang chuẩn bị hàng.",
        );
    }

    /**
     * Chuyển đơn hàng sang Đang giao hàng (`processing` -> `shipping`).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/giao-hang (`admin.orders.ship`)
     */
    public function ship(OrderActionRequest $request, Order $order): RedirectResponse
    {
        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->markShipping(
                actor: $request->user(),
                order: $order,
                note: $request->validated('note'),
            ),
            successMessage: "Đã chuyển đơn hàng {$order->order_code} sang trạng thái Đang giao hàng.",
        );
    }

    /**
     * Đánh dấu đơn hàng đã giao đến người nhận (`shipping` -> `delivered`).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/da-giao (`admin.orders.deliver`)
     */
    public function deliver(OrderActionRequest $request, Order $order): RedirectResponse
    {
        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->markDelivered(
                actor: $request->user(),
                order: $order,
                note: $request->validated('note'),
            ),
            successMessage: "Đã đánh dấu đơn hàng {$order->order_code} là Đã giao hàng.",
        );
    }

    /**
     * Ghi nhận giao hàng thất bại (`shipping` -> `delivery_failed`).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/giao-that-bai (`admin.orders.delivery-failed`)
     */
    public function deliveryFailed(OrderActionRequest $request, Order $order): RedirectResponse
    {
        $reason = $request->validated('reason') ?? $request->validated('note');

        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->markDeliveryFailed(
                actor: $request->user(),
                order: $order,
                reason: $reason,
            ),
            successMessage: "Đã ghi nhận giao hàng thất bại cho đơn hàng {$order->order_code}.",
        );
    }

    /**
     * Hoàn tất đơn hàng (`delivered` -> `completed`, yêu cầu đã xác nhận thanh toán COD).
     *
     * Entry point: POST /quan-tri/don-hang/{order}/hoan-tat (`admin.orders.complete`)
     */
    public function complete(OrderActionRequest $request, Order $order): RedirectResponse
    {
        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->completeOrder(
                actor: $request->user(),
                order: $order,
                note: $request->validated('note'),
            ),
            successMessage: "Đã hoàn tất đơn hàng {$order->order_code}.",
        );
    }

    /**
     * Quản trị viên hủy đơn hàng, hoàn tồn kho và hủy bản ghi thanh toán chưa thu tiền.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/huy (`admin.orders.cancel`)
     */
    public function cancel(OrderActionRequest $request, Order $order): RedirectResponse
    {
        $reason = $request->validated('reason') ?? $request->validated('note');

        return $this->handleOrderTransition(
            order: $order,
            callback: fn () => $this->orderService->cancelByAdmin(
                actor: $request->user(),
                order: $order,
                reason: $reason,
            ),
            successMessage: "Đã hủy đơn hàng {$order->order_code} và hoàn trả tồn kho sách in (nếu có).",
        );
    }

    /**
     * Xác nhận thu tiền mặt COD cho đơn hàng.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/xac-nhan-cod (`admin.orders.confirm-cod`)
     */
    public function confirmCod(OrderActionRequest $request, Order $order): RedirectResponse
    {
        try {
            $collectedAmount = $request->validated('collected_amount_vnd');
            $result = $this->orderService->confirmCodPayment(
                actor: $request->user(),
                order: $order,
                collectedAmountVnd: $collectedAmount !== null ? (int) $collectedAmount : null,
                collectionReference: $request->validated('collection_reference'),
                note: $request->validated('note'),
            );

            $message = $result['already_paid']
                ? "Thanh toán COD của đơn hàng {$order->order_code} đã được xác nhận trước đó."
                : "Đã xác nhận thu tiền COD thành công cho đơn hàng {$order->order_code}.";

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', $message);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Đối soát hoàn tất giao dịch thanh toán COD đã thu tiền.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/doi-soat-cod (`admin.orders.reconcile-cod`)
     */
    public function reconcileCod(OrderActionRequest $request, Order $order): RedirectResponse
    {
        try {
            $this->paymentService->reconcileCodPayment(
                order: $order,
                actor: $request->user(),
                note: $request->validated('note'),
            );

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', "Đã đối soát giao dịch COD cho đơn hàng {$order->order_code}.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Xác nhận đã hoàn tất gom hàng về chi nhánh/kho xuất hàng cụ thể.
     *
     * Entry point: POST /quan-tri/don-hang/{order}/hoan-tat-gom-hang (`admin.orders.mark-consolidated`)
     */
    public function markConsolidated(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('manage', $order);

        $validated = $request->validate([
            'fulfillment_branch_id' => ['required', 'integer', 'exists:branches,id'],
        ], [
            'fulfillment_branch_id.required' => 'Vui lòng chọn chi nhánh hoặc kho xuất hàng sau khi gom.',
            'fulfillment_branch_id.exists' => 'Chi nhánh hoặc kho xuất hàng không tồn tại.',
        ]);

        $targetBranchId = (int) $validated['fulfillment_branch_id'];
        abort_unless(
            $this->authorization->canManageBranchCommerce($request->user(), $targetBranchId),
            403,
            'Bạn không có quyền xác nhận gom hàng cho chi nhánh hoặc kho đích đã chọn.',
        );

        try {
            $this->orderService->markConsolidated(
                actor: $request->user(),
                order: $order,
                fulfillmentBranchId: $targetBranchId,
            );

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', "Đã hoàn tất gom hàng cho đơn hàng {$order->order_code}.");
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }

    /**
     * Trợ lý điều phối chung cho các hành động chuyển trạng thái đơn hàng.
     */
    private function handleOrderTransition(Order $order, callable $callback, string $successMessage): RedirectResponse
    {
        try {
            $callback();

            return redirect()
                ->route('admin.orders.show', $order)
                ->with('success', $successMessage);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.orders.show', $order)
                ->with('error', $exception->getMessage());
        }
    }
}
