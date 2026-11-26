<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\SaveAuthorRequest;
use App\Http\Requests\Admin\Catalog\SaveBookTagRequest;
use App\Http\Requests\Admin\Catalog\SavePublisherRequest;
use App\Http\Requests\Admin\Catalog\StoreBookCategoryRequest;
use App\Http\Requests\Admin\Catalog\UpdateBookCategoryRequest;
use App\Models\Author;
use App\Models\BookCategory;
use App\Models\Publisher;
use App\Services\Catalog\CatalogTaxonomyService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối HTTP cho trung tâm phân loại danh mục sách (Thể loại, Tác giả, Nhà xuất bản).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> CatalogTaxonomyController -> FormRequest / Gate -> CatalogTaxonomyService -> Blade View / Redirect
 */
class CatalogTaxonomyController extends Controller
{
    public function __construct(
        private readonly CatalogTaxonomyService $taxonomyService,
    ) {}

    /**
     * Hiển thị giao diện quản trị phân loại danh mục theo 3 thẻ (Thể loại, Tác giả, Nhà xuất bản).
     *
     * Entry point: GET /quan-tri/danh-muc-sach (`admin.catalog.taxonomy.index`)
     * Output: View `admin.catalog.taxonomy`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', BookCategory::class);

        $tab = (string) $request->query('tab', 'categories');
        if (! in_array($tab, ['categories', 'authors', 'publishers'], true)) {
            $tab = 'categories';
        }

        $search = trim((string) $request->query('search', ''));
        $editId = $request->integer('edit') ?: null;

        $categories = $tab === 'categories'
            ? $this->taxonomyService->paginateCategories($search)
            : null;
        $authors = $tab === 'authors'
            ? $this->taxonomyService->paginateAuthors($search)
            : null;
        $publishers = $tab === 'publishers'
            ? $this->taxonomyService->paginatePublishers($search)
            : null;

        $editingCategory = $tab === 'categories' && $editId !== null ? BookCategory::query()->find($editId) : null;
        $editingAuthor = $tab === 'authors' && $editId !== null ? Author::query()->find($editId) : null;
        $editingPublisher = $tab === 'publishers' && $editId !== null ? Publisher::query()->find($editId) : null;

        $parentCategoryOptions = BookCategory::query()
            ->when($editingCategory !== null, static fn ($q) => $q->where('id', '!=', $editingCategory->id))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('admin.catalog.taxonomy', [
            'activeTab' => $tab,
            'search' => $search,
            'categories' => $categories,
            'authors' => $authors,
            'publishers' => $publishers,
            'counts' => [
                'categories' => BookCategory::query()->count(),
                'authors' => Author::query()->count(),
                'publishers' => Publisher::query()->count(),
            ],
            'parentCategoryOptions' => $parentCategoryOptions,
            'editingCategory' => $editingCategory,
            'editingAuthor' => $editingAuthor,
            'editingPublisher' => $editingPublisher,
        ]);
    }

    /**
     * Lưu mới một thể loại sách (hỗ trợ cả biểu mẫu chuẩn và thêm nhanh JSON từ trang Tạo/Sửa sách).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/the-loai (`admin.catalog.categories.store`)
     */
    public function storeCategory(StoreBookCategoryRequest $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validated();

        if ($request->expectsJson()) {
            $existing = $this->taxonomyService->findExistingCategoryByName((string) $validated['name']);
            if ($existing !== null) {
                return response()->json([
                    'status' => 'duplicate',
                    'message' => "Thể loại \"{$existing->name}\" đã tồn tại. Bạn có thể chọn ngay mục này.",
                    'existing' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'slug' => $existing->slug,
                        'parent_id' => $existing->parent_id,
                    ],
                ], 409);
            }

            $category = $this->taxonomyService->createCategory($validated);

            return response()->json([
                'status' => 'created',
                'message' => "Đã thêm thể loại \"{$category->name}\".",
                'item' => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                    'parent_id' => $category->parent_id,
                ],
            ], 201);
        }

        $category = $this->taxonomyService->createCategory($validated);

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'categories'])
            ->with('success', "Đã tạo thể loại sách \"{$category->name}\".");
    }

    /**
     * Cập nhật một thể loại sách hiện có.
     *
     * Entry point: PATCH /quan-tri/danh-muc-sach/the-loai/{category} (`admin.catalog.categories.update`)
     */
    public function updateCategory(UpdateBookCategoryRequest $request, BookCategory $category): RedirectResponse
    {
        try {
            $updated = $this->taxonomyService->updateCategory($category, $request->validated());
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.catalog.taxonomy.index', ['tab' => 'categories', 'edit' => $category->id])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'categories'])
            ->with('success', "Đã cập nhật thể loại \"{$updated->name}\".");
    }

    /**
     * Xóa an toàn một thể loại sách khi không còn ràng buộc dữ liệu.
     *
     * Entry point: DELETE /quan-tri/danh-muc-sach/the-loai/{category} (`admin.catalog.categories.destroy`)
     */
    public function destroyCategory(BookCategory $category): RedirectResponse
    {
        Gate::authorize('delete', $category);
        $name = $category->name;

        try {
            $this->taxonomyService->deleteCategory($category);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.catalog.taxonomy.index', ['tab' => 'categories'])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'categories'])
            ->with('success', "Đã xóa thể loại \"{$name}\".");
    }

    /**
     * Lưu mới một tác giả (hỗ trợ cả biểu mẫu chuẩn và thêm nhanh JSON từ trang Tạo/Sửa sách).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/tac-gia (`admin.catalog.authors.store`)
     */
    public function storeAuthor(SaveAuthorRequest $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validated();

        if ($request->expectsJson()) {
            $existing = $this->taxonomyService->findExistingAuthorByName((string) $validated['name']);
            if ($existing !== null) {
                return response()->json([
                    'status' => 'duplicate',
                    'message' => "Tác giả \"{$existing->name}\" đã tồn tại. Bạn có thể chọn ngay mục này.",
                    'existing' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'slug' => $existing->slug,
                    ],
                ], 409);
            }

            $author = $this->taxonomyService->createAuthor($validated);

            return response()->json([
                'status' => 'created',
                'message' => "Đã thêm tác giả \"{$author->name}\".",
                'item' => [
                    'id' => $author->id,
                    'name' => $author->name,
                    'slug' => $author->slug,
                ],
            ], 201);
        }

        $author = $this->taxonomyService->createAuthor($validated);

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'authors'])
            ->with('success', "Đã thêm tác giả \"{$author->name}\".");
    }

    /**
     * Cập nhật hồ sơ tác giả.
     *
     * Entry point: PATCH /quan-tri/danh-muc-sach/tac-gia/{author} (`admin.catalog.authors.update`)
     */
    public function updateAuthor(SaveAuthorRequest $request, Author $author): RedirectResponse
    {
        $updated = $this->taxonomyService->updateAuthor($author, $request->validated());

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'authors'])
            ->with('success', "Đã cập nhật tác giả \"{$updated->name}\".");
    }

    /**
     * Xóa an toàn hồ sơ tác giả.
     *
     * Entry point: DELETE /quan-tri/danh-muc-sach/tac-gia/{author} (`admin.catalog.authors.destroy`)
     */
    public function destroyAuthor(Author $author): RedirectResponse
    {
        Gate::authorize('delete', $author);
        $name = $author->name;

        try {
            $this->taxonomyService->deleteAuthor($author);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.catalog.taxonomy.index', ['tab' => 'authors'])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'authors'])
            ->with('success', "Đã xóa tác giả \"{$name}\".");
    }

    /**
     * Lưu mới một nhà xuất bản (hỗ trợ cả biểu mẫu chuẩn và thêm nhanh JSON từ trang Tạo/Sửa sách).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/nha-xuat-ban (`admin.catalog.publishers.store`)
     */
    public function storePublisher(SavePublisherRequest $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validated();

        if ($request->expectsJson()) {
            $existing = $this->taxonomyService->findExistingPublisherByName((string) $validated['name']);
            if ($existing !== null) {
                return response()->json([
                    'status' => 'duplicate',
                    'message' => "Nhà xuất bản \"{$existing->name}\" đã tồn tại. Bạn có thể chọn ngay mục này.",
                    'existing' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'slug' => $existing->slug,
                    ],
                ], 409);
            }

            $publisher = $this->taxonomyService->createPublisher($validated);

            return response()->json([
                'status' => 'created',
                'message' => "Đã thêm nhà xuất bản \"{$publisher->name}\".",
                'item' => [
                    'id' => $publisher->id,
                    'name' => $publisher->name,
                    'slug' => $publisher->slug,
                ],
            ], 201);
        }

        $publisher = $this->taxonomyService->createPublisher($validated);

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'publishers'])
            ->with('success', "Đã thêm nhà xuất bản \"{$publisher->name}\".");
    }

    /**
     * Lưu mới một thẻ mô tả dùng chung (`book_tags`) kèm ánh xạ thể loại nếu có.
     *
     * Entry point: POST /quan-tri/danh-muc-sach/the-mo-ta (`admin.catalog.tags.store`)
     */
    public function storeTag(SaveBookTagRequest $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validated();

        if ($request->expectsJson()) {
            $existing = $this->taxonomyService->findExistingTagByName((string) $validated['name']);
            if ($existing !== null) {
                return response()->json([
                    'status' => 'duplicate',
                    'message' => "Thẻ mô tả \"#{$existing->name}\" đã tồn tại. Bạn có thể chọn ngay thẻ này.",
                    'existing' => [
                        'id' => $existing->id,
                        'name' => $existing->name,
                        'slug' => $existing->slug,
                    ],
                ], 409);
            }

            $tag = $this->taxonomyService->createTag($validated);

            return response()->json([
                'status' => 'created',
                'message' => "Đã thêm thẻ mô tả \"#{$tag->name}\".",
                'item' => [
                    'id' => $tag->id,
                    'name' => $tag->name,
                    'slug' => $tag->slug,
                ],
            ], 201);
        }

        $tag = $this->taxonomyService->createTag($validated);

        return redirect()
            ->back()
            ->with('success', "Đã thêm thẻ mô tả \"#{$tag->name}\".");
    }

    /**
     * Cập nhật hồ sơ nhà xuất bản.
     *
     * Entry point: PATCH /quan-tri/danh-muc-sach/nha-xuat-ban/{publisher} (`admin.catalog.publishers.update`)
     */
    public function updatePublisher(SavePublisherRequest $request, Publisher $publisher): RedirectResponse
    {
        $updated = $this->taxonomyService->updatePublisher($publisher, $request->validated());

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'publishers'])
            ->with('success', "Đã cập nhật nhà xuất bản \"{$updated->name}\".");
    }

    /**
     * Xóa an toàn nhà xuất bản.
     *
     * Entry point: DELETE /quan-tri/danh-muc-sach/nha-xuat-ban/{publisher} (`admin.catalog.publishers.destroy`)
     */
    public function destroyPublisher(Publisher $publisher): RedirectResponse
    {
        Gate::authorize('delete', $publisher);
        $name = $publisher->name;

        try {
            $this->taxonomyService->deletePublisher($publisher);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.catalog.taxonomy.index', ['tab' => 'publishers'])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.taxonomy.index', ['tab' => 'publishers'])
            ->with('success', "Đã xóa nhà xuất bản \"{$name}\".");
    }
}
