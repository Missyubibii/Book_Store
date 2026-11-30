<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\SaveBookEditionRequest;
use App\Http\Requests\Admin\Catalog\SaveBookRequest;
use App\Http\Requests\Admin\Catalog\UpdateBookStatusRequest;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Services\Catalog\BookCatalogService;
use App\Services\Catalog\BulkBookPublicationService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

/**
 * Điều phối HTTP cho quản trị Tác phẩm sách và Phiên bản bán hàng (Sách in / eBook).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> BookController -> FormRequest / Gate -> BookCatalogService -> Blade View / Redirect
 */
class BookController extends Controller
{
    public function __construct(
        private readonly BookCatalogService $bookCatalog,
        private readonly BulkBookPublicationService $bulkPublication,
    ) {}

    /**
     * Phát hành hàng loạt các tác phẩm sách được quản trị viên chọn tường minh từ danh sách.
     *
     * Entry point: POST /quan-tri/sach/phat-hanh-hang-loat (`admin.books.bulk-publish`)
     * Next step: BulkBookPublicationService::publishSelectedBooks() -> BookCatalogService::updateBookStatus()
     */
    public function bulkPublish(Request $request): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validate([
            'book_ids' => ['required', 'array', 'min:1'],
            'book_ids.*' => ['integer', 'exists:books,id'],
            'batch_id' => ['nullable', 'string', 'max:120'],
        ], [
            'book_ids.required' => 'Vui lòng chọn ít nhất một tác phẩm sách cần phát hành.',
            'book_ids.min' => 'Vui lòng chọn ít nhất một tác phẩm sách cần phát hành.',
        ]);

        $summary = $this->bulkPublication->publishSelectedBooks(
            actor: $request->user(),
            bookIds: array_map('intval', (array) $validated['book_ids']),
            batchId: isset($validated['batch_id']) ? (string) $validated['batch_id'] : null,
        );

        $parts = [
            "Phát hành thành công: {$summary['published_count']}/{$summary['total_selected']} sách",
        ];
        if ($summary['already_published_count'] > 0) {
            $parts[] = "bỏ qua {$summary['already_published_count']} sách đã phát hành";
        }
        if ($summary['blocked_count'] > 0) {
            $parts[] = "chặn {$summary['blocked_count']} sách chưa đủ điều kiện";
        }
        if ($summary['failed_count'] > 0) {
            $parts[] = "lỗi {$summary['failed_count']} sách";
        }

        $message = implode(' · ', $parts).'.';
        $flashType = $summary['published_count'] > 0 ? 'success' : 'error';

        return redirect()
            ->route('admin.books.index')
            ->with($flashType, $message);
    }

    /**
     * Hiển thị danh sách tác phẩm sách với bộ lọc thể loại, định dạng, trạng thái và tìm kiếm.
     *
     * Entry point: GET /quan-tri/sach (`admin.books.index`)
     * Output: View `admin.books.index`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Book::class);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'status' => trim((string) $request->query('status', '')),
            'category_id' => $request->integer('category_id') ?: null,
            'format' => trim((string) $request->query('format', '')),
        ];

        return view('admin.books.index', [
            'books' => $this->bookCatalog->paginateBooks($filters),
            'summary' => $this->bookCatalog->summaryMetrics(),
            'filters' => $filters,
            'statusOptions' => BookStatus::cases(),
            'formatOptions' => BookFormat::cases(),
            'categoryOptions' => BookCategory::query()->orderBy('sort_order')->orderBy('name')->get(),
        ]);
    }

    /**
     * Hiển thị biểu mẫu tạo mới tác phẩm sách.
     *
     * Entry point: GET /quan-tri/sach/tao-moi (`admin.books.create`)
     * Output: View `admin.books.create`
     */
    public function create(): View
    {
        Gate::authorize('create', Book::class);

        return view('admin.books.create', $this->formOptions());
    }

    /**
     * Lưu mới tác phẩm sách và điều hướng sang trang chi tiết để bổ sung phiên bản bán hàng.
     *
     * Entry point: POST /quan-tri/sach (`admin.books.store`)
     */
    public function store(SaveBookRequest $request): RedirectResponse
    {
        try {
            $book = $this->bookCatalog->createBook(
                actor: $request->user(),
                data: $request->validated(),
                coverFile: $request->file('cover'),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', "Đã tạo tác phẩm \"{$book->title}\". Bạn có thể thêm phiên bản sách in hoặc eBook bên dưới.");
    }

    /**
     * Hiển thị hồ sơ chi tiết tác phẩm kèm thẻ xem trước phiên bản bán hàng và biểu mẫu quản lý phiên bản.
     *
     * Entry point: GET /quan-tri/sach/{book} (`admin.books.show`)
     * Output: View `admin.books.show`
     */
    public function show(Request $request, Book $book): View
    {
        Gate::authorize('view', $book);

        $relations = ['publisher', 'categories', 'authors', 'editions', 'creator', 'updater'];
        if (\Illuminate\Support\Facades\Schema::hasTable('book_tags')) {
            $relations[] = 'tags';
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('book_images')) {
            $relations[] = 'images';
        }
        $book->load($relations);

        $editingEditionId = $request->integer('edit_edition') ?: null;
        $editingEdition = $editingEditionId !== null
            ? $book->editions->firstWhere('id', $editingEditionId)
            : null;

        return view('admin.books.show', [
            'book' => $book,
            'statusOptions' => BookStatus::cases(),
            'formatOptions' => BookFormat::cases(),
            'editionStatusOptions' => EditionStatus::cases(),
            'editingEdition' => $editingEdition,
        ]);
    }

    /**
     * Hiển thị biểu mẫu chỉnh sửa thông tin biên mục tác phẩm.
     *
     * Entry point: GET /quan-tri/sach/{book}/chinh-sua (`admin.books.edit`)
     * Output: View `admin.books.edit`
     */
    public function edit(Book $book): View
    {
        Gate::authorize('update', $book);

        $relations = ['categories', 'authors'];
        if (Schema::hasTable('book_tags')) {
            $relations[] = 'tags';
        }
        $book->load($relations);

        return view('admin.books.edit', array_merge($this->formOptions(), [
            'book' => $book,
        ]));
    }

    /**
     * Cập nhật thông tin biên mục tác phẩm sách.
     *
     * Entry point: PATCH /quan-tri/sach/{book} (`admin.books.update`)
     */
    public function update(SaveBookRequest $request, Book $book): RedirectResponse
    {
        try {
            $updated = $this->bookCatalog->updateBook(
                actor: $request->user(),
                book: $book,
                data: $request->validated(),
                coverFile: $request->file('cover'),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $updated)
            ->with('success', "Đã cập nhật thông tin tác phẩm \"{$updated->title}\".");
    }

    /**
     * Xóa an toàn tác phẩm sách cùng các phiên bản và tệp phương tiện liên quan (chặn nếu đã có đơn hàng).
     *
     * Entry point: DELETE /quan-tri/sach/{book} (`admin.books.destroy`)
     */
    public function destroy(Book $book): RedirectResponse
    {
        Gate::authorize('delete', $book);
        $title = $book->title;

        try {
            $this->bookCatalog->deleteBook($book);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.books.show', $book)
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.index')
            ->with('success', "Đã xóa tác phẩm \"{$title}\" cùng toàn bộ tệp ảnh và bản đọc thử liên quan.");
    }

    /**
     * Tải lên một hoặc nhiều hình ảnh vào thư viện ảnh sản phẩm của tác phẩm (hỗ trợ cả JSON AJAX và biểu mẫu chuẩn).
     *
     * Entry point: POST /quan-tri/sach/{book}/hinh-anh (`admin.books.images.store`)
     * Next step: BookCatalogService::addBookImage()
     * Output: JsonResponse (khi gọi từ gallery kéo-thả) hoặc RedirectResponse về `admin.books.show`.
     */
    public function storeImage(Request $request, Book $book): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $book);

        $validated = $request->validate([
            'image' => ['required_without:images', 'nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
            'images' => ['required_without:image', 'nullable', 'array', 'min:1', 'max:10'],
            'images.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
            'role' => ['nullable', 'string', 'in:cover,back_cover,gallery,sample_page'],
        ], [
            'image.required_without' => 'Vui lòng chọn ít nhất một tệp hình ảnh cần tải lên.',
            'images.required_without' => 'Vui lòng chọn ít nhất một tệp hình ảnh cần tải lên.',
            'image.image' => 'Tệp tải lên phải là hình ảnh hợp lệ.',
            'image.mimes' => 'Chỉ hỗ trợ hình ảnh định dạng JPG, PNG hoặc WebP.',
            'image.max' => 'Dung lượng mỗi hình ảnh tối đa là 3 MB.',
            'images.*.image' => 'Mỗi tệp tải lên phải là hình ảnh hợp lệ.',
            'images.*.mimes' => 'Chỉ hỗ trợ hình ảnh định dạng JPG, PNG hoặc WebP.',
            'images.*.max' => 'Dung lượng mỗi hình ảnh tối đa là 3 MB.',
            'images.max' => 'Chỉ có thể tải lên tối đa 10 ảnh trong một lần.',
        ]);

        $files = [];
        if ($request->hasFile('images')) {
            $files = array_values(array_filter((array) $request->file('images')));
        } elseif ($request->hasFile('image')) {
            $files = [$request->file('image')];
        }

        $role = (string) ($validated['role'] ?? 'gallery');
        $uploadedCount = 0;
        $duplicateCount = 0;
        $errors = [];

        foreach ($files as $file) {
            try {
                $this->bookCatalog->addBookImage(
                    book: $book->refresh(),
                    file: $file,
                    role: $role,
                );
                $uploadedCount++;
            } catch (DomainInvariantException $exception) {
                if ($exception->invariantCode === 'catalog.duplicate_book_image') {
                    $duplicateCount++;
                } else {
                    $errors[] = $exception->getMessage();
                }
            }
        }

        $messageParts = [];
        if ($uploadedCount > 0) {
            $messageParts[] = "Đã tải lên {$uploadedCount} hình ảnh mới.";
        }
        if ($duplicateCount > 0) {
            $messageParts[] = "Bỏ qua {$duplicateCount} ảnh trùng lặp đã có trong thư viện.";
        }
        if ($errors !== []) {
            $messageParts[] = implode(' ', array_unique($errors));
        }
        $message = $messageParts !== [] ? implode(' ', $messageParts) : 'Không có hình ảnh nào được thêm.';

        if ($request->expectsJson()) {
            $status = $uploadedCount > 0 ? 200 : 422;

            return response()->json([
                'ok' => $uploadedCount > 0,
                'message' => $message,
                'uploaded_count' => $uploadedCount,
                'duplicate_count' => $duplicateCount,
                'images' => $this->serializeGalleryImages($book->refresh()),
            ], $status);
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with($uploadedCount > 0 ? 'success' : 'error', $message);
    }

    /**
     * Đặt một hình ảnh hiện có làm ảnh bìa chính (`cover`) của tác phẩm.
     *
     * Entry point: PATCH /quan-tri/sach/{book}/hinh-anh/{image}/anh-bia (`admin.books.images.primary`)
     * Next step: BookCatalogService::setPrimaryBookImage()
     */
    public function setPrimaryImage(Request $request, Book $book, BookImage $image): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $book);

        try {
            $this->bookCatalog->setPrimaryBookImage($book, $image);
        } catch (DomainInvariantException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $exception->getMessage()], $exception->statusCode);
            }

            return redirect()
                ->route('admin.books.show', $book)
                ->with('error', $exception->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Đã đặt hình ảnh được chọn làm ảnh bìa chính.',
                'images' => $this->serializeGalleryImages($book->refresh()),
            ]);
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', 'Đã đặt hình ảnh được chọn làm ảnh bìa chính.');
    }

    /**
     * Xóa một hình ảnh khỏi thư viện sản phẩm của tác phẩm (hỗ trợ cả JSON AJAX và biểu mẫu chuẩn).
     *
     * Entry point: DELETE /quan-tri/sach/{book}/hinh-anh/{image} (`admin.books.images.destroy`)
     */
    public function destroyImage(Request $request, Book $book, BookImage $image): RedirectResponse|JsonResponse
    {
        Gate::authorize('update', $book);

        try {
            $this->bookCatalog->deleteBookImage($book, $image);
        } catch (DomainInvariantException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $exception->getMessage()], $exception->statusCode);
            }

            return redirect()
                ->route('admin.books.show', $book)
                ->with('error', $exception->getMessage());
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => 'Đã xóa hình ảnh khỏi thư viện sản phẩm.',
                'images' => $this->serializeGalleryImages($book->refresh()),
            ]);
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', 'Đã xóa hình ảnh khỏi thư viện sản phẩm.');
    }

    /**
     * Chuẩn hóa danh sách hình ảnh của sách phục vụ đồng bộ tức thì cho bộ thư viện ảnh quản trị.
     *
     * @return list<array<string, mixed>>
     */
    private function serializeGalleryImages(Book $book): array
    {
        if (! Schema::hasTable('book_images')) {
            return [];
        }

        $book->load('images');

        return $book->images->map(static function (BookImage $img) use ($book): array {
            $isCover = $img->role === 'cover' || ($book->cover_path !== null && $book->cover_path === $img->image_path);

            return [
                'id' => $img->id,
                'url' => $img->url(),
                'alt' => $img->alt_text ?: $book->title,
                'role' => $img->role,
                'is_cover' => $isCover,
                'width' => $img->width,
                'height' => $img->height,
                'delete_url' => route('admin.books.images.destroy', [$book, $img], false),
                'primary_url' => route('admin.books.images.primary', [$book, $img], false),
            ];
        })->values()->all();
    }

    /**
     * Chuyển đổi trạng thái phát hành của tác phẩm sách (Bản nháp / Đang phát hành / Ngừng kinh doanh).
     *
     * Entry point: PATCH /quan-tri/sach/{book}/trang-thai (`admin.books.status.update`)
     */
    public function updateStatus(UpdateBookStatusRequest $request, Book $book): RedirectResponse
    {
        $newStatus = BookStatus::from((string) $request->validated('status'));

        try {
            $updated = $this->bookCatalog->updateBookStatus($request->user(), $book, $newStatus);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.books.show', $book)
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $updated)
            ->with('success', "Đã chuyển trạng thái tác phẩm sang \"{$updated->status->label()}\".");
    }

    /**
     * Thêm mới phiên bản bán hàng (Sách in / eBook) cho tác phẩm.
     *
     * Entry point: POST /quan-tri/sach/{book}/phien-ban (`admin.books.editions.store`)
     */
    public function storeEdition(SaveBookEditionRequest $request, Book $book): RedirectResponse
    {
        try {
            $edition = $this->bookCatalog->createEdition(
                book: $book,
                data: $request->validated(),
                previewFile: $request->file('preview_file'),
                fullContentFile: $request->file('full_content_file'),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.books.show', $book)
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', "Đã thêm phiên bản \"{$edition->edition_label}\" ({$edition->sku}).");
    }

    /**
     * Cập nhật phiên bản bán hàng thuộc tác phẩm.
     *
     * Entry point: PATCH /quan-tri/sach/{book}/phien-ban/{edition} (`admin.books.editions.update`)
     */
    public function updateEdition(SaveBookEditionRequest $request, Book $book, BookEdition $edition): RedirectResponse
    {
        try {
            $updated = $this->bookCatalog->updateEdition(
                book: $book,
                edition: $edition,
                data: $request->validated(),
                previewFile: $request->file('preview_file'),
                fullContentFile: $request->file('full_content_file'),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.books.show', ['book' => $book, 'edit_edition' => $edition->id])
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', "Đã cập nhật phiên bản \"{$updated->edition_label}\" ({$updated->sku}).");
    }

    /**
     * Xóa an toàn một phiên bản bán hàng thuộc tác phẩm.
     *
     * Entry point: DELETE /quan-tri/sach/{book}/phien-ban/{edition} (`admin.books.editions.destroy`)
     */
    public function destroyEdition(Book $book, BookEdition $edition): RedirectResponse
    {
        Gate::authorize('update', $book);
        $label = $edition->edition_label;

        try {
            $this->bookCatalog->deleteEdition($book, $edition);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->route('admin.books.show', $book)
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.books.show', $book)
            ->with('success', "Đã xóa phiên bản \"{$label}\".");
    }

    /**
     * Danh sách lựa chọn dùng chung cho biểu mẫu tạo/sửa tác phẩm.
     *
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'categories' => BookCategory::query()->orderBy('sort_order')->orderBy('name')->get(),
            'authors' => Author::query()->orderBy('name')->get(),
            'publishers' => Publisher::query()->orderBy('name')->get(),
            'tags' => Schema::hasTable('book_tags') ? BookTag::query()->orderBy('name')->get() : collect(),
            'statusOptions' => BookStatus::cases(),
        ];
    }
}
