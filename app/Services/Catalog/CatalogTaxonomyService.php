<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\AuditAction;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Author;
use App\Models\BookCategory;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Support\UnicodeText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ quản lý danh mục phân loại sách: Thể loại, Tác giả và Nhà xuất bản.
 *
 * Luồng xử lý:
 * CatalogTaxonomyController -> CatalogTaxonomyService -> Eloquent Models -> SQLite
 *
 * Quy tắc nghiệp vụ:
 * - Tự động chuẩn hóa và đảm bảo tính duy nhất của `slug` khi tạo mới hoặc đổi tên.
 * - Ngăn chặn vòng lặp cha-con trên thể loại (một thể loại không thể tự làm cha của chính mình).
 * - Không cho phép xóa thể loại/tác giả/nhà xuất bản khi vẫn còn tác phẩm hoặc thể loại con liên kết.
 */
class CatalogTaxonomyService
{
    /**
     * Truy vấn danh sách thể loại có phân trang, hỗ trợ tìm kiếm theo tên/slug và đếm số tác phẩm liên kết.
     */
    public function paginateCategories(?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        $query = BookCategory::query()
            ->with('parent')
            ->withCount(['books', 'children'])
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($search !== null && trim($search) !== '') {
            $term = '%'.UnicodeText::normalizeString($search).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term);
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Truy vấn danh sách tác giả có phân trang, hỗ trợ tìm kiếm theo tên/quốc tịch.
     */
    public function paginateAuthors(?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        $query = Author::query()
            ->withCount('books')
            ->orderBy('name');

        if ($search !== null && trim($search) !== '') {
            $term = '%'.UnicodeText::normalizeString($search).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('nationality', 'like', $term);
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Truy vấn danh sách nhà xuất bản có phân trang, hỗ trợ tìm kiếm theo tên/địa chỉ.
     */
    public function paginatePublishers(?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        $query = Publisher::query()
            ->withCount('books')
            ->orderBy('name');

        if ($search !== null && trim($search) !== '') {
            $term = '%'.UnicodeText::normalizeString($search).'%';
            $query->where(static function ($q) use ($term): void {
                $q->where('name', 'like', $term)
                    ->orWhere('address', 'like', $term);
            });
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Tạo mới một thể loại sách trong giao dịch nguyên tử.
     *
     * @param  array<string, mixed>  $data
     */
    public function createCategory(array $data): BookCategory
    {
        return DB::transaction(function () use ($data): BookCategory {
            $name = UnicodeText::normalizeString((string) $data['name']);
            $slug = $this->generateUniqueSlug(BookCategory::class, (string) ($data['slug'] ?? $name));

            /** @var BookCategory $category */
            $category = BookCategory::query()->create([
                'name' => $name,
                'slug' => $slug,
                'parent_id' => $data['parent_id'] ?? null,
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'sort_order' => (int) ($data['sort_order'] ?? 0),
            ]);

            $this->recordAuditLog(
                subjectType: 'book_category',
                subjectId: $category->id,
                oldValues: null,
                newValues: ['name' => $category->name, 'slug' => $category->slug],
                reason: "Tạo mới thể loại sách \"{$category->name}\"",
            );

            return $category;
        });
    }

    /**
     * Cập nhật thông tin thể loại sách và bảo vệ bất biến không tự tham chiếu cha-con.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateCategory(BookCategory $category, array $data): BookCategory
    {
        $parentId = isset($data['parent_id']) && $data['parent_id'] !== '' ? (int) $data['parent_id'] : null;

        if ($parentId === $category->id) {
            throw new DomainInvariantException('Thể loại không thể tự chọn chính mình làm thể loại cha.', 'catalog.category_self_parent');
        }

        if ($parentId !== null && $this->isDescendantCategory($category->id, $parentId)) {
            throw new DomainInvariantException('Không thể chọn thể loại con làm thể loại cha để tránh vòng lặp phân cấp.', 'catalog.category_cycle');
        }

        return DB::transaction(function () use ($category, $data, $parentId): BookCategory {
            $oldName = $category->name;
            $name = UnicodeText::normalizeString((string) $data['name']);
            $slugSource = isset($data['slug']) && trim((string) $data['slug']) !== ''
                ? (string) $data['slug']
                : $name;
            $slug = $this->generateUniqueSlug(BookCategory::class, $slugSource, $category->id);

            $category->update([
                'name' => $name,
                'slug' => $slug,
                'parent_id' => $parentId,
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'sort_order' => (int) ($data['sort_order'] ?? 0),
            ]);

            $this->recordAuditLog(
                subjectType: 'book_category',
                subjectId: $category->id,
                oldValues: ['name' => $oldName],
                newValues: ['name' => $name, 'slug' => $slug],
                reason: "Cập nhật thể loại sách \"{$name}\"",
            );

            return $category->refresh();
        });
    }

    /**
     * Xóa an toàn một thể loại khi không còn thể loại con hoặc tác phẩm liên kết.
     */
    public function deleteCategory(BookCategory $category): void
    {
        if ($category->children()->exists()) {
            throw new DomainInvariantException('Không thể xóa thể loại này vì vẫn còn thể loại con trực thuộc.', 'catalog.category_has_children');
        }

        if ($category->books()->exists()) {
            throw new DomainInvariantException('Không thể xóa thể loại này vì đang có tác phẩm sách thuộc thể loại.', 'catalog.category_has_books');
        }

        $deletedId = $category->id;
        $deletedName = $category->name;

        DB::transaction(function () use ($category, $deletedId, $deletedName): void {
            $category->delete();

            $this->recordAuditLog(
                subjectType: 'book_category',
                subjectId: $deletedId,
                oldValues: ['name' => $deletedName],
                newValues: null,
                reason: "Xóa thể loại sách \"{$deletedName}\"",
            );
        });
    }

    /**
     * Tạo mới hồ sơ tác giả.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAuthor(array $data): Author
    {
        return DB::transaction(function () use ($data): Author {
            $name = UnicodeText::normalizeString((string) $data['name']);

            /** @var Author $author */
            $author = Author::query()->create([
                'name' => $name,
                'slug' => $this->generateUniqueSlug(Author::class, $name),
                'nationality' => UnicodeText::normalize(isset($data['nationality']) ? (string) $data['nationality'] : null),
                'bio' => UnicodeText::normalize(isset($data['bio']) ? (string) $data['bio'] : null),
            ]);

            $this->recordAuditLog(
                subjectType: 'author',
                subjectId: $author->id,
                oldValues: null,
                newValues: ['name' => $author->name, 'slug' => $author->slug],
                reason: "Tạo mới hồ sơ tác giả \"{$author->name}\"",
            );

            return $author;
        });
    }

    /**
     * Cập nhật hồ sơ tác giả.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateAuthor(Author $author, array $data): Author
    {
        return DB::transaction(function () use ($author, $data): Author {
            $oldName = $author->name;
            $name = UnicodeText::normalizeString((string) $data['name']);

            $author->update([
                'name' => $name,
                'slug' => $this->generateUniqueSlug(Author::class, $name, $author->id),
                'nationality' => UnicodeText::normalize(isset($data['nationality']) ? (string) $data['nationality'] : null),
                'bio' => UnicodeText::normalize(isset($data['bio']) ? (string) $data['bio'] : null),
            ]);

            $this->recordAuditLog(
                subjectType: 'author',
                subjectId: $author->id,
                oldValues: ['name' => $oldName],
                newValues: ['name' => $name, 'slug' => $author->slug],
                reason: "Cập nhật hồ sơ tác giả \"{$name}\"",
            );

            return $author->refresh();
        });
    }

    /**
     * Xóa an toàn hồ sơ tác giả khi chưa gắn với tác phẩm nào.
     */
    public function deleteAuthor(Author $author): void
    {
        if ($author->books()->exists()) {
            throw new DomainInvariantException('Không thể xóa tác giả này vì đang có tác phẩm liên kết.', 'catalog.author_has_books');
        }

        $deletedId = $author->id;
        $deletedName = $author->name;

        DB::transaction(function () use ($author, $deletedId, $deletedName): void {
            $author->delete();

            $this->recordAuditLog(
                subjectType: 'author',
                subjectId: $deletedId,
                oldValues: ['name' => $deletedName],
                newValues: null,
                reason: "Xóa hồ sơ tác giả \"{$deletedName}\"",
            );
        });
    }

    /**
     * Tạo mới hồ sơ nhà xuất bản.
     *
     * @param  array<string, mixed>  $data
     */
    public function createPublisher(array $data): Publisher
    {
        return DB::transaction(function () use ($data): Publisher {
            $name = UnicodeText::normalizeString((string) $data['name']);

            /** @var Publisher $publisher */
            $publisher = Publisher::query()->create([
                'name' => $name,
                'slug' => $this->generateUniqueSlug(Publisher::class, $name),
                'website' => isset($data['website']) ? trim((string) $data['website']) ?: null : null,
                'address' => UnicodeText::normalize(isset($data['address']) ? (string) $data['address'] : null),
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
            ]);

            $this->recordAuditLog(
                subjectType: 'publisher',
                subjectId: $publisher->id,
                oldValues: null,
                newValues: ['name' => $publisher->name, 'slug' => $publisher->slug],
                reason: "Tạo mới hồ sơ nhà xuất bản \"{$publisher->name}\"",
            );

            return $publisher;
        });
    }

    /**
     * Cập nhật hồ sơ nhà xuất bản.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePublisher(Publisher $publisher, array $data): Publisher
    {
        return DB::transaction(function () use ($publisher, $data): Publisher {
            $oldName = $publisher->name;
            $name = UnicodeText::normalizeString((string) $data['name']);

            $publisher->update([
                'name' => $name,
                'slug' => $this->generateUniqueSlug(Publisher::class, $name, $publisher->id),
                'website' => isset($data['website']) ? trim((string) $data['website']) ?: null : null,
                'address' => UnicodeText::normalize(isset($data['address']) ? (string) $data['address'] : null),
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
            ]);

            $this->recordAuditLog(
                subjectType: 'publisher',
                subjectId: $publisher->id,
                oldValues: ['name' => $oldName],
                newValues: ['name' => $name, 'slug' => $publisher->slug],
                reason: "Cập nhật hồ sơ nhà xuất bản \"{$name}\"",
            );

            return $publisher->refresh();
        });
    }

    /**
     * Xóa an toàn nhà xuất bản khi chưa gắn với tác phẩm nào.
     */
    public function deletePublisher(Publisher $publisher): void
    {
        if ($publisher->books()->exists()) {
            throw new DomainInvariantException('Không thể xóa nhà xuất bản này vì đang có tác phẩm liên kết.', 'catalog.publisher_has_books');
        }

        $deletedId = $publisher->id;
        $deletedName = $publisher->name;

        DB::transaction(function () use ($publisher, $deletedId, $deletedName): void {
            $publisher->delete();

            $this->recordAuditLog(
                subjectType: 'publisher',
                subjectId: $deletedId,
                oldValues: ['name' => $deletedName],
                newValues: null,
                reason: "Xóa hồ sơ nhà xuất bản \"{$deletedName}\"",
            );
        });
    }

    /**
     * Tạo mới thẻ mô tả dùng chung (`book_tags`) và ánh xạ tùy chọn với các thể loại sách (`book_category_tag`).
     *
     * @param  array<string, mixed>  $data
     */
    public function createTag(array $data): BookTag
    {
        return DB::transaction(function () use ($data): BookTag {
            $name = UnicodeText::normalizeString((string) $data['name']);

            /** @var BookTag $tag */
            $tag = BookTag::query()->create([
                'name' => $name,
                'slug' => $this->generateUniqueSlug(BookTag::class, $name),
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);

            $categoryIds = collect((array) ($data['category_ids'] ?? []))
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();

            if ($categoryIds !== []) {
                $tag->categories()->syncWithoutDetaching($categoryIds);
            }

            $this->recordAuditLog(
                subjectType: 'book_tag',
                subjectId: $tag->id,
                oldValues: null,
                newValues: ['name' => $tag->name, 'slug' => $tag->slug],
                reason: "Tạo mới thẻ mô tả \"{$tag->name}\"",
            );

            return $tag->refresh();
        });
    }

    /**
     * Tìm thể loại đã tồn tại trùng tên chuẩn hóa hoặc trùng slug (dùng cho phát hiện trùng lặp khi thêm nhanh).
     */
    public function findExistingCategoryByName(string $name): ?BookCategory
    {
        $normalized = UnicodeText::normalizeString($name);
        $slug = Str::slug($normalized, '-', 'vi');

        return BookCategory::query()
            ->where(static function ($q) use ($normalized, $slug): void {
                $q->whereRaw('LOWER(name) = ?', [mb_strtolower($normalized)]);
                if ($slug !== '') {
                    $q->orWhere('slug', $slug);
                }
            })
            ->first();
    }

    /**
     * Tìm tác giả đã tồn tại trùng tên chuẩn hóa hoặc trùng slug.
     */
    public function findExistingAuthorByName(string $name): ?Author
    {
        $normalized = UnicodeText::normalizeString($name);
        $slug = Str::slug($normalized, '-', 'vi');

        return Author::query()
            ->where(static function ($q) use ($normalized, $slug): void {
                $q->whereRaw('LOWER(name) = ?', [mb_strtolower($normalized)]);
                if ($slug !== '') {
                    $q->orWhere('slug', $slug);
                }
            })
            ->first();
    }

    /**
     * Tìm nhà xuất bản đã tồn tại trùng tên chuẩn hóa hoặc trùng slug.
     */
    public function findExistingPublisherByName(string $name): ?Publisher
    {
        $normalized = UnicodeText::normalizeString($name);
        $slug = Str::slug($normalized, '-', 'vi');

        return Publisher::query()
            ->where(static function ($q) use ($normalized, $slug): void {
                $q->whereRaw('LOWER(name) = ?', [mb_strtolower($normalized)]);
                if ($slug !== '') {
                    $q->orWhere('slug', $slug);
                }
            })
            ->first();
    }

    /**
     * Tìm thẻ mô tả đã tồn tại trùng tên chuẩn hóa hoặc trùng slug.
     */
    public function findExistingTagByName(string $name): ?BookTag
    {
        $normalized = UnicodeText::normalizeString($name);
        $slug = Str::slug($normalized, '-', 'vi');

        return BookTag::query()
            ->where(static function ($q) use ($normalized, $slug): void {
                $q->whereRaw('LOWER(name) = ?', [mb_strtolower($normalized)]);
                if ($slug !== '') {
                    $q->orWhere('slug', $slug);
                }
            })
            ->first();
    }

    /**
     * Tạo slug không trùng lặp cho một bảng danh mục cụ thể.
     *
     * @param  class-string<BookCategory|Author|Publisher|BookTag>  $modelClass
     */
    private function generateUniqueSlug(string $modelClass, string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug(UnicodeText::normalizeString($source), '-', 'vi');
        if ($base === '') {
            $base = 'muc-danh-muc';
        }

        $candidate = $base;
        $counter = 2;

        while ($modelClass::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, static fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Kiểm tra một ID đích có phải là nhánh con của thể loại hiện tại hay không để chặn vòng lặp.
     */
    private function isDescendantCategory(int $ancestorId, int $candidateId): bool
    {
        $currentId = $candidateId;
        $visited = [];

        while ($currentId !== null && ! in_array($currentId, $visited, true)) {
            $visited[] = $currentId;
            $parentId = BookCategory::query()->whereKey($currentId)->value('parent_id');

            if ($parentId === null) {
                return false;
            }

            if ((int) $parentId === $ancestorId) {
                return true;
            }

            $currentId = (int) $parentId;
        }

        return false;
    }

    /**
     * Ghi nhận bản ghi Nhật ký Hoạt động Hệ thống (`audit_logs`) bất biến cho thao tác danh mục phân loại.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAuditLog(
        string $subjectType,
        ?int $subjectId,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $req = app()->bound('request') ? request() : null;

        AuditLog::query()->create([
            'actor_id' => auth()->id(),
            'target_user_id' => null,
            'branch_id' => null,
            'action' => AuditAction::CatalogTaxonomyChanged,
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
