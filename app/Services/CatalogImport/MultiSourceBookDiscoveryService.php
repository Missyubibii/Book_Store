<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Support\Str;

/**
 * Dịch vụ điều phối khám phá sách & hình ảnh đa nguồn dùng chung cho cả `BookAutoFillService` và `BookMediaRepairService`.
 *
 * Nguồn tham gia (có thể mở rộng thêm bất kỳ adapter nào triển khai `BookSourceProviderInterface`):
 * 1. `AppleBooksProvider` (iTunes / Apple Books Search API — nhanh, hỗ trợ VN & US, bìa 600x600 chất lượng cao).
 * 2. `GoogleBooksProvider` (Google Books API — có mạch ngắt HTTP 429).
 * 3. `OpenLibraryProvider` (Open Library Search + Covers API).
 * 4. `InternetArchiveProvider` (Internet Archive Texts API + Covers).
 * 5. `GutendexProvider` (Project Gutenberg Public Domain API cho tác phẩm kinh điển).
 *
 * Quy tắc toàn vẹn:
 * - Khi một nguồn bị HTTP 429 hoặc quá thời gian (timeout 5s), tự động tiếp tục với các nguồn còn lại.
 * - Đối khớp chéo nghiêm ngặt theo ISBN hoặc Tiêu đề (>= 75% từ trùng) + Tác giả để chặn gắn nhầm ảnh sai ấn bản.
 */
class MultiSourceBookDiscoveryService
{
    /** @var list<BookSourceProviderInterface> */
    private readonly array $providers;

    public function __construct(
        private readonly AppleBooksProvider $appleBooks,
        private readonly GoogleBooksProvider $googleBooks,
        private readonly OpenLibraryProvider $openLibrary,
        private readonly InternetArchiveProvider $internetArchive,
        private readonly GutendexProvider $gutendex,
    ) {
        $this->providers = [
            $this->appleBooks,
            $this->googleBooks,
            $this->openLibrary,
            $this->internetArchive,
            $this->gutendex,
        ];
    }

    /**
     * Thu thập ứng viên sách từ nhiều nguồn công khai trong ngân sách thời gian quy định.
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     sources_used: list<string>,
     *     warnings: list<string>
     * }
     */
    public function discoverCandidates(string $query, ?string $language, int $limit, ?int $deadlineNs = null): array
    {
        $items = [];
        $sourcesUsed = [];
        $warnings = [];
        $perProviderLimit = max(3, min(10, $limit));

        foreach ($this->providers as $provider) {
            if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
                break;
            }

            // Gutendex chủ yếu cho văn học kinh điển tiếng Anh/quốc tế; tránh gọi thừa cho truy vấn tiếng Việt ngắn
            if ($provider instanceof GutendexProvider && $language === 'vi') {
                continue;
            }

            $res = $provider->search($query, $language, $perProviderLimit);
            if ($res['warning'] !== null) {
                $warnings[] = $res['warning'];
            }

            if ($res['items'] !== []) {
                $sourcesUsed[] = $provider->providerKey();
                foreach ($res['items'] as $item) {
                    $items[] = $item;
                }
            }

            // Dừng sớm khi đã có đủ lượng ứng viên dồi dào cho truy vấn hiện tại (tiết kiệm ngân sách thời gian)
            if (count($items) >= max(8, $limit * 2)) {
                break;
            }
        }

        return [
            'items' => $items,
            'sources_used' => array_values(array_unique($sourcesUsed)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Đối chiếu chéo các nguồn khác bằng ISBN hoặc Tiêu đề + Tác giả để gom thêm URL ảnh thật cho cùng một cuốn sách.
     *
     * @param  array<string, mixed>  $bookMeta
     * @return array{urls: list<array{url: string, role: string, provider: string}>, sources_used: list<string>, warnings: list<string>}
     */
    public function collectCrossSourceImageUrls(array $bookMeta, ?int $deadlineNs = null): array
    {
        $title = UnicodeText::normalizeString((string) ($bookMeta['title'] ?? ''));
        $authors = UnicodeText::normalizeList((array) ($bookMeta['authors'] ?? []));
        $isbn = isset($bookMeta['isbn']) && trim((string) $bookMeta['isbn']) !== '' ? trim((string) $bookMeta['isbn']) : null;
        $isbn10 = isset($bookMeta['isbn_10']) && trim((string) $bookMeta['isbn_10']) !== '' ? trim((string) $bookMeta['isbn_10']) : null;
        $sourceProvider = (string) ($bookMeta['source_provider'] ?? '');
        $lang = in_array($bookMeta['language'] ?? null, ['vi', 'en'], true) ? (string) $bookMeta['language'] : null;

        $urls = [];
        $seen = [];
        $sourcesUsed = [];
        $warnings = [];

        $addUrl = static function (string $url, string $role, string $provider) use (&$urls, &$seen): void {
            $clean = trim($url);
            if ($clean === '' || isset($seen[$clean])) {
                return;
            }
            $seen[$clean] = true;
            $urls[] = ['url' => $clean, 'role' => $role, 'provider' => $provider];
        };

        $bookIsbns = array_values(array_filter(array_map(
            static fn ($i): string => preg_replace('/[^0-9Xx]/', '', (string) $i) ?? '',
            array_filter([$isbn, $isbn10]),
        )));

        $searchByTitleAuthor = trim($title.' '.($authors[0] ?? ''));
        $isbnTerm = $bookIsbns !== [] ? $bookIsbns[0] : $searchByTitleAuthor;
        if ($isbnTerm === '' && $searchByTitleAuthor === '') {
            return ['urls' => [], 'sources_used' => [], 'warnings' => []];
        }

        $excluded = array_values(array_filter(array_map(
            'strval',
            array_merge([$sourceProvider], (array) ($bookMeta['exclude_providers'] ?? [])),
        )));

        // Truy vấn chéo các nguồn khác để mở rộng ảnh thật (tối đa 3 nguồn bổ sung)
        $checked = 0;
        foreach ($this->providers as $provider) {
            if ($checked >= 3 || count($urls) >= 8) {
                break;
            }
            if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
                break;
            }
            if (in_array($provider->providerKey(), $excluded, true)) {
                continue;
            }
            if ($provider instanceof GutendexProvider && $lang === 'vi') {
                continue;
            }

            // Apple Books, Internet Archive và Gutendex tìm chính xác hơn theo Tiêu đề + Tác giả thay vì mã ISBN trần
            $providerTerm = ($provider instanceof GoogleBooksProvider || $provider instanceof OpenLibraryProvider)
                ? $isbnTerm
                : ($searchByTitleAuthor !== '' ? $searchByTitleAuthor : $isbnTerm);
            if ($providerTerm === '') {
                continue;
            }

            $checked++;
            $res = $provider->search($providerTerm, $lang, 4);
            if ($res['warning'] !== null) {
                $warnings[] = $res['warning'];
            }

            foreach ($res['items'] as $candidate) {
                if (! $this->matchesBookConfidence($title, $authors, $bookIsbns, $candidate)) {
                    continue;
                }
                $candImgs = (array) ($candidate['image_references'] ?? []);
                if ($candImgs !== []) {
                    $sourcesUsed[] = $provider->providerKey();
                    foreach ($candImgs as $imgUrl) {
                        $addUrl((string) $imgUrl, 'gallery', $provider->providerKey());
                    }
                }
            }
        }

        return [
            'urls' => $urls,
            'sources_used' => array_values(array_unique($sourcesUsed)),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Kiểm tra ứng viên từ nguồn khác có khớp chính xác cuốn sách/ấn bản hiện tại hay không.
     *
     * @param  list<string>  $bookAuthors
     * @param  list<string>  $bookIsbns
     * @param  array<string, mixed>  $candidate
     */
    public function matchesBookConfidence(string $bookTitle, array $bookAuthors, array $bookIsbns, array $candidate): bool
    {
        $candIsbns = array_values(array_filter(array_map(
            static fn ($i): string => preg_replace('/[^0-9Xx]/', '', (string) $i) ?? '',
            array_filter([$candidate['isbn'] ?? null, $candidate['isbn_10'] ?? null]),
        )));

        if ($bookIsbns !== [] && $candIsbns !== []) {
            return array_intersect($bookIsbns, $candIsbns) !== [];
        }

        $bookSlug = Str::slug(UnicodeText::normalizeString($bookTitle), '-', 'vi');
        $candSlug = Str::slug(UnicodeText::normalizeString((string) ($candidate['title'] ?? '')), '-', 'vi');
        if ($bookSlug === '' || $candSlug === '') {
            return false;
        }

        $titleOk = $bookSlug === $candSlug
            || str_starts_with($candSlug, $bookSlug.'-')
            || str_starts_with($bookSlug, $candSlug.'-');

        if (! $titleOk) {
            $bTokens = array_values(array_filter(explode('-', $bookSlug), static fn ($t) => strlen($t) >= 2));
            $cTokens = array_values(array_filter(explode('-', $candSlug), static fn ($t) => strlen($t) >= 2));
            if ($bTokens === [] || $cTokens === []) {
                return false;
            }
            $ratio = count(array_intersect($bTokens, $cTokens)) / max(count($bTokens), count($cTokens));
            if ($ratio < 0.75) {
                return false;
            }
        }

        $normBookAuthors = array_values(array_filter(array_map(
            static fn ($a) => Str::slug(UnicodeText::normalizeString($a), '-', 'vi'),
            $bookAuthors,
        )));
        $normCandAuthors = array_values(array_filter(array_map(
            static fn ($a) => Str::slug(UnicodeText::normalizeString((string) $a), '-', 'vi'),
            (array) ($candidate['authors'] ?? []),
        )));

        if ($normBookAuthors !== []) {
            if ($normCandAuthors === []) {
                return false;
            }
            foreach ($normBookAuthors as $ba) {
                foreach ($normCandAuthors as $ca) {
                    if ($ba === $ca || str_contains($ca, $ba) || str_contains($ba, $ca)) {
                        return true;
                    }
                }
            }

            return false;
        }

        return true;
    }
}
