<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Enums\BookStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Models\User;
use App\Services\Catalog\BookCatalogService;
use App\Services\Catalog\CatalogTaxonomyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dịch vụ nhập dữ liệu sách đã được phê duyệt từ tệp Manifest vào danh mục Book_Store.
 *
 * Luồng xử lý:
 * `bookstore:ai:catalog-import --approved --manifest=...` hoặc `CatalogImportController::approve`
 * -> CatalogManifestImportService::importFromManifest(User $actor, string $manifestIdOrPath)
 * -> Xác thực từng bản ghi -> Khớp hoặc tạo mới Thể loại / Tác giả / NXB qua `CatalogTaxonomyService`
 * -> Tạo Tác phẩm ở trạng thái `draft` qua `BookCatalogService` trong `DB::transaction()`
 * -> Bỏ qua bản ghi trùng lặp (hỗ trợ chạy lại idempotent), KHÔNG tự bịa đặt giá bán VNĐ.
 */
class CatalogManifestImportService
{
    public function __construct(
        private readonly CatalogManifestService $manifestService,
        private readonly CatalogTaxonomyService $taxonomyService,
        private readonly BookCatalogService $bookCatalogService,
    ) {}

    /**
     * Nhập toàn bộ ứng viên hợp lệ từ một tệp manifest đã xem xét vào CSDL ở trạng thái Bản nháp (`draft`).
     *
     * @return array{
     *     manifest_id: string,
     *     imported: int,
     *     skipped: int,
     *     failed: int,
     *     details: list<array{title: string, status: string, reason: string}>
     * }
     */
    public function importFromManifest(User $actor, string $manifestIdOrPath): array
    {
        $manifest = $this->manifestService->loadManifest($manifestIdOrPath);
        $candidates = (array) ($manifest['candidates'] ?? []);

        $imported = 0;
        $skipped = 0;
        $failed = 0;
        $details = [];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }

            $title = trim((string) ($candidate['title'] ?? ''));
            if ($title === '') {
                $failed++;
                $details[] = ['title' => '(Không có tiêu đề)', 'status' => 'failed', 'reason' => 'Thiếu tên sách bắt buộc.'];
                continue;
            }

            if (($candidate['duplicate_status'] ?? 'unique') !== 'unique') {
                $skipped++;
                $details[] = ['title' => $title, 'status' => 'skipped', 'reason' => 'Đã đánh dấu trùng lặp trong manifest.'];
                continue;
            }

            $authors = array_values(array_filter(array_map('strval', (array) ($candidate['authors'] ?? []))));
            if ($authors === []) {
                $skipped++;
                $details[] = ['title' => $title, 'status' => 'skipped', 'reason' => 'Thiếu tác giả (cần rà soát thủ công).'];
                continue;
            }

            $slug = Str::slug($title);
            if ($slug !== '' && Book::query()->where('slug', $slug)->exists()) {
                $skipped++;
                $details[] = ['title' => $title, 'status' => 'skipped', 'reason' => 'Tác phẩm đã tồn tại trong CSDL (idempotent skip).'];
                continue;
            }

            try {
                DB::transaction(function () use ($actor, $candidate, $title, $authors): void {
                    $publisherId = null;
                    $publisherName = isset($candidate['publisher']) ? trim((string) $candidate['publisher']) : '';
                    if ($publisherName !== '') {
                        $publisher = $this->findOrCreatePublisher($publisherName);
                        $publisherId = $publisher->id;
                    }

                    $authorIds = [];
                    foreach ($authors as $authorName) {
                        $authorIds[] = $this->findOrCreateAuthor($authorName)->id;
                    }

                    $rawCategories = array_values(array_filter(array_map('strval', (array) ($candidate['categories'] ?? []))));
                    if ($rawCategories === []) {
                        $rawCategories = ['Chờ phân loại'];
                    }

                    $categoryIds = [];
                    foreach ($rawCategories as $catName) {
                        $categoryIds[] = $this->findOrCreateCategory($catName)->id;
                    }

                    $lang = strtolower(trim((string) ($candidate['language'] ?? 'vi')));
                    if (! in_array($lang, ['vi', 'en', 'other'], true)) {
                        $lang = 'other';
                    }

                    $book = $this->bookCatalogService->createBook(
                        actor: $actor,
                        data: [
                            'title' => $title,
                            'subtitle' => $candidate['subtitle'] ?? null,
                            'publisher_id' => $publisherId,
                            'publication_year' => $candidate['publication_year'] ?? null,
                            'language_code' => $lang,
                            'summary' => $candidate['summary'] ?? null,
                            'description' => $candidate['description'] ?? null,
                            'status' => BookStatus::Draft->value,
                            'is_featured' => false,
                            'category_ids' => $categoryIds,
                            'author_ids' => $authorIds,
                        ],
                    );

                    // Đồng bộ các thẻ mô tả đã xác thực nếu bảng `book_tags` đã được triển khai
                    $rawTags = array_values(array_filter(array_map('strval', (array) ($candidate['tags'] ?? []))));
                    if ($rawTags !== [] && Schema::hasTable('book_tags') && Schema::hasTable('book_tag')) {
                        $tagIds = [];
                        foreach ($rawTags as $tagName) {
                            $tagSlug = Str::slug($tagName);
                            if ($tagSlug === '') {
                                continue;
                            }
                            $tag = BookTag::query()->firstOrCreate(
                                ['slug' => $tagSlug],
                                ['name' => Str::limit(trim($tagName), 95, ''), 'is_active' => true],
                            );
                            $tagIds[] = $tag->id;
                        }
                        if ($tagIds !== []) {
                            $book->tags()->syncWithoutDetaching(array_values(array_unique($tagIds)));
                        }
                    }
                });

                $imported++;
                $details[] = ['title' => $title, 'status' => 'imported', 'reason' => 'Đã nhập thành công ở trạng thái Bản nháp (chưa gán giá bán).'];
            } catch (Throwable $exception) {
                $failed++;
                $details[] = ['title' => $title, 'status' => 'failed', 'reason' => $exception->getMessage()];
            }
        }

        return [
            'manifest_id' => (string) $manifest['manifest_id'],
            'imported' => $imported,
            'skipped' => $skipped,
            'failed' => $failed,
            'details' => $details,
        ];
    }

    /**
     * Khớp thể loại hiện có theo slug/tên hoặc tạo mới qua `CatalogTaxonomyService`.
     */
    private function findOrCreateCategory(string $name): BookCategory
    {
        $clean = trim($name);
        $slug = Str::slug($clean);

        $existing = BookCategory::query()
            ->where('slug', $slug)
            ->orWhere('name', $clean)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createCategory([
            'name' => Str::limit($clean, 145, ''),
            'is_active' => true,
            'sort_order' => 100,
        ]);
    }

    /**
     * Khớp tác giả hiện có theo slug/tên hoặc tạo mới qua `CatalogTaxonomyService`.
     */
    private function findOrCreateAuthor(string $name): Author
    {
        $clean = trim($name);
        $slug = Str::slug($clean);

        $existing = Author::query()
            ->where('slug', $slug)
            ->orWhere('name', $clean)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createAuthor([
            'name' => Str::limit($clean, 145, ''),
        ]);
    }

    /**
     * Khớp nhà xuất bản hiện có theo slug/tên hoặc tạo mới qua `CatalogTaxonomyService`.
     */
    private function findOrCreatePublisher(string $name): Publisher
    {
        $clean = trim($name);
        $slug = Str::slug($clean);

        $existing = Publisher::query()
            ->where('slug', $slug)
            ->orWhere('name', $clean)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createPublisher([
            'name' => Str::limit($clean, 145, ''),
        ]);
    }
}
