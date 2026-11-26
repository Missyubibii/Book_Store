<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\AddCartItemRequest;
use App\Http\Requests\Storefront\UpdateCartItemRequest;
use App\Models\BookEdition;
use App\Services\Storefront\ShoppingCartService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * Điều phối HTTP cho Giỏ hàng Phiên làm việc (Session-Based Shopping Cart) trên hiệu sách công khai.
 *
 * Luồng xử lý:
 * Request -> FormRequest (`AddCartItemRequest` / `UpdateCartItemRequest`)
 * -> Storefront\ShoppingCartController -> ShoppingCartService -> Blade View / Redirect
 */
class ShoppingCartController extends Controller
{
    public function __construct(
        private readonly ShoppingCartService $cart,
    ) {}

    /**
     * Hiển thị trang chi tiết giỏ hàng với dữ liệu tồn kho và giá bán đã tái xác thực từ máy chủ.
     *
     * Entry point: GET /gio-hang (`storefront.cart.index`)
     */
    public function index(): View
    {
        $cartData = $this->cart->getValidatedCart();

        return view('storefront.cart.index', [
            'cart' => $cartData,
        ]);
    }

    /**
     * Thêm một phiên bản sách đang bán vào giỏ hàng.
     *
     * Entry point: POST /gio-hang/them (`storefront.cart.store`)
     */
    public function store(AddCartItemRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $editionId = (int) $validated['book_edition_id'];
        $quantity = (int) ($validated['quantity'] ?? 1);

        try {
            $this->cart->addEdition($editionId, $quantity);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->back()
            ->with('success', 'Đã thêm phiên bản sách vào giỏ hàng của bạn.');
    }

    /**
     * Cập nhật số lượng của một dòng phiên bản sách trong giỏ hàng.
     *
     * Entry point: PATCH /gio-hang/cap-nhat/{edition} (`storefront.cart.update`)
     */
    public function update(UpdateCartItemRequest $request, BookEdition $edition): RedirectResponse
    {
        $quantity = (int) $request->validated()['quantity'];

        try {
            $this->cart->updateQuantity($edition->id, $quantity);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('storefront.cart.index')
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('storefront.cart.index')
            ->with('success', "Đã cập nhật số lượng cho phiên bản \"{$edition->edition_label}\".");
    }

    /**
     * Xóa một dòng phiên bản sách khỏi giỏ hàng.
     *
     * Entry point: DELETE /gio-hang/xoa/{edition} (`storefront.cart.destroy`)
     */
    public function destroy(BookEdition $edition): RedirectResponse
    {
        $this->cart->removeEdition($edition->id);

        return redirect()
            ->route('storefront.cart.index')
            ->with('success', "Đã xóa phiên bản \"{$edition->edition_label}\" khỏi giỏ hàng.");
    }

    /**
     * Làm trống toàn bộ giỏ hàng hiện tại.
     *
     * Entry point: DELETE /gio-hang/lam-trong (`storefront.cart.clear`)
     */
    public function clear(): RedirectResponse
    {
        $this->cart->clear();

        return redirect()
            ->route('storefront.cart.index')
            ->with('success', 'Đã làm trống toàn bộ giỏ hàng của bạn.');
    }
}
