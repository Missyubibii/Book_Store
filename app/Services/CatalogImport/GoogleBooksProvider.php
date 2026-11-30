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

        $apiKey = trim((string) config('bookstore.google_books_api_key', ''));
        if ($apiKey !== '') {
            $params['key'] = $apiKey;
        }

        if ($language !== null && $language !== '') {
            $params['langRestrict'] = $language;
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout(20)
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
     * Truy vấn chi tiết chính thức một Volume từ Google Books API theo Google Volume ID.
     *
     * @return array{ok: bool, item: ?array<string, mixed>, warning: ?string}
     */
    public function getVolume(string $volumeId): array
    {
        $cleanId = trim($volumeId);
        if ($cleanId === '') {
            return ['ok' => false, 'item' => null, 'warning' => 'Thiếu Google Volume ID.'];
        }

        $cacheKey = 'catalog_import:google_books:vol:'.hash('sha256', $cleanId);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'item' => $cached, 'warning' => null];
        }

        $params = [];
        $apiKey = trim((string) config('bookstore.google_books_api_key', ''));
        if ($apiKey !== '') {
            $params['key'] = $apiKey;
        }

        try {
            $response = Http::connectTimeout(10)
                ->timeout(20)
                ->acceptJson()
                ->get(self::ENDPOINT.'/'.rawurlencode($cleanId), $params);
        } catch (ConnectionException) {
            return ['ok' => false, 'item' => null, 'warning' => "Google Books quá thời gian chờ khi tải Volume {$cleanId}."];
        }

        if (! $response->successful()) {
            return ['ok' => false, 'item' => null, 'warning' => "Google Books trả về HTTP {$response->status()} cho Volume {$cleanId}."];
        }

        $raw = $response->json();
        if (! is_array($raw) || ! is_array($raw['volumeInfo'] ?? null)) {
            return ['ok' => false, 'item' => null, 'warning' => "Dữ liệu Volume {$cleanId} không hợp lệ."];
        }

        $normalized = $this->normalizeVolume($raw);
        if ($normalized === null) {
            return ['ok' => false, 'item' => null, 'warning' => "Volume {$cleanId} thiếu tiêu đề hợp lệ."];
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'item' => $normalized, 'warning' => null];
    }

    /**
     * Xác minh và trích xuất siêu dữ liệu thư mục chính thức từ Google Books cho một ứng viên sách.
     *
     * Quy tắc:
     * - Google Books Volume là nguồn siêu dữ liệu thư mục duy nhất có thẩm quyền (không dùng phỏng đoán của AI).
     * - Không gộp ấn bản không liên quan; trả về điểm tin cậy (`confidence`) và danh sách trường thiếu trung thực.
     *
     * @param  array<string, mixed>  $candidate
     * @return array{
     *     ok: bool,
     *     volume: ?array<string, mixed>,
     *     confidence: float,
     *     matched_by: ?string,
     *     missing_fields: list<string>,
     *     warning: ?string
     * }
     */
    public function verifyCandidate(array $candidate): array
    {
        $title = UnicodeText::normalizeString((string) ($candidate['title'] ?? ''));
        $authors = UnicodeText::normalizeList((array) ($candidate['authors'] ?? []));
        $primaryAuthor = $authors[0] ?? '';
        $isbn = trim((string) ($candidate['isbn'] ?? ''));
        $language = isset($candidate['language']) && trim((string) $candidate['language']) !== ''
            ? strtolower(trim((string) $candidate['language']))
            : null;
        $volumeId = trim((string) ($candidate['google_volume_id'] ?? $candidate['source_id'] ?? ''));

        if ($volumeId !== '' && ($candidate['source_provider'] ?? '') === 'google_books') {
            $direct = $this->getVolume($volumeId);
            if ($direct['ok'] && is_array($direct['item'])) {
                return [
                    'ok' => true,
                    'volume' => $direct['item'],
                    'confidence' => 1.0,
                    'matched_by' => 'volume_id',
                    'missing_fields' => $this->detectMissingMetadata($direct['item']),
                    'warning' => null,
                ];
            }
        }

        $attempts = [];
        if ($isbn !== '') {
            $attempts[] = ['strategy' => 'isbn', 'query' => 'isbn:'.preg_replace('/[^0-9Xx]/', '', $isbn), 'lang' => null];
        }
        if ($title !== '' && $primaryAuthor !== '') {
            $attempts[] = ['strategy' => 'exact_title_author', 'query' => "intitle:\"{$title}\" inauthor:\"{$primaryAuthor}\"", 'lang' => $language];
            $attempts[] = ['strategy' => 'normalized_title_author', 'query' => "{$title} {$primaryAuthor}", 'lang' => $language];
        } elseif ($title !== '') {
            $attempts[] = ['strategy' => 'exact_title', 'query' => "intitle:\"{$title}\"", 'lang' => $language];
        }

        $bestItem = null;
        $bestScore = 0.0;
        $bestStrategy = null;
        $lastWarning = null;

        foreach ($attempts as $att) {
            $res = $this->search($att['query'], $att['lang'], 8);
            if (! $res['ok']) {
                $lastWarning = $res['warning'];
                continue;
            }

            foreach ($res['items'] as $vol) {
                $score = $this->scoreVolumeMatch($candidate, $vol);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestItem = $vol;
                    $bestStrategy = $att['strategy'];
                }
            }

            if ($bestScore >= 0.85) {
                break;
            }
        }

        if ($bestItem === null || $bestScore < 0.55) {
            return [
                'ok' => false,
                'volume' => null,
                'confidence' => round($bestScore, 3),
                'matched_by' => $bestStrategy,
                'missing_fields' => [],
                'warning' => $lastWarning ?? "Không tìm thấy Volume Google Books khớp đủ tin cậy cho \"{$title}\".",
            ];
        }

        // Nạp chi tiết Volume đầy đủ khi có Volume ID để lấy mô tả và ảnh bìa chất lượng cao nhất
        if (! empty($bestItem['source_id'])) {
            $full = $this->getVolume((string) $bestItem['source_id']);
            if ($full['ok'] && is_array($full['item'])) {
                $bestItem = $full['item'];
            }
        }

        return [
            'ok' => true,
            'volume' => $bestItem,
            'confidence' => round($bestScore, 3),
            'matched_by' => $bestStrategy,
            'missing_fields' => $this->detectMissingMetadata($bestItem),
            'warning' => null,
        ];
    }

    /**
     * Chấm điểm mức độ khớp giữa ứng viên và một Volume Google Books (0.0 -> 1.0).
     *
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $volume
     */
    private function scoreVolumeMatch(array $candidate, array $volume): float
    {
        $candIsbn = preg_replace('/[^0-9Xx]/', '', (string) ($candidate['isbn'] ?? '')) ?? '';
        $volIsbn13 = preg_replace('/[^0-9Xx]/', '', (string) ($volume['isbn'] ?? '')) ?? '';
        $volIsbn10 = preg_replace('/[^0-9Xx]/', '', (string) ($volume['isbn_10'] ?? '')) ?? '';

        if ($candIsbn !== '' && ($candIsbn === $volIsbn13 || strcasecmp($candIsbn, $volIsbn10) === 0)) {
            return 1.0;
        }

        $candTitle = mb_strtolower(UnicodeText::normalizeString((string) ($candidate['title'] ?? '')));
        $volTitle = mb_strtolower(UnicodeText::normalizeString((string) ($volume['title'] ?? '')));

        if ($candTitle === '' || $volTitle === '') {
            return 0.0;
        }

        similar_text($candTitle, $volTitle, $titlePct);
        $titleScore = $titlePct / 100.0;

        $candAuthors = array_map(
            static fn (string $a): string => mb_strtolower(UnicodeText::normalizeString($a)),
            (array) ($candidate['authors'] ?? []),
        );
        $volAuthors = array_map(
            static fn (string $a): string => mb_strtolower(UnicodeText::normalizeString($a)),
            (array) ($volume['authors'] ?? []),
        );

        $authorScore = 0.5;
        if ($candAuthors !== [] && $volAuthors !== []) {
            $bestAuthor = 0.0;
            foreach ($candAuthors as $ca) {
                foreach ($volAuthors as $va) {
                    similar_text($ca, $va, $pct);
                    $bestAuthor = max($bestAuthor, $pct / 100.0);
                }
            }
            $authorScore = $bestAuthor;
        }

        return ($titleScore * 0.72) + ($authorScore * 0.28);
    }

    /**
     * Liệt kê trung thực các trường siêu dữ liệu còn thiếu trên Volume Google Books.
     *
     * @param  array<string, mixed>  $volume
     * @return list<string>
     */
    private function detectMissingMetadata(array $volume): array
    {
        $missing = [];
        if (empty($volume['authors'])) {
            $missing[] = 'tác giả';
        }
        if (empty($volume['publisher'])) {
            $missing[] = 'nhà xuất bản';
        }
        if (empty($volume['publication_year'])) {
            $missing[] = 'năm xuất bản';
        }
        if (empty($volume['isbn']) && empty($volume['isbn_10'])) {
            $missing[] = 'ISBN';
        }
        if (empty($volume['description'])) {
            $missing[] = 'mô tả';
        }
        if (empty($volume['cover_reference'])) {
            $missing[] = 'ảnh bìa Google Books';
        }

        return $missing;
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
