<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\OrderStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Orders\OrderService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP cho khu vực "Đơn hàng của tôi" của độc giả đã đăng nhập.
 *
 * Luồng xử lý:
 * GET /don-hang (`storefront.orders.index`) -> Danh sách đơn hàng phân trang của chủ tài khoản
 * GET /don-hang/{orderCode} (`storefront.orders.show`) -> Kiểm tra quyền sở hữu -> Chi tiết đơn hàng
 * POST /don-hang/{orderCode}/huy (`storefront.orders.cancel`) -> OrderPolicy::cancelAsCustomer -> OrderService::cancelByCustomer
 */
class CustomerOrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
    ) {}

    /**
     * Hiển thị danh sách đơn hàng của tài khoản hiện tại có lọc theo trạng thái và phân trang.
     *
     * Entry point: GET /don-hang (`storefront.orders.index`)
     */
    public function index(Request $request): View
    {
        $rawStatus = trim((string) $request->query('status', ''));
        $activeStatus = $rawStatus !== '' ? OrderStatus::tryFrom($rawStatus) : null;

        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with(['items', 'latestPayment', 'pickupBranch'])
            ->when($activeStatus !== null, static function ($query) use ($activeStatus): void {
                $query->where('status', $activeStatus->value);
            })
            ->latest('placed_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('storefront.orders.index', [
            'orders' => $orders,
            'activeStatus' => $activeStatus,
            'statusOptions' => OrderStatus::cases(),
        ]);
    }

    /**
     * Hiển thị chi tiết một đơn hàng thuộc quyền sở hữu của khách hàng.
     *
     * Entry point: GET /don-hang/{orderCode} (`storefront.orders.show`)
     */
    public function show(Request $request, string $orderCode): View
    {
        $order = Order::query()
            ->with(['items', 'statusHistories.actor', 'payments', 'pickupBranch'])
            ->where('order_code', $orderCode)
            ->firstOrFail();

        if ((int) $order->user_id !== (int) $request->user()?->id) {
            abort(403, 'Bạn không có quyền truy cập đơn hàng này.');
        }

        Gate::authorize('view', $order);

        return view('storefront.orders.show', [
            'order' => $order,
        ]);
    }

    /**
     * Cho phép khách hàng tự hủy đơn hàng khi đơn còn ở trạng thái Chờ xác nhận.
     *
     * Entry point: POST /don-hang/{orderCode}/huy (`storefront.orders.cancel`)
     */
    public function cancel(Request $request, string $orderCode): RedirectResponse
    {
        $order = Order::query()
            ->where('order_code', $orderCode)
            ->firstOrFail();

        if ((int) $order->user_id !== (int) $request->user()?->id) {
            abort(403, 'Bạn không có quyền hủy đơn hàng này.');
        }

        Gate::authorize('cancelAsCustomer', $order);

        $rawReason = trim((string) $request->input('cancel_reason', ''));
        $reason = $rawReason !== '' ? mb_substr($rawReason, 0, 500) : null;

        try {
            $this->orders->cancelByCustomer($request->user(), $order, $reason);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('storefront.orders.show', ['orderCode' => $order->order_code])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('storefront.orders.show', ['orderCode' => $order->order_code])
            ->with('success', "Đơn hàng {$order->order_code} đã được hủy thành công.");
    }
}
