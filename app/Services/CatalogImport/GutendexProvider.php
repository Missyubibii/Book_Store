<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Services\CatalogImport\Contracts\BookSourceProviderInterface;
use App\Support\UnicodeText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Bộ thu thập siêu dữ liệu và ảnh bìa sách thuộc phạm vi công cộng (Public Domain) từ Gutendex API (`gutendex.com`).
 *
 * Đặc điểm:
 * - Cung cấp các tác phẩm văn học kinh điển tiếng Anh/đa ngôn ngữ với giấy phép mở hợp pháp.
 * - Ảnh bìa thật lưu tại `https://www.gutenberg.org/cache/epub/{id}/pg{id}.cover.medium.jpg`.
 */
class GutendexProvider implements BookSourceProviderInterface
{
    private const ENDPOINT = 'https://gutendex.com/books';

    public function providerKey(): string
    {
        return 'gutendex';
    }

    /**
     * Tìm kiếm sách kinh điển từ Gutendex API.
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, warning: ?string}
     */
    public function search(string $query, ?string $language = 'en', int $limit = 8): array
    {
        $cleanQuery = UnicodeText::normalizeString($query);
        if ($cleanQuery === '') {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $boundedLimit = max(1, min(15, $limit));
        $langParam = $language === 'vi' ? 'vi' : 'en';
        $cacheKey = 'catalog_import:gutendex:'.hash('sha256', "{$cleanQuery}|{$langParam}|{$boundedLimit}");

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return ['ok' => true, 'items' => $cached, 'warning' => null];
        }

        if (Cache::get('catalog_import:gutendex:timeout_cooldown') === true) {
            return ['ok' => false, 'items' => [], 'warning' => 'Gutendex đang tạm nghỉ sau lỗi quá thời gian chờ; tự động dùng nguồn khác.'];
        }

        try {
            $response = Http::timeout(4)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'BookStoreCatalogDiscovery/1.0'])
                ->get(self::ENDPOINT, [
                    'search' => $cleanQuery,
                    'languages' => $langParam,
                ]);
        } catch (ConnectionException) {
            Cache::put('catalog_import:gutendex:timeout_cooldown', true, 120);

            return [
                'ok' => false,
                'items' => [],
                'warning' => "Gutendex quá thời gian chờ cho từ khóa \"{$cleanQuery}\"; tạm chuyển sang các nguồn còn lại.",
            ];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'items' => [],
                'warning' => "Gutendex trả về HTTP {$response->status()} cho \"{$cleanQuery}\".",
            ];
        }

        $results = $response->json('results', []);
        if (! is_array($results)) {
            return ['ok' => true, 'items' => [], 'warning' => null];
        }

        $normalized = [];
        foreach (array_slice($results, 0, $boundedLimit) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $item = $this->normalizeEntry($raw, $langParam);
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        Cache::put($cacheKey, $normalized, 1800);

        return ['ok' => true, 'items' => $normalized, 'warning' => null];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function normalizeEntry(array $raw, string $fallbackLang): ?array
    {
        $title = UnicodeText::normalizeString((string) ($raw['title'] ?? ''));
        if ($title === '') {
            return null;
        }

        $authors = [];
        foreach ((array) ($raw['authors'] ?? []) as $authorObj) {
            if (is_array($authorObj) && ! empty($authorObj['name'])) {
                $name = UnicodeText::normalizeString((string) $authorObj['name']);
                // Chuyển định dạng "Austen, Jane" -> "Jane Austen"
                if (str_contains($name, ',')) {
                    $parts = array_map('trim', explode(',', $name, 2));
                    $name = trim(($parts[1] ?? '').' '.($parts[0] ?? ''));
                }
                if ($name !== '') {
                    $authors[] = $name;
                }
            }
        }
        if ($authors === []) {
            return null;
        }

        $formats = is_array($raw['formats'] ?? null) ? $raw['formats'] : [];
        $coverUrl = isset($formats['image/jpeg']) ? trim((string) $formats['image/jpeg']) : null;
        $imageUrls = $coverUrl !== null && $coverUrl !== '' ? [str_replace('http://', 'https://', $coverUrl)] : [];

        $langs = (array) ($raw['languages'] ?? []);
        $lang = in_array('vi', $langs, true) ? 'vi' : (in_array('en', $langs, true) ? 'en' : $fallbackLang);

        return [
            'source_provider' => $this->providerKey(),
            'source_id' => (string) ($raw['id'] ?? ''),
            'title' => $title,
            'subtitle' => null,
            'authors' => array_slice(array_values(array_unique($authors)), 0, 5),
            'publisher' => 'Project Gutenberg (Public Domain)',
            'categories' => array_slice(UnicodeText::normalizeList((array) ($raw['subjects'] ?? [])), 0, 4),
            'isbn' => null,
            'isbn_10' => null,
            'language' => $lang,
            'description' => null,
            'cover_reference' => $imageUrls[0] ?? null,
            'image_references' => $imageUrls,
            'publication_year' => null,
            'page_count' => null,
        ];
    }
}
