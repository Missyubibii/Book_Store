<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Services\Storefront\WishlistService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Điều phối HTTP cho Tủ sách Yêu thích (Wishlist / Favorites) của độc giả đã đăng nhập.
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`) -> Storefront\WishlistController -> WishlistService -> JSON (Fetch AJAX) hoặc Redirect (Fallback HTML Form)
 */
class WishlistController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
    ) {}

    /**
     * Hiển thị danh sách tác phẩm đã phát hành trong tủ sách yêu thích của độc giả.
     *
     * Entry point: GET /yeu-thich (`storefront.wishlist.index`)
     */
    public function index(Request $request): View
    {
        $user = $request->user();

        return view('storefront.wishlist.index', [
            'books' => $this->wishlist->listFavorites($user),
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($user),
        ]);
    }

    /**
     * Thêm một tác phẩm đã phát hành vào tủ sách yêu thích.
     *
     * Entry point: POST /yeu-thich/{book} (`storefront.wishlist.store`)
     * - Trả JSON khi client gọi qua `fetch()` (`Accept: application/json`) để không tải lại trang hay đặt lại vị trí cuộn.
     * - Giữ nguyên redirect cho biểu mẫu HTML chuẩn khi trình duyệt tắt JavaScript.
     */
    public function store(Request $request, Book $book): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $this->wishlist->add($user, $book);
        $message = "Đã lưu \"{$book->title}\" vào tủ sách yêu thích của bạn.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'favorited' => true,
                'book_id' => $book->id,
                'favorite_count' => count($this->wishlist->favoriteBookIds($user)),
                'message' => $message,
            ]);
        }

        return redirect()
            ->back()
            ->with('success', $message);
    }

    /**
     * Xóa một tác phẩm khỏi tủ sách yêu thích.
     *
     * Entry point: DELETE /yeu-thich/{book} (`storefront.wishlist.destroy`)
     * - Trả JSON khi client gọi qua `fetch()` (`Accept: application/json`) để không tải lại trang hay đặt lại vị trí cuộn.
     * - Giữ nguyên redirect cho biểu mẫu HTML chuẩn khi trình duyệt tắt JavaScript.
     */
    public function destroy(Request $request, Book $book): RedirectResponse|JsonResponse
    {
        $user = $request->user();
        $this->wishlist->remove($user, $book);
        $message = "Đã bỏ \"{$book->title}\" khỏi tủ sách yêu thích.";

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'favorited' => false,
                'book_id' => $book->id,
                'favorite_count' => count($this->wishlist->favoriteBookIds($user)),
                'message' => $message,
            ]);
        }

        return redirect()
            ->back()
            ->with('success', $message);
    }
}
