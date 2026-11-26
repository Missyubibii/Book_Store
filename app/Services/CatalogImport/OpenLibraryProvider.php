<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bộ thu thập siêu dữ liệu sách từ Open Library Search API (dữ liệu mở, không tải sách có bản quyền).
 *
 * Luồng xử lý:
 * MultiSourceBookDiscoveryService -> OpenLibraryProvider::search(query, language, limit)
 * -> Kiểm tra bộ nhớ đệm -> GET https://openlibrary.org/search.json (timeout 5s, User-Agent lịch sự)
 * -> Chuẩn hóa về cấu trúc ứng viên thống nhất.
 */
class OpenLibraryProvider implements BookSourceProviderInterface
{
    private const ENDPOINT = 'https://openlibrary.org/search.json';

    public function providerKey(): string
    {
        return 'open_library';
    }

    /**
     * Tìm kiếm ứng viên sách từ Open Library theo từ khóa và ngôn ngữ (ví dụ: `vie`, `eng`).
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, warning: ?string}
     */
    public function search(string $query, ?string $languageCode = 'vi', int $limit = 10, int $page = 1): array
    {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $boundedLimit = max(1, min(20, $limit));
        $olLang = $languageCode === 'vi' ? 'vie' : ($languageCode === 'en' ? 'eng' : null);
        $cacheKey = 'catalog_import:open_library:'.hash('sha256', "{$cleanQuery}|{$olLang}|{$boundedLimit}|{$page}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'items' => $cached, 'warning' => null];
        }

        $params = [
            'q' => $cleanQuery,
            'limit' => $boundedLimit,
            'page' => max(1, $page),
            'fields' => 'key,title,subtitle,author_name,publisher,isbn,first_publish_year,language,subject,cover_i,cover_edition_key,edition_key,number_of_pages_median',
        ];

        if ($olLang !== null) {
            $params['language'] = $olLang;
        }

        try {
            $response = Http::timeout(5)
                ->withHeaders(['User-Agent' => 'BookStoreCatalogPopulation/1.0 (Academic Project)'])
                ->acceptJson()
                ->get(self::ENDPOINT, $params);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Open Library quá thời gian chờ cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Open Library trả về HTTP {$response->status()} cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        $docs = $response->json('docs', []);
        if (! is_array($docs)) {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $normalized = [];
        foreach ($docs as $doc) {
            if (! is_array($doc)) {
                continue;
            }

            $item = $this->normalizeDoc($doc, $languageCode ?? 'vi');
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'items' => $normalized, 'warning' => null];
    }

    /**
     * Chuẩn hóa một bản ghi `doc` từ Open Library sang cấu trúc ứng viên chuẩn (không bịa đặt dữ liệu thiếu).
     *
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>|null
     */
    private function normalizeDoc(array $doc, string $fallbackLang): ?array
    {
        $title = UnicodeText::normalizeString((string) ($doc['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $authors = array_slice(UnicodeText::normalizeList((array) ($doc['author_name'] ?? [])), 0, 5);
        $publishers = UnicodeText::normalizeList((array) ($doc['publisher'] ?? []));
        $categories = array_slice(UnicodeText::normalizeList((array) ($doc['subject'] ?? [])), 0, 4);

        $isbn = $this->extractVerifiedIsbn((array) ($doc['isbn'] ?? []));

        $year = isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year'])
            ? (int) $doc['first_publish_year']
            : null;
        if ($year !== null && ($year < 1900 || $year > ((int) date('Y') + 2))) {
            $year = null;
        }

        $imageReferences = [];
        if (isset($doc['cover_i']) && is_numeric($doc['cover_i']) && (int) $doc['cover_i'] > 0) {
            $imageReferences[] = 'https://covers.openlibrary.org/b/id/'.(int) $doc['cover_i'].'-L.jpg?default=false';
        }
        if ($isbn !== null) {
            $imageReferences[] = 'https://covers.openlibrary.org/b/isbn/'.$isbn.'-L.jpg?default=false';
        }
        $coverEditionKey = trim((string) ($doc['cover_edition_key'] ?? ''));
        if ($coverEditionKey !== '') {
            $imageReferences[] = 'https://covers.openlibrary.org/b/olid/'.$coverEditionKey.'-L.jpg?default=false';
        }
        foreach (array_slice((array) ($doc['edition_key'] ?? []), 0, 3) as $edKey) {
            $edKeyStr = trim((string) $edKey);
            if ($edKeyStr !== '' && $edKeyStr !== $coverEditionKey) {
                $imageReferences[] = 'https://covers.openlibrary.org/b/olid/'.$edKeyStr.'-L.jpg?default=false';
            }
        }
        $imageReferences = array_values(array_unique($imageReferences));
        $coverUrl = $imageReferences[0] ?? null;

        $langs = (array) ($doc['language'] ?? []);
        $language = in_array('vie', $langs, true)
            ? 'vi'
            : (in_array('eng', $langs, true) ? 'en' : $fallbackLang);

        return [
            'source_provider' => 'open_library',
            'source_id' => trim((string) ($doc['key'] ?? '')),
            'title' => $title,
            'subtitle' => UnicodeText::normalize(isset($doc['subtitle']) ? (string) $doc['subtitle'] : null),
            'authors' => $authors,
            'publisher' => $publishers[0] ?? null,
            'categories' => $categories,
            'isbn' => $isbn,
            'language' => $language,
            'description' => null,
            'cover_reference' => $coverUrl,
            'image_references' => $imageReferences,
            'publication_year' => $year,
            'page_count' => isset($doc['number_of_pages_median']) && is_numeric($doc['number_of_pages_median']) && (int) $doc['number_of_pages_median'] > 0
                ? (int) $doc['number_of_pages_median']
                : null,
        ];
    }

    /**
     * Lọc ISBN-13 (ưu tiên) hoặc ISBN-10 hợp lệ từ danh sách ISBN của Open Library.
     *
     * @param  list<mixed>  $rawIsbns
     */
    private function extractVerifiedIsbn(array $rawIsbns): ?string
    {
        $isbn10 = null;
        foreach ($rawIsbns as $raw) {
            $clean = preg_replace('/[^0-9Xx]/', '', (string) $raw) ?? '';
            if (strlen($clean) === 13 && ctype_digit($clean)) {
                return $clean;
            }
            if ($isbn10 === null && strlen($clean) === 10) {
                $isbn10 = strtoupper($clean);
            }
        }

        return $isbn10;
    }
}
