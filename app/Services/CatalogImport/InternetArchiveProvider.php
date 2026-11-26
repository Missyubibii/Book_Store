<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bộ thu thập siêu dữ liệu và ảnh bìa sách công khai từ Internet Archive (`archive.org`).
 *
 * Đặc điểm:
 * - Sử dụng API tìm kiếm mở chính thức `advancedsearch.php` (chỉ lọc `mediatype:texts`), không vượt rào cản truy cập.
 * - Cung cấp ảnh bìa thật qua `https://archive.org/services/img/{identifier}` kèm metadata NXB, tác giả, năm XB.
 */
class InternetArchiveProvider implements BookSourceProviderInterface
{
    private const ENDPOINT = 'https://archive.org/advancedsearch.php';

    public function providerKey(): string
    {
        return 'internet_archive';
    }

    /**
     * Tìm kiếm sách từ Internet Archive theo từ khóa và ngôn ngữ.
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, warning: ?string}
     */
    public function search(string $query, ?string $language = 'vi', int $limit = 8): array
    {
        $cleanQuery = UnicodeText::normalizeString($query);
        if ($cleanQuery === '') {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $boundedLimit = max(1, min(15, $limit));
        $cacheKey = 'catalog_import:internet_archive:'.hash('sha256', "{$cleanQuery}|{$language}|{$boundedLimit}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'items' => $cached, 'warning' => null];
        }

        $escaped = str_replace(['"', '(', ')'], '', $cleanQuery);
        $q = 'mediatype:texts AND -access-restricted-item:true AND ('.$escaped.')';
        if ($language === 'vi') {
            $q .= ' AND (language:Vietnamese OR language:vie OR title:('.$escaped.'))';
        } elseif ($language === 'en') {
            $q .= ' AND (language:English OR language:eng)';
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'BookStoreCatalogDiscovery/1.0 (Academic Project)'])
                ->get(self::ENDPOINT, [
                    'q' => $q,
                    'fl' => ['identifier', 'title', 'creator', 'publisher', 'year', 'description', 'subject', 'language'],
                    'rows' => $boundedLimit,
                    'page' => 1,
                    'output' => 'json',
                ]);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Internet Archive quá thời gian chờ cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Internet Archive trả về HTTP {$response->status()} cho \"{$cleanQuery}\".",
            ];
        }

        $docs = $response->json('response.docs', []);
        if (! is_array($docs)) {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $normalized = [];
        foreach ($docs as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $item = $this->normalizeDoc($doc, $language ?? 'en');
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'items' => $normalized, 'warning' => null];
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>|null
     */
    private function normalizeDoc(array $doc, string $fallbackLang): ?array
    {
        $identifier = trim((string) ($doc['identifier'] ?? ''));
        $title = UnicodeText::normalizeString((string) ($doc['title'] ?? ''));
        if ($identifier === '' || $title === '') {
            return null;
        }

        $creators = is_array($doc['creator'] ?? null)
            ? $doc['creator']
            : (isset($doc['creator']) ? [(string) $doc['creator']] : []);
        $authors = array_slice(UnicodeText::normalizeList($creators), 0, 5);
        if ($authors === []) {
            return null;
        }

        $publishers = is_array($doc['publisher'] ?? null)
            ? $doc['publisher']
            : (isset($doc['publisher']) ? [(string) $doc['publisher']] : []);
        $publisher = UnicodeText::normalizeList($publishers)[0] ?? null;

        $year = isset($doc['year']) && is_numeric($doc['year']) ? (int) $doc['year'] : null;
        if ($year !== null && ($year < 1900 || $year > ((int) date('Y') + 2))) {
            $year = null;
        }

        $rawDesc = is_array($doc['description'] ?? null)
            ? implode(' ', array_map('strval', $doc['description']))
            : (string) ($doc['description'] ?? '');
        $description = UnicodeText::normalize(strip_tags($rawDesc));

        $subjects = is_array($doc['subject'] ?? null)
            ? $doc['subject']
            : (isset($doc['subject']) ? [(string) $doc['subject']] : []);

        $coverUrl = 'https://archive.org/services/img/'.rawurlencode($identifier);

        $rawLang = strtolower(is_array($doc['language'] ?? null)
            ? implode(' ', array_map('strval', $doc['language']))
            : (string) ($doc['language'] ?? ''));
        $lang = str_contains($rawLang, 'viet') || str_contains($rawLang, 'vie')
            ? 'vi'
            : (str_contains($rawLang, 'eng') ? 'en' : $fallbackLang);

        return [
            'source_provider' => $this->providerKey(),
            'source_id' => $identifier,
            'title' => $title,
            'subtitle' => null,
            'authors' => $authors,
            'publisher' => $publisher,
            'categories' => array_slice(UnicodeText::normalizeList($subjects), 0, 4),
            'isbn' => null,
            'isbn_10' => null,
            'language' => $lang,
            'description' => $description,
            'cover_reference' => $coverUrl,
            'image_references' => [$coverUrl],
            'publication_year' => $year,
            'page_count' => null,
        ];
    }

    /**
     * Thu thập danh sách URL ảnh trang bìa & trang đọc thử chính thức từ ấn bản mở (open-access) trên Internet Archive.
     *
     * Chỉ lấy ảnh khi mục tài liệu KHÔNG bị gắn cờ hạn chế truy cập (`access-restricted-item != true`)
     * và có gói ảnh số hóa `*_jp2.zip` công khai. Tuyệt đối không vượt rào cản mượn sách hay bản quyền.
     *
     * @return array{urls: list<array{url: string, role: string, provider: string}>, warning: ?string}
     */
    public function fetchOpenAccessBookPages(string $identifier, int $maxPages = 6): array
    {
        $cleanId = trim($identifier);
        if ($cleanId === '') {
            return ['urls' => [], 'warning' => null];
        }

        $cacheKey = 'catalog_import:ia_pages:'.hash('sha256', "{$cleanId}|{$maxPages}");
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['urls' => $cached, 'warning' => null];
        }

        try {
            $response = Http::timeout(6)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'BookStoreCatalogResearch/1.0 (Academic Project)'])
                ->get('https://archive.org/metadata/'.rawurlencode($cleanId));
        } catch (ConnectionException) {
            return ['urls' => [], 'warning' => "Internet Archive metadata quá thời gian chờ cho {$cleanId}."];
        }

        if (! $response->successful()) {
            return ['urls' => [], 'warning' => null];
        }

        $meta = $response->json();
        if (! is_array($meta)) {
            return ['urls' => [], 'warning' => null];
        }

        // Tuân thủ nghiêm ngặt trạng thái truy cập: bỏ qua mọi tài liệu bị hạn chế mượn/bản quyền
        $restricted = strtolower((string) ($meta['metadata']['access-restricted-item'] ?? 'false'));
        if ($restricted === 'true' || $restricted === '1') {
            Cache::put($cacheKey, [], 1800);

            return ['urls' => [], 'warning' => null];
        }

        $server = trim((string) ($meta['d1'] ?? $meta['server'] ?? ''));
        $dir = trim((string) ($meta['dir'] ?? ''));
        if ($server === '' || $dir === '' || ! str_ends_with(strtolower($server), '.archive.org')) {
            Cache::put($cacheKey, [], 1800);

            return ['urls' => [], 'warning' => null];
        }

        $jp2Zip = null;
        foreach ((array) ($meta['files'] ?? []) as $file) {
            if (! is_array($file)) {
                continue;
            }
            $name = (string) ($file['name'] ?? '');
            if (str_ends_with($name, '_jp2.zip') && ! str_contains($name, '/')) {
                $jp2Zip = $name;
                break;
            }
        }

        if ($jp2Zip === null) {
            Cache::put($cacheKey, [], 1800);

            return ['urls' => [], 'warning' => null];
        }

        $prefix = substr($jp2Zip, 0, -4); // {id}_jp2
        $innerPrefix = substr($jp2Zip, 0, -8); // {id}
        $imageCount = isset($meta['metadata']['imagecount']) && is_numeric($meta['metadata']['imagecount'])
            ? (int) $meta['metadata']['imagecount']
            : 24;

        // Chọn các trang đại diện khác biệt rõ rệt: bìa trước, trang phụ/nhan đề, 3 trang nội dung đọc thử, bìa sau
        $leafPlan = [
            ['leaf' => 0, 'role' => 'front_cover'],
            ['leaf' => 1, 'role' => 'alternate'],
            ['leaf' => min(7, max(2, $imageCount - 2)), 'role' => 'preview_page'],
            ['leaf' => min(11, max(3, $imageCount - 2)), 'role' => 'preview_page'],
            ['leaf' => min(15, max(4, $imageCount - 2)), 'role' => 'preview_page'],
        ];
        if ($imageCount >= 20) {
            $leafPlan[] = ['leaf' => $imageCount - 1, 'role' => 'back_cover'];
        }

        $urls = [];
        $seenLeaves = [];
        foreach (array_slice($leafPlan, 0, max(1, $maxPages)) as $entry) {
            $leaf = $entry['leaf'];
            if (isset($seenLeaves[$leaf])) {
                continue;
            }
            $seenLeaves[$leaf] = true;
            $num = sprintf('%04d', $leaf);
            $url = "https://{$server}/BookReader/BookReaderImages.php?zip="
                .rawurlencode("{$dir}/{$jp2Zip}")
                .'&file='.rawurlencode("{$prefix}/{$innerPrefix}_{$num}.jp2")
                .'&id='.rawurlencode($cleanId)
                .'&scale=4&rotate=0';

            $urls[] = [
                'url' => $url,
                'role' => $entry['role'],
                'provider' => 'internet_archive_pages',
            ];
        }

        Cache::put($cacheKey, $urls, 1800);

        return ['urls' => $urls, 'warning' => null];
    }
}
