<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\CollectionPlacement;
use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookTag;
use App\Services\Catalog\BookCollectionService;
use App\Services\Storefront\WishlistService;
use App\Support\UnicodeText;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class HomeController extends Controller
{
    public function __construct(
        private readonly WishlistService $wishlist,
        private readonly BookCollectionService $collections,
    ) {}

    /**
     * Hiển thị trang chủ công khai của hiệu sách trực tuyến Book_Store.
     *
     * Flow: GET / (route 'home', không yêu cầu đăng nhập)
     *       -> HomeController::__invoke()
     *       -> Truy vấn các tác phẩm `published` có phiên bản `active` (Sách nổi bật, Sách mới, Tiêu điểm Hero),
     *          cây Thể loại cha-con đang hoạt động (`parentCategories`), Thẻ chủ đề đọc (`curatedTags`) và thống kê ngôn ngữ
     *       -> View 'welcome' (kế thừa `layouts.storefront`, thiết kế iOS 27 Liquid White).
     */
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $keyword = UnicodeText::normalizeString((string) $request->query('tu-khoa', ''));

        $hasCatalogTables = Schema::hasTable('books') && Schema::hasTable('book_editions');
        $publishedBaseQuery = $hasCatalogTables
            ? Book::query()->published()->whereHas('activeEditions')
            : null;

        $publishedBooksCount = $publishedBaseQuery !== null ? (clone $publishedBaseQuery)->count() : 0;

        $featuredBooks = ($publishedBooksCount > 0 && $publishedBaseQuery !== null)
            ? (clone $publishedBaseQuery)
                ->where('is_featured', true)
                ->with(['publisher', 'categories', 'authors', 'activeEditions'])
                ->latest('updated_at')
                ->limit(4)
                ->get()
            : collect();

        $recentBooks = ($publishedBooksCount > 0 && $publishedBaseQuery !== null)
            ? (clone $publishedBaseQuery)
                ->with(['publisher', 'categories', 'authors', 'activeEditions'])
                ->latest('updated_at')
                ->limit(8)
                ->get()
            : collect();

        $heroShowcaseBooks = collect();
        if ($publishedBooksCount > 0 && $publishedBaseQuery !== null) {
            $heroShowcaseBooks = (clone $publishedBaseQuery)
                ->with(['authors', 'activeEditions'])
                ->orderByRaw('CASE WHEN cover_path IS NOT NULL AND cover_path != "" THEN 0 ELSE 1 END')
                ->orderByDesc('is_featured')
                ->latest('updated_at')
                ->limit(3)
                ->get();
        }

        $vietnameseBooksCount = ($publishedBooksCount > 0 && $publishedBaseQuery !== null)
            ? (clone $publishedBaseQuery)->where('language_code', 'vi')->count()
            : 0;

        $englishBooksCount = ($publishedBooksCount > 0 && $publishedBaseQuery !== null)
            ? (clone $publishedBaseQuery)->where('language_code', 'en')->count()
            : 0;

        $hasCategoryTable = Schema::hasTable('book_categories');
        $parentCategories = $hasCategoryTable
            ? BookCategory::query()
                ->active()
                ->whereNull('parent_id')
                ->with([
                    'children' => static function ($q): void {
                        $q->active()->orderBy('sort_order')->orderBy('name');
                    },
                ])
                ->when($hasCatalogTables, static function ($q): void {
                    $q->withCount([
                        'books as published_books_count' => static function ($bq): void {
                            $bq->published()->whereHas('activeEditions');
                        },
                    ]);
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->limit(6)
                ->get()
            : collect();

        $activeCategories = $hasCategoryTable
            ? BookCategory::query()
                ->active()
                ->when($hasCatalogTables, static function ($q): void {
                    $q->withCount([
                        'books as published_books_count' => static function ($bq): void {
                            $bq->published()->whereHas('activeEditions');
                        },
                    ]);
                })
                ->orderBy('sort_order')
                ->orderBy('name')
                ->limit(12)
                ->get()
            : collect();

        $curatedTags = Schema::hasTable('book_tags')
            ? BookTag::query()
                ->active()
                ->orderBy('name')
                ->limit(16)
                ->get()
            : collect();

        $searchResults = collect();
        if ($keyword !== '' && $publishedBooksCount > 0 && $publishedBaseQuery !== null) {
            $term = '%'.$keyword.'%';
            $searchResults = (clone $publishedBaseQuery)
                ->with(['publisher', 'categories', 'authors', 'activeEditions'])
                ->where(static function ($q) use ($term): void {
                    $q->where('title', 'like', $term)
                        ->orWhere('subtitle', 'like', $term)
                        ->orWhereHas('authors', static fn ($aq) => $aq->where('name', 'like', $term))
                        ->orWhereHas('activeEditions', static fn ($eq) => $eq->where('isbn', 'like', $term)->orWhere('sku', 'like', $term));
                })
                ->latest('updated_at')
                ->limit(8)
                ->get();
        }

        $homepageCollections = Schema::hasTable('book_collections')
            ? $this->collections->getPublishedCollectionsForPlacement(CollectionPlacement::Homepage, 4)
            : collect();

        return view('welcome', [
            'currentUser' => $user,
            'needsEmailVerification' => $user !== null && ! $user->hasVerifiedEmail(),
            'publishedBooksCount' => $publishedBooksCount,
            'featuredBooks' => $featuredBooks,
            'recentBooks' => $recentBooks,
            'heroShowcaseBooks' => $heroShowcaseBooks,
            'parentCategories' => $parentCategories,
            'activeCategories' => $activeCategories,
            'curatedTags' => $curatedTags,
            'vietnameseBooksCount' => $vietnameseBooksCount,
            'englishBooksCount' => $englishBooksCount,
            'searchResults' => $searchResults,
            'homepageCollections' => $homepageCollections,
            'favoriteBookIds' => $this->wishlist->favoriteBookIds($user),
        ]);
    }
}
