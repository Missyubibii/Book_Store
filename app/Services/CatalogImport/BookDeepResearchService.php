<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Dịch vụ Lập kế hoạch ứng viên (Phase A), Nghiên cứu sâu từng đầu sách (Phase B)
 * và Kiểm định siêu dữ liệu / thứ tự tên tác giả Việt Nam (Phase D) cho pipeline nhập sách chuẩn 5 ảnh.
 *
 * Luồng xử lý:
 * BookAutoFillService::execute()
 * -> Phase A: BookDeepResearchService::planCandidateList() -> lưu manifest bền vững `catalog_imports/research_manifest.json`
 * -> Phase B: BookDeepResearchService::researchCandidate() -> tìm kiếm đa tổ hợp trên Apple Books, Open Library,
 *    Internet Archive (kèm trang đọc thử open-access `BookReaderImages.php`), Google Books, Gutendex và Wikimedia Commons
 * -> Phase D: BookDeepResearchService::verifyAuthorOrderAndMetadata() -> chuẩn hóa NFC, phát hiện tên tác giả Việt đảo ngược
 * -> Trả ứng viên đã thẩm định về BookAutoFillService để qua Cổng 5 ảnh (Phase C) và Lưu nguyên tử (Phase E).
 */
class BookDeepResearchService
{
    public const MANIFEST_PATH = 'catalog_imports/research_manifest.json';

    /**
     * Các họ phổ biến của người Việt (không dấu) dùng để phát hiện tên bị đảo ngược theo chuẩn thư mục phương Tây
     * như "Sat Nguyen", "Quan Nguyen", "Anh Nguyen".
     *
     * @var list<string>
     */
    private const VIETNAMESE_SURNAMES_ASCII = [
        'nguyen', 'tran', 'le', 'pham', 'hoang', 'huynh', 'phan', 'vu', 'vo',
        'dang', 'bui', 'do', 'ho', 'ngo', 'duong', 'ly', 'dinh', 'trinh',
        'doan', 'truong', 'mai', 'cao', 'ta', 'luong', 'to', 'ha', 'chu',
    ];

    public function __construct(
        private readonly MultiSourceBookDiscoveryService $multiSource,
        private readonly InternetArchiveProvider $internetArchive,
    ) {}

    /**
     * Phase A: Lập danh sách ứng viên sách lớn hơn mục tiêu N để sàng lọc chất lượng, khử trùng với CSDL hiện có
     * và lưu manifest bền vững có thể xem trước hoặc tiếp tục sau khi gián đoạn.
     *
     * @param  array<string, mixed>  $options
     * @param  list<array<string, mixed>>  $queries
     * @param  array<string, true>  $existingIsbns
     * @param  array<string, true>  $existingSlugs
     * @return array<string, mixed>
     */
    public function planCandidateList(
        array $options,
        array $queries,
        array $existingIsbns,
        array $existingSlugs,
        ?int $deadlineNs = null,
    ): array {
        $limit = max(1, min(150, (int) ($options['limit'] ?? 5)));
        $targetPool = min(60, max($limit * 3, 10));
        $languageFilter = (string) ($options['language'] ?? 'all');
        $profile = (string) ($options['profile'] ?? 'strict');
        $minimumImages = (int) ($options['minimum_images'] ?? ($profile === 'strict' ? 5 : 1));

        $candidates = [];
        $seenIsbns = $existingIsbns;
        $seenSlugs = $existingSlugs;
        $sourcesUsed = [];
        $warnings = [];
        $skippedDuplicates = 0;
        $skippedInvalid = 0;
        $nextQueryIndex = (int) ($options['start_query_index'] ?? 0);

        // Khi chọn đa ngôn ngữ (`all`), xen kẽ truy vấn Việt và Anh để danh sách ứng viên cân bằng ngay từ đầu
        $orderedQueries = $languageFilter === 'all'
            ? $this->interleaveMultilingualQueries($queries)
            : $queries;

        $totalQueries = count($orderedQueries);
        if ($nextQueryIndex >= $totalQueries) {
            $nextQueryIndex = 0;
        }

        for ($qIdx = $nextQueryIndex; $qIdx < $totalQueries; $qIdx++) {
            if (count($candidates) >= $targetPool) {
                $nextQueryIndex = $qIdx;
                break;
            }
            if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
                $nextQueryIndex = $qIdx;
                $warnings[] = 'Đã chạm giới hạn thời gian lập danh sách ứng viên (Phase A); có thể dùng --resume để tiếp tục.';
                break;
            }

            $qDef = $orderedQueries[$qIdx];
            $discovery = $this->multiSource->discoverCandidates($qDef['query'], $qDef['language'], 8, $deadlineNs);
            $sourcesUsed = array_merge($sourcesUsed, $discovery['sources_used']);
            $warnings = array_merge($warnings, $discovery['warnings']);

            foreach ($discovery['items'] as $raw) {
                if (count($candidates) >= $targetPool) {
                    break;
                }

                $title = UnicodeText::normalizeString((string) ($raw['title'] ?? ''));
                $authors = UnicodeText::normalizeList((array) ($raw['authors'] ?? []));
                $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;

                if ($title === '' || $authors === [] || mb_strlen($title) < 2) {
                    $skippedInvalid++;
                    continue;
                }

                $slug = Str::slug($title, '-', 'vi');
                if ($slug === '' || isset($seenSlugs[$slug]) || ($isbn !== null && isset($seenIsbns[$isbn]))) {
                    $skippedDuplicates++;
                    continue;
                }

                $rawImgs = array_values(array_unique(array_filter(array_merge(
                    (array) ($raw['image_references'] ?? []),
                    ! empty($raw['cover_reference']) ? [(string) $raw['cover_reference']] : [],
                ))));

                // Đánh giá khả năng có nhiều ảnh thật (open-access IA / ISBN / nguồn ảnh bìa gốc)
                $plausibleMultiImage = $raw['source_provider'] === 'internet_archive'
                    || count($rawImgs) >= 2
                    || $isbn !== null
                    || $rawImgs !== [];

                if (! $plausibleMultiImage) {
                    continue;
                }

                $seenSlugs[$slug] = true;
                if ($isbn !== null) {
                    $seenIsbns[$isbn] = true;
                }

                $candidates[] = [
                    'candidate_id' => 'cand_'.substr(hash('sha256', $slug.'|'.($raw['source_provider'] ?? '')), 0, 10),
                    'status' => 'planned',
                    'title' => $title,
                    'language' => (string) ($raw['language'] ?? $qDef['language'] ?? 'vi'),
                    'authors' => $authors,
                    'publisher' => UnicodeText::normalize(isset($raw['publisher']) ? (string) $raw['publisher'] : null),
                    'isbn' => $isbn,
                    'isbn_10' => isset($raw['isbn_10']) && trim((string) $raw['isbn_10']) !== '' ? trim((string) $raw['isbn_10']) : null,
                    'publication_year' => $raw['publication_year'] ?? null,
                    'source_provider' => (string) ($raw['source_provider'] ?? 'unknown'),
                    'source_id' => (string) ($raw['source_id'] ?? ''),
                    'initial_image_count' => count($rawImgs),
                    'plausible_multi_image' => $plausibleMultiImage,
                    'q_def' => $qDef,
                    'raw' => $raw,
                    'research' => null,
                    'imported_book_id' => null,
                ];
            }

            $nextQueryIndex = $qIdx + 1;
        }

        // Ưu tiên các ứng viên có nguồn ảnh mở đa trang (Internet Archive open-access) và có ISBN lên đầu danh sách nghiên cứu
        usort($candidates, static function (array $a, array $b): int {
            $scoreA = ($a['source_provider'] === 'internet_archive' ? 30 : 0)
                + ($a['isbn'] !== null ? 15 : 0)
                + min(10, (int) $a['initial_image_count'] * 3);
            $scoreB = ($b['source_provider'] === 'internet_archive' ? 30 : 0)
                + ($b['isbn'] !== null ? 15 : 0)
                + min(10, (int) $b['initial_image_count'] * 3);

            return $scoreB <=> $scoreA;
        });

        $manifest = [
            'manifest_id' => 'plan_'.now()->format('Ymd_His'),
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
            'options' => [
                'limit' => $limit,
                'language' => $languageFilter,
                'profile' => $profile,
                'minimum_images' => $minimumImages,
                'target_images' => BookMediaImportService::TARGET_IMAGE_COUNT,
            ],
            'checkpoint' => [
                'next_query_index' => $nextQueryIndex,
                'total_queries' => $totalQueries,
                'skipped_duplicates' => $skippedDuplicates,
                'skipped_invalid' => $skippedInvalid,
            ],
            'sources_used' => array_values(array_unique($sourcesUsed)),
            'warnings' => array_values(array_unique($warnings)),
            'candidates' => $candidates,
        ];

        $this->saveManifest($manifest);

        return $manifest;
    }

    /**
     * Phase B: Nghiên cứu sâu từng cuốn sách qua nhiều tổ hợp truy vấn và nhiều nguồn công khai hợp pháp.
     * Không bao giờ dừng sau khi tìm thấy 1 ảnh bìa đầu tiên.
     *
     * @param  array<string, mixed>  $candidate
     * @return array{
     *     sources_investigated: list<string>,
     *     image_candidates: list<array{url: string, role: string, provider: string}>,
     *     cross_matched_authors: list<string>,
     *     warnings: list<string>,
     *     elapsed_seconds: float
     * }
     */
    public function researchCandidate(array $candidate, ?int $deadlineNs = null): array
    {
        $t0 = microtime(true);
        $raw = (array) ($candidate['raw'] ?? $candidate);
        $title = UnicodeText::normalizeString((string) ($raw['title'] ?? ''));
        $authors = UnicodeText::normalizeList((array) ($raw['authors'] ?? []));
        $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;
        $isbn10 = isset($raw['isbn_10']) && trim((string) $raw['isbn_10']) !== '' ? trim((string) $raw['isbn_10']) : null;
        $sourceProvider = (string) ($raw['source_provider'] ?? 'unknown');
        $sourceId = trim((string) ($raw['source_id'] ?? ''));
        $lang = in_array($raw['language'] ?? null, ['vi', 'en'], true) ? (string) $raw['language'] : null;

        $sourcesInvestigated = [$sourceProvider];
        $imageCandidates = [];
        $seenUrls = [];
        $warnings = [];
        $crossMatchedAuthors = [];
        $semanticRoles = ['front_cover', 'back_cover', 'alternate', 'preview_page', 'gallery'];

        $addImage = static function (string $url, string $role, string $provider) use (&$imageCandidates, &$seenUrls, $semanticRoles): void {
            $clean = trim($url);
            if ($clean === '' || isset($seenUrls[$clean])) {
                return;
            }
            $seenUrls[$clean] = true;
            $roleResolved = $role !== '' ? $role : $semanticRoles[min(count($imageCandidates), count($semanticRoles) - 1)];
            $imageCandidates[] = [
                'url' => $clean,
                'role' => $roleResolved,
                'provider' => $provider,
            ];
        };

        // 1. Ảnh gốc từ nguồn phát hiện ban đầu
        $rawImgs = array_values(array_unique(array_filter(array_merge(
            (array) ($raw['image_references'] ?? []),
            ! empty($raw['cover_reference']) ? [(string) $raw['cover_reference']] : [],
        ))));
        foreach ($rawImgs as $idx => $url) {
            $addImage((string) $url, $idx === 0 ? 'front_cover' : 'alternate', $sourceProvider);
        }

        // 2. Nếu bản ghi đến từ Internet Archive open-access: lấy bộ trang bìa & trang đọc thử chính thức của chính ấn bản đó
        if ($sourceProvider === 'internet_archive' && $sourceId !== '' && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
            $sourcesInvestigated[] = 'internet_archive_pages';
            $iaPages = $this->internetArchive->fetchOpenAccessBookPages($sourceId, 7);
            if ($iaPages['warning'] !== null) {
                $warnings[] = $iaPages['warning'];
            }
            foreach ($iaPages['urls'] as $pageImg) {
                $addImage($pageImg['url'], $pageImg['role'], $pageImg['provider']);
            }
        }

        // 3. Bổ sung ảnh bìa theo ISBN xác thực từ Open Library Covers API
        foreach (array_values(array_unique(array_filter([$isbn, $isbn10]))) as $verifiedIsbn) {
            $sourcesInvestigated[] = 'open_library_cover';
            $addImage(
                'https://covers.openlibrary.org/b/isbn/'.rawurlencode($verifiedIsbn).'-L.jpg?default=false',
                'front_cover',
                'open_library_cover',
            );
        }

        // 4. Đối chiếu chéo đa nguồn (Apple Books, Google Books, Open Library, Internet Archive, Gutendex)
        if ($deadlineNs === null || hrtime(true) < $deadlineNs) {
            $cross = $this->multiSource->collectCrossSourceImageUrls([
                'title' => $title,
                'authors' => $authors,
                'isbn' => $isbn,
                'isbn_10' => $isbn10,
                'language' => $lang,
                'source_provider' => $sourceProvider,
            ], $deadlineNs);

            $sourcesInvestigated = array_merge($sourcesInvestigated, $cross['sources_used']);
            $warnings = array_merge($warnings, $cross['warnings']);
            foreach ($cross['urls'] as $item) {
                $addImage((string) $item['url'], (string) ($item['role'] ?? 'gallery'), (string) ($item['provider'] ?? 'cross_source'));
            }
        }

        // 5. Nếu chưa đủ 6 ứng viên ảnh và nguồn gốc không phải Internet Archive: tìm ấn bản open-access khớp tin cậy trên Internet Archive
        if (count($imageCandidates) < 6 && $sourceProvider !== 'internet_archive' && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
            $sourcesInvestigated[] = 'internet_archive';
            $iaSearchTerm = trim($title.' '.($authors[0] ?? ''));
            $iaRes = $this->internetArchive->search($iaSearchTerm, $lang, 4);
            if ($iaRes['warning'] !== null) {
                $warnings[] = $iaRes['warning'];
            }
            $bookIsbns = array_values(array_filter([$isbn, $isbn10]));
            foreach ($iaRes['items'] as $iaItem) {
                if (! $this->multiSource->matchesBookConfidence($title, $authors, $bookIsbns, $iaItem)) {
                    continue;
                }
                foreach ((array) ($iaItem['authors'] ?? []) as $matchedAuthor) {
                    $crossMatchedAuthors[] = (string) $matchedAuthor;
                }
                $iaId = trim((string) ($iaItem['source_id'] ?? ''));
                if ($iaId !== '') {
                    $sourcesInvestigated[] = 'internet_archive_pages';
                    $iaPages = $this->internetArchive->fetchOpenAccessBookPages($iaId, 6);
                    foreach ($iaPages['urls'] as $pageImg) {
                        $addImage($pageImg['url'], $pageImg['role'], $pageImg['provider']);
                    }
                    if (count($imageCandidates) >= 6) {
                        break;
                    }
                }
            }
        }

        // 6. Nếu vẫn thiếu ứng viên ảnh (< 6): tra cứu hình ảnh bìa/minh họa giấy phép mở trên Wikimedia Commons
        if (count($imageCandidates) < 6 && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
            $sourcesInvestigated[] = 'wikimedia_commons';
            $wmRes = $this->fetchWikimediaCommonsBookImages($title, $authors);
            foreach ($wmRes['urls'] as $wmImg) {
                $addImage($wmImg['url'], $wmImg['role'], $wmImg['provider']);
            }
            if ($wmRes['warning'] !== null) {
                $warnings[] = $wmRes['warning'];
            }
        }

        return [
            'sources_investigated' => array_values(array_unique(array_filter($sourcesInvestigated))),
            'image_candidates' => $imageCandidates,
            'cross_matched_authors' => array_values(array_unique(array_filter($crossMatchedAuthors))),
            'warnings' => array_values(array_unique(array_filter($warnings))),
            'elapsed_seconds' => round(microtime(true) - $t0, 2),
        ];
    }

    /**
     * Phase D: Kiểm tra & phát hiện tên tác giả tiếng Việt bị đảo ngược theo chuẩn phương Tây (ví dụ: "Sat Nguyen", "Quan Nguyen").
     *
     * @param  list<string>  $authors
     * @param  list<string>  $crossMatchedAuthors
     * @return array{authors: list<string>, warnings: list<string>, has_unverified_reversed_author: bool}
     */
    public function verifyAuthorOrderAndMetadata(array $authors, array $crossMatchedAuthors = []): array
    {
        $resolved = [];
        $warnings = [];
        $hasUnverifiedReversed = false;

        foreach ($authors as $rawAuthor) {
            $author = UnicodeText::normalizeString($rawAuthor);
            if ($author === '') {
                continue;
            }

            if ($this->looksLikeReversedVietnameseName($author)) {
                $verifiedMatch = $this->findVerifiedVietnameseAuthorMatch($author, $crossMatchedAuthors);
                if ($verifiedMatch !== null) {
                    $resolved[] = $verifiedMatch;
                    continue;
                }

                $hasUnverifiedReversed = true;
                $warnings[] = "Phát hiện tên tác giả nghi bị đảo ngược từ nguồn quốc tế (\"{$author}\"); chưa có nguồn đối khớp có dấu tiếng Việt để xác minh.";
            }

            $resolved[] = $author;
        }

        return [
            'authors' => array_values(array_unique($resolved)),
            'warnings' => $warnings,
            'has_unverified_reversed_author' => $hasUnverifiedReversed,
        ];
    }

    /**
     * Phát hiện chuỗi tên không dấu có họ người Việt nằm ở cuối (ví dụ: "Sat Nguyen", "Quan Nguyen").
     */
    public function looksLikeReversedVietnameseName(string $name): bool
    {
        $trimmed = trim($name);
        if ($trimmed === '' || preg_match('/[ăâđêôơưĂÂĐÊÔƠƯáàảãạấầẩẫậắằẳẵặéèẻẽẹếềểễệíìỉĩịóòỏõọốồổỗộớờởỡợúùủũụứừửữựýỳỷỹỵ]/u', $trimmed) === 1) {
            return false;
        }

        $parts = preg_split('/\s+/u', strtolower($trimmed)) ?: [];
        if (count($parts) < 2 || count($parts) > 4) {
            return false;
        }

        $first = preg_replace('/[^a-z]/', '', $parts[0]) ?? '';
        $last = preg_replace('/[^a-z]/', '', $parts[count($parts) - 1]) ?? '';

        return $last !== ''
            && in_array($last, self::VIETNAMESE_SURNAMES_ASCII, true)
            && ! in_array($first, self::VIETNAMESE_SURNAMES_ASCII, true);
    }

    /**
     * Tìm tên tác giả có dấu tiếng Việt khớp cùng tập âm tiết từ các nguồn đối chiếu chéo.
     *
     * @param  list<string>  $crossMatchedAuthors
     */
    private function findVerifiedVietnameseAuthorMatch(string $reversedAsciiName, array $crossMatchedAuthors): ?string
    {
        $targetTokens = array_values(array_filter(explode('-', Str::slug($reversedAsciiName, '-', 'vi'))));
        sort($targetTokens);

        foreach ($crossMatchedAuthors as $cand) {
            $norm = UnicodeText::normalizeString($cand);
            if ($this->looksLikeReversedVietnameseName($norm)) {
                continue;
            }
            $candTokens = array_values(array_filter(explode('-', Str::slug($norm, '-', 'vi'))));
            sort($candTokens);
            if ($candTokens === $targetTokens && $candTokens !== []) {
                return $norm;
            }
        }

        return null;
    }

    /**
     * Tra cứu ảnh bìa / minh họa sách có giấy phép mở trên Wikimedia Commons (chỉ nhận tệp khớp chặt tiêu đề sách).
     *
     * @param  list<string>  $authors
     * @return array{urls: list<array{url: string, role: string, provider: string}>, warning: ?string}
     */
    private function fetchWikimediaCommonsBookImages(string $title, array $authors): array
    {
        $cleanTitle = UnicodeText::normalizeString($title);
        if ($cleanTitle === '') {
            return ['urls' => [], 'warning' => null];
        }

        $cacheKey = 'catalog_import:wikimedia:'.hash('sha256', $cleanTitle.'|'.($authors[0] ?? ''));
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['urls' => $cached, 'warning' => null];
        }

        try {
            $res = Http::timeout(4)
                ->withHeaders(['User-Agent' => 'BookStoreCatalogResearch/1.0 (https://bookstore.local; academic-project@bookstore.local)'])
                ->get('https://commons.wikimedia.org/w/api.php', [
                    'action' => 'query',
                    'generator' => 'search',
                    'gsrsearch' => $cleanTitle.' book',
                    'gsrnamespace' => 6,
                    'gsrlimit' => 5,
                    'prop' => 'imageinfo',
                    'iiprop' => 'url|size|mime',
                    'iiurlwidth' => 640,
                    'format' => 'json',
                ]);
        } catch (ConnectionException) {
            return ['urls' => [], 'warning' => null];
        }

        if (! $res->successful()) {
            return ['urls' => [], 'warning' => null];
        }

        $titleSlug = Str::slug($cleanTitle, '-', 'vi');
        $titleTokens = array_values(array_filter(explode('-', $titleSlug), static fn ($t) => strlen($t) >= 3));
        if ($titleTokens === []) {
            return ['urls' => [], 'warning' => null];
        }

        $urls = [];
        foreach ((array) $res->json('query.pages', []) as $page) {
            if (! is_array($page)) {
                continue;
            }
            $fileTitleSlug = Str::slug((string) ($page['title'] ?? ''), '-', 'vi');
            $matched = count(array_intersect($titleTokens, explode('-', $fileTitleSlug)));
            if (($matched / count($titleTokens)) < 0.7) {
                continue;
            }

            $info = $page['imageinfo'][0] ?? [];
            $mime = strtolower((string) ($info['mime'] ?? ''));
            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                continue;
            }

            $imgUrl = trim((string) ($info['thumburl'] ?? $info['url'] ?? ''));
            if ($imgUrl !== '' && str_starts_with($imgUrl, 'https://')) {
                $urls[] = [
                    'url' => $imgUrl,
                    'role' => 'gallery',
                    'provider' => 'wikimedia_commons',
                ];
            }
        }

        Cache::put($cacheKey, $urls, 1800);

        return ['urls' => $urls, 'warning' => null];
    }

    /**
     * Xen kẽ truy vấn tiếng Việt và tiếng Anh để Phase A thu thập danh sách ứng viên cân bằng đa ngôn ngữ.
     *
     * @param  list<array<string, mixed>>  $queries
     * @return list<array<string, mixed>>
     */
    private function interleaveMultilingualQueries(array $queries): array
    {
        $vi = [];
        $en = [];
        foreach ($queries as $q) {
            if (($q['language'] ?? 'vi') === 'en') {
                $en[] = $q;
            } else {
                $vi[] = $q;
            }
        }

        $interleaved = [];
        $max = max(count($vi), count($en));
        for ($i = 0; $i < $max; $i++) {
            if (isset($en[$i])) {
                $interleaved[] = $en[$i];
            }
            if (isset($vi[$i])) {
                $interleaved[] = $vi[$i];
            }
        }

        return $interleaved;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadManifest(): ?array
    {
        if (! Storage::disk('local')->exists(self::MANIFEST_PATH)) {
            return null;
        }

        $decoded = json_decode((string) Storage::disk('local')->get(self::MANIFEST_PATH), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function saveManifest(array $manifest): void
    {
        $manifest['updated_at'] = now()->toIso8601String();
        Storage::disk('local')->put(
            self::MANIFEST_PATH,
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
    }
}
