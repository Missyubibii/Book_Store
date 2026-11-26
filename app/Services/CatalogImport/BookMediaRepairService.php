<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Models\Book;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dịch vụ sửa chữa & bổ sung hình ảnh sản phẩm cho các bản ghi sách đã tồn tại trong CSDL (`bookstore:books:repair-media`).
 *
 * Luồng xử lý:
 * BooksRepairMediaCommand -> BookMediaRepairService::repairBooks()
 * -> Đọc metadata hiện có của sách (Tiêu đề, Tác giả, NXB, ISBN, `source_identifier`)
 * -> Tìm ứng viên ảnh từ Open Library Work/Editions API, Open Library Search và Google Books (có mạch ngắt 429)
 * -> Đối khớp độ tin cậy cao theo ISBN / Tiêu đề + Tác giả (từ chối ảnh sai phiên bản / sai sách)
 * -> Kiểm định byte thật (JPG/PNG/WebP) & khử trùng SHA-256 với ảnh đã có
 * -> Lưu vào thư mục di động `books/{book_id}-{stable_slug}/images/` + tạo `BookImage` + cập nhật `cover_path` nếu đang trống
 * -> Dọn tệp tức thì nếu giao dịch CSDL lỗi.
 *
 * Quy tắc bất biến:
 * - TUYỆT ĐỐI không thay đổi tiêu đề, tác giả, NXB, giá bán, SKU, tồn kho hay trạng thái phát hành của sách.
 * - Không bao giờ ghi đè ảnh bìa hợp lệ đã có và không nhân bản ảnh trùng nội dung.
 */
class BookMediaRepairService
{
    private const CHECKPOINT_PATH = 'catalog_imports/media_repair_checkpoint.json';

    public function __construct(
        private readonly GoogleBooksProvider $googleBooks,
        private readonly OpenLibraryProvider $openLibrary,
        private readonly BookMediaImportService $mediaService,
        private readonly MultiSourceBookDiscoveryService $multiSource,
    ) {}

    /**
     * Thực thi kiểm tra (dry-run) hoặc tải bổ sung hình ảnh thật cho danh sách sách mục tiêu.
     *
     * @param  array{
     *     book_id?: ?int,
     *     missing_only?: bool,
     *     limit?: int,
     *     resume?: bool,
     *     dry_run?: bool
     * }  $options
     * @return array{
     *     dry_run: bool,
     *     processed_count: int,
     *     repaired_count: int,
     *     unchanged_count: int,
     *     unmatched_count: int,
     *     failed_count: int,
     *     last_book_id: int,
     *     results: list<array<string, mixed>>,
     *     warnings: list<string>
     * }
     */
    public function repairBooks(array $options = []): array
    {
        $bookId = isset($options['book_id']) && $options['book_id'] !== null ? (int) $options['book_id'] : null;
        $missingOnly = (bool) ($options['missing_only'] ?? true);
        $limit = max(1, min(150, (int) ($options['limit'] ?? 10)));
        $resume = (bool) ($options['resume'] ?? false);
        $dryRun = (bool) ($options['dry_run'] ?? true);

        $query = Book::query()
            ->with(['authors', 'publisher', 'editions', 'images'])
            ->orderBy('id');

        if ($bookId !== null) {
            $query->whereKey($bookId);
        } else {
            if ($missingOnly) {
                $query->where(static function ($q): void {
                    $q->whereNull('cover_path')
                        ->orWhere('cover_path', '');
                    if (Schema::hasTable('book_images')) {
                        $q->orWhereDoesntHave('images');
                    }
                });
            }

            if ($resume) {
                $checkpoint = $this->loadCheckpoint();
                $afterId = is_array($checkpoint) ? (int) ($checkpoint['last_book_id'] ?? 0) : 0;
                if ($afterId > 0) {
                    $query->where('id', '>', $afterId);
                }
            }

            $query->limit($limit);
        }

        $books = $query->get();

        $results = [];
        $warnings = [];
        $repairedCount = 0;
        $unchangedCount = 0;
        $unmatchedCount = 0;
        $failedCount = 0;
        $lastBookId = 0;

        foreach ($books as $book) {
            $lastBookId = $book->id;

            try {
                $itemResult = $this->repairSingleBook($book, $dryRun);
                $results[] = $itemResult;
                $warnings = array_merge($warnings, $itemResult['warnings']);

                if ($itemResult['status'] === 'repaired' || $itemResult['status'] === 'ready_to_repair') {
                    $repairedCount++;
                } elseif ($itemResult['status'] === 'already_complete') {
                    $unchangedCount++;
                } else {
                    $unmatchedCount++;
                }
            } catch (Throwable $exception) {
                $failedCount++;
                $warnings[] = "Lỗi sửa ảnh cho sách #{$book->id} (\"{$book->title}\"): {$exception->getMessage()}";
                $results[] = [
                    'book_id' => $book->id,
                    'title' => $book->title,
                    'status' => 'failed',
                    'existing_images' => $book->images->count(),
                    'candidates_found' => 0,
                    'images_added' => 0,
                    'total_images' => $book->images->count(),
                    'media_directory' => $this->mediaService->resolveBookMediaDirectory($book),
                    'saved_paths' => [],
                    'warnings' => [$exception->getMessage()],
                ];
            }

            if (! $dryRun && $bookId === null) {
                $this->saveCheckpoint($lastBookId, $repairedCount);
            }
        }

        return [
            'dry_run' => $dryRun,
            'processed_count' => $books->count(),
            'repaired_count' => $repairedCount,
            'unchanged_count' => $unchangedCount,
            'unmatched_count' => $unmatchedCount,
            'failed_count' => $failedCount,
            'last_book_id' => $lastBookId,
            'results' => $results,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Tìm kiếm, đối khớp độ tin cậy, kiểm định và gắn ảnh còn thiếu cho một cuốn sách cụ thể.
     *
     * @return array{
     *     book_id: int,
     *     title: string,
     *     status: string,
     *     existing_images: int,
     *     candidates_found: int,
     *     images_added: int,
     *     total_images: int,
     *     media_directory: string,
     *     saved_paths: list<string>,
     *     warnings: list<string>
     * }
     */
    public function repairSingleBook(Book $book, bool $dryRun = true): array
    {
        $targetCount = BookMediaImportService::TARGET_IMAGE_COUNT;
        $existingImages = Schema::hasTable('book_images') ? $book->images()->orderBy('sort_order')->get() : collect();
        $existingCount = $existingImages->count();
        $mediaDir = $this->mediaService->resolveBookMediaDirectory($book);

        if ($existingCount >= $targetCount && $book->cover_path !== null && $book->cover_path !== '') {
            return [
                'book_id' => $book->id,
                'title' => $book->title,
                'status' => 'already_complete',
                'existing_images' => $existingCount,
                'candidates_found' => 0,
                'images_added' => 0,
                'total_images' => $existingCount,
                'media_directory' => $mediaDir,
                'saved_paths' => [],
                'warnings' => [],
            ];
        }

        $discovery = $this->discoverVerifiedImageCandidates($book);
        $candidates = $discovery['candidates'];
        $warnings = $discovery['warnings'];

        if ($candidates === []) {
            return [
                'book_id' => $book->id,
                'title' => $book->title,
                'status' => 'no_confident_match',
                'existing_images' => $existingCount,
                'candidates_found' => 0,
                'images_added' => 0,
                'total_images' => $existingCount,
                'media_directory' => $mediaDir,
                'saved_paths' => [],
                'warnings' => $warnings !== [] ? $warnings : ['Không tìm thấy nguồn ảnh bìa khớp tin cậy cho tác phẩm/ấn bản này.'],
            ];
        }

        if ($dryRun) {
            return [
                'book_id' => $book->id,
                'title' => $book->title,
                'status' => 'ready_to_repair',
                'existing_images' => $existingCount,
                'candidates_found' => count($candidates),
                'images_added' => 0,
                'total_images' => $existingCount,
                'media_directory' => $mediaDir,
                'saved_paths' => [],
                'warnings' => $warnings,
            ];
        }

        // Tải & kiểm định byte ảnh thật vào thư mục tạm/đích, sau đó lọc trùng SHA-256 với ảnh hiện có
        $existingHashes = $existingImages->pluck('content_hash')->filter()->flip()->all();
        $needed = max(0, $targetCount - $existingCount);
        $downloadResult = $this->mediaService->fetchAndStoreImages($book->slug, $candidates, $mediaDir);
        $warnings = array_merge($warnings, $downloadResult['warnings']);

        $newImages = [];
        $duplicateFilesToCleanup = [];
        foreach ($downloadResult['saved'] as $img) {
            if (isset($existingHashes[$img['content_hash']]) || count($newImages) >= $needed) {
                $duplicateFilesToCleanup[] = $img['image_path'];
                continue;
            }
            $existingHashes[$img['content_hash']] = true;
            $newImages[] = $img;
        }

        // Dọn ngay các tệp trùng hash với ảnh đã tồn tại trong CSDL (nếu khác đường dẫn)
        $existingPaths = $existingImages->pluck('image_path')->filter()->flip()->all();
        foreach ($duplicateFilesToCleanup as $dupPath) {
            if (! isset($existingPaths[$dupPath])) {
                Storage::disk('public')->delete($dupPath);
            }
        }

        if ($newImages === []) {
            return [
                'book_id' => $book->id,
                'title' => $book->title,
                'status' => 'no_confident_match',
                'existing_images' => $existingCount,
                'candidates_found' => count($candidates),
                'images_added' => 0,
                'total_images' => $existingCount,
                'media_directory' => $mediaDir,
                'saved_paths' => [],
                'warnings' => $warnings,
            ];
        }

        $filesToCleanupOnRollback = array_column($newImages, 'image_path');
        /** @var BookEdition|null $primaryEdition */
        $primaryEdition = $book->editions->first();

        try {
            DB::transaction(function () use ($book, $primaryEdition, $newImages, $existingCount, $mediaDir): void {
                $nextSort = $existingCount;
                $needsPrimaryCover = $book->cover_path === null || trim($book->cover_path) === '';

                foreach ($newImages as $idx => $img) {
                    $isCover = $needsPrimaryCover && $idx === 0;
                    BookImage::query()->firstOrCreate(
                        [
                            'book_id' => $book->id,
                            'content_hash' => $img['content_hash'],
                        ],
                        [
                            'book_edition_id' => $primaryEdition?->id,
                            'image_path' => $img['image_path'],
                            'role' => $isCover ? 'cover' : ($img['role'] === 'cover' ? 'gallery' : $img['role']),
                            'alt_text' => $book->title,
                            'mime_type' => $img['mime_type'],
                            'width' => $img['width'],
                            'height' => $img['height'],
                            'size_bytes' => $img['size_bytes'],
                            'source_provider' => $img['source_provider'],
                            'source_url' => $img['source_url'],
                            'sort_order' => $isCover ? 0 : $nextSort,
                        ],
                    );
                    $nextSort++;
                }

                $bookUpdates = [];
                if ($needsPrimaryCover) {
                    $bookUpdates['cover_path'] = $newImages[0]['image_path'];
                }
                if (Schema::hasColumn('books', 'import_metadata')) {
                    $meta = is_array($book->import_metadata) ? $book->import_metadata : [];
                    if (empty($meta['media_directory'])) {
                        $meta['media_directory'] = $mediaDir;
                    }
                    $meta['images_saved_count'] = $existingCount + count($newImages);
                    $bookUpdates['import_metadata'] = $meta;
                }
                if ($bookUpdates !== []) {
                    $book->update($bookUpdates);
                }
            });
        } catch (Throwable $exception) {
            foreach ($filesToCleanupOnRollback as $path) {
                if (! isset($existingPaths[$path])) {
                    Storage::disk('public')->delete($path);
                }
            }

            throw $exception;
        }

        return [
            'book_id' => $book->id,
            'title' => $book->title,
            'status' => 'repaired',
            'existing_images' => $existingCount,
            'candidates_found' => count($candidates),
            'images_added' => count($newImages),
            'total_images' => $existingCount + count($newImages),
            'media_directory' => $mediaDir,
            'saved_paths' => array_column($newImages, 'image_path'),
            'warnings' => $warnings,
        ];
    }

    /**
     * Tìm kiếm danh sách URL ảnh ứng viên khớp tin cậy từ Open Library Work/Editions, Open Library Search và Google Books.
     *
     * @return array{candidates: list<array{url: string, role: string, provider: string}>, warnings: list<string>}
     */
    public function discoverVerifiedImageCandidates(Book $book): array
    {
        $candidates = [];
        $seenUrls = [];
        $warnings = [];

        $addCandidate = static function (string $url, string $role, string $provider) use (&$candidates, &$seenUrls): void {
            $clean = trim($url);
            if ($clean === '' || isset($seenUrls[$clean])) {
                return;
            }
            $seenUrls[$clean] = true;
            $candidates[] = [
                'url' => $clean,
                'role' => $role,
                'provider' => $provider,
            ];
        };

        // 1. Ưu tiên ISBN thật của các phiên bản sách hiện có
        $isbns = [];
        foreach ($book->editions as $edition) {
            foreach ([$edition->isbn, $edition->isbn_10] as $rawIsbn) {
                $cleanIsbn = preg_replace('/[^0-9Xx]/', '', (string) $rawIsbn) ?? '';
                if (strlen($cleanIsbn) === 10 || strlen($cleanIsbn) === 13) {
                    $isbns[] = $cleanIsbn;
                }
            }
        }
        $isbns = array_values(array_unique($isbns));

        foreach ($isbns as $isbn) {
            $addCandidate('https://covers.openlibrary.org/b/isbn/'.rawurlencode($isbn).'-L.jpg?default=false', 'cover', 'open_library_isbn');
        }

        // 2. Nếu sách có `source_identifier` Open Library (`/works/OL...`), kiểm tra trực tiếp Work & Editions JSON
        if ($book->source_provider === 'open_library' && is_string($book->source_identifier) && str_starts_with($book->source_identifier, '/works/')) {
            $olDirect = $this->fetchOpenLibraryWorkCovers($book->source_identifier);
            foreach ($olDirect['urls'] as $idx => $url) {
                $addCandidate($url, $idx === 0 ? 'cover' : 'gallery', 'open_library_work');
            }
            $warnings = array_merge($warnings, $olDirect['warnings']);
        }

        // 3. Truy vấn Google Books & Open Library theo ISBN (nếu có) hoặc Tiêu đề + Tác giả (đối khớp tin cậy nghiêm ngặt)
        $primaryAuthor = $book->authors->first()?->name;
        $searchQuery = $isbns !== []
            ? 'isbn:'.$isbns[0]
            : trim($book->title.' '.($primaryAuthor ?? ''));
        $lang = in_array($book->language_code, ['vi', 'en'], true) ? $book->language_code : null;

        $gbRes = $this->googleBooks->search($searchQuery, $lang, 6);
        if ($gbRes['warning'] !== null) {
            $warnings[] = $gbRes['warning'];
        }
        foreach ($gbRes['items'] as $item) {
            if (! $this->matchesBookConfidence($book, $item, $isbns)) {
                continue;
            }
            foreach ((array) ($item['image_references'] ?? []) as $idx => $url) {
                $addCandidate((string) $url, $idx === 0 ? 'cover' : 'gallery', 'google_books');
            }
        }

        $olQuery = $isbns !== [] ? $isbns[0] : trim($book->title.' '.($primaryAuthor ?? ''));
        $olRes = $this->openLibrary->search($olQuery, $lang, 6);
        if ($olRes['warning'] !== null) {
            $warnings[] = $olRes['warning'];
        }
        foreach ($olRes['items'] as $item) {
            if (! $this->matchesBookConfidence($book, $item, $isbns)) {
                continue;
            }
            foreach ((array) ($item['image_references'] ?? []) as $idx => $url) {
                $addCandidate((string) $url, $idx === 0 ? 'cover' : 'gallery', 'open_library');
            }
        }

        // 4. Mở rộng đối chiếu sang các nguồn bổ sung dùng chung (Apple Books, Internet Archive, Gutendex)
        $crossResult = $this->multiSource->collectCrossSourceImageUrls([
            'title' => $book->title,
            'authors' => $book->authors->pluck('name')->all(),
            'isbn' => $isbns[0] ?? null,
            'isbn_10' => $isbns[1] ?? null,
            'language' => $lang,
            'exclude_providers' => ['google_books', 'open_library'],
        ]);
        $warnings = array_merge($warnings, $crossResult['warnings']);
        foreach ($crossResult['urls'] as $idx => $item) {
            $addCandidate((string) $item['url'], $idx === 0 && $candidates === [] ? 'cover' : 'gallery', (string) $item['provider']);
        }

        return [
            'candidates' => $candidates,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Đối khớp ứng viên bên ngoài với bản ghi sách hiện có để chặn tuyệt đối việc gắn nhầm ảnh sách/phiên bản khác.
     *
     * @param  array<string, mixed>  $candidate
     * @param  list<string>  $bookIsbns
     */
    public function matchesBookConfidence(Book $book, array $candidate, array $bookIsbns = []): bool
    {
        $candIsbn = preg_replace('/[^0-9Xx]/', '', (string) ($candidate['isbn'] ?? '')) ?? '';
        $candIsbn10 = preg_replace('/[^0-9Xx]/', '', (string) ($candidate['isbn_10'] ?? '')) ?? '';
        $candIsbns = array_values(array_filter([$candIsbn, $candIsbn10]));

        // Nếu cả 2 đều có ISBN: bắt buộc khớp chính xác, xung đột ISBN => từ chối ngay (sai ấn bản/sách)
        if ($bookIsbns !== [] && $candIsbns !== []) {
            return array_intersect($bookIsbns, $candIsbns) !== [];
        }

        // So khớp tiêu đề đã chuẩn hóa (không phân biệt hoa thường, giữ nguyên ngữ nghĩa)
        $bookTitleSlug = Str::slug(UnicodeText::normalizeString($book->title), '-', 'vi');
        $candTitleSlug = Str::slug(UnicodeText::normalizeString((string) ($candidate['title'] ?? '')), '-', 'vi');
        if ($bookTitleSlug === '' || $candTitleSlug === '') {
            return false;
        }

        $titleMatches = $bookTitleSlug === $candTitleSlug
            || str_starts_with($candTitleSlug, $bookTitleSlug.'-')
            || str_starts_with($bookTitleSlug, $candTitleSlug.'-');

        if (! $titleMatches) {
            $bookTokens = array_values(array_filter(explode('-', $bookTitleSlug), static fn ($t) => strlen($t) >= 2));
            $candTokens = array_values(array_filter(explode('-', $candTitleSlug), static fn ($t) => strlen($t) >= 2));
            if ($bookTokens === [] || $candTokens === []) {
                return false;
            }
            $overlap = count(array_intersect($bookTokens, $candTokens));
            $ratio = $overlap / max(count($bookTokens), count($candTokens));
            if ($ratio < 0.75) {
                return false;
            }
        }

        // Bắt buộc khớp ít nhất 1 tác giả khi sách có thông tin tác giả
        $bookAuthors = $book->authors->pluck('name')->map(static fn ($a) => Str::slug(UnicodeText::normalizeString((string) $a), '-', 'vi'))->filter()->all();
        $candAuthors = array_map(static fn ($a) => Str::slug(UnicodeText::normalizeString((string) $a), '-', 'vi'), (array) ($candidate['authors'] ?? []));
        $candAuthors = array_values(array_filter($candAuthors));

        if ($bookAuthors !== []) {
            if ($candAuthors === []) {
                return false;
            }

            $authorMatched = false;
            foreach ($bookAuthors as $ba) {
                $baParts = array_filter(explode('-', $ba), static fn ($p) => strlen($p) >= 2);
                foreach ($candAuthors as $ca) {
                    if ($ba === $ca || str_contains($ca, $ba) || str_contains($ba, $ca)) {
                        $authorMatched = true;
                        break 2;
                    }
                    $caParts = array_filter(explode('-', $ca), static fn ($p) => strlen($p) >= 2);
                    if ($baParts !== [] && count(array_intersect($baParts, $caParts)) >= min(2, count($baParts))) {
                        $authorMatched = true;
                        break 2;
                    }
                }
            }

            if (! $authorMatched) {
                return false;
            }
        }

        return true;
    }

    /**
     * Kiểm tra trực tiếp Open Library Work JSON và danh sách Editions JSON để lấy mã `covers[]` thật (nếu có).
     *
     * @return array{urls: list<string>, warnings: list<string>}
     */
    private function fetchOpenLibraryWorkCovers(string $workKey): array
    {
        $urls = [];
        $warnings = [];
        $cleanKey = '/'.ltrim(trim($workKey), '/');

        foreach (["https://openlibrary.org{$cleanKey}.json", "https://openlibrary.org{$cleanKey}/editions.json?limit=10"] as $endpoint) {
            try {
                $res = Http::timeout(8)
                    ->withHeaders(['User-Agent' => 'BookStoreMediaRepair/1.0 (Academic Project)'])
                    ->acceptJson()
                    ->get($endpoint);
            } catch (ConnectionException) {
                $warnings[] = "Quá thời gian chờ khi kiểm tra Open Library ({$cleanKey}).";
                continue;
            }

            if (! $res->successful()) {
                continue;
            }

            $data = $res->json();
            if (! is_array($data)) {
                continue;
            }

            // Work JSON: `covers: [12345, ...]`
            foreach ((array) ($data['covers'] ?? []) as $coverId) {
                if (is_numeric($coverId) && (int) $coverId > 0) {
                    $urls[] = 'https://covers.openlibrary.org/b/id/'.(int) $coverId.'-L.jpg?default=false';
                }
            }

            // Editions JSON: `entries: [{ covers: [...], isbn_13: [...], isbn_10: [...] }]`
            foreach ((array) ($data['entries'] ?? []) as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                foreach ((array) ($entry['covers'] ?? []) as $coverId) {
                    if (is_numeric($coverId) && (int) $coverId > 0) {
                        $urls[] = 'https://covers.openlibrary.org/b/id/'.(int) $coverId.'-L.jpg?default=false';
                    }
                }
                foreach (array_merge((array) ($entry['isbn_13'] ?? []), (array) ($entry['isbn_10'] ?? [])) as $edIsbn) {
                    $cleanIsbn = preg_replace('/[^0-9Xx]/', '', (string) $edIsbn) ?? '';
                    if (strlen($cleanIsbn) === 10 || strlen($cleanIsbn) === 13) {
                        $urls[] = 'https://covers.openlibrary.org/b/isbn/'.rawurlencode($cleanIsbn).'-L.jpg?default=false';
                    }
                }
            }
        }

        return [
            'urls' => array_values(array_unique($urls)),
            'warnings' => $warnings,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadCheckpoint(): ?array
    {
        if (! Storage::disk('local')->exists(self::CHECKPOINT_PATH)) {
            return null;
        }

        $decoded = json_decode((string) Storage::disk('local')->get(self::CHECKPOINT_PATH), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function saveCheckpoint(int $lastBookId, int $repairedCount): void
    {
        Storage::disk('local')->put(
            self::CHECKPOINT_PATH,
            json_encode([
                'last_book_id' => $lastBookId,
                'repaired_count' => $repairedCount,
                'updated_at' => now()->toIso8601String(),
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
    }
}
