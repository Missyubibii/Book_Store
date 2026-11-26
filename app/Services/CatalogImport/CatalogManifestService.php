<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Enums\AiTaskType;
use App\Enums\EnrichmentStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ thu thập siêu dữ liệu sách tách biệt khỏi Gemini, chuẩn hóa, khử trùng lặp và tạo Manifest xem trước.
 *
 * Luồng xử lý:
 * CLI (`bookstore:ai:catalog-import --dry-run`) hoặc Admin UI (`CatalogImportController::collect`)
 * -> CatalogManifestService::collectToManifest()
 * -> GoogleBooksProvider + OpenLibraryProvider (giới hạn thời gian tổng, lưu checkpoint sau từng đợt)
 * -> Khử trùng lặp (manifest + CSDL hiện có) & gắn cảnh báo kiểm tra thủ công
 * -> (Tùy chọn) Làm giàu bằng Gemini qua `GeminiModelRouter` (lỗi Gemini KHÔNG làm mất dữ liệu)
 * -> Ghi tệp JSON xem trước vào `storage/app/private/catalog_imports/{manifest_id}.json`.
 */
class CatalogManifestService
{
    public function __construct(
        private readonly GoogleBooksProvider $googleBooks,
        private readonly OpenLibraryProvider $openLibrary,
        private readonly GeminiModelRouter $geminiRouter,
        private readonly CatalogTaxonomyGeneratorService $taxonomyGenerator,
    ) {}

    /**
     * Danh sách truy vấn mặc định ưu tiên sách tiếng Việt kết hợp đầu sách quốc tế tiêu biểu.
     *
     * @return list<array{query: string, language: string, topic: string}>
     */
    public static function defaultQueries(): array
    {
        return [
            ['query' => 'Nguyễn Nhật Ánh', 'language' => 'vi', 'topic' => 'Văn học Việt Nam'],
            ['query' => 'văn học Việt Nam', 'language' => 'vi', 'topic' => 'Văn học Việt Nam'],
            ['query' => 'kinh tế quản trị Việt Nam', 'language' => 'vi', 'topic' => 'Kinh tế & Quản trị'],
            ['query' => 'kỹ năng sống tư duy', 'language' => 'vi', 'topic' => 'Kỹ năng sống'],
            ['query' => 'lịch sử Việt Nam', 'language' => 'vi', 'topic' => 'Lịch sử & Văn hóa'],
            ['query' => 'lập trình công nghệ phần mềm', 'language' => 'vi', 'topic' => 'Công nghệ thông tin'],
            ['query' => 'sách thiếu nhi Việt Nam', 'language' => 'vi', 'topic' => 'Thiếu nhi'],
            ['query' => 'Clean Code software architecture', 'language' => 'en', 'topic' => 'Công nghệ thông tin'],
            ['query' => 'Atomic Habits psychology', 'language' => 'en', 'topic' => 'Kỹ năng sống'],
        ];
    }

    /**
     * Thu thập ứng viên sách thật, lưu checkpoint và xuất tệp manifest xem trước (không ghi vào CSDL).
     *
     * @param  array{
     *     limit?: int,
     *     enable_gemini?: bool,
     *     budget_seconds?: int,
     *     queries?: list<array{query: string, language: string, topic: string}>,
     *     resume_manifest_id?: ?string
     * }  $options
     * @return array<string, mixed>
     */
    public function collectToManifest(array $options = []): array
    {
        $limit = max(1, min(100, (int) ($options['limit'] ?? 50)));
        $enableGemini = (bool) ($options['enable_gemini'] ?? false);
        $budgetSeconds = max(5, min(180, (int) ($options['budget_seconds'] ?? 45)));
        $taxonomyManifestId = isset($options['taxonomy_manifest_id']) && is_string($options['taxonomy_manifest_id']) && trim($options['taxonomy_manifest_id']) !== ''
            ? trim($options['taxonomy_manifest_id'])
            : null;
        $queries = $options['queries'] ?? ($taxonomyManifestId !== null
            ? $this->buildCategoryAwareQueries($taxonomyManifestId)
            : self::defaultQueries());
        $resumeId = isset($options['resume_manifest_id']) && is_string($options['resume_manifest_id']) && trim($options['resume_manifest_id']) !== ''
            ? trim($options['resume_manifest_id'])
            : null;

        $startedAt = hrtime(true);
        $deadlineNs = $startedAt + ($budgetSeconds * 1_000_000_000);

        // Khôi phục từ checkpoint nếu đang tiếp tục một manifest bị gián đoạn
        if ($resumeId !== null) {
            $manifest = $this->loadManifest($resumeId);
            $startQueryIndex = (int) ($manifest['checkpoint']['next_query_index'] ?? 0);
            $candidates = is_array($manifest['candidates'] ?? null) ? $manifest['candidates'] : [];
            $providerWarnings = is_array($manifest['provider_warnings'] ?? null) ? $manifest['provider_warnings'] : [];
            $manifestId = (string) $manifest['manifest_id'];
        } else {
            $manifestId = 'catalog_manifest_'.date('Ymd_His').'_'.Str::lower(Str::random(4));
            $startQueryIndex = 0;
            $candidates = [];
            $providerWarnings = [];
        }

        // Nạp trước tập khóa đối chiếu từ CSDL hiện có (tránh truy vấn N+1 trong vòng lặp)
        [$existingIsbns, $existingSlugs] = $this->loadExistingCatalogKeys();
        [$seenIsbns, $seenTitleAuthorKeys] = $this->extractSeenKeys($candidates);

        $completedAllQueries = true;
        $nextQueryIndex = $startQueryIndex;

        for ($idx = $startQueryIndex; $idx < count($queries); $idx++) {
            $uniqueValidCount = count(array_filter(
                $candidates,
                static fn (array $c): bool => ($c['duplicate_status'] ?? 'unique') === 'unique',
            ));

            if ($uniqueValidCount >= $limit) {
                $nextQueryIndex = $idx;
                break;
            }

            if (hrtime(true) >= $deadlineNs) {
                $completedAllQueries = false;
                $nextQueryIndex = $idx;
                $providerWarnings[] = "Đã đạt ngân sách thời gian tổng ({$budgetSeconds}s) tại bước truy vấn #{$idx}; có thể dùng --resume để tiếp tục.";
                break;
            }

            $qDef = $queries[$idx];
            $batchLimit = min(10, max(4, $limit - $uniqueValidCount + 2));

            // 1. Thu thập từ Google Books
            $gbResult = $this->googleBooks->search($qDef['query'], $qDef['language'], $batchLimit);
            if ($gbResult['warning'] !== null) {
                $providerWarnings[] = $gbResult['warning'];
            }

            // 2. Thu thập từ Open Library (nếu còn ngân sách thời gian)
            $olItems = [];
            if (hrtime(true) < $deadlineNs) {
                $olResult = $this->openLibrary->search($qDef['query'], $qDef['language'], min(8, $batchLimit));
                if ($olResult['warning'] !== null) {
                    $providerWarnings[] = $olResult['warning'];
                }
                $olItems = $olResult['items'];
            }

            $mergedRaw = array_merge($gbResult['items'], $olItems);

            foreach ($mergedRaw as $raw) {
                if (count($candidates) >= $limit * 2) {
                    break;
                }

                $candidate = $this->normalizeAndValidateCandidate(
                    raw: $raw,
                    enableGemini: $enableGemini,
                    existingIsbns: $existingIsbns,
                    existingSlugs: $existingSlugs,
                    seenIsbns: $seenIsbns,
                    seenTitleAuthorKeys: $seenTitleAuthorKeys,
                    queryContext: $qDef,
                );

                $candidates[] = $candidate;

                if ($candidate['isbn'] !== null) {
                    $seenIsbns[$candidate['isbn']] = true;
                }
                $seenTitleAuthorKeys[$candidate['dedupe_key']] = true;

                $currentUnique = count(array_filter(
                    $candidates,
                    static fn (array $c): bool => ($c['duplicate_status'] ?? 'unique') === 'unique',
                ));
                if ($currentUnique >= $limit) {
                    break;
                }
            }

            $nextQueryIndex = $idx + 1;

            // Lưu checkpoint sau mỗi lô truy vấn để sẵn sàng tiếp tục nếu bị gián đoạn
            $this->saveManifestFile($this->assembleManifestPayload(
                manifestId: $manifestId,
                limit: $limit,
                enableGemini: $enableGemini,
                candidates: $candidates,
                providerWarnings: array_values(array_unique($providerWarnings)),
                checkpoint: [
                    'status' => 'in_progress',
                    'next_query_index' => $nextQueryIndex,
                    'total_queries' => count($queries),
                ],
            ));
        }

        // Bước làm giàu tùy chọn bằng Gemini (theo lô nhỏ, dừng ngay nếu Gemini đang lỗi để không làm chậm hệ thống)
        $aiMetadata = [
            'enabled' => $enableGemini,
            'model_used' => null,
            'warning' => null,
        ];

        if ($enableGemini) {
            $aiMetadata = $this->runBoundedGeminiEnrichment($candidates, $deadlineNs);
        }

        $finalManifest = $this->assembleManifestPayload(
            manifestId: $manifestId,
            limit: $limit,
            enableGemini: $enableGemini,
            candidates: $candidates,
            providerWarnings: array_values(array_unique($providerWarnings)),
            checkpoint: [
                'status' => $completedAllQueries ? 'completed' : 'interrupted',
                'next_query_index' => $nextQueryIndex,
                'total_queries' => count($queries),
            ],
            aiMetadata: $aiMetadata,
        );

        $filePath = $this->saveManifestFile($finalManifest);
        $finalManifest['manifest_path'] = $filePath;

        return $finalManifest;
    }

    /**
     * Liệt kê các tệp manifest đã tạo theo thứ tự mới nhất trước.
     *
     * @return list<array<string, mixed>>
     */
    public function listManifests(int $limit = 10): array
    {
        $dir = $this->manifestDirectory();
        if (! is_dir($dir)) {
            return [];
        }

        $files = glob($dir.DIRECTORY_SEPARATOR.'*.json') ?: [];
        rsort($files);

        $items = [];
        foreach (array_slice($files, 0, $limit) as $file) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded) && isset($decoded['manifest_id'])) {
                $decoded['manifest_path'] = $file;
                $items[] = $decoded;
            }
        }

        return $items;
    }

    /**
     * Đọc một tệp manifest đã lưu theo mã `manifest_id` hoặc đường dẫn đầy đủ.
     *
     * @return array<string, mixed>
     */
    public function loadManifest(string $manifestIdOrPath): array
    {
        $path = file_exists($manifestIdOrPath)
            ? $manifestIdOrPath
            : $this->manifestPath($manifestIdOrPath);

        if (! file_exists($path)) {
            throw new \RuntimeException("Không tìm thấy tệp manifest: {$manifestIdOrPath}");
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || ! is_array($decoded['candidates'] ?? null)) {
            throw new \RuntimeException("Tệp manifest không hợp lệ hoặc bị hỏng định dạng JSON: {$manifestIdOrPath}");
        }

        $decoded['manifest_path'] = $path;

        return $decoded;
    }

    /**
     * Đường dẫn tệp manifest an toàn trong thư mục riêng tư `storage/app/private/catalog_imports/`.
     */
    public function manifestPath(string $manifestId): string
    {
        $safeId = preg_replace('/[^A-Za-z0-9_\-]/', '', $manifestId) ?? '';
        if ($safeId === '') {
            throw new \InvalidArgumentException('Mã manifest không hợp lệ.');
        }

        return $this->manifestDirectory().DIRECTORY_SEPARATOR.$safeId.'.json';
    }

    /**
     * Thư mục lưu trữ manifest (riêng tư, không công khai qua storage:link, được .gitignore loại trừ).
     */
    public function manifestDirectory(): string
    {
        return storage_path('app/private/catalog_imports');
    }

    /**
     * Chuẩn hóa một ứng viên thô, kiểm tra trùng lặp, ánh xạ danh mục/thẻ theo bằng chứng thực tế và gắn cảnh báo.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, bool>  $existingIsbns
     * @param  array<string, bool>  $existingSlugs
     * @param  array<string, bool>  $seenIsbns
     * @param  array<string, bool>  $seenTitleAuthorKeys
     * @param  array<string, mixed>  $queryContext
     * @return array<string, mixed>
     */
    private function normalizeAndValidateCandidate(
        array $raw,
        bool $enableGemini,
        array $existingIsbns,
        array $existingSlugs,
        array $seenIsbns,
        array $seenTitleAuthorKeys,
        array $queryContext = [],
    ): array {
        $title = trim((string) ($raw['title'] ?? ''));
        $authors = array_values(array_filter(array_map('strval', (array) ($raw['authors'] ?? []))));
        $publisher = isset($raw['publisher']) && trim((string) $raw['publisher']) !== '' ? trim((string) $raw['publisher']) : null;
        $sourceCategories = array_values(array_filter(array_map('strval', (array) ($raw['categories'] ?? []))));
        $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;
        $description = isset($raw['description']) && trim((string) $raw['description']) !== '' ? trim((string) $raw['description']) : null;
        $year = isset($raw['publication_year']) && is_numeric($raw['publication_year']) ? (int) $raw['publication_year'] : null;

        // Ánh xạ danh mục từ ngữ cảnh truy vấn theo cấu trúc cây (nếu có) kết hợp dữ liệu nguồn
        $mappedCategories = [];
        if (! empty($queryContext['parent_name'])) {
            $mappedCategories[] = (string) $queryContext['parent_name'];
        }
        if (! empty($queryContext['child_name'])) {
            $mappedCategories[] = (string) $queryContext['child_name'];
        }
        $categories = $mappedCategories !== []
            ? array_values(array_unique($mappedCategories))
            : $sourceCategories;

        // Khớp thẻ mô tả dựa trên bằng chứng văn bản thực tế (tiêu đề, mô tả, chủ đề nguồn)
        $haystack = Str::lower(implode(' ', array_filter([$title, (string) ($raw['subtitle'] ?? ''), $description ?? '', implode(' ', $sourceCategories)])));
        $candidatePoolTags = array_values(array_filter(array_map('strval', (array) ($queryContext['candidate_tags'] ?? []))));
        [$assignedTags, $uncertainTags] = $this->matchRelevantTags($haystack, $candidatePoolTags);

        $slug = Str::slug($title);
        $primaryAuthorKey = Str::slug($authors[0] ?? '');
        $dedupeKey = $slug.'|'.$primaryAuthorKey;

        // Xác định trạng thái trùng lặp
        $duplicateStatus = 'unique';
        if (($isbn !== null && isset($existingIsbns[$isbn])) || ($slug !== '' && isset($existingSlugs[$slug]))) {
            $duplicateStatus = 'duplicate_in_database';
        } elseif (($isbn !== null && isset($seenIsbns[$isbn])) || isset($seenTitleAuthorKeys[$dedupeKey])) {
            $duplicateStatus = 'duplicate_in_manifest';
        }

        // Gắn cảnh báo kiểm tra thủ công (không bịa đặt dữ liệu thiếu)
        $warnings = [];
        if ($authors === []) {
            $warnings[] = 'Thiếu thông tin tác giả';
        }
        if ($publisher === null) {
            $warnings[] = 'Thiếu nhà xuất bản';
        }
        if ($categories === []) {
            $warnings[] = 'Thiếu thể loại từ nguồn gốc';
        }
        if ($isbn === null) {
            $warnings[] = 'Chưa có mã ISBN xác thực';
        }
        if ($description === null) {
            $warnings[] = 'Thiếu mô tả giới thiệu';
        }
        if ($uncertainTags !== []) {
            $warnings[] = 'Thẻ gợi ý cần xác nhận: '.implode(', ', $uncertainTags);
        }

        $isValid = $title !== '' && $authors !== [] && $duplicateStatus === 'unique';
        $requiresManualReview = $warnings !== [] || $duplicateStatus !== 'unique';

        return [
            'candidate_id' => Str::lower(Str::random(10)),
            'source_provider' => (string) ($raw['source_provider'] ?? 'unknown'),
            'source_id' => (string) ($raw['source_id'] ?? ''),
            'title' => $title,
            'subtitle' => $raw['subtitle'] ?? null,
            'authors' => $authors,
            'publisher' => $publisher,
            'categories' => $categories,
            'tags' => $assignedTags,
            'uncertain_tags' => $uncertainTags,
            'isbn' => $isbn,
            'language' => (string) ($raw['language'] ?? 'vi'),
            'description' => $description,
            'summary' => $description !== null ? Str::limit($description, 260) : null,
            'cover_reference' => $raw['cover_reference'] ?? null,
            'publication_year' => $year,
            'page_count' => isset($raw['page_count']) && is_numeric($raw['page_count']) ? (int) $raw['page_count'] : null,
            'dedupe_key' => $dedupeKey,
            'duplicate_status' => $duplicateStatus,
            'is_valid' => $isValid,
            'requires_manual_review' => $requiresManualReview,
            'validation_warnings' => $warnings,
            'ai_enrichment_status' => $enableGemini ? EnrichmentStatus::Pending->value : EnrichmentStatus::Skipped->value,
            'ai_enrichment_note' => null,
        ];
    }

    /**
     * Xây dựng danh sách truy vấn theo từng danh mục con từ một tệp đề xuất cấu trúc danh mục.
     *
     * @return list<array<string, mixed>>
     */
    private function buildCategoryAwareQueries(string $taxonomyManifestId): array
    {
        $taxonomy = $this->taxonomyGenerator->loadTaxonomyManifest($taxonomyManifestId);
        $queries = [];

        foreach ((array) ($taxonomy['parents'] ?? []) as $parent) {
            foreach ((array) ($parent['children'] ?? []) as $child) {
                $childQueries = (array) ($child['search_queries'] ?? [$child['name']]);
                $firstQuery = trim((string) ($childQueries[0] ?? $child['name']));
                $isEnglish = preg_match('/^[A-Za-z0-9\s\-&]+$/', $firstQuery) === 1;

                $queries[] = [
                    'query' => $firstQuery,
                    'language' => $isEnglish ? 'en' : 'vi',
                    'topic' => (string) $child['name'],
                    'parent_name' => (string) $parent['name'],
                    'child_name' => (string) $child['name'],
                    'candidate_tags' => array_column((array) ($child['tags'] ?? []), 'name'),
                ];
            }
        }

        return $queries !== [] ? $queries : self::defaultQueries();
    }

    /**
     * Khớp các thẻ mô tả thực sự phù hợp dựa trên bằng chứng từ khóa trong siêu dữ liệu cuốn sách;
     * nếu bằng chứng yếu thì đặt vào `uncertain_tags` thay vì gán bừa.
     *
     * @param  list<string>  $poolTags
     * @return array{0: list<string>, 1: list<string>}
     */
    private function matchRelevantTags(string $haystack, array $poolTags): array
    {
        if ($poolTags === []) {
            return [[], []];
        }

        $keywordsByTag = [
            'Tình cảm' => ['tình cảm', 'yêu', 'love', 'romance', 'lãng mạn'],
            'Chính kịch' => ['chính kịch', 'drama', 'xã hội', 'bi kịch', 'tiểu thuyết'],
            'Hài hước' => ['hài hước', 'vui', 'humor', 'comedy', 'cười'],
            'Tâm lý' => ['tâm lý', 'psychology', 'cảm xúc', 'thói quen', 'habit'],
            'Phiêu lưu' => ['phiêu lưu', 'adventure', 'hành trình', 'khám phá'],
            'Bí ẩn' => ['bí ẩn', 'trinh thám', 'mystery', 'detective', 'vụ án'],
            'Trưởng thành' => ['trưởng thành', 'tuổi thơ', 'thanh thiếu niên', 'coming of age'],
            'Lịch sử' => ['lịch sử', 'history', 'cổ đại', 'chiến tranh', 'di sản'],
            'Giáo dục' => ['giáo dục', 'học tập', 'education', 'kiến thức', 'stem'],
            'Giả tưởng' => ['giả tưởng', 'fantasy', 'cổ tích', 'thần thoại', 'fairy'],
            'Thực hành' => ['thực hành', 'practice', 'clean code', 'hướng dẫn', 'cẩm nang'],
            'Hệ thống' => ['hệ thống', 'architecture', 'system', 'database', 'software'],
            'Dữ liệu' => ['dữ liệu', 'data', 'ai', 'machine learning', 'trí tuệ nhân tạo'],
            'Quản lý' => ['quản lý', 'quản trị', 'management', 'leadership'],
            'Chiến lược' => ['chiến lược', 'strategy', 'marketing', 'kinh doanh'],
            'Thiên nhiên' => ['thiên nhiên', 'nature', 'động vật', 'vũ trụ', 'sinh học'],
            'Gia đình' => ['gia đình', 'family', 'cha mẹ', 'trẻ em', 'thiếu nhi'],
            'Kinh điển' => ['kinh điển', 'classic', 'kiệt tác'],
        ];

        $confirmed = [];
        foreach ($poolTags as $tagName) {
            $keywords = $keywordsByTag[$tagName] ?? [Str::lower($tagName)];
            foreach ($keywords as $kw) {
                if ($kw !== '' && str_contains($haystack, $kw)) {
                    $confirmed[] = $tagName;
                    break;
                }
            }
        }

        if ($confirmed !== []) {
            return [array_values(array_unique($confirmed)), []];
        }

        // Bằng chứng yếu -> đánh dấu tối đa 2 thẻ đề xuất là chưa chắc chắn để quản trị viên duyệt
        return [[], array_slice($poolTags, 0, 2)];
    }

    /**
     * Làm giàu dữ liệu tùy chọn bằng Gemini theo lô nhỏ có giới hạn thời gian; lỗi Gemini không làm mất metadata.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return array{enabled: bool, model_used: ?string, warning: ?string}
     */
    private function runBoundedGeminiEnrichment(array &$candidates, int $deadlineNs): array
    {
        $eligibleIndexes = [];
        foreach ($candidates as $i => $candidate) {
            if (($candidate['duplicate_status'] ?? 'unique') === 'unique'
                && ($candidate['ai_enrichment_status'] ?? '') === EnrichmentStatus::Pending->value) {
                $eligibleIndexes[] = $i;
            }
        }

        $modelUsed = null;
        $warning = null;

        // Xử lý theo lô nhỏ tối đa 5 cuốn / yêu cầu để tránh gọi tuần tự cho từng trường
        foreach (array_chunk($eligibleIndexes, 5) as $batchIndexes) {
            if (hrtime(true) >= $deadlineNs) {
                $warning = 'Đã chạm ngân sách thời gian; các bản ghi còn lại giữ trạng thái pending để làm giàu sau.';
                break;
            }

            $batchInput = [];
            foreach ($batchIndexes as $idx) {
                $c = $candidates[$idx];
                $batchInput[] = [
                    'candidate_id' => $c['candidate_id'],
                    'title' => $c['title'],
                    'authors' => $c['authors'],
                    'categories' => $c['categories'],
                    'description' => Str::limit((string) ($c['description'] ?? ''), 250),
                ];
            }

            $prompt = 'Hãy chuẩn hóa tóm tắt ngắn tiếng Việt (1-2 câu gốc, không trích dẫn bản quyền) và gợi ý 1-2 thể loại tiếng Việt cho danh sách sách sau. '
                .'Trả về JSON dạng {"items":[{"candidate_id":"...","summary":"...","categories":["..."]}]}. Dữ liệu: '
                .json_encode($batchInput, JSON_UNESCAPED_UNICODE);

            try {
                $result = $this->geminiRouter->generate(
                    task: AiTaskType::CatalogEnrichment,
                    prompt: $prompt,
                    jsonSchema: null,
                    options: [
                        'max_output_tokens' => 768,
                        'temperature' => 0.2,
                        'max_retries' => 0,
                        'max_fallbacks' => 2,
                        'max_total_duration_seconds' => 15,
                    ],
                );

                $modelUsed = $result->actualModel;
                $returnedItems = is_array($result->json['items'] ?? null) ? $result->json['items'] : [];
                $byId = [];
                foreach ($returnedItems as $item) {
                    if (is_array($item) && isset($item['candidate_id'])) {
                        $byId[(string) $item['candidate_id']] = $item;
                    }
                }

                foreach ($batchIndexes as $idx) {
                    $cid = (string) $candidates[$idx]['candidate_id'];
                    if (isset($byId[$cid])) {
                        $enriched = $byId[$cid];
                        if (! empty($enriched['summary']) && is_string($enriched['summary'])) {
                            $candidates[$idx]['summary'] = trim($enriched['summary']);
                        }
                        if (! empty($enriched['categories']) && is_array($enriched['categories']) && $candidates[$idx]['categories'] === []) {
                            $candidates[$idx]['categories'] = array_values(array_filter(array_map('strval', $enriched['categories'])));
                        }
                        $candidates[$idx]['ai_enrichment_status'] = EnrichmentStatus::Completed->value;
                        $candidates[$idx]['ai_enrichment_note'] = "Hoàn tất bởi {$result->actualModel}";
                    } else {
                        $candidates[$idx]['ai_enrichment_status'] = EnrichmentStatus::Failed->value;
                        $candidates[$idx]['ai_enrichment_note'] = 'Phản hồi Gemini không chứa mã ứng viên tương ứng.';
                    }
                }
            } catch (AiProviderException $exception) {
                $warning = 'Gemini tạm không khả dụng ('.$exception->category->value.'); toàn bộ siêu dữ liệu thu thập vẫn được giữ nguyên.';
                foreach ($batchIndexes as $idx) {
                    $candidates[$idx]['ai_enrichment_status'] = EnrichmentStatus::Failed->value;
                    $candidates[$idx]['ai_enrichment_note'] = $exception->category->label();
                }

                // Dừng gọi Gemini cho các lô sau trong cùng phiên để tránh lặp lỗi kéo dài
                break;
            }
        }

        return [
            'enabled' => true,
            'model_used' => $modelUsed,
            'warning' => $warning,
        ];
    }

    /**
     * Nạp sẵn tập ISBN và slug hiện có trong CSDL để khử trùng lặp nhanh mà không truy vấn trong vòng lặp.
     *
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function loadExistingCatalogKeys(): array
    {
        $existingIsbns = [];
        $existingSlugs = [];

        if (Schema::hasTable('book_editions')) {
            foreach (BookEdition::query()->whereNotNull('isbn')->pluck('isbn') as $isbn) {
                $clean = preg_replace('/[^0-9Xx]/', '', (string) $isbn) ?? '';
                if ($clean !== '') {
                    $existingIsbns[$clean] = true;
                }
            }
        }

        if (Schema::hasTable('books')) {
            foreach (Book::query()->pluck('slug') as $slug) {
                $existingSlugs[(string) $slug] = true;
            }
        }

        return [$existingIsbns, $existingSlugs];
    }

    /**
     * Trích xuất khóa đã thu thập từ danh sách ứng viên hiện có (phục vụ chế độ `--resume`).
     *
     * @param  list<array<string, mixed>>  $candidates
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function extractSeenKeys(array $candidates): array
    {
        $isbns = [];
        $titleAuthor = [];

        foreach ($candidates as $c) {
            if (! empty($c['isbn'])) {
                $isbns[(string) $c['isbn']] = true;
            }
            if (! empty($c['dedupe_key'])) {
                $titleAuthor[(string) $c['dedupe_key']] = true;
            }
        }

        return [$isbns, $titleAuthor];
    }

    /**
     * Tổng hợp cấu trúc manifest chuẩn kèm số liệu thống kê đầy đủ.
     *
     * @param  list<array<string, mixed>>  $candidates
     * @param  list<string>  $providerWarnings
     * @param  array<string, mixed>  $checkpoint
     * @param  array<string, mixed>|null  $aiMetadata
     * @return array<string, mixed>
     */
    private function assembleManifestPayload(
        string $manifestId,
        int $limit,
        bool $enableGemini,
        array $candidates,
        array $providerWarnings,
        array $checkpoint,
        ?array $aiMetadata = null,
    ): array {
        $validCount = 0;
        $duplicateCount = 0;
        $manualReviewCount = 0;
        $enrichedCount = 0;
        $pendingEnrichCount = 0;
        $failedEnrichCount = 0;
        $skippedEnrichCount = 0;

        foreach ($candidates as $c) {
            if (($c['is_valid'] ?? false) === true) {
                $validCount++;
            }
            if (($c['duplicate_status'] ?? 'unique') !== 'unique') {
                $duplicateCount++;
            }
            if (($c['requires_manual_review'] ?? false) === true) {
                $manualReviewCount++;
            }

            match ($c['ai_enrichment_status'] ?? 'skipped') {
                EnrichmentStatus::Completed->value => $enrichedCount++,
                EnrichmentStatus::Pending->value => $pendingEnrichCount++,
                EnrichmentStatus::Failed->value => $failedEnrichCount++,
                default => $skippedEnrichCount++,
            };
        }

        return [
            'manifest_id' => $manifestId,
            'generated_at' => now()->toIso8601String(),
            'mode' => 'dry_run',
            'target_limit' => $limit,
            'summary' => [
                'collected' => count($candidates),
                'valid' => $validCount,
                'duplicates' => $duplicateCount,
                'requires_manual_review' => $manualReviewCount,
                'gemini_enriched' => $enrichedCount,
                'gemini_pending' => $pendingEnrichCount,
                'gemini_failed' => $failedEnrichCount,
                'gemini_skipped' => $skippedEnrichCount,
            ],
            'ai_enrichment' => $aiMetadata ?? [
                'enabled' => $enableGemini,
                'model_used' => null,
                'warning' => null,
            ],
            'checkpoint' => $checkpoint,
            'provider_warnings' => $providerWarnings,
            'candidates' => $candidates,
        ];
    }

    /**
     * Ghi tệp JSON manifest vào thư mục riêng tư `storage/app/private/catalog_imports/`.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function saveManifestFile(array $manifest): string
    {
        $dir = $this->manifestDirectory();
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $this->manifestPath((string) $manifest['manifest_id']);
        file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }
}
