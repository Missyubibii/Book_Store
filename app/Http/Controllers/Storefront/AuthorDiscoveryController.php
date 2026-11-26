<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BookFormat;
use App\Enums\EditionStatus;
use App\Http\Controllers\Controller;
use App\Models\Author;
use App\Models\BookEdition;
use App\Services\Catalog\BookCollectionService;
use App\Services\Storefront\WishlistService;
use App\Support\UnicodeText;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP hiển thị trang khám phá tác giả công khai và các tác phẩm đã phát hành của tác giả đó.
 *
 * Luồng xử lý:
 * GET /tac-gia/{author:slug} (`storefront.authors.show`)
 *   -> AuthorDiscoveryController::show()
 *   -> Author::books()->published()->whereHas('activeEditions') + BookCollectionService::getPublishedCollectionsForAuthor()
 *   -> View `storefront.authors.show`
 *
 * Quy tắc nghiệp vụ & hiển thị:
 * - Chỉ hiển thị tác phẩm ở trạng thái `published` có ít nhất một phiên bản `active`.
 * - Không bao giờ bịa đặt tiểu sử tác giả khi dữ liệu `bio` trống.
 * - Tái sử dụng WishlistService và BookCollectionService (chống N+1, có phân trang 12 tác phẩm/trang).
 */
class AuthorDiscoveryController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
        private readonly BookCollectionService $collections,
    ) {}

    /**
     * Hiển thị trang hồ sơ tác giả công khai kèm bộ lọc tìm kiếm, định dạng, ngôn ngữ, sắp xếp và bộ sưu tập liên quan.
     *
     * Entry point: GET /tac-gia/{author:slug} (`storefront.authors.show`)
     * Output: View `storefront.authors.show`
     */
    public function show(Request $request, Author $author): View
    {
        $rawSearch = (string) ($request->query('tu-khoa', $request->query('search', '')));
        $search = UnicodeText::normalizeString($rawSearch);
        $format = trim((string) $request->query('dinh_dang', ''));
        $language = trim((string) $request->query('ngon_ngu', ''));
        $sort = trim((string) $request->query('sap_xep', 'moi_nhat')) ?: 'moi_nhat';

        if (! in_array($format, BookFormat::values(), true)) {
            $format = '';
        }

        if (! in_array($language, ['vi', 'en', 'other'], true)) {
            $language = '';
        }

        if (! in_array($sort, ['moi_nhat', 'gia_thap', 'gia_cao', 'ten_az'], true)) {
            $sort = 'moi_nhat';
        }

        $baseQuery = $author->books()
            ->published()
            ->whereHas('activeEditions');

        $totalPublishedBooksCount = (clone $baseQuery)->count();

        $query = (clone $baseQuery)
            ->with(['publisher', 'categories', 'authors', 'activeEditions']);

        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('books.title', 'like', $term)
                    ->orWhere('books.subtitle', 'like', $term)
                    ->orWhereHas('activeEditions', static function ($eq) use ($term): void {
                        $eq->where('isbn', 'like', $term)
                            ->orWhere('isbn_10', 'like', $term)
                            ->orWhere('sku', 'like', $term);
                    });
            });
        }

        if ($format !== '') {
            $query->whereHas('activeEditions', static function ($eq) use ($format): void {
                $eq->where('format', $format);
            });
        }

        if ($language !== '') {
            $query->where('books.language_code', $language);
        }

        $minPriceSubquery = BookEdition::query()
            ->selectRaw('MIN(price_vnd)')
            ->whereColumn('book_editions.book_id', 'books.id')
            ->where('status', EditionStatus::Active->value);

        match ($sort) {
            'gia_thap' => $query->orderBy($minPriceSubquery, 'asc')->latest('books.updated_at'),
            'gia_cao' => $query->orderBy($minPriceSubquery, 'desc')->latest('books.updated_at'),
            'ten_az' => $query->orderBy('books.title', 'asc'),
            default => $query->latest('books.updated_at'),
        };

        $relatedCollections = Schema::hasTable('book_collections')
            ? $this->collections->getPublishedCollectionsForAuthor($author, 3)
            : collect();

        return view('storefront.authors.show', [
            'author' => $author,
            'books' => $query->paginate(12)->withQueryString(),
            'totalPublishedBooksCount' => $totalPublishedBooksCount,
            'formatOptions' => BookFormat::cases(),
            'search' => $search,
            'selectedFormat' => $format,
            'selectedLanguage' => $language,
            'selectedSort' => $sort,
            'relatedCollections' => $relatedCollections,
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($request->user()),
        ]);
    }
}
