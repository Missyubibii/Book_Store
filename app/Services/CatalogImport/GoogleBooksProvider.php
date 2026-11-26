<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bộ thu thập siêu dữ liệu sách từ Google Books API (chỉ lấy metadata hợp pháp, không tải toàn văn có bản quyền).
 *
 * Luồng xử lý:
 * MultiSourceBookDiscoveryService -> GoogleBooksProvider::search(query, lang, limit)
 * -> Kiểm tra bộ nhớ đệm & mạch ngắt 429 -> GET https://www.googleapis.com/books/v1/volumes (timeout 5s)
 * -> Chuẩn hóa về định dạng ứng viên thống nhất (kèm nguồn gốc `source_provider` & `source_id`).
 */
class GoogleBooksProvider implements BookSourceProviderInterface
{
    private const ENDPOINT = 'https://www.googleapis.com/books/v1/volumes';

    public function providerKey(): string
    {
        return 'google_books';
    }

    /**
     * Tìm kiếm ứng viên sách từ Google Books API theo từ khóa và ngôn ngữ ưu tiên.
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, warning: ?string}
     */
    public function search(string $query, ?string $language = 'vi', int $limit = 10, int $startIndex = 0): array
    {
        $cleanQuery = trim($query);
        if ($cleanQuery === '') {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $boundedLimit = max(1, min(20, $limit));
        $cacheKey = 'catalog_import:google_books:'.hash('sha256', "{$cleanQuery}|{$language}|{$boundedLimit}|{$startIndex}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'items' => $cached, 'warning' => null];
        }

        // Mạch ngắt tạm thời khi Google Books trả về HTTP 429 để tuân thủ giới hạn nhà cung cấp
        if (Cache::get('catalog_import:google_books:rate_limited') === true) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => 'Google Books đang tạm giới hạn tốc độ (HTTP 429 cooldown); tự động ưu tiên Open Library.',
            ];
        }

        $params = [
            'q' => $cleanQuery,
            'maxResults' => $boundedLimit,
            'startIndex' => max(0, $startIndex),
            'printType' => 'books',
        ];

        if ($language !== null && $language !== '') {
            $params['langRestrict'] = $language;
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->get(self::ENDPOINT, $params);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Google Books quá thời gian chờ cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        if ($response->status() === 429) {
            Cache::put('catalog_import:google_books:rate_limited', true, 120);

            return [
                'ok' => false,
                'items' => [],
                'warning' => "Google Books trả về HTTP 429 (giới hạn lưu lượng) cho \"{$cleanQuery}\"; đã kích hoạt tạm nghỉ 120s và chuyển sang Open Library.",
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Google Books trả về HTTP {$response->status()} cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        $rawItems = $response->json('items', []);
        if (! is_array($rawItems)) {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $normalized = [];
        foreach ($rawItems as $raw) {
            if (! is_array($raw) || ! is_array($raw['volumeInfo'] ?? null)) {
                continue;
            }

            $item = $this->normalizeVolume($raw);
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'items' => $normalized, 'warning' => null];
    }

    /**
     * Chuẩn hóa một bản ghi `volumeInfo` từ Google Books sang cấu trúc ứng viên chuẩn (không bịa đặt dữ liệu thiếu).
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function normalizeVolume(array $raw): ?array
    {
        $info = (array) $raw['volumeInfo'];
        $title = UnicodeText::normalizeString((string) ($info['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $isbn = $this->extractVerifiedIsbn((array) ($info['industryIdentifiers'] ?? []));
        $isbn10 = $this->extractIsbn10((array) ($info['industryIdentifiers'] ?? []));
        $publishedDate = trim((string) ($info['publishedDate'] ?? ''));
        $publicationYear = $this->extractYear($publishedDate);

        $coverUrl = null;
        $imageUrls = [];
        if (is_array($info['imageLinks'] ?? null)) {
            foreach (['extraLarge', 'large', 'medium', 'small', 'thumbnail', 'smallThumbnail'] as $sizeKey) {
                $rawImg = trim((string) ($info['imageLinks'][$sizeKey] ?? ''));
                if ($rawImg !== '') {
                    $httpsUrl = str_replace('http://', 'https://', $rawImg);
                    if ($coverUrl === null) {
                        $coverUrl = $httpsUrl;
                    }
                    if (! in_array($httpsUrl, $imageUrls, true)) {
                        $imageUrls[] = $httpsUrl;
                    }
                }
            }
        }

        $saleInfo = is_array($raw['saleInfo'] ?? null) ? $raw['saleInfo'] : [];
        $retailPrice = is_array($saleInfo['retailPrice'] ?? null) ? $saleInfo['retailPrice'] : (is_array($saleInfo['listPrice'] ?? null) ? $saleInfo['listPrice'] : []);
        $referenceAmount = isset($retailPrice['amount']) && is_numeric($retailPrice['amount']) ? (float) $retailPrice['amount'] : null;
        $referenceCurrency = isset($retailPrice['currencyCode']) ? strtoupper(trim((string) $retailPrice['currencyCode'])) : null;

        $authors = UnicodeText::normalizeList((array) ($info['authors'] ?? []));
        $categories = UnicodeText::normalizeList((array) ($info['categories'] ?? []));

        return [
            'source_provider' => 'google_books',
            'source_id' => trim((string) ($raw['id'] ?? '')),
            'title' => $title,
            'subtitle' => UnicodeText::normalize(isset($info['subtitle']) ? (string) $info['subtitle'] : null),
            'authors' => $authors,
            'publisher' => UnicodeText::normalize(isset($info['publisher']) ? (string) $info['publisher'] : null),
            'categories' => $categories,
            'isbn' => $isbn,
            'isbn_10' => $isbn10,
            'language' => strtolower(trim((string) ($info['language'] ?? 'vi'))) ?: 'vi',
            'country_code' => isset($saleInfo['country']) ? strtoupper(trim((string) $saleInfo['country'])) ?: null : null,
            'description' => UnicodeText::normalize(strip_tags((string) ($info['description'] ?? ''))),
            'cover_reference' => $coverUrl,
            'image_references' => $imageUrls,
            'publication_year' => $publicationYear,
            'publication_date' => $publishedDate !== '' ? $publishedDate : null,
            'page_count' => isset($info['pageCount']) && is_numeric($info['pageCount']) && (int) $info['pageCount'] > 0
                ? (int) $info['pageCount']
                : null,
            'reference_price_amount' => $referenceAmount,
            'reference_price_currency' => $referenceCurrency,
        ];
    }

    /**
     * Trích xuất ISBN-10 hợp lệ nếu có.
     *
     * @param  list<mixed>  $identifiers
     */
    private function extractIsbn10(array $identifiers): ?string
    {
        foreach ($identifiers as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $type = strtoupper((string) ($entry['type'] ?? ''));
            $value = preg_replace('/[^0-9Xx]/', '', (string) ($entry['identifier'] ?? '')) ?? '';
            if ($type === 'ISBN_10' && strlen($value) === 10) {
                return strtoupper($value);
            }
        }

        return null;
    }

    /**
     * Trích xuất ISBN-13 (ưu tiên) hoặc ISBN-10 hợp lệ; tuyệt đối không tự sinh ISBN.
     *
     * @param  list<mixed>  $identifiers
     */
    private function extractVerifiedIsbn(array $identifiers): ?string
    {
        $isbn13 = null;
        $isbn10 = null;

        foreach ($identifiers as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $type = strtoupper((string) ($entry['type'] ?? ''));
            $value = preg_replace('/[^0-9Xx]/', '', (string) ($entry['identifier'] ?? '')) ?? '';

            if ($type === 'ISBN_13' && strlen($value) === 13 && ctype_digit($value)) {
                $isbn13 = $value;
            } elseif ($type === 'ISBN_10' && strlen($value) === 10) {
                $isbn10 = strtoupper($value);
            }
        }

        return $isbn13 ?? $isbn10;
    }

    /**
     * Trích xuất năm xuất bản 4 chữ số hợp lệ (1900..năm hiện tại + 2).
     */
    private function extractYear(string $publishedDate): ?int
    {
        if (preg_match('/\b(19\d{2}|20\d{2})\b/', $publishedDate, $matches) === 1) {
            $year = (int) $matches[1];
            if ($year >= 1900 && $year <= ((int) date('Y') + 2)) {
                return $year;
            }
        }

        return null;
    }
}
