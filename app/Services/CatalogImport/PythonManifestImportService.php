<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Enums\AiTaskType;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Models\AuditLog;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\Publisher;
use App\Models\User;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use App\Services\Catalog\BookIdentifierService;
use App\Support\UnicodeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Ranh giới tích hợp tối giản giữa công cụ nghiên cứu Python (`tools/book_importer`) và Laravel.
 *
 * Luồng xử lý:
 * - Kế hoạch ứng viên: `PlanBookCandidatesCommand` -> `planCandidates()` -> `GeminiModelRouter` (hoặc hạt giống dự phòng).
 * - Ghi dữ liệu xác thực: `CommitBookManifestCommand` -> `commitManifest()` -> Kiểm định hợp đồng JSON,
 *   khử trùng lặp CSDL, sao lưu SQLite nguyên tử (`VACUUM INTO`), tạo bản ghi `Book` (`draft`, `stock_quantity = 0`),
 *   lưu 5 tệp `BookImage` di động (`books/{id}-{slug}/images/`) và ghi `AuditLog` tập trung trong `DB::transaction`.
 *
 * Nguyên tắc kiến trúc:
 * - Python chịu trách nhiệm nghiên cứu Google Books & 5 hình ảnh đa nguồn; KHÔNG bao giờ ghi trực tiếp SQLite.
 * - Laravel nắm toàn quyền xác thực, lưu trữ, kiểm duyệt, phát hành và nhật ký kiểm toán.
 */
class PythonManifestImportService
{
    public const CHECKPOINT_PATH = 'catalog_imports/python_importer_checkpoint.json';

    public const REQUIRED_IMAGES = 5;

    public function __construct(
        private readonly GeminiModelRouter $gemini,
        private readonly BookMediaImportService $mediaService,
        private readonly BookIdentifierService $identifiers,
    ) {}

    /**
     * Lập danh sách ứng viên sách (tên + tác giả + truy vấn tìm kiếm) thông qua `GeminiModelRouter`.
     * Không tạo giá, ISBN hay mô tả giả; mọi metadata thật do Python xác minh qua Google Books.
     *
     * @return array{
     *     source: string,
     *     model: ?string,
     *     warning: ?string,
     *     candidates: list<array{title: string, authors: list<string>, language: string, search_query: string}>
     * }
     */
    public function planCandidates(int $count, string $language = 'all', ?string $subject = null): array
    {
        $poolTarget = max(1, min(120, $count));
        $lang = in_array($language, ['vi', 'en', 'all'], true) ? $language : 'all';
        $subjectClean = trim((string) ($subject ?? ''));

        $langDesc = match ($lang) {
            'vi' => 'Vietnamese books',
            'en' => 'English books',
            default => 'a balanced mix of Vietnamese and English books',
        };
        $subjectStr = $subjectClean !== ''
            ? $subjectClean
            : 'Literature, Economics, Technology, Psychology, History, Science';

        $prompt = "Propose {$poolTarget} real, well-known, published books ({$langDesc}) in subjects: {$subjectStr}. "
            .'Return ONLY JSON with key "candidates": an array of objects containing "title" (exact original-language title), '
            .'"authors" (array of strings), "language" ("vi" or "en"), and "search_query" (concise Google Books query). '
            .'Do NOT invent fake ISBNs, prices, or descriptions.';

        $schema = [
            'type' => 'OBJECT',
            'properties' => [
                'candidates' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'title' => ['type' => 'STRING'],
                            'authors' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                            'language' => ['type' => 'STRING'],
                            'search_query' => ['type' => 'STRING'],
                        ],
                        'required' => ['title', 'authors', 'language'],
                    ],
                ],
            ],
            'required' => ['candidates'],
        ];

        try {
            $result = $this->gemini->generate(AiTaskType::CatalogEnrichment, $prompt, $schema, [
                'temperature' => 0.4,
                'max_output_tokens' => 2048,
            ]);

            $items = is_array($result->json['candidates'] ?? null) ? $result->json['candidates'] : [];
            $normalized = $this->normalizeCandidateList($items, $lang);
            if ($normalized !== []) {
                return [
                    'source' => 'gemini_ai',
                    'model' => $result->actualModel,
                    'warning' => null,
                    'candidates' => array_slice($normalized, 0, $poolTarget),
                ];
            }

            return [
                'source' => 'curated_fallback',
                'model' => $result->actualModel,
                'warning' => 'Gemini không trả về danh sách ứng viên hợp lệ; chuyển sang danh sách hạt giống dự phòng.',
                'candidates' => $this->fallbackCandidateSeeds($poolTarget, $lang, $subjectClean),
            ];
        } catch (AiProviderException $e) {
            return [
                'source' => 'curated_fallback',
                'model' => null,
                'warning' => 'Gemini không khả dụng ('.$e->getMessage().'); dùng danh sách hạt giống dự phòng để Google Books xác minh.',
                'candidates' => $this->fallbackCandidateSeeds($poolTarget, $lang, $subjectClean),
            ];
        }
    }

    /**
     * Xác thực manifest JSON từ Python và ghi nguyên tử vào CSDL Book_Store (mặc định `draft`, tồn kho = 0).
     *
     * @return array{
     *     batch_id: string,
     *     imported_count: int,
     *     skipped_count: int,
     *     backup_path: ?string,
     *     imported_book_ids: list<int>,
     *     errors: list<string>
     * }
     */
    public function commitManifest(string $manifestPath, ?User $actor = null, bool $createBackup = true): array
    {
        if (! is_file($manifestPath)) {
            throw new RuntimeException("Không tìm thấy tệp manifest tại: {$manifestPath}");
        }

        $decoded = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($decoded) || empty($decoded['batch_id']) || ! is_array($decoded['books'] ?? null)) {
            throw new RuntimeException('Định dạng JSON manifest nhập sách không hợp lệ.');
        }

        $batchId = (string) $decoded['batch_id'];
        $backupPath = $createBackup ? $this->verifyAndBackupRealSqliteIfApplicable() : null;

        $importedIds = [];
        $skipped = 0;
        $errors = [];

        foreach ($decoded['books'] as $entry) {
            if (! is_array($entry) || ($entry['status'] ?? '') !== 'COMPLETE') {
                $skipped++;
                continue;
            }

            $meta = is_array($entry['metadata'] ?? null) ? $entry['metadata'] : [];
            $images = is_array($entry['images'] ?? null) ? $entry['images'] : [];

            $title = UnicodeText::normalizeString((string) ($meta['title'] ?? ''));
            $volumeId = trim((string) ($meta['google_volume_id'] ?? ''));
            if ($title === '' || $volumeId === '') {
                $errors[] = 'Bỏ qua bản ghi thiếu tiêu đề hoặc Google Volume ID.';
                $skipped++;
                continue;
            }

            if (count($images) < self::REQUIRED_IMAGES) {
                $errors[] = "Bỏ qua \"{$title}\": không đủ ".self::REQUIRED_IMAGES.' ảnh đã kiểm định.';
                $skipped++;
                continue;
            }

            $dupReason = $this->detectDatabaseDuplicate($meta);
            if ($dupReason !== null) {
                $skipped++;
                continue;
            }

            $storedFiles = [];

            try {
                /** @var Book $book */
                $book = DB::transaction(function () use ($meta, $images, $actor, $batchId, $title, $volumeId, &$storedFiles): Book {
                    $publisherId = null;
                    if (! empty($meta['publisher'])) {
                        $pubName = UnicodeText::normalizeString((string) $meta['publisher']);
                        $publisher = Publisher::query()->firstOrCreate(
                            ['slug' => Str::slug($pubName, '-', 'vi') ?: 'nxb-'.substr(hash('sha256', $pubName), 0, 8)],
                            ['name' => $pubName],
                        );
                        $publisherId = $publisher->id;
                    }

                    $slug = $this->identifiers->generateUniqueSlug($title);
                    $langCode = in_array($meta['language'] ?? '', ['vi', 'en'], true) ? (string) $meta['language'] : 'other';
                    $description = isset($meta['description']) && is_string($meta['description']) && trim($meta['description']) !== ''
                        ? UnicodeText::normalizeString($meta['description'])
                        : null;

                    /** @var Book $book */
                    $book = Book::query()->create([
                        'title' => $title,
                        'slug' => $slug,
                        'subtitle' => isset($meta['subtitle']) && is_string($meta['subtitle']) && trim($meta['subtitle']) !== ''
                            ? UnicodeText::normalizeString($meta['subtitle'])
                            : null,
                        'publisher_id' => $publisherId,
                        'publication_year' => isset($meta['publication_year']) && is_numeric($meta['publication_year'])
                            ? (int) $meta['publication_year']
                            : null,
                        'language_code' => $langCode,
                        'summary' => $description !== null ? Str::limit($description, 260) : null,
                        'description' => $description,
                        'cover_path' => null,
                        'status' => BookStatus::Draft->value,
                        'is_featured' => false,
                        'source_provider' => 'google_books',
                        'source_identifier' => $volumeId,
                        'import_metadata' => [
                            'import_batch_id' => $batchId,
                            'google_volume_id' => $volumeId,
                            'verified_by' => 'google_books',
                            'image_researcher' => 'python_first_importer',
                            'match_confidence' => $meta['match_confidence'] ?? null,
                        ],
                        'created_by' => $actor?->id,
                        'updated_by' => $actor?->id,
                    ]);

                    // Gắn tác giả
                    $authorSync = [];
                    foreach (array_values((array) ($meta['authors'] ?? [])) as $aIdx => $authorName) {
                        $cleanAuthor = UnicodeText::normalizeString((string) $authorName);
                        if ($cleanAuthor === '') {
                            continue;
                        }
                        $author = Author::query()->firstOrCreate(
                            ['slug' => Str::slug($cleanAuthor, '-', 'vi') ?: 'tac-gia-'.substr(hash('sha256', $cleanAuthor), 0, 8)],
                            ['name' => $cleanAuthor],
                        );
                        $authorSync[$author->id] = ['sort_order' => $aIdx];
                    }
                    if ($authorSync !== []) {
                        $book->authors()->sync($authorSync);
                    }

                    // Khớp danh mục có sẵn (nếu tên trùng với danh mục Google Books; không tự ý tạo cây danh mục rác)
                    $catNames = array_values(array_filter(array_map(
                        static fn ($c): string => UnicodeText::normalizeString((string) $c),
                        (array) ($meta['categories'] ?? []),
                    )));
                    if ($catNames !== [] && Schema::hasTable('book_categories')) {
                        $matchedCatIds = BookCategory::query()
                            ->whereIn('name', $catNames)
                            ->pluck('id')
                            ->all();
                        if ($matchedCatIds !== []) {
                            $book->categories()->syncWithoutDetaching($matchedCatIds);
                        }
                    }

                    // Lưu 5 tệp hình ảnh đã kiểm định vào thư mục di động `books/{id}-{slug}/images/`
                    $mediaDir = $this->mediaService->resolveBookMediaDirectory($book);
                    $bookMeta = is_array($book->import_metadata) ? $book->import_metadata : [];
                    $bookMeta['media_directory'] = $mediaDir;

                    $coverPath = null;
                    foreach (array_slice($images, 0, self::REQUIRED_IMAGES) as $imgIdx => $img) {
                        $localPath = (string) ($img['local_path'] ?? '');
                        if ($localPath === '' || ! is_file($localPath)) {
                            throw new RuntimeException("Thiếu tệp ảnh đã kiểm định tại {$localPath}.");
                        }

                        $ext = strtolower((string) (pathinfo($localPath, PATHINFO_EXTENSION) ?: 'jpg'));
                        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                            $ext = 'jpg';
                        }

                        $targetRel = $imgIdx === 0
                            ? "{$mediaDir}/images/cover.{$ext}"
                            : sprintf('%s/images/image-%02d.%s', $mediaDir, $imgIdx + 1, $ext);

                        Storage::disk('public')->put($targetRel, (string) file_get_contents($localPath));
                        $storedFiles[] = $targetRel;

                        if ($imgIdx === 0) {
                            $coverPath = $targetRel;
                        }

                        if (Schema::hasTable('book_images')) {
                            BookImage::query()->create([
                                'book_id' => $book->id,
                                'image_path' => $targetRel,
                                'role' => $imgIdx === 0 ? 'cover' : (string) ($img['role'] ?? 'gallery'),
                                'alt_text' => $book->title,
                                'mime_type' => (string) ($img['mime_type'] ?? 'image/jpeg'),
                                'width' => (int) ($img['width'] ?? 0),
                                'height' => (int) ($img['height'] ?? 0),
                                'size_bytes' => (int) ($img['size_bytes'] ?? 0),
                                'content_hash' => (string) ($img['sha256'] ?? hash_file('sha256', $localPath)),
                                'source_provider' => (string) ($img['provider'] ?? 'unknown'),
                                'source_url' => (string) ($img['source_url'] ?? ''),
                                'sort_order' => $imgIdx,
                            ]);
                        }
                    }

                    $book->update([
                        'cover_path' => $coverPath,
                        'import_metadata' => $bookMeta,
                    ]);

                    // Chỉ tạo phiên bản nháp khi Google Books có giá tham chiếu VNĐ thật (stock_quantity = 0)
                    $refPrice = isset($meta['reference_price_amount'], $meta['reference_price_currency'])
                        && strtoupper((string) $meta['reference_price_currency']) === 'VND'
                        && (int) round((float) $meta['reference_price_amount']) > 0
                        ? (int) round((float) $meta['reference_price_amount'])
                        : null;

                    if ($refPrice !== null) {
                        $sku = $this->identifiers->generateUniqueEditionSku($book, BookFormat::Printed, 'Bìa mềm', 'Ấn bản tiêu chuẩn');
                        BookEdition::query()->create([
                            'book_id' => $book->id,
                            'format' => BookFormat::Printed->value,
                            'edition_label' => 'Ấn bản tiêu chuẩn',
                            'sku' => $sku,
                            'isbn' => $meta['isbn'] ?? null,
                            'isbn_10' => $meta['isbn_10'] ?? null,
                            'price_vnd' => $refPrice,
                            'compare_at_price_vnd' => null,
                            'page_count' => $meta['page_count'] ?? null,
                            'stock_quantity' => 0,
                            'status' => EditionStatus::Inactive->value,
                        ]);
                    }

                    if (Schema::hasTable('audit_logs')) {
                        AuditLog::query()->create([
                            'actor_id' => $actor?->id,
                            'action' => AuditAction::BookCreated,
                            'subject_type' => 'book',
                            'subject_id' => $book->id,
                            'old_values' => null,
                            'new_values' => [
                                'title' => $book->title,
                                'slug' => $book->slug,
                                'status' => BookStatus::Draft->value,
                                'import_batch_id' => $batchId,
                                'google_volume_id' => $volumeId,
                                'verified_images_count' => self::REQUIRED_IMAGES,
                            ],
                            'reason' => "Nhập mới bản nháp \"{$book->title}\" từ Python Importer + Google Books kèm ".self::REQUIRED_IMAGES.' ảnh đã xác minh.',
                            'occurred_at' => now(),
                        ]);
                    }

                    return $book;
                });

                $importedIds[] = (int) $book->id;
            } catch (Throwable $e) {
                foreach ($storedFiles as $path) {
                    Storage::disk('public')->delete($path);
                }
                $errors[] = "Lỗi khi lưu \"{$title}\": {$e->getMessage()}";
            }
        }

        return [
            'batch_id' => $batchId,
            'imported_count' => count($importedIds),
            'skipped_count' => $skipped,
            'backup_path' => $backupPath,
            'imported_book_ids' => $importedIds,
            'errors' => $errors,
        ];
    }

    /**
     * Kiểm tra trùng lặp sách trong CSDL theo Google Volume ID, ISBN-13/10, slug và tiêu đề.
     *
     * @param  array<string, mixed>  $meta
     */
    public function detectDatabaseDuplicate(array $meta): ?string
    {
        if (! Schema::hasTable('books')) {
            return null;
        }

        $volumeId = trim((string) ($meta['google_volume_id'] ?? $meta['source_id'] ?? ''));
        if ($volumeId !== '' && Schema::hasColumn('books', 'source_identifier')) {
            if (Book::query()->where('source_provider', 'google_books')->where('source_identifier', $volumeId)->exists()) {
                return "Trùng Google Volume ID ({$volumeId})";
            }
        }

        $isbn13 = preg_replace('/[^0-9Xx]/', '', (string) ($meta['isbn'] ?? '')) ?? '';
        $isbn10 = preg_replace('/[^0-9Xx]/', '', (string) ($meta['isbn_10'] ?? '')) ?? '';
        if (($isbn13 !== '' || $isbn10 !== '') && Schema::hasTable('book_editions')) {
            $existsIsbn = BookEdition::query()
                ->where(static function ($q) use ($isbn13, $isbn10): void {
                    if ($isbn13 !== '') {
                        $q->orWhere('isbn', $isbn13);
                    }
                    if ($isbn10 !== '') {
                        $q->orWhere('isbn', $isbn10);
                        if (Schema::hasColumn('book_editions', 'isbn_10')) {
                            $q->orWhere('isbn_10', $isbn10);
                        }
                    }
                })
                ->exists();
            if ($existsIsbn) {
                return 'Trùng mã ISBN trong book_editions';
            }
        }

        $title = UnicodeText::normalizeString((string) ($meta['title'] ?? ''));
        if ($title !== '') {
            $slug = Str::slug($title, '-', 'vi');
            if ($slug !== '' && Book::query()->where('slug', $slug)->exists()) {
                return "Trùng đường dẫn/tác phẩm ({$slug})";
            }

            if (Book::query()->whereRaw('LOWER(title) = ?', [mb_strtolower($title)])->exists()) {
                return 'Trùng tiêu đề tác phẩm hiện có';
            }
        }

        return null;
    }

    /**
     * @param  list<mixed>  $items
     * @return list<array{title: string, authors: list<string>, language: string, search_query: string}>
     */
    private function normalizeCandidateList(array $items, string $defaultLang): array
    {
        $seen = [];
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = UnicodeText::normalizeString((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $authors = UnicodeText::normalizeList((array) ($item['authors'] ?? []));
            $key = mb_strtolower($title.'|'.($authors[0] ?? ''));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $lang = in_array($item['language'] ?? '', ['vi', 'en'], true)
                ? (string) $item['language']
                : ($defaultLang === 'all' ? 'vi' : $defaultLang);

            $out[] = [
                'title' => $title,
                'authors' => $authors,
                'language' => $lang,
                'search_query' => trim((string) ($item['search_query'] ?? trim($title.' '.($authors[0] ?? '')))),
            ];
        }

        return $out;
    }

    /**
     * Danh sách ứng viên hạt giống có thật khi Gemini không khả dụng (vẫn bắt buộc Google Books xác minh).
     *
     * @return list<array{title: string, authors: list<string>, language: string, search_query: string}>
     */
    private function fallbackCandidateSeeds(int $poolTarget, string $language, string $subject): array
    {
        $seeds = [
            ['title' => 'Số Đỏ', 'authors' => ['Vũ Trọng Phụng'], 'language' => 'vi'],
            ['title' => 'Tắt Đèn', 'authors' => ['Ngô Tất Tố'], 'language' => 'vi'],
            ['title' => 'Lão Hạc', 'authors' => ['Nam Cao'], 'language' => 'vi'],
            ['title' => 'Đất Rừng Phương Nam', 'authors' => ['Đoàn Giỏi'], 'language' => 'vi'],
            ['title' => 'Mắt Biếc', 'authors' => ['Nguyễn Nhật Ánh'], 'language' => 'vi'],
            ['title' => 'Cho Tôi Xin Một Vé Đi Tuổi Thơ', 'authors' => ['Nguyễn Nhật Ánh'], 'language' => 'vi'],
            ['title' => 'Tuổi Thơ Dữ Dội', 'authors' => ['Phùng Quán'], 'language' => 'vi'],
            ['title' => 'Nỗi Buồn Chiến Tranh', 'authors' => ['Bảo Ninh'], 'language' => 'vi'],
            ['title' => 'Clean Code', 'authors' => ['Robert C. Martin'], 'language' => 'en'],
            ['title' => 'The Pragmatic Programmer', 'authors' => ['David Thomas'], 'language' => 'en'],
            ['title' => 'Designing Data-Intensive Applications', 'authors' => ['Martin Kleppmann'], 'language' => 'en'],
            ['title' => 'Atomic Habits', 'authors' => ['James Clear'], 'language' => 'en'],
            ['title' => 'Thinking, Fast and Slow', 'authors' => ['Daniel Kahneman'], 'language' => 'en'],
            ['title' => 'The Mystery of the Blue Train', 'authors' => ['Agatha Christie'], 'language' => 'en'],
            ['title' => 'Pride and Prejudice', 'authors' => ['Jane Austen'], 'language' => 'en'],
            ['title' => '1984', 'authors' => ['George Orwell'], 'language' => 'en'],
        ];

        $filtered = array_values(array_filter($seeds, static fn (array $s): bool => $language === 'all' || $s['language'] === $language));
        $normalized = array_map(static fn (array $s): array => [
            'title' => $s['title'],
            'authors' => $s['authors'],
            'language' => $s['language'],
            'search_query' => trim($s['title'].' '.$s['authors'][0].($subject !== '' ? " {$subject}" : '')),
        ], $filtered);

        return array_slice($normalized, 0, $poolTarget);
    }

    /**
     * Kiểm tra toàn vẹn và tạo bản sao lưu SQLite nguyên tử (`VACUUM INTO`) khi ghi vào tệp SQLite thực.
     */
    private function verifyAndBackupRealSqliteIfApplicable(): ?string
    {
        if (config('database.default') !== 'sqlite') {
            return null;
        }

        $dbPath = (string) config('database.connections.sqlite.database', '');
        if ($dbPath === '' || $dbPath === ':memory:' || ! is_file($dbPath)) {
            return null;
        }

        $pdo = new PDO('sqlite:'.$dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $integrity = $pdo->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN);
        if ($integrity !== ['ok']) {
            throw new RuntimeException('Kiểm tra toàn vẹn SQLite thất bại trước khi ghi đợt nhập sách.');
        }

        $backupDir = storage_path('app/backups/sqlite');
        if (! is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }

        $backupPath = $backupDir.DIRECTORY_SEPARATOR.'book_store_pre_python_import_'.now()->format('Ymd_His').'.sqlite';
        $escaped = str_replace("'", "''", $backupPath);
        $pdo->exec("VACUUM INTO '{$escaped}'");

        return $backupPath;
    }
}
