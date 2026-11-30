<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\User;
use App\Services\CatalogImport\BookMediaImportService;
use App\Support\UnicodeText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Dịch vụ nghiệp vụ quản lý Tác phẩm sách và Phiên bản bán hàng (Sách in / eBook).
 *
 * Luồng xử lý:
 * BookController -> BookCatalogService -> Book / BookEdition / Pivot -> SQLite & File Storage
 *
 * Quy tắc bất biến:
 * - Một tác phẩm có thể sở hữu nhiều phiên bản sách in (`printed`) và eBook (`ebook`).
 * - Chỉ được phát hành (`published`) khi tác phẩm có ít nhất 1 phiên bản đang bán (`active`).
 * - Giá bán lưu dạng số nguyên dương VNĐ; giá so sánh (nếu có) không được thấp hơn giá bán.
 * - Tệp đọc thử (`preview_file_path`) lưu đĩa `public`; tệp nội dung đầy đủ eBook (`full_content_path`)
 *   chỉ lưu đĩa riêng tư `local`, tách biệt hoàn toàn và không bao giờ công khai.
 */
class BookCatalogService
{
    public function __construct(
        private readonly BookIdentifierService $identifiers,
        private readonly BookMediaImportService $mediaService,
    ) {}

    /**
     * Truy vấn danh sách tác phẩm quản trị có lọc, tìm kiếm và phân trang.
     *
     * @param  array{search?: string, status?: string, category_id?: int|null, format?: string}  $filters
     */
    public function paginateBooks(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = Book::query()
            ->with(['publisher', 'categories', 'authors', 'editions'])
            ->latest('updated_at');

        $search = UnicodeText::normalizeString((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('title', 'like', $term)
                    ->orWhere('subtitle', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhereHas('editions', static function ($eq) use ($term): void {
                        $eq->where('sku', 'like', $term)
                            ->orWhere('isbn', 'like', $term);
                    })
                    ->orWhereHas('authors', static function ($aq) use ($term): void {
                        $aq->where('name', 'like', $term);
                    });
            });
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, BookStatus::values(), true)) {
            $query->where('status', $status);
        }

        $categoryId = $filters['category_id'] ?? null;
        if ($categoryId !== null && $categoryId > 0) {
            $query->whereHas('categories', static function ($cq) use ($categoryId): void {
                $cq->where('book_categories.id', $categoryId);
            });
        }

        $format = trim((string) ($filters['format'] ?? ''));
        if ($format !== '' && in_array($format, BookFormat::values(), true)) {
            $query->whereHas('editions', static function ($eq) use ($format): void {
                $eq->where('format', $format);
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Thống kê tổng quan danh mục sách cho các thẻ KPI quản trị.
     *
     * @return array{total_books: int, published_books: int, printed_editions: int, ebook_editions: int}
     */
    public function summaryMetrics(): array
    {
        return [
            'total_books' => Book::query()->count(),
            'published_books' => Book::query()->where('status', BookStatus::Published->value)->count(),
            'printed_editions' => BookEdition::query()->where('format', BookFormat::Printed->value)->count(),
            'ebook_editions' => BookEdition::query()->where('format', BookFormat::Ebook->value)->count(),
        ];
    }

    /**
     * Tạo mới một tác phẩm sách kèm phân loại thể loại, thẻ, tác giả và ảnh bìa (lưu trong thư mục di động của sách).
     *
     * @param  array<string, mixed>  $data
     */
    public function createBook(User $actor, array $data, ?UploadedFile $coverFile = null): Book
    {
        $storedCoverPath = null;

        try {
            return DB::transaction(function () use ($actor, $data, $coverFile, &$storedCoverPath): Book {
                $title = UnicodeText::normalizeString((string) $data['title']);
                $status = BookStatus::tryFrom((string) ($data['status'] ?? BookStatus::Draft->value)) ?? BookStatus::Draft;

                // Tác phẩm mới chưa có phiên bản bán hàng không thể phát hành ngay lập tức.
                if ($status === BookStatus::Published) {
                    throw new DomainInvariantException('Tác phẩm mới cần có ít nhất một phiên bản đang bán trước khi chuyển sang trạng thái Đang phát hành.', 'catalog.book_publish_requires_active_edition');
                }

                /** @var Book $book */
                $book = Book::query()->create([
                    'title' => $title,
                    'slug' => $this->identifiers->generateUniqueSlug($title),
                    'subtitle' => UnicodeText::normalize(isset($data['subtitle']) ? (string) $data['subtitle'] : null),
                    'publisher_id' => isset($data['publisher_id']) && $data['publisher_id'] !== '' ? (int) $data['publisher_id'] : null,
                    'publication_year' => isset($data['publication_year']) && $data['publication_year'] !== '' ? (int) $data['publication_year'] : null,
                    'language_code' => trim((string) ($data['language_code'] ?? 'vi')) ?: 'vi',
                    'summary' => UnicodeText::normalize(isset($data['summary']) ? (string) $data['summary'] : null),
                    'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                    'cover_path' => null,
                    'status' => $status->value,
                    'is_featured' => (bool) ($data['is_featured'] ?? false),
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);

                $mediaDir = $this->mediaService->resolveBookMediaDirectory($book);
                if (Schema::hasColumn('books', 'import_metadata')) {
                    $meta = is_array($book->import_metadata) ? $book->import_metadata : [];
                    $meta['media_directory'] = $mediaDir;
                    $book->update(['import_metadata' => $meta]);
                }

                if ($coverFile !== null) {
                    $uploaded = $this->mediaService->storeUploadedImage($book, $coverFile, 'cover');
                    $storedCoverPath = $uploaded['image_path'];
                    $book->update(['cover_path' => $storedCoverPath]);

                    if (Schema::hasTable('book_images')) {
                        BookImage::query()->firstOrCreate(
                            ['book_id' => $book->id, 'content_hash' => $uploaded['content_hash']],
                            [
                                'image_path' => $uploaded['image_path'],
                                'role' => 'cover',
                                'alt_text' => $book->title,
                                'mime_type' => $uploaded['mime_type'],
                                'width' => $uploaded['width'],
                                'height' => $uploaded['height'],
                                'size_bytes' => $uploaded['size_bytes'],
                                'source_provider' => 'manual_upload',
                                'sort_order' => 0,
                            ],
                        );
                    }
                }

                $this->syncRelations($book, $data);

                $this->recordAuditLog(
                    action: AuditAction::BookCreated,
                    subjectType: 'book',
                    subjectId: $book->id,
                    oldValues: null,
                    newValues: [
                        'title' => $book->title,
                        'slug' => $book->slug,
                        'status' => $status->value,
                        'status_label' => $status->label(),
                        'is_featured' => (bool) $book->is_featured,
                    ],
                    reason: "Tạo mới tác phẩm sách \"{$book->title}\" ({$status->label()})",
                    actor: $actor,
                );

                return $book->refresh()->load(['publisher', 'categories', 'authors', 'editions']);
            });
        } catch (\Throwable $exception) {
            if ($storedCoverPath !== null) {
                Storage::disk('public')->delete($storedCoverPath);
            }

            throw $exception;
        }
    }

    /**
     * Cập nhật thông tin biên mục tác phẩm, đồng bộ thể loại/thẻ/tác giả và ảnh bìa mới (nếu có).
     *
     * Bất biến:
     * - Không tự động đổi tên thư mục media đã gắn với sách (`media_directory`).
     * - Không tự động đổi mã SKU của các phiên bản hiện có khi sửa tên sách.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateBook(User $actor, Book $book, array $data, ?UploadedFile $coverFile = null): Book
    {
        $newCoverPath = null;
        $uploadedCover = null;
        if ($coverFile !== null) {
            $uploadedCover = $this->mediaService->storeUploadedImage($book, $coverFile, 'cover');
            $newCoverPath = $uploadedCover['image_path'];
        }

        $oldCoverPath = $book->cover_path;

        try {
            $updated = DB::transaction(function () use ($actor, $book, $data, $newCoverPath, $uploadedCover): Book {
                $oldTitle = $book->title;
                $oldFeatured = (bool) $book->is_featured;
                $title = UnicodeText::normalizeString((string) $data['title']);
                $nextSlug = $title === $book->title
                    ? $book->slug
                    : $this->identifiers->generateUniqueSlug($title, $book->id);

                $updatePayload = [
                    'title' => $title,
                    'slug' => $nextSlug,
                    'subtitle' => UnicodeText::normalize(isset($data['subtitle']) ? (string) $data['subtitle'] : null),
                    'publisher_id' => isset($data['publisher_id']) && $data['publisher_id'] !== '' ? (int) $data['publisher_id'] : null,
                    'publication_year' => isset($data['publication_year']) && $data['publication_year'] !== '' ? (int) $data['publication_year'] : null,
                    'language_code' => trim((string) ($data['language_code'] ?? 'vi')) ?: 'vi',
                    'summary' => UnicodeText::normalize(isset($data['summary']) ? (string) $data['summary'] : null),
                    'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                    'cover_path' => $newCoverPath ?? $book->cover_path,
                    'is_featured' => (bool) ($data['is_featured'] ?? false),
                    'updated_by' => $actor->id,
                ];

                // Đảm bảo khóa cứng `media_directory` ban đầu trước khi đổi slug (nếu chưa ghi)
                if (Schema::hasColumn('books', 'import_metadata')) {
                    $meta = is_array($book->import_metadata) ? $book->import_metadata : [];
                    if (empty($meta['media_directory'])) {
                        $meta['media_directory'] = $this->mediaService->resolveBookMediaDirectory($book);
                    }
                    $updatePayload['import_metadata'] = $meta;
                }

                $book->update($updatePayload);

                if ($uploadedCover !== null && Schema::hasTable('book_images')) {
                    BookImage::query()->updateOrCreate(
                        ['book_id' => $book->id, 'content_hash' => $uploadedCover['content_hash']],
                        [
                            'image_path' => $uploadedCover['image_path'],
                            'role' => 'cover',
                            'alt_text' => $book->title,
                            'mime_type' => $uploadedCover['mime_type'],
                            'width' => $uploadedCover['width'],
                            'height' => $uploadedCover['height'],
                            'size_bytes' => $uploadedCover['size_bytes'],
                            'source_provider' => 'manual_upload',
                            'sort_order' => 0,
                        ],
                    );
                }

                $this->syncRelations($book, $data);

                $this->recordAuditLog(
                    action: AuditAction::BookUpdated,
                    subjectType: 'book',
                    subjectId: $book->id,
                    oldValues: [
                        'title' => $oldTitle,
                        'is_featured' => $oldFeatured,
                    ],
                    newValues: [
                        'title' => $book->title,
                        'slug' => $book->slug,
                        'is_featured' => (bool) $book->is_featured,
                    ],
                    reason: "Cập nhật thông tin biên mục tác phẩm \"{$book->title}\"",
                    actor: $actor,
                );

                return $book->refresh()->load(['publisher', 'categories', 'authors', 'editions']);
            });
        } catch (\Throwable $exception) {
            if ($newCoverPath !== null) {
                Storage::disk('public')->delete($newCoverPath);
            }

            throw $exception;
        }

        if ($newCoverPath !== null && $oldCoverPath !== null && $oldCoverPath !== $newCoverPath) {
            $stillReferenced = Schema::hasTable('book_images')
                && BookImage::query()->where('book_id', $book->id)->where('image_path', $oldCoverPath)->exists();
            if (! $stillReferenced) {
                Storage::disk('public')->delete($oldCoverPath);
            }
        }

        return $updated;
    }

    /**
     * Tải lên thêm một ảnh vào thư viện hình ảnh sản phẩm (`book_images`) trong thư mục di động của sách.
     *
     * @throws DomainInvariantException
     */
    public function addBookImage(Book $book, UploadedFile $file, string $role = 'gallery'): BookImage
    {
        if (! Schema::hasTable('book_images')) {
            throw new DomainInvariantException('Bảng thư viện ảnh sản phẩm chưa được khởi tạo.', 'catalog.book_images_unavailable', 500);
        }

        $uploaded = $this->mediaService->storeUploadedImage($book, $file, $role);

        try {
            return DB::transaction(function () use ($book, $uploaded, $role): BookImage {
                $existing = BookImage::query()
                    ->where('book_id', $book->id)
                    ->where('content_hash', $uploaded['content_hash'])
                    ->first();

                if ($existing !== null) {
                    if ($uploaded['image_path'] !== $existing->image_path) {
                        Storage::disk('public')->delete($uploaded['image_path']);
                    }

                    throw new DomainInvariantException('Hình ảnh này đã tồn tại trong thư viện sản phẩm (trùng nội dung SHA-256).', 'catalog.duplicate_book_image', 422);
                }

                $nextSort = ((int) BookImage::query()->where('book_id', $book->id)->max('sort_order')) + 1;
                $resolvedRole = ($role === 'cover' || $book->cover_path === null) ? 'cover' : $role;

                /** @var BookImage $image */
                $image = BookImage::query()->create([
                    'book_id' => $book->id,
                    'image_path' => $uploaded['image_path'],
                    'role' => $resolvedRole,
                    'alt_text' => $book->title,
                    'mime_type' => $uploaded['mime_type'],
                    'width' => $uploaded['width'],
                    'height' => $uploaded['height'],
                    'size_bytes' => $uploaded['size_bytes'],
                    'content_hash' => $uploaded['content_hash'],
                    'source_provider' => 'manual_upload',
                    'sort_order' => $resolvedRole === 'cover' ? 0 : $nextSort,
                ]);

                if ($resolvedRole === 'cover' || $book->cover_path === null) {
                    $book->update(['cover_path' => $image->image_path]);
                }

                $this->recordAuditLog(
                    action: AuditAction::BookMediaUpdated,
                    subjectType: 'book',
                    subjectId: $book->id,
                    oldValues: null,
                    newValues: [
                        'title' => $book->title,
                        'image_id' => $image->id,
                        'role' => $resolvedRole,
                    ],
                    reason: "Tải lên hình ảnh sản phẩm mới (#{$image->id}) cho tác phẩm \"{$book->title}\"",
                );

                return $image;
            });
        } catch (\Throwable $exception) {
            if (! ($exception instanceof DomainInvariantException && $exception->invariantCode === 'catalog.duplicate_book_image')) {
                Storage::disk('public')->delete($uploaded['image_path']);
            }

            throw $exception;
        }
    }

    /**
     * Xóa an toàn một ảnh khỏi thư viện sản phẩm và dọn tệp vật lý trên đĩa `public`.
     */
    public function deleteBookImage(Book $book, BookImage $image): void
    {
        if ($image->book_id !== $book->id) {
            throw new DomainInvariantException('Hình ảnh không thuộc tác phẩm được chỉ định.', 'catalog.image_book_mismatch', 404);
        }

        $imagePath = $image->image_path;
        $imageId = $image->id;

        DB::transaction(function () use ($book, $image, $imagePath, $imageId): void {
            $image->delete();

            if ($book->cover_path === $imagePath) {
                $nextCover = BookImage::query()
                    ->where('book_id', $book->id)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();
                $book->update(['cover_path' => $nextCover?->image_path]);
            }

            $this->recordAuditLog(
                action: AuditAction::BookMediaUpdated,
                subjectType: 'book',
                subjectId: $book->id,
                oldValues: [
                    'title' => $book->title,
                    'deleted_image_id' => $imageId,
                ],
                newValues: [
                    'title' => $book->title,
                ],
                reason: "Xóa hình ảnh sản phẩm (#{$imageId}) khỏi tác phẩm \"{$book->title}\"",
            );
        });

        Storage::disk('public')->delete($imagePath);
    }

    /**
     * Đặt một hình ảnh hiện có trong thư viện làm ảnh bìa chính (`cover`) của tác phẩm.
     *
     * Luồng xử lý:
     * BookController::setPrimaryImage() -> BookCatalogService::setPrimaryBookImage()
     * -> Hạ vai trò các ảnh `cover` cũ sang `gallery` -> Cập nhật `role = 'cover'`, `sort_order = 0`
     * -> Đồng bộ `books.cover_path` để quản trị và cửa hàng hiển thị nhất quán.
     *
     * @throws DomainInvariantException
     */
    public function setPrimaryBookImage(Book $book, BookImage $image): BookImage
    {
        if ($image->book_id !== $book->id) {
            throw new DomainInvariantException('Hình ảnh không thuộc tác phẩm được chỉ định.', 'catalog.image_book_mismatch', 404);
        }

        return DB::transaction(function () use ($book, $image): BookImage {
            BookImage::query()
                ->where('book_id', $book->id)
                ->where('id', '!=', $image->id)
                ->where('role', 'cover')
                ->update(['role' => 'gallery']);

            $otherImages = BookImage::query()
                ->where('book_id', $book->id)
                ->where('id', '!=', $image->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            foreach ($otherImages as $idx => $other) {
                $other->update(['sort_order' => $idx + 1]);
            }

            $image->update([
                'role' => 'cover',
                'sort_order' => 0,
            ]);

            $book->update([
                'cover_path' => $image->image_path,
            ]);

            $this->recordAuditLog(
                action: AuditAction::BookMediaUpdated,
                subjectType: 'book',
                subjectId: $book->id,
                oldValues: null,
                newValues: [
                    'title' => $book->title,
                    'primary_image_id' => $image->id,
                ],
                reason: "Đặt ảnh bìa chính (#{$image->id}) cho tác phẩm \"{$book->title}\"",
            );

            return $image->refresh();
        });
    }

    /**
     * Xóa an toàn một tác phẩm sách cùng phiên bản, liên kết pivot và toàn bộ tệp media liên quan.
     *
     * Bất biến nghiệp vụ:
     * - Từ chối xóa nếu bất kỳ phiên bản nào của sách đã có phát sinh đơn hàng (`order_items`).
     * - Không để lại tệp mồ côi trên đĩa `public` hoặc `local`.
     *
     * @throws DomainInvariantException
     */
    public function deleteBook(Book $book): void
    {
        if (Schema::hasTable('order_items')) {
            $editionIds = $book->editions()->pluck('id')->all();
            if ($editionIds !== [] && DB::table('order_items')->whereIn('book_edition_id', $editionIds)->exists()) {
                throw new DomainInvariantException(
                    'Không thể xóa tác phẩm đã phát sinh đơn hàng. Vui lòng chuyển sang trạng thái Ngừng kinh doanh.',
                    'catalog.book_has_order_references',
                    422,
                );
            }
        }

        $publicFilesToDelete = [];
        $privateFilesToDelete = [];

        if ($book->cover_path) {
            $publicFilesToDelete[] = $book->cover_path;
        }

        foreach ($book->editions()->get(['preview_file_path', 'full_content_path']) as $edition) {
            if ($edition->preview_file_path) {
                $publicFilesToDelete[] = $edition->preview_file_path;
            }
            if ($edition->full_content_path) {
                $privateFilesToDelete[] = $edition->full_content_path;
            }
        }

        if (Schema::hasTable('book_images')) {
            foreach ($book->images()->pluck('image_path')->all() as $imgPath) {
                if (is_string($imgPath) && $imgPath !== '') {
                    $publicFilesToDelete[] = $imgPath;
                }
            }
        }

        $deletedBookId = $book->id;
        $deletedTitle = $book->title;
        $deletedSlug = $book->slug;

        DB::transaction(function () use ($book, $deletedBookId, $deletedTitle, $deletedSlug): void {
            $book->categories()->detach();
            $book->authors()->detach();
            if (Schema::hasTable('book_tag')) {
                $book->tags()->detach();
            }
            if (Schema::hasTable('book_images')) {
                $book->images()->delete();
            }
            $book->editions()->delete();
            $book->delete();

            $this->recordAuditLog(
                action: AuditAction::BookDeleted,
                subjectType: 'book',
                subjectId: $deletedBookId,
                oldValues: [
                    'title' => $deletedTitle,
                    'slug' => $deletedSlug,
                ],
                newValues: null,
                reason: "Xóa tác phẩm sách \"{$deletedTitle}\" khỏi danh mục",
            );
        });

        foreach (array_values(array_unique($publicFilesToDelete)) as $path) {
            Storage::disk('public')->delete($path);
        }
        foreach (array_values(array_unique($privateFilesToDelete)) as $path) {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * Chuyển đổi trạng thái phát hành của tác phẩm kèm kiểm tra điều kiện có phiên bản đang bán.
     *
     * Tính lũy đẳng: nếu sách đã ở đúng trạng thái đích thì trả về ngay và không ghi trùng `AuditLog`.
     *
     * @param  array<string, mixed>  $auditContext
     */
    public function updateBookStatus(
        User $actor,
        Book $book,
        BookStatus $newStatus,
        ?string $reason = null,
        array $auditContext = [],
    ): Book {
        $currentStatus = $book->status instanceof BookStatus
            ? $book->status
            : (BookStatus::tryFrom((string) $book->status) ?? BookStatus::Draft);

        if ($currentStatus === $newStatus) {
            return $book;
        }

        if ($newStatus === BookStatus::Published) {
            $hasActiveEdition = $book->editions()
                ->where('status', EditionStatus::Active->value)
                ->where('price_vnd', '>', 0)
                ->exists();

            if (! $hasActiveEdition) {
                throw new DomainInvariantException('Không thể phát hành tác phẩm khi chưa có ít nhất một phiên bản đang bán (Đang bán) kèm giá bán hợp lệ.', 'catalog.book_publish_requires_active_edition');
            }
        }

        return DB::transaction(function () use ($actor, $book, $newStatus, $currentStatus, $reason, $auditContext): Book {
            $book->update([
                'status' => $newStatus->value,
                'updated_by' => $actor->id,
            ]);

            $safeContext = array_filter(
                $auditContext,
                static fn ($key): bool => ! preg_match('/password|secret|token|api_key/i', (string) $key),
                ARRAY_FILTER_USE_KEY,
            );

            $this->recordAuditLog(
                action: AuditAction::BookStatusChanged,
                subjectType: 'book',
                subjectId: $book->id,
                oldValues: [
                    'title' => $book->title,
                    'status' => $currentStatus->value,
                    'status_label' => $currentStatus->label(),
                ],
                newValues: array_merge([
                    'title' => $book->title,
                    'status' => $newStatus->value,
                    'status_label' => $newStatus->label(),
                ], $safeContext),
                reason: $reason ?: "Chuyển trạng thái phát hành sách \"{$book->title}\" từ {$currentStatus->label()} sang {$newStatus->label()}",
                actor: $actor,
            );

            return $book->refresh();
        });
    }

    /**
     * Thêm mới một phiên bản bán hàng (Sách in hoặc eBook) cho tác phẩm.
     *
     * @param  array<string, mixed>  $data
     */
    public function createEdition(
        Book $book,
        array $data,
        ?UploadedFile $previewFile = null,
        ?UploadedFile $fullContentFile = null,
    ): BookEdition {
        $format = BookFormat::from((string) $data['format']);
        $mediaDir = $this->mediaService->resolveBookMediaDirectory($book);
        $previewPath = $previewFile?->store("{$mediaDir}/previews", 'public');
        $fullContentPath = $format === BookFormat::Ebook
            ? $fullContentFile?->store('ebooks/content', 'local')
            : null;

        try {
            return DB::transaction(function () use ($book, $data, $format, $previewPath, $fullContentPath): BookEdition {
                /** @var BookEdition $edition */
                $edition = $book->editions()->create($this->buildEditionAttributes(
                    book: $book,
                    format: $format,
                    data: $data,
                    previewPath: $previewPath,
                    fullContentPath: $fullContentPath,
                    existingEdition: null,
                ));

                $this->recordAuditLog(
                    action: AuditAction::BookEditionCreated,
                    subjectType: 'book_edition',
                    subjectId: $edition->id,
                    oldValues: null,
                    newValues: [
                        'book_id' => $book->id,
                        'title' => $book->title,
                        'edition_label' => $edition->edition_label,
                        'format' => $format->value,
                        'sku' => $edition->sku,
                        'price_vnd' => (int) $edition->price_vnd,
                        'status' => $edition->status instanceof EditionStatus ? $edition->status->value : (string) $edition->status,
                    ],
                    reason: "Thêm phiên bản \"{$edition->edition_label}\" ({$format->label()}, SKU: {$edition->sku}) cho tác phẩm \"{$book->title}\"",
                );

                return $edition;
            });
        } catch (\Throwable $exception) {
            if ($previewPath !== null) {
                Storage::disk('public')->delete($previewPath);
            }
            if ($fullContentPath !== null) {
                Storage::disk('local')->delete($fullContentPath);
            }

            throw $exception;
        }
    }

    /**
     * Cập nhật một phiên bản bán hàng thuộc tác phẩm và thay thế tệp đính kèm an toàn.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateEdition(
        Book $book,
        BookEdition $edition,
        array $data,
        ?UploadedFile $previewFile = null,
        ?UploadedFile $fullContentFile = null,
    ): BookEdition {
        if ($edition->book_id !== $book->id) {
            throw new DomainInvariantException('Phiên bản không thuộc tác phẩm được chỉ định.', 'catalog.edition_book_mismatch', 404);
        }

        $format = BookFormat::from((string) $data['format']);
        $newStatus = EditionStatus::from((string) ($data['status'] ?? EditionStatus::Active->value));

        if ($book->status === BookStatus::Published && $newStatus === EditionStatus::Inactive) {
            $otherActiveExists = $book->editions()
                ->where('id', '!=', $edition->id)
                ->where('status', EditionStatus::Active->value)
                ->exists();

            if (! $otherActiveExists) {
                throw new DomainInvariantException('Không thể tạm ngừng phiên bản đang bán duy nhất của một tác phẩm đang phát hành.', 'catalog.published_book_last_active_edition');
            }
        }

        $mediaDir = $this->mediaService->resolveBookMediaDirectory($book);
        $newPreviewPath = $previewFile?->store("{$mediaDir}/previews", 'public');
        $newFullContentPath = $format === BookFormat::Ebook
            ? $fullContentFile?->store('ebooks/content', 'local')
            : null;

        $oldPreviewPath = $edition->preview_file_path;
        $oldFullContentPath = $edition->full_content_path;

        try {
            $updated = DB::transaction(function () use ($book, $edition, $format, $data, $newPreviewPath, $newFullContentPath): BookEdition {
                $oldSnapshot = [
                    'book_id' => $book->id,
                    'title' => $book->title,
                    'edition_label' => $edition->edition_label,
                    'sku' => $edition->sku,
                    'price_vnd' => (int) $edition->price_vnd,
                    'status' => $edition->status instanceof EditionStatus ? $edition->status->value : (string) $edition->status,
                ];

                $attributes = $this->buildEditionAttributes(
                    book: $book,
                    format: $format,
                    data: $data,
                    previewPath: $newPreviewPath ?? $edition->preview_file_path,
                    fullContentPath: $format === BookFormat::Ebook
                        ? ($newFullContentPath ?? $edition->full_content_path)
                        : null,
                    existingEdition: $edition,
                );

                $edition->update($attributes);
                $refreshed = $edition->refresh();

                $this->recordAuditLog(
                    action: AuditAction::BookEditionUpdated,
                    subjectType: 'book_edition',
                    subjectId: $refreshed->id,
                    oldValues: $oldSnapshot,
                    newValues: [
                        'book_id' => $book->id,
                        'title' => $book->title,
                        'edition_label' => $refreshed->edition_label,
                        'sku' => $refreshed->sku,
                        'price_vnd' => (int) $refreshed->price_vnd,
                        'status' => $refreshed->status instanceof EditionStatus ? $refreshed->status->value : (string) $refreshed->status,
                    ],
                    reason: "Cập nhật phiên bản \"{$refreshed->edition_label}\" (SKU: {$refreshed->sku}) của tác phẩm \"{$book->title}\"",
                );

                return $refreshed;
            });
        } catch (\Throwable $exception) {
            if ($newPreviewPath !== null) {
                Storage::disk('public')->delete($newPreviewPath);
            }
            if ($newFullContentPath !== null) {
                Storage::disk('local')->delete($newFullContentPath);
            }

            throw $exception;
        }

        if ($newPreviewPath !== null && $oldPreviewPath !== null && $oldPreviewPath !== $newPreviewPath) {
            Storage::disk('public')->delete($oldPreviewPath);
        }

        if ($oldFullContentPath !== null && ($newFullContentPath !== null || $format !== BookFormat::Ebook) && $oldFullContentPath !== $newFullContentPath) {
            Storage::disk('local')->delete($oldFullContentPath);
        }

        return $updated;
    }

    /**
     * Xóa an toàn một phiên bản sách và thu hồi các tệp đính kèm liên quan.
     */
    public function deleteEdition(Book $book, BookEdition $edition): void
    {
        if ($edition->book_id !== $book->id) {
            throw new DomainInvariantException('Phiên bản không thuộc tác phẩm được chỉ định.', 'catalog.edition_book_mismatch', 404);
        }

        if ($book->status === BookStatus::Published && $edition->status === EditionStatus::Active) {
            $otherActiveExists = $book->editions()
                ->where('id', '!=', $edition->id)
                ->where('status', EditionStatus::Active->value)
                ->exists();

            if (! $otherActiveExists) {
                throw new DomainInvariantException('Không thể xóa phiên bản đang bán duy nhất khi tác phẩm đang ở trạng thái Đang phát hành.', 'catalog.published_book_last_active_edition');
            }
        }

        $previewPath = $edition->preview_file_path;
        $fullContentPath = $edition->full_content_path;
        $deletedEditionId = $edition->id;
        $deletedLabel = $edition->edition_label;
        $deletedSku = $edition->sku;

        DB::transaction(function () use ($book, $edition, $deletedEditionId, $deletedLabel, $deletedSku): void {
            $edition->delete();

            $this->recordAuditLog(
                action: AuditAction::BookEditionDeleted,
                subjectType: 'book_edition',
                subjectId: $deletedEditionId,
                oldValues: [
                    'book_id' => $book->id,
                    'title' => $book->title,
                    'edition_label' => $deletedLabel,
                    'sku' => $deletedSku,
                ],
                newValues: null,
                reason: "Xóa phiên bản \"{$deletedLabel}\" (SKU: {$deletedSku}) khỏi tác phẩm \"{$book->title}\"",
            );
        });

        if ($previewPath !== null) {
            Storage::disk('public')->delete($previewPath);
        }
        if ($fullContentPath !== null) {
            Storage::disk('local')->delete($fullContentPath);
        }
    }

    /**
     * Chuẩn hóa dữ liệu thuộc tính của phiên bản theo đúng định dạng Sách in hoặc eBook.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function buildEditionAttributes(
        Book $book,
        BookFormat $format,
        array $data,
        ?string $previewPath,
        ?string $fullContentPath,
        ?BookEdition $existingEdition = null,
    ): array {
        $priceVnd = (int) $data['price_vnd'];
        $compareAtVnd = isset($data['compare_at_price_vnd']) && $data['compare_at_price_vnd'] !== ''
            ? (int) $data['compare_at_price_vnd']
            : null;

        if ($compareAtVnd !== null && $compareAtVnd < $priceVnd) {
            throw new DomainInvariantException('Giá gốc so sánh không được thấp hơn giá bán thực tế.', 'catalog.invalid_compare_at_price');
        }

        $isEbook = $format === BookFormat::Ebook;
        $editionLabel = UnicodeText::normalizeString((string) $data['edition_label']);
        $coverType = ! $isEbook && isset($data['cover_type']) ? UnicodeText::normalize((string) $data['cover_type']) : null;

        $rawSku = trim((string) ($data['sku'] ?? ''));
        if ($rawSku === '') {
            $resolvedSku = $existingEdition !== null && $existingEdition->sku !== ''
                ? $existingEdition->sku
                : $this->identifiers->generateUniqueEditionSku(
                    book: $book,
                    format: $format,
                    coverType: $coverType,
                    editionLabel: $editionLabel,
                    ignoreEditionId: $existingEdition?->id,
                );
        } else {
            $resolvedSku = $rawSku;
        }

        return [
            'format' => $format->value,
            'edition_label' => $editionLabel,
            'sku' => $resolvedSku,
            'isbn' => isset($data['isbn']) && trim((string) $data['isbn']) !== '' ? trim((string) $data['isbn']) : null,
            'price_vnd' => $priceVnd,
            'compare_at_price_vnd' => $compareAtVnd,
            'page_count' => isset($data['page_count']) && $data['page_count'] !== '' ? (int) $data['page_count'] : null,
            'weight_grams' => ! $isEbook && isset($data['weight_grams']) && $data['weight_grams'] !== '' ? (int) $data['weight_grams'] : null,
            'dimensions' => ! $isEbook && isset($data['dimensions']) ? (trim((string) $data['dimensions']) ?: null) : null,
            'cover_type' => $coverType,
            'ebook_file_format' => $isEbook && isset($data['ebook_file_format']) ? (strtoupper(trim((string) $data['ebook_file_format'])) ?: 'PDF') : null,
            'preview_file_path' => $previewPath,
            'full_content_path' => $isEbook ? $fullContentPath : null,
            'status' => EditionStatus::from((string) ($data['status'] ?? EditionStatus::Active->value))->value,
        ];
    }

    /**
     * Đồng bộ danh sách thể loại, thẻ mô tả và tác giả (kèm thứ tự tác giả) cho tác phẩm.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncRelations(Book $book, array $data): void
    {
        $categoryIds = array_values(array_unique(array_map('intval', (array) ($data['category_ids'] ?? []))));
        $book->categories()->sync($categoryIds);

        $authorIds = array_values(array_unique(array_map('intval', (array) ($data['author_ids'] ?? []))));
        $authorSync = [];
        foreach ($authorIds as $index => $authorId) {
            $authorSync[$authorId] = ['sort_order' => $index];
        }
        $book->authors()->sync($authorSync);

        if (array_key_exists('tag_ids', $data) && Schema::hasTable('book_tags') && Schema::hasTable('book_tag')) {
            $tagIds = array_values(array_unique(array_map('intval', (array) ($data['tag_ids'] ?? []))));
            $book->tags()->sync($tagIds);
        }
    }

    /**
     * Ghi nhận bản ghi Nhật ký Hoạt động Hệ thống (`audit_logs`) bất biến (chỉ thêm) cho các thao tác danh mục sách.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAuditLog(
        AuditAction $action,
        string $subjectType,
        ?int $subjectId,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        ?User $actor = null,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $req = app()->bound('request') ? request() : null;

        AuditLog::query()->create([
            'actor_id' => $actor?->id ?? auth()->id(),
            'target_user_id' => null,
            'branch_id' => null,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'ip_address' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 500) : null,
            'occurred_at' => now(),
        ]);
    }
}
