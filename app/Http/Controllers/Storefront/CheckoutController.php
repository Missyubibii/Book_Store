<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\CheckoutRequest;
use App\Models\Branch;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Services\Storefront\ShoppingCartService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Điều phối HTTP cho quy trình Đặt hàng (Checkout) của độc giả đã đăng nhập.
 *
 * Luồng xử lý:
 * GET /thanh-toan (`storefront.checkout.index`) -> ShoppingCartService::getValidatedSelection() -> Blade View
 * POST /thanh-toan (`storefront.checkout.store`) -> CheckoutRequest -> OrderService::placeOrder()
 * -> ShoppingCartService::removeEditions() -> Redirect `storefront.checkout.confirmation`
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly ShoppingCartService $cart,
        private readonly OrderService $orders,
    ) {}

    /**
     * Hiển thị trang đặt hàng với tóm tắt giỏ hàng đã tái xác thực từ máy chủ.
     *
     * Entry point: GET /thanh-toan (`storefront.checkout.index`)
     */
    public function index(Request $request): View|RedirectResponse
    {
        $selectedIds = $this->parseSelectedEditionIds($request->query('selected'));
        $fulfillmentMethod = (string) old('fulfillment_method', 'standard_delivery');

        if (! in_array($fulfillmentMethod, ['standard_delivery', 'branch_pickup'], true)) {
            $fulfillmentMethod = 'standard_delivery';
        }

        $selection = $this->cart->getValidatedSelection($selectedIds, $fulfillmentMethod);

        if ($selection['lines'] === []) {
            return redirect()
                ->route('storefront.cart.index')
                ->with('error', 'Không có phiên bản sách hợp lệ nào được chọn để tiến hành đặt hàng.');
        }

        $retailBranches = Branch::query()
            ->where('type', BranchType::RetailBranch)
            ->where('status', BranchStatus::Active)
            ->orderBy('name')
            ->get();

        $user = $request->user();
        $idempotencyKey = (string) old('idempotency_key', (string) Str::uuid());

        return view('storefront.checkout.index', [
            'selection' => $selection,
            'retailBranches' => $retailBranches,
            'idempotencyKey' => $idempotencyKey,
            'customerName' => (string) ($user?->name ?? ''),
            'customerEmail' => (string) ($user?->email ?? ''),
            'standardShippingFeeVnd' => max(0, (int) config('bookstore.checkout.standard_shipping_fee_vnd', 30000)),
            'freeShippingThresholdVnd' => max(0, (int) config('bookstore.checkout.free_shipping_threshold_vnd', 300000)),
        ]);
    }

    /**
     * Tiếp nhận yêu cầu đặt hàng, ủy quyền cho OrderService và chỉ xóa các sản phẩm đã mua sau khi giao dịch thành công.
     *
     * Entry point: POST /thanh-toan (`storefront.checkout.store`)
     */
    public function store(CheckoutRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $selectedIds = $this->parseSelectedEditionIds($validated['selected_edition_ids'] ?? null);
        $fulfillmentMethod = (string) $validated['fulfillment_method'];

        $selection = $this->cart->getValidatedSelection($selectedIds, $fulfillmentMethod);

        if ($selection['lines'] === []) {
            return redirect()
                ->route('storefront.cart.index')
                ->with('error', 'Giỏ hàng không có sản phẩm hợp lệ hoặc sản phẩm bạn chọn đã hết hàng.');
        }

        try {
            $order = $this->orders->placeOrder(
                $request->user(),
                $selection['lines'],
                $validated,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        // Chỉ gỡ các phiên bản sách đã đặt mua sau khi OrderService hoàn tất giao dịch CSDL.
        $purchasedEditionIds = array_map(
            static fn (array $line): int => (int) $line['edition_id'],
            $selection['lines'],
        );
        $this->cart->removeEditions($purchasedEditionIds);

        return redirect()
            ->route('storefront.checkout.confirmation', ['orderCode' => $order->order_code])
            ->with('success', "Đặt hàng thành công! Mã đơn hàng của bạn là {$order->order_code}.");
    }

    /**
     * Hiển thị trang xác nhận đặt hàng thành công (chỉ chủ đơn hàng được phép xem).
     *
     * Entry point: GET /thanh-toan/xac-nhan/{orderCode} (`storefront.checkout.confirmation`)
     */
    public function confirmation(Request $request, string $orderCode): View
    {
        $order = Order::query()
            ->with(['items', 'payments', 'pickupBranch', 'statusHistories'])
            ->where('order_code', $orderCode)
            ->firstOrFail();

        if ((int) $order->user_id !== (int) $request->user()?->id) {
            abort(403, 'Bạn không có quyền xem thông tin đơn hàng này.');
        }

        return view('storefront.checkout.confirmation', [
            'order' => $order,
        ]);
    }

    /**
     * @param mixed $rawSelected
     * @return list<int>|null
     */
    private function parseSelectedEditionIds(mixed $rawSelected): ?array
    {
        if (! is_array($rawSelected) || $rawSelected === []) {
            return null;
        }

        $ids = [];
        foreach ($rawSelected as $value) {
            $id = (int) $value;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return $ids === [] ? null : array_values($ids);
    }
}
