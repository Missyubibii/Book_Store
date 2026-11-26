<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BookFormat;
use App\Enums\EditionStatus;
use App\Http\Controllers\Controller;
use App\Models\BookEdition;
use App\Models\Publisher;
use App\Services\Catalog\BookCollectionService;
use App\Services\Storefront\WishlistService;
use App\Support\UnicodeText;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP hiển thị trang khám phá nhà xuất bản công khai và các tác phẩm đã phát hành của đơn vị đó.
 *
 * Luồng xử lý:
 * GET /nha-xuat-ban/{publisher:slug} (`storefront.publishers.show`)
 *   -> PublisherDiscoveryController::show()
 *   -> Publisher::books()->published()->whereHas('activeEditions') + BookCollectionService::getPublishedCollectionsForPublisher()
 *   -> View `storefront.publishers.show`
 *
 * Quy tắc nghiệp vụ & hiển thị:
 * - Chỉ hiển thị tác phẩm ở trạng thái `published` có ít nhất một phiên bản `active`.
 * - Không bao giờ bịa đặt mô tả lịch sử nhà xuất bản khi `description` trống.
 * - Chỉ cho phép hiển thị liên kết website hợp lệ theo giao thức `http` hoặc `https`.
 */
class PublisherDiscoveryController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
        private readonly BookCollectionService $collections,
    ) {}

    /**
     * Hiển thị trang hồ sơ nhà xuất bản công khai kèm bộ lọc tìm kiếm, định dạng, ngôn ngữ, sắp xếp và bộ sưu tập liên quan.
     *
     * Entry point: GET /nha-xuat-ban/{publisher:slug} (`storefront.publishers.show`)
     * Output: View `storefront.publishers.show`
     */
    public function show(Request $request, Publisher $publisher): View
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

        $baseQuery = $publisher->books()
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
                    ->orWhereHas('authors', static fn ($aq) => $aq->where('name', 'like', $term))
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
            ? $this->collections->getPublishedCollectionsForPublisher($publisher, 3)
            : collect();

        return view('storefront.publishers.show', [
            'publisher' => $publisher,
            'safeWebsiteUrl' => $this->resolveSafeWebsiteUrl($publisher->website),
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

    /**
     * Chỉ chấp nhận đường dẫn website thuộc giao thức `http` hoặc `https` để đảm bảo an toàn khi hiển thị liên kết công khai.
     */
    private function resolveSafeWebsiteUrl(?string $website): ?string
    {
        if ($website === null) {
            return null;
        }

        $trimmed = trim($website);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $trimmed;
    }
}
