<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bộ thu thập siêu dữ liệu sách và ảnh bìa chất lượng cao từ Apple Books / iTunes Search API công khai.
 *
 * Đặc điểm:
 * - API công khai chính thức của Apple (không cần API key), tốc độ phản hồi nhanh (~200-500ms).
 * - Hỗ trợ cả kho Việt Nam (`country=vn`) cho sách tiếng Việt và kho quốc tế (`country=us`) cho sách tiếng Anh.
 * - Cung cấp ảnh bìa độ phân giải cao (`600x600bb.jpg` trên `*.mzstatic.com`), giá tham chiếu thực tế và mô tả gốc.
 */
class AppleBooksProvider implements BookSourceProviderInterface
{
    private const ENDPOINT = 'https://itunes.apple.com/search';

    public function providerKey(): string
    {
        return 'apple_books';
    }

    /**
     * Tìm kiếm ứng viên sách từ Apple Books Search API theo từ khóa và ngôn ngữ.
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
        // Kho Apple Books `us` chứa cả đầu sách tiếng Anh lẫn tiếng Việt phát hành quốc tế (kho `vn` không mở danh mục ebook).
        $country = 'us';
        $cacheKey = 'catalog_import:apple_books:'.hash('sha256', "{$cleanQuery}|{$country}|{$boundedLimit}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'items' => $cached, 'warning' => null];
        }

        if (Cache::get('catalog_import:apple_books:rate_limited') === true) {
            return ['ok' => false, 'items' => [], 'warning' => 'Apple Books đang tạm nghỉ do giới hạn lưu lượng.'];
        }

        try {
            $response = Http::timeout(5)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'BookStoreCatalogDiscovery/1.0'])
                ->get(self::ENDPOINT, [
                    'term' => $cleanQuery,
                    'media' => 'ebook',
                    'entity' => 'ebook',
                    'country' => $country,
                    'limit' => $boundedLimit,
                ]);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Apple Books quá thời gian chờ cho từ khóa \"{$cleanQuery}\".",
            ];
        }

        if ($response->status() === 429 || $response->status() === 403) {
            Cache::put('catalog_import:apple_books:rate_limited', true, 90);

            return [
                'ok' => false,
                'items' => [],
                'warning' => "Apple Books tạm giới hạn truy vấn (HTTP {$response->status()}); chuyển sang nguồn khác.",
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Apple Books trả về HTTP {$response->status()} cho \"{$cleanQuery}\".",
            ];
        }

        $results = $response->json('results', []);
        if (! is_array($results)) {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $normalized = [];
        foreach ($results as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $item = $this->normalizeEntry($raw, $language ?? 'vi');
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'items' => $normalized, 'warning' => null];
    }

    /**
     * Chuẩn hóa một bản ghi kết quả từ Apple Books API về định dạng ứng viên chung.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function normalizeEntry(array $raw, string $fallbackLang): ?array
    {
        $title = UnicodeText::normalizeString((string) ($raw['trackName'] ?? ''));
        $author = UnicodeText::normalizeString((string) ($raw['artistName'] ?? ''));
        if ($title === '' || $author === '') {
            return null;
        }

        $artwork = trim((string) ($raw['artworkUrl100'] ?? $raw['artworkUrl60'] ?? ''));
        $imageUrls = [];
        $extractedIsbn = null;
        if ($artwork !== '') {
            $highRes = preg_replace('/\/\d+x\d+bb\.(jpg|png|webp)$/i', '/600x600bb.jpg', $artwork) ?? $artwork;
            $imageUrls[] = str_replace('http://', 'https://', $highRes);
            if (preg_match('/\/(97[89]\d{10})\.(jpg|jpeg|png|webp)\//i', $artwork, $isbnMatch) === 1) {
                $extractedIsbn = $isbnMatch[1];
            }
        }

        $releaseDate = trim((string) ($raw['releaseDate'] ?? ''));
        $year = null;
        if (preg_match('/^(\d{4})/', $releaseDate, $m) === 1) {
            $parsedYear = (int) $m[1];
            if ($parsedYear >= 1900 && $parsedYear <= ((int) date('Y') + 2)) {
                $year = $parsedYear;
            }
        }

        $desc = UnicodeText::normalize(strip_tags((string) ($raw['description'] ?? '')));
        $price = isset($raw['price']) && is_numeric($raw['price']) && (float) $raw['price'] > 0
            ? (float) $raw['price']
            : null;
        $currency = isset($raw['currency']) ? strtoupper(trim((string) $raw['currency'])) : null;

        // Nhận diện ngôn ngữ từ tiêu đề/mô tả để bảo toàn chính xác sách Việt và sách Anh
        $detectedLang = $this->detectLanguage($title.' '.($desc ?? ''), $fallbackLang);

        return [
            'source_provider' => $this->providerKey(),
            'source_id' => (string) ($raw['trackId'] ?? ''),
            'title' => $title,
            'subtitle' => null,
            'authors' => [$author],
            'publisher' => null,
            'categories' => UnicodeText::normalizeList((array) ($raw['genres'] ?? [])),
            'isbn' => $extractedIsbn,
            'isbn_10' => null,
            'language' => $detectedLang,
            'country_code' => $fallbackLang === 'vi' ? 'VN' : 'US',
            'description' => $desc,
            'cover_reference' => $imageUrls[0] ?? null,
            'image_references' => $imageUrls,
            'publication_year' => $year,
            'publication_date' => $releaseDate !== '' ? substr($releaseDate, 0, 10) : null,
            'page_count' => null,
            'reference_price_amount' => $price,
            'reference_price_currency' => $currency,
        ];
    }

    private function detectLanguage(string $sample, string $fallback): string
    {
        if (preg_match('/[ăâđêôơưĂÂĐÊÔƠƯáàảãạấầẩẫậắằẳẵặéèẻẽẹếềểễệíìỉĩịóòỏõọốồổỗộớờởỡợúùủũụứừửữựýỳỷỹỵ]/u', $sample) === 1) {
            return 'vi';
        }

        return in_array($fallback, ['vi', 'en'], true) ? $fallback : 'en';
    }
}
