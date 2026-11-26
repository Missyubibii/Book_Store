<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Storefront\FilterStorefrontBooksRequest;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Services\Catalog\BookCollectionService;
use App\Services\Storefront\WishlistService;
use App\Support\UnicodeText;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP hiển thị danh mục sách công khai và trang chi tiết tác phẩm cho độc giả.
 *
 * Luồng xử lý:
 * GET /sach hoặc GET /sach/{slug} -> Storefront\BookCatalogController -> Book::published() -> Blade View
 *
 * Quy tắc bảo mật & hiển thị:
 * - Chỉ hiển thị tác phẩm ở trạng thái `published` có ít nhất một phiên bản `active`.
 * - Tuyệt đối không trả về đường dẫn tệp nội dung đầy đủ eBook (`full_content_path`); chỉ cho phép truy cập đọc thử công khai (`previewUrl()`).
 */
class BookCatalogController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
        private readonly BookCollectionService $collections,
    ) {}

    /**
     * Hiển thị danh mục sách công khai hỗ trợ tìm kiếm (tiêu đề Việt/Anh, tác giả, ISBN, SKU),
     * lọc theo thể loại cha/con, định dạng, ngôn ngữ, khoảng giá nguyên VNĐ và sắp xếp.
     *
     * Entry point: GET /sach (`storefront.books.index`)
     * Output: View `storefront.books.index`
     */
    public function index(FilterStorefrontBooksRequest $request): View
    {
        $validated = $request->validated();
        $rawSearch = (string) ($validated['search'] ?? $validated['tu-khoa'] ?? '');
        $search = UnicodeText::normalizeString($rawSearch);
        $categorySlug = trim((string) ($validated['the_loai'] ?? ''));
        $format = trim((string) ($validated['dinh_dang'] ?? ''));
        $language = trim((string) ($validated['ngon_ngu'] ?? ''));
        $minPrice = isset($validated['gia_tu']) && $validated['gia_tu'] !== '' ? (int) $validated['gia_tu'] : null;
        $maxPrice = isset($validated['gia_den']) && $validated['gia_den'] !== '' ? (int) $validated['gia_den'] : null;
        $sort = trim((string) ($validated['sap_xep'] ?? 'moi_nhat')) ?: 'moi_nhat';

        $query = Book::query()
            ->published()
            ->whereHas('activeEditions')
            ->with(['publisher', 'categories', 'authors', 'activeEditions']);

        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('title', 'like', $term)
                    ->orWhere('subtitle', 'like', $term)
                    ->orWhereHas('authors', static fn ($aq) => $aq->where('name', 'like', $term))
                    ->orWhereHas('activeEditions', static function ($eq) use ($term): void {
                        $eq->where('isbn', 'like', $term)
                            ->orWhere('isbn_10', 'like', $term)
                            ->orWhere('sku', 'like', $term);
                    });
            });
        }

        $selectedCategory = null;
        if ($categorySlug !== '') {
            $selectedCategory = BookCategory::query()
                ->active()
                ->with('children')
                ->where('slug', $categorySlug)
                ->first();

            if ($selectedCategory !== null) {
                $categoryIds = array_values(array_unique(array_merge(
                    [$selectedCategory->id],
                    $selectedCategory->children->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                )));
                $query->whereHas('categories', static function ($cq) use ($categoryIds): void {
                    $cq->whereIn('book_categories.id', $categoryIds);
                });
            } else {
                $query->whereHas('categories', static function ($cq) use ($categorySlug): void {
                    $cq->where('slug', $categorySlug);
                });
            }
        }

        if ($language !== '' && in_array($language, ['vi', 'en', 'other'], true)) {
            $query->where('language_code', $language);
        }

        if ($format !== '' || $minPrice !== null || $maxPrice !== null) {
            $query->whereHas('activeEditions', static function ($eq) use ($format, $minPrice, $maxPrice): void {
                if ($format !== '' && in_array($format, BookFormat::values(), true)) {
                    $eq->where('format', $format);
                }
                if ($minPrice !== null) {
                    $eq->where('price_vnd', '>=', $minPrice);
                }
                if ($maxPrice !== null) {
                    $eq->where('price_vnd', '<=', $maxPrice);
                }
            });
        }

        $minPriceSubquery = BookEdition::query()
            ->selectRaw('MIN(price_vnd)')
            ->whereColumn('book_editions.book_id', 'books.id')
            ->where('status', EditionStatus::Active->value);

        match ($sort) {
            'gia_thap' => $query->orderBy($minPriceSubquery, 'asc')->latest('updated_at'),
            'gia_cao' => $query->orderBy($minPriceSubquery, 'desc')->latest('updated_at'),
            'ten_az' => $query->orderBy('title', 'asc'),
            'nam_xb' => $query->orderByDesc('publication_year')->latest('updated_at'),
            default => $query->latest('updated_at'),
        };

        $categories = BookCategory::query()
            ->active()
            ->with('parent')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('storefront.books.index', [
            'books' => $query->paginate(12)->withQueryString(),
            'categories' => $categories,
            'parentCategories' => $categories->whereNull('parent_id')->values(),
            'selectedCategory' => $selectedCategory,
            'formatOptions' => BookFormat::cases(),
            'search' => $search,
            'selectedCategorySlug' => $categorySlug,
            'selectedFormat' => $format,
            'selectedLanguage' => $language,
            'minPrice' => $minPrice,
            'maxPrice' => $maxPrice,
            'selectedSort' => $sort,
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($request->user()),
        ]);
    }

    /**
     * Hiển thị trang chi tiết công khai của một tác phẩm sách đã phát hành.
     *
     * Entry point: GET /sach/{book:slug} (`storefront.books.show`)
     * Output: View `storefront.books.show` (hoặc 404 nếu tác phẩm chưa phát hành / không có phiên bản đang bán)
     */
    public function show(Request $request, Book $book): View
    {
        if ($book->status !== BookStatus::Published) {
            abort(404);
        }

        $relations = ['publisher', 'categories', 'authors', 'activeEditions'];
        if (Schema::hasTable('book_tags')) {
            $relations[] = 'tags';
        }
        if (Schema::hasTable('book_images')) {
            $relations[] = 'images';
        }
        $book->load($relations);

        if ($book->activeEditions->isEmpty()) {
            abort(404);
        }

        $relatedBooks = Book::query()
            ->published()
            ->whereKeyNot($book->id)
            ->whereHas('activeEditions')
            ->whereHas('categories', static function ($cq) use ($book): void {
                $cq->whereIn('book_categories.id', $book->categories->pluck('id'));
            })
            ->with(['publisher', 'categories', 'authors', 'activeEditions'])
            ->limit(4)
            ->get();

        $user = $request->user();
        $bookCollections = Schema::hasTable('book_collections')
            ? $this->collections->getPublishedCollectionsForBook($book, 3)
            : collect();

        return view('storefront.books.show', [
            'book' => $book,
            'printedEditions' => $book->activeEditions->where('format', BookFormat::Printed)->values(),
            'ebookEditions' => $book->activeEditions->where('format', BookFormat::Ebook)->values(),
            'relatedBooks' => $relatedBooks,
            'bookCollections' => $bookCollections,
            'isFavorited' => $this->wishlist->isFavorited($user, $book),
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($user),
        ]);
    }
}
