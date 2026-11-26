<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Services\Catalog\BookCollectionService;
use App\Services\Storefront\WishlistService;
use BackedEnum;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP hiển thị trang chi tiết công khai của một Bộ sưu tập sách đã phát hành.
 *
 * Luồng xử lý:
 * GET /bo-suu-tap/{slug} (`storefront.collections.show`)
 *   -> CollectionDiscoveryController::show()
 *   -> BookCollectionService::findPublishedBySlug() -> Truy vấn sách thành viên hợp lệ (có phân trang)
 *   -> View `storefront.collections.show`
 *
 * Quy tắc bảo mật & hiển thị:
 * - Trả về HTTP 404 nếu bảng chưa tồn tại, bộ sưu tập không tồn tại hoặc không ở trạng thái `published`.
 * - Chỉ hiển thị tác phẩm đã phát hành (`published`), có ít nhất một phiên bản `active` và không bị loại trừ (`is_excluded = false`).
 * - Sắp xếp ưu tiên các tác phẩm được ghim (`is_pinned DESC`), sau đó theo thứ tự tuyển chọn (`sort_order ASC`).
 */
class CollectionDiscoveryController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
        private readonly BookCollectionService $collections,
    ) {}

    /**
     * Hiển thị trang công khai của một bộ sưu tập sách đã phát hành kèm danh sách tác phẩm phân trang.
     *
     * Entry point: GET /bo-suu-tap/{slug} (`storefront.collections.show`)
     * Output: View `storefront.collections.show` (hoặc HTTP 404 nếu không hợp lệ)
     */
    public function show(Request $request, string $slug): View
    {
        if (! Schema::hasTable('book_collections') || ! Schema::hasTable('book_collection_items')) {
            abort(404);
        }

        $collection = $this->collections->findPublishedBySlug($slug);
        if ($collection === null) {
            abort(404);
        }

        $books = Book::query()
            ->select('books.*')
            ->join('book_collection_items', 'book_collection_items.book_id', '=', 'books.id')
            ->where('book_collection_items.book_collection_id', $collection->id)
            ->where('book_collection_items.is_excluded', false)
            ->published()
            ->whereHas('activeEditions')
            ->with(['publisher', 'categories', 'authors', 'activeEditions'])
            ->orderByDesc('book_collection_items.is_pinned')
            ->orderBy('book_collection_items.sort_order')
            ->orderBy('book_collection_items.id')
            ->paginate(12)
            ->withQueryString();

        $typeValue = $collection->type instanceof BackedEnum
            ? (string) $collection->type->value
            : (string) $collection->type;

        $consumerSourceLabel = match ($typeValue) {
            'manual' => 'Tuyển chọn biên tập',
            'rule_based' => 'Tuyển chọn theo chủ đề',
            'ai_proposed' => 'Gợi ý tuyển chọn Book_Store',
            default => 'Bộ sưu tập Book_Store',
        };

        return view('storefront.collections.show', [
            'collection' => $collection,
            'books' => $books,
            'consumerSourceLabel' => $consumerSourceLabel,
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($request->user()),
        ]);
    }
}
