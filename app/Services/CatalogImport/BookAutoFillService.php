<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Enums\AiTaskType;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Models\User;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use App\Services\Catalog\BookCatalogService;
use App\Services\Catalog\BookIdentifierService;
use App\Services\Catalog\CatalogTaxonomyService;
use App\Support\UnicodeText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dịch vụ tự động thu thập và nhập sách thật hoàn chỉnh cho Book_Store (`bookstore:books:auto-fill`).
 *
 * Luồng xử lý:
 * BooksAutoFillCommand -> BookAutoFillService::execute()
 * -> Đọc cấu trúc danh mục -> Tìm sách thật đa nguồn qua MultiSourceBookDiscoveryService (Apple Books, Google Books, Open Library, Internet Archive, Gutendex)
 * -> Khử trùng lặp (chỉ tính sách mới chưa có trong CSDL) -> (Tùy chọn) Làm giàu mô tả/thẻ qua GeminiModelRouter
 * -> Xác thực/đề xuất giá VNĐ nguyên qua BookPricingService -> Gom ảnh đa nguồn & kiểm định qua BookMediaImportService
 * -> Tạo PDF "Bản giới thiệu sách" qua BookIntroPdfGenerator
 * -> Lưu nguyên tử qua CatalogTaxonomyService + BookCatalogService (trạng thái Bản nháp, tồn kho ban đầu = 0).
 */
class BookAutoFillService
{
    public function __construct(
        private readonly MultiSourceBookDiscoveryService $multiSource,
        private readonly BookDeepResearchService $deepResearch,
        private readonly BookPricingService $pricingService,
        private readonly BookMediaImportService $mediaService,
        private readonly BookIntroPdfGenerator $pdfGenerator,
        private readonly CatalogTaxonomyService $taxonomyService,
        private readonly BookCatalogService $bookCatalogService,
        private readonly BookIdentifierService $identifiers,
        private readonly GeminiModelRouter $geminiRouter,
    ) {}

    /**
     * Thực thi pipeline Plan-First -> Deep Research -> Cổng 5 ảnh -> Kiểm định metadata -> Lưu nguyên tử.
     *
     * @param  array{
     *     limit?: int,
     *     category?: ?string,
     *     language?: string,
     *     profile?: string,
     *     minimum_images?: int,
     *     enable_gemini?: bool,
     *     resume?: bool,
     *     dry_run?: bool,
     *     plan_only?: bool,
     *     budget_seconds?: int
     * }  $options
     * @return array<string, mixed>
     */
    public function executePlanFirst(?User $actor, array $options = []): array
    {
        $limit = max(1, min(150, (int) ($options['limit'] ?? 5)));
        $categoryFilter = isset($options['category']) && is_string($options['category']) && trim($options['category']) !== ''
            ? Str::slug(trim($options['category']))
            : null;
        $languageFilter = isset($options['language']) && is_string($options['language'])
            ? strtolower(trim($options['language']))
            : 'all';
        if (! in_array($languageFilter, ['all', 'vi', 'en'], true)) {
            $languageFilter = 'all';
        }

        $profile = strtolower(trim((string) ($options['profile'] ?? 'strict')));
        if (! in_array($profile, ['strict', 'relaxed'], true)) {
            $profile = 'strict';
        }
        $minimumImages = isset($options['minimum_images'])
            ? max(0, min(BookMediaImportService::TARGET_IMAGE_COUNT, (int) $options['minimum_images']))
            : ($profile === 'strict' ? BookMediaImportService::TARGET_IMAGE_COUNT : 1);

        $enableGemini = (bool) ($options['enable_gemini'] ?? false);
        $resume = (bool) ($options['resume'] ?? false);
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $planOnly = (bool) ($options['plan_only'] ?? false);
        $budgetSeconds = max(15, min(300, (int) ($options['budget_seconds'] ?? ($limit <= 5 ? 90 : 180))));

        $deadlineNs = hrtime(true) + ($budgetSeconds * 1_000_000_000);
        $queries = $this->buildDiscoveryQueries($categoryFilter, $languageFilter);
        [$existingIsbns, $existingSlugs] = $this->loadExistingCatalogKeys();

        // Phase A: Nạp manifest cũ khi --resume hoặc lập danh sách ứng viên mới lớn hơn N
        $manifest = $resume ? $this->deepResearch->loadManifest() : null;
        if (! is_array($manifest) || empty($manifest['candidates'])) {
            $planDeadlineNs = hrtime(true) + (int) max(15, min(40, $budgetSeconds * 0.4)) * 1_000_000_000;
            $manifest = $this->deepResearch->planCandidateList([
                'limit' => $limit,
                'language' => $languageFilter,
                'profile' => $profile,
                'minimum_images' => $minimumImages,
                'start_query_index' => 0,
            ], $queries, $existingIsbns, $existingSlugs, min($deadlineNs, $planDeadlineNs));
        }

        $manifest['options']['limit'] = $limit;
        $manifest['options']['profile'] = $profile;
        $manifest['options']['minimum_images'] = $minimumImages;

        if ($planOnly) {
            $this->deepResearch->saveManifest($manifest);

            return [
                'plan_only' => true,
                'dry_run' => true,
                'profile' => $profile,
                'minimum_images' => $minimumImages,
                'target_limit' => $limit,
                'imported_count' => 0,
                'stop_reason' => 'plan_ready',
                'budget_seconds' => $budgetSeconds,
                'manifest_path' => BookDeepResearchService::MANIFEST_PATH,
                'planned_candidates' => count($manifest['candidates']),
                'candidates' => $manifest['candidates'],
                'skipped_duplicates' => (int) ($manifest['checkpoint']['skipped_duplicates'] ?? 0),
                'skipped_invalid' => (int) ($manifest['checkpoint']['skipped_invalid'] ?? 0),
                'skipped_no_cover' => 0,
                'skipped_insufficient_images' => 0,
                'failed_count' => 0,
                'checkpoint_query_index' => (int) ($manifest['checkpoint']['next_query_index'] ?? 0),
                'total_queries' => (int) ($manifest['checkpoint']['total_queries'] ?? count($queries)),
                'sources_used' => (array) ($manifest['sources_used'] ?? []),
                'books' => [],
                'research_breakdown' => [],
                'provider_warnings' => (array) ($manifest['warnings'] ?? []),
            ];
        }

        $importedBooks = [];
        $researchBreakdown = [];
        $sourcesUsed = (array) ($manifest['sources_used'] ?? []);
        $providerWarnings = (array) ($manifest['warnings'] ?? []);
        $skippedDuplicates = (int) ($manifest['checkpoint']['skipped_duplicates'] ?? 0);
        $skippedInvalid = (int) ($manifest['checkpoint']['skipped_invalid'] ?? 0);
        $skippedInsufficientImages = 0;
        $failedCount = 0;
        $geminiDisabledForRun = ! $enableGemini;
        $stopReason = 'exhausted_candidates';

        // Phase B -> C -> D -> E cho từng ứng viên trong manifest
        foreach ($manifest['candidates'] as $idx => $candidate) {
            if (count($importedBooks) >= $limit) {
                $stopReason = 'target_reached';
                break;
            }
            if (hrtime(true) >= $deadlineNs) {
                $stopReason = 'time_budget_reached';
                $providerWarnings[] = "Đã chạm ngân sách thời gian ({$budgetSeconds}s) trong quá trình nghiên cứu sâu; dùng --resume để tiếp tục từ ứng viên tiếp theo.";
                break;
            }

            // Không xử lý lại ứng viên đã hoàn tất hoặc đã bị loại ở đợt trước khi --resume
            if (in_array((string) ($candidate['status'] ?? 'planned'), ['imported', 'rejected_insufficient_images', 'rejected_invalid_metadata'], true)) {
                continue;
            }

            $raw = (array) ($candidate['raw'] ?? []);
            $qDef = (array) ($candidate['q_def'] ?? [
                'parent_name' => 'Văn học',
                'parent_slug' => 'van-hoc',
                'child_name' => '',
                'candidate_tags' => [],
            ]);
            $title = UnicodeText::normalizeString((string) ($raw['title'] ?? $candidate['title'] ?? ''));
            $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;
            $slug = Str::slug($title, '-', 'vi');

            if ($title === '' || $this->isGenericCategoryHeading($title, $isbn)) {
                $manifest['candidates'][$idx]['status'] = 'rejected_invalid_metadata';
                $skippedInvalid++;
                $this->deepResearch->saveManifest($manifest);
                continue;
            }

            if (($isbn !== null && isset($existingIsbns[$isbn])) || ($slug !== '' && isset($existingSlugs[$slug]))) {
                $manifest['candidates'][$idx]['status'] = 'rejected_duplicate';
                $skippedDuplicates++;
                $this->deepResearch->saveManifest($manifest);
                continue;
            }

            // Phase B: Nghiên cứu sâu đa nguồn cho cuốn sách hiện tại (không dừng ở ảnh bìa đầu tiên)
            $research = $this->deepResearch->researchCandidate($candidate, $deadlineNs);
            $sourcesUsed = array_merge($sourcesUsed, $research['sources_investigated']);

            // Phase D: Kiểm định thứ tự tên tác giả Việt Nam & chuẩn hóa metadata
            $authorCheck = $this->deepResearch->verifyAuthorOrderAndMetadata(
                UnicodeText::normalizeList((array) ($raw['authors'] ?? [])),
                $research['cross_matched_authors'],
            );
            $raw['authors'] = $authorCheck['authors'];
            $extraWarnings = array_merge($research['warnings'], $authorCheck['warnings']);

            if ($raw['authors'] === []) {
                $manifest['candidates'][$idx]['status'] = 'rejected_invalid_metadata';
                $skippedInvalid++;
                $this->deepResearch->saveManifest($manifest);
                continue;
            }

            $enrichment = $this->enrichCandidateMetadata($raw, $qDef, $geminiDisabledForRun);
            if ($enrichment['disable_further_gemini']) {
                $geminiDisabledForRun = true;
            }

            $pricing = $this->pricingService->resolvePrice([
                'title' => $title,
                'parent_category_slug' => $qDef['parent_slug'] ?? 'van-hoc',
                'page_count' => $raw['page_count'] ?? null,
                'reference_amount' => $raw['reference_price_amount'] ?? null,
                'reference_currency' => $raw['reference_price_currency'] ?? null,
                'reference_source' => ($raw['source_provider'] ?? 'external').'_retail',
            ]);

            $assignedCategories = array_values(array_unique(array_filter([
                (string) ($qDef['parent_name'] ?? 'Văn học'),
                (string) ($qDef['child_name'] ?? ''),
            ])));

            if ($dryRun) {
                $candImgCount = count($research['image_candidates']);
                $passedGate = $candImgCount >= $minimumImages;
                $breakdown = [
                    'title' => $title,
                    'authors' => $raw['authors'],
                    'language' => (string) ($raw['language'] ?? 'vi'),
                    'isbn' => $isbn,
                    'sources_investigated' => $research['sources_investigated'],
                    'image_candidates_found' => $candImgCount,
                    'images_downloaded' => 0,
                    'valid_distinct_images' => 0,
                    'rejected_images' => [],
                    'saved_paths' => [],
                    'elapsed_seconds' => $research['elapsed_seconds'],
                    'quality_gate' => $passedGate ? 'eligible_dry_run' : "insufficient_candidates ({$candImgCount}/{$minimumImages})",
                ];
                $researchBreakdown[] = $breakdown;
                $manifest['candidates'][$idx]['research'] = $breakdown;

                if ($passedGate) {
                    $importedBooks[] = [
                        'id' => null,
                        'slug' => $slug,
                        'admin_url' => null,
                        'title' => $title,
                        'authors' => $raw['authors'],
                        'publisher' => $raw['publisher'] ?? null,
                        'isbn' => $isbn,
                        'categories' => $assignedCategories,
                        'tags' => $enrichment['tags'],
                        'price_vnd' => $pricing['price_vnd'],
                        'compare_at_price_vnd' => $pricing['compare_at_price_vnd'],
                        'price_source' => $pricing['price_source'],
                        'price_verification_status' => $pricing['price_verification_status'],
                        'images_saved' => $candImgCount,
                        'pdf_preview' => 'Sẽ tạo Bản giới thiệu sách (PDF) khi nhập thật',
                        'stock_quantity' => 0,
                        'source_provider' => (string) ($raw['source_provider'] ?? 'unknown'),
                        'warnings' => $extraWarnings,
                    ];
                } else {
                    $skippedInsufficientImages++;
                }
                continue;
            }

            // Phase C + E: Cổng chất lượng 5 ảnh & Lưu nguyên tử (tự rollback + dọn tệp nếu không đủ ngưỡng minimumImages)
            try {
                $persisted = $this->persistBookTransaction(
                    actor: $actor,
                    raw: $raw,
                    qDef: $qDef,
                    assignedCategories: $assignedCategories,
                    assignedTags: $enrichment['tags'],
                    summary: $enrichment['summary'],
                    description: $enrichment['description'],
                    pricing: $pricing,
                    aiNote: $enrichment['ai_note'],
                    extraWarnings: array_merge($extraWarnings, $enrichment['warnings']),
                    requirePrimaryCover: $minimumImages >= 1,
                    deadlineNs: $deadlineNs,
                    minimumImages: $minimumImages,
                    preResearchedImageCandidates: $research['image_candidates'],
                );

                if (($persisted['skipped_insufficient_images'] ?? false) === true) {
                    $skippedInsufficientImages++;
                    $breakdown = [
                        'title' => $title,
                        'authors' => $raw['authors'],
                        'language' => (string) ($raw['language'] ?? 'vi'),
                        'isbn' => $isbn,
                        'sources_investigated' => $research['sources_investigated'],
                        'image_candidates_found' => count($research['image_candidates']),
                        'images_downloaded' => (int) ($persisted['valid_distinct_images'] ?? 0),
                        'valid_distinct_images' => (int) ($persisted['valid_distinct_images'] ?? 0),
                        'rejected_images' => (array) ($persisted['rejected_images'] ?? []),
                        'saved_paths' => [],
                        'elapsed_seconds' => $research['elapsed_seconds'],
                        'quality_gate' => 'failed_insufficient_images ('.((int) ($persisted['valid_distinct_images'] ?? 0))."/{$minimumImages})",
                    ];
                    $researchBreakdown[] = $breakdown;
                    $manifest['candidates'][$idx]['status'] = 'rejected_insufficient_images';
                    $manifest['candidates'][$idx]['research'] = $breakdown;
                    $this->deepResearch->saveManifest($manifest);
                    continue;
                }

                $breakdown = [
                    'title' => $persisted['title'],
                    'authors' => $persisted['authors'],
                    'language' => (string) ($raw['language'] ?? 'vi'),
                    'isbn' => $isbn,
                    'sources_investigated' => $research['sources_investigated'],
                    'image_candidates_found' => count($research['image_candidates']),
                    'images_downloaded' => (int) $persisted['images_saved'],
                    'valid_distinct_images' => (int) $persisted['images_saved'],
                    'rejected_images' => (array) ($persisted['rejected_images'] ?? []),
                    'saved_paths' => (array) ($persisted['saved_image_paths'] ?? []),
                    'elapsed_seconds' => $research['elapsed_seconds'],
                    'quality_gate' => "passed ({$persisted['images_saved']}/{$minimumImages})",
                ];
                $researchBreakdown[] = $breakdown;

                $manifest['candidates'][$idx]['status'] = 'imported';
                $manifest['candidates'][$idx]['imported_book_id'] = $persisted['id'];
                $manifest['candidates'][$idx]['research'] = $breakdown;
                $this->deepResearch->saveManifest($manifest);

                $sourcesUsed = array_merge($sourcesUsed, (array) ($persisted['image_sources'] ?? []));
                $importedBooks[] = $persisted;
                if ($isbn !== null) {
                    $existingIsbns[$isbn] = true;
                }
                $existingSlugs[$persisted['slug']] = true;
            } catch (Throwable $exception) {
                $failedCount++;
                $manifest['candidates'][$idx]['status'] = 'failed';
                $this->deepResearch->saveManifest($manifest);
                $providerWarnings[] = "Lỗi lưu sách \"{$title}\": {$exception->getMessage()}";
            }
        }

        if (count($importedBooks) >= $limit) {
            $stopReason = 'target_reached';
        }

        $manifest['sources_used'] = array_values(array_unique(array_filter($sourcesUsed)));
        $this->deepResearch->saveManifest($manifest);

        return [
            'plan_only' => false,
            'dry_run' => $dryRun,
            'profile' => $profile,
            'minimum_images' => $minimumImages,
            'target_limit' => $limit,
            'imported_count' => count($importedBooks),
            'remaining_count' => max(0, $limit - count($importedBooks)),
            'stop_reason' => $stopReason,
            'budget_seconds' => $budgetSeconds,
            'manifest_path' => BookDeepResearchService::MANIFEST_PATH,
            'planned_candidates' => count($manifest['candidates']),
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_invalid' => $skippedInvalid,
            'skipped_no_cover' => $skippedInsufficientImages,
            'skipped_insufficient_images' => $skippedInsufficientImages,
            'failed_count' => $failedCount,
            'checkpoint_query_index' => (int) ($manifest['checkpoint']['next_query_index'] ?? 0),
            'total_queries' => (int) ($manifest['checkpoint']['total_queries'] ?? count($queries)),
            'sources_used' => array_values(array_unique(array_filter($sourcesUsed))),
            'books' => $importedBooks,
            'research_breakdown' => $researchBreakdown,
            'provider_warnings' => array_values(array_unique(array_filter($providerWarnings))),
        ];
    }

    /**
     * Thực thi quy trình tự động thu thập và nhập tối đa `$limit` cuốn sách thật MỚI (không tính sách đã tồn tại).
     *
     * @param  array{
     *     limit?: int,
     *     category?: ?string,
     *     enable_gemini?: bool,
     *     resume?: bool,
     *     dry_run?: bool,
     *     budget_seconds?: int
     * }  $options
     * @return array{
     *     dry_run: bool,
     *     target_limit: int,
     *     imported_count: int,
     *     skipped_duplicates: int,
     *     skipped_invalid: int,
     *     failed_count: int,
     *     checkpoint_query_index: int,
     *     total_queries: int,
     *     books: list<array<string, mixed>>,
     *     provider_warnings: list<string>
     * }
     */
    public function execute(?User $actor, array $options = []): array
    {
        $limit = max(1, min(150, (int) ($options['limit'] ?? 1)));
        $categoryFilter = isset($options['category']) && is_string($options['category']) && trim($options['category']) !== ''
            ? Str::slug(trim($options['category']))
            : null;
        $languageFilter = isset($options['language']) && is_string($options['language'])
            ? strtolower(trim($options['language']))
            : 'all';
        if (! in_array($languageFilter, ['all', 'vi', 'en'], true)) {
            $languageFilter = 'all';
        }
        $requirePrimaryCover = (bool) ($options['require_primary_cover'] ?? true);
        $enableGemini = (bool) ($options['enable_gemini'] ?? true);
        $resume = (bool) ($options['resume'] ?? false);
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $budgetSeconds = max(10, min(300, (int) ($options['budget_seconds'] ?? 90)));

        $queries = $this->buildDiscoveryQueries($categoryFilter, $languageFilter);
        $checkpoint = $resume ? $this->loadCheckpoint() : null;
        $startIndex = is_array($checkpoint) ? (int) ($checkpoint['next_query_index'] ?? 0) : 0;
        if ($startIndex >= count($queries)) {
            $startIndex = 0;
        }

        [$existingIsbns, $existingSlugs] = $this->loadExistingCatalogKeys();
        $deadlineNs = hrtime(true) + ($budgetSeconds * 1_000_000_000);

        $importedBooks = [];
        $skippedDuplicates = 0;
        $skippedInvalid = 0;
        $skippedNoCover = 0;
        $failedCount = 0;
        $providerWarnings = [];
        $sourcesUsed = [];
        $geminiDisabledForRun = ! $enableGemini;
        $nextQueryIndex = $startIndex;
        $stopReason = 'exhausted_queries';

        for ($qIdx = $startIndex; $qIdx < count($queries); $qIdx++) {
            if (count($importedBooks) >= $limit) {
                $nextQueryIndex = $qIdx;
                $stopReason = 'target_reached';
                break;
            }

            if (hrtime(true) >= $deadlineNs) {
                $providerWarnings[] = "Đã chạm ngân sách thời gian ({$budgetSeconds}s) tại truy vấn #{$qIdx}; có thể dùng --resume để tiếp tục.";
                $nextQueryIndex = $qIdx;
                $stopReason = 'time_budget_reached';
                break;
            }

            $qDef = $queries[$qIdx];
            $needed = $limit - count($importedBooks);
            $fetchCount = min(15, max(4, $needed * 2));

            $discovery = $this->multiSource->discoverCandidates($qDef['query'], $qDef['language'], $fetchCount, $deadlineNs);
            $providerWarnings = array_merge($providerWarnings, $discovery['warnings']);
            $sourcesUsed = array_merge($sourcesUsed, $discovery['sources_used']);
            $rawBatch = $discovery['items'];

            foreach ($rawBatch as $raw) {
                if (count($importedBooks) >= $limit) {
                    break;
                }

                $title = UnicodeText::normalizeString((string) ($raw['title'] ?? ''));
                $authors = UnicodeText::normalizeList((array) ($raw['authors'] ?? []));
                $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;

                if ($title === '' || $authors === [] || $this->isGenericCategoryHeading($title, $isbn)) {
                    $skippedInvalid++;
                    continue;
                }

                $slug = Str::slug($title, '-', 'vi');

                // Bỏ qua sách đã tồn tại (không tính vào hạn mức số sách mới của đợt chạy)
                if (($isbn !== null && isset($existingIsbns[$isbn])) || ($slug !== '' && isset($existingSlugs[$slug]))) {
                    $skippedDuplicates++;
                    continue;
                }

                // Kiểm tra ứng viên có ít nhất 1 nguồn ảnh tiềm năng khi bật chế độ bắt buộc ảnh bìa
                $rawCandidateImgs = array_filter(array_merge(
                    (array) ($raw['image_references'] ?? []),
                    ! empty($raw['cover_reference']) ? [(string) $raw['cover_reference']] : [],
                ));
                if ($requirePrimaryCover && $rawCandidateImgs === [] && $isbn === null && empty($raw['isbn_10'])) {
                    $skippedNoCover++;
                    continue;
                }

                // Tùy chọn làm giàu mô tả & thẻ bằng Gemini (lỗi Gemini không chặn nhập sách)
                $enrichment = $this->enrichCandidateMetadata($raw, $qDef, $geminiDisabledForRun);
                if ($enrichment['disable_further_gemini']) {
                    $geminiDisabledForRun = true;
                }

                // Xác thực hoặc đề xuất giá VNĐ nguyên hợp lý (không bịa giá gốc so sánh)
                $pricing = $this->pricingService->resolvePrice([
                    'title' => $title,
                    'parent_category_slug' => $qDef['parent_slug'],
                    'page_count' => $raw['page_count'] ?? null,
                    'reference_amount' => $raw['reference_price_amount'] ?? null,
                    'reference_currency' => $raw['reference_price_currency'] ?? null,
                    'reference_source' => ($raw['source_provider'] ?? 'external').'_retail',
                ]);

                $assignedCategories = array_values(array_unique(array_filter([
                    $qDef['parent_name'],
                    $qDef['child_name'],
                ])));
                $assignedTags = $enrichment['tags'];
                $summary = $enrichment['summary'];
                $description = $enrichment['description'];

                if ($dryRun) {
                    $importedBooks[] = [
                        'id' => null,
                        'slug' => $slug,
                        'admin_url' => null,
                        'title' => $title,
                        'authors' => $authors,
                        'publisher' => $raw['publisher'] ?? null,
                        'isbn' => $isbn,
                        'categories' => $assignedCategories,
                        'tags' => $assignedTags,
                        'price_vnd' => $pricing['price_vnd'],
                        'compare_at_price_vnd' => $pricing['compare_at_price_vnd'],
                        'price_source' => $pricing['price_source'],
                        'price_verification_status' => $pricing['price_verification_status'],
                        'images_saved' => count((array) ($raw['image_references'] ?? ($raw['cover_reference'] ? [$raw['cover_reference']] : []))),
                        'pdf_preview' => 'Sẽ tạo Bản giới thiệu sách (PDF) khi nhập thật',
                        'stock_quantity' => 0,
                        'source_provider' => (string) ($raw['source_provider'] ?? 'unknown'),
                        'warnings' => $enrichment['warnings'],
                    ];

                    if ($isbn !== null) {
                        $existingIsbns[$isbn] = true;
                    }
                    $existingSlugs[$slug] = true;
                    continue;
                }

                // Lưu thực tế vào CSDL trong giao dịch nguyên tử + tự dọn tệp nếu lỗi
                try {
                    $persisted = $this->persistBookTransaction(
                        actor: $actor,
                        raw: $raw,
                        qDef: $qDef,
                        assignedCategories: $assignedCategories,
                        assignedTags: $assignedTags,
                        summary: $summary,
                        description: $description,
                        pricing: $pricing,
                        aiNote: $enrichment['ai_note'],
                        extraWarnings: $enrichment['warnings'],
                        requirePrimaryCover: $requirePrimaryCover,
                        deadlineNs: $deadlineNs,
                    );

                    if ($persisted === null) {
                        $skippedNoCover++;
                        continue;
                    }

                    $sourcesUsed = array_merge($sourcesUsed, (array) ($persisted['image_sources'] ?? []));
                    $importedBooks[] = $persisted;
                    if ($isbn !== null) {
                        $existingIsbns[$isbn] = true;
                    }
                    $existingSlugs[$persisted['slug']] = true;
                } catch (Throwable $exception) {
                    $failedCount++;
                    $providerWarnings[] = "Lỗi lưu sách \"{$title}\": {$exception->getMessage()}";
                }
            }

            $nextQueryIndex = $qIdx + 1;
            if (! $dryRun) {
                $this->saveCheckpoint($nextQueryIndex, count($queries), count($importedBooks));
            }
        }

        if (count($importedBooks) >= $limit) {
            $stopReason = 'target_reached';
        }

        return [
            'dry_run' => $dryRun,
            'target_limit' => $limit,
            'imported_count' => count($importedBooks),
            'stop_reason' => $stopReason,
            'budget_seconds' => $budgetSeconds,
            'skipped_duplicates' => $skippedDuplicates,
            'skipped_invalid' => $skippedInvalid,
            'skipped_no_cover' => $skippedNoCover,
            'failed_count' => $failedCount,
            'checkpoint_query_index' => $nextQueryIndex,
            'total_queries' => count($queries),
            'sources_used' => array_values(array_unique(array_filter($sourcesUsed))),
            'books' => $importedBooks,
            'provider_warnings' => array_values(array_unique($providerWarnings)),
        ];
    }

    /**
     * Lưu nguyên tử 1 cuốn sách thật (Tác phẩm + Danh mục + Thẻ + Tác giả + NXB + 1 Phiên bản sách in + Ảnh + PDF giới thiệu).
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $qDef
     * @param  list<string>  $assignedCategories
     * @param  list<string>  $assignedTags
     * @param  array<string, mixed>  $pricing
     * @param  list<string>  $extraWarnings
     * @return array<string, mixed>|null
     */
    private function persistBookTransaction(
        ?User $actor,
        array $raw,
        array $qDef,
        array $assignedCategories,
        array $assignedTags,
        string $summary,
        string $description,
        array $pricing,
        ?string $aiNote,
        array $extraWarnings,
        bool $requirePrimaryCover = true,
        ?int $deadlineNs = null,
        ?int $minimumImages = null,
        ?array $preResearchedImageCandidates = null,
    ): ?array {
        if ($actor === null) {
            throw new \RuntimeException('Cần tài khoản Super Admin hợp lệ để thực thi lưu danh mục.');
        }

        $effectiveMinImages = $minimumImages ?? ($requirePrimaryCover ? 1 : 0);

        $title = UnicodeText::normalizeString((string) $raw['title']);
        $authors = UnicodeText::normalizeList((array) ($raw['authors'] ?? []));
        $publisherName = UnicodeText::normalize(isset($raw['publisher']) ? (string) $raw['publisher'] : null);
        $isbn = isset($raw['isbn']) && trim((string) $raw['isbn']) !== '' ? trim((string) $raw['isbn']) : null;
        $isbn10 = isset($raw['isbn_10']) && trim((string) $raw['isbn_10']) !== '' ? trim((string) $raw['isbn_10']) : null;
        $summary = UnicodeText::normalizeString($summary);
        $description = UnicodeText::normalizeString($description);

        // Chuẩn bị danh sách ứng viên URL ảnh công khai hợp lệ (tái sử dụng kết quả Phase B nếu đã nghiên cứu sâu)
        $imageCandidates = [];
        $seenCandidateUrls = [];
        $crossSourceProviders = [];
        $semanticRoles = ['front_cover', 'back_cover', 'alternate', 'preview_page', 'gallery'];

        if (is_array($preResearchedImageCandidates) && $preResearchedImageCandidates !== []) {
            foreach ($preResearchedImageCandidates as $preItem) {
                $cleanUrl = trim((string) ($preItem['url'] ?? ''));
                if ($cleanUrl === '' || isset($seenCandidateUrls[$cleanUrl])) {
                    continue;
                }
                $seenCandidateUrls[$cleanUrl] = true;
                $roleIdx = min(count($imageCandidates), count($semanticRoles) - 1);
                $imageCandidates[] = [
                    'url' => $cleanUrl,
                    'role' => (string) ($preItem['role'] ?? $semanticRoles[$roleIdx]),
                    'provider' => (string) ($preItem['provider'] ?? 'deep_research'),
                ];
            }
        } else {
            $rawImageUrls = (array) ($raw['image_references'] ?? []);
            if ($rawImageUrls === [] && ! empty($raw['cover_reference'])) {
                $rawImageUrls = [(string) $raw['cover_reference']];
            }

            foreach (array_slice($rawImageUrls, 0, 10) as $imgUrl) {
                $cleanUrl = trim((string) $imgUrl);
                if ($cleanUrl === '' || isset($seenCandidateUrls[$cleanUrl])) {
                    continue;
                }
                $seenCandidateUrls[$cleanUrl] = true;
                $roleIdx = min(count($imageCandidates), count($semanticRoles) - 1);
                $imageCandidates[] = [
                    'url' => $cleanUrl,
                    'role' => $semanticRoles[$roleIdx],
                    'provider' => (string) ($raw['source_provider'] ?? 'unknown'),
                ];
            }

            // Bổ sung ảnh bìa đối chiếu theo ISBN thật từ Open Library (sẽ tự khử trùng nếu cùng byte SHA-256)
            foreach (array_values(array_unique(array_filter([$isbn, $isbn10]))) as $verifiedIsbn) {
                $olCoverUrl = 'https://covers.openlibrary.org/b/isbn/'.rawurlencode($verifiedIsbn).'-L.jpg?default=false';
                if (! isset($seenCandidateUrls[$olCoverUrl])) {
                    $seenCandidateUrls[$olCoverUrl] = true;
                    $roleIdx = min(count($imageCandidates), count($semanticRoles) - 1);
                    $imageCandidates[] = [
                        'url' => $olCoverUrl,
                        'role' => $semanticRoles[$roleIdx],
                        'provider' => 'open_library_cover',
                    ];
                }
            }

            // Mở rộng tìm ảnh chéo trên các nguồn công khai khác khi chưa đủ mục tiêu 5 ảnh ứng viên
            if (count($imageCandidates) < BookMediaImportService::TARGET_IMAGE_COUNT && ($deadlineNs === null || hrtime(true) < $deadlineNs)) {
                $crossImages = $this->multiSource->collectCrossSourceImageUrls([
                    'title' => $title,
                    'authors' => $authors,
                    'isbn' => $isbn,
                    'isbn_10' => $isbn10,
                    'language' => $raw['language'] ?? 'vi',
                    'source_provider' => (string) ($raw['source_provider'] ?? ''),
                ], $deadlineNs);

                $crossSourceProviders = $crossImages['sources_used'];
                foreach ($crossImages['urls'] as $crossItem) {
                    $cleanUrl = trim((string) ($crossItem['url'] ?? ''));
                    if ($cleanUrl === '' || isset($seenCandidateUrls[$cleanUrl])) {
                        continue;
                    }
                    $seenCandidateUrls[$cleanUrl] = true;
                    $roleIdx = min(count($imageCandidates), count($semanticRoles) - 1);
                    $imageCandidates[] = [
                        'url' => $cleanUrl,
                        'role' => $semanticRoles[$roleIdx],
                        'provider' => (string) ($crossItem['provider'] ?? 'cross_source'),
                    ];
                }
            }
        }

        $filesToCleanupOnRollback = [];
        $lastMediaStats = ['valid' => 0, 'rejected' => []];

        try {
            return DB::transaction(function () use (
                $actor,
                $raw,
                $qDef,
                $title,
                $authors,
                $publisherName,
                $isbn,
                $isbn10,
                $assignedCategories,
                $assignedTags,
                $summary,
                $description,
                $pricing,
                $imageCandidates,
                $crossSourceProviders,
                $aiNote,
                $extraWarnings,
                $effectiveMinImages,
                &$filesToCleanupOnRollback,
                &$lastMediaStats
            ): array {
                $publisherId = null;
                if ($publisherName !== null) {
                    $publisherId = $this->findOrCreatePublisher($publisherName)->id;
                }

                $authorIds = [];
                foreach ($authors as $authorName) {
                    $authorIds[] = $this->findOrCreateAuthor($authorName)->id;
                }

                $parentCategory = $this->findOrCreateCategory($qDef['parent_name'], null);
                $childCategory = $qDef['child_name'] !== '' && $qDef['child_name'] !== $qDef['parent_name']
                    ? $this->findOrCreateCategory($qDef['child_name'], $parentCategory->id)
                    : null;

                $categoryIds = array_values(array_unique(array_filter([
                    $parentCategory->id,
                    $childCategory?->id,
                ])));

                $lang = strtolower(trim((string) ($raw['language'] ?? 'vi')));
                if (! in_array($lang, ['vi', 'en', 'other'], true)) {
                    $lang = 'other';
                }

                // 1. Tạo bản ghi Book trước để nhận ID bất biến cho thư mục di động `books/{id}-{stable_slug}`
                $book = $this->bookCatalogService->createBook(
                    actor: $actor,
                    data: [
                        'title' => $title,
                        'subtitle' => UnicodeText::normalize(isset($raw['subtitle']) ? (string) $raw['subtitle'] : null),
                        'publisher_id' => $publisherId,
                        'publication_year' => $raw['publication_year'] ?? null,
                        'language_code' => $lang,
                        'summary' => $summary,
                        'description' => $description,
                        'status' => BookStatus::Draft->value,
                        'is_featured' => false,
                        'category_ids' => $categoryIds,
                        'author_ids' => $authorIds,
                    ],
                );

                $bookMediaDir = $this->mediaService->resolveBookMediaDirectory($book);

                // 2. Tải & kiểm định tối đa 5 ảnh thật vào thư mục di động `books/{id}-{stable_slug}/images/`
                $mediaResult = $this->mediaService->fetchAndStoreImages($book->slug, $imageCandidates, $bookMediaDir);
                $savedImages = $mediaResult['saved'];
                $rejectedImages = (array) ($mediaResult['rejected'] ?? []);
                $lastMediaStats = ['valid' => count($savedImages), 'rejected' => $rejectedImages];
                $warnings = array_merge($extraWarnings, $mediaResult['warnings']);
                foreach ($savedImages as $savedImg) {
                    $filesToCleanupOnRollback[] = $savedImg['image_path'];
                }

                // Phase C — Cổng chất lượng số ảnh tối thiểu: rollback toàn bộ + dọn tệp nếu không đạt ngưỡng (mặc định 5 ảnh ở chế độ strict)
                if ($effectiveMinImages > 0 && count($savedImages) < $effectiveMinImages) {
                    throw new \RuntimeException($effectiveMinImages > 1 ? '__SKIP_INSUFFICIENT_IMAGES__' : '__SKIP_NO_COVER__');
                }

                $targetImages = BookMediaImportService::TARGET_IMAGE_COUNT;
                if (count($savedImages) < $targetImages) {
                    $warnings[] = 'Nguồn chỉ cung cấp '.count($savedImages)."/{$targetImages} hình ảnh thật khác nhau (không nhân bản ảnh giả).";
                }

                // 3. Tạo tệp PDF "Bản giới thiệu sách" vào `books/{id}-{stable_slug}/previews/gioi-thieu-sach.pdf`
                $previewPdfPath = $this->pdfGenerator->generateAndStore([
                    'slug' => $book->slug,
                    'title' => $title,
                    'language_code' => $lang,
                    'authors' => $authors,
                    'publisher' => $publisherName,
                    'publication_year' => $raw['publication_year'] ?? null,
                    'isbn' => $isbn,
                    'categories' => $assignedCategories,
                    'tags' => $assignedTags,
                    'summary' => $summary,
                ], $bookMediaDir);
                $filesToCleanupOnRollback[] = $previewPdfPath;

                $qualityStatus = count($savedImages) >= $targetImages ? 'media_complete' : 'media_incomplete';

                // 4. Cập nhật ảnh bìa và siêu dữ liệu mở rộng (gồm `media_directory` cố định)
                $extraBookFields = [];
                if ($savedImages !== []) {
                    $extraBookFields['cover_path'] = $savedImages[0]['image_path'];
                }
                if (Schema::hasColumn('books', 'source_provider')) {
                    $extraBookFields['publication_date'] = $raw['publication_date'] ?? null;
                    $extraBookFields['country_code'] = $raw['country_code'] ?? null;
                    $extraBookFields['source_provider'] = (string) ($raw['source_provider'] ?? 'unknown');
                    $extraBookFields['source_identifier'] = (string) ($raw['source_id'] ?? '');
                    $extraBookFields['import_metadata'] = [
                        'imported_via' => 'bookstore:books:auto-fill',
                        'imported_at' => now()->toIso8601String(),
                        'media_directory' => $bookMediaDir,
                        'quality_status' => $qualityStatus,
                        'ai_note' => $aiNote,
                        'warnings' => $warnings,
                        'images_saved_count' => count($savedImages),
                        'images_target' => $targetImages,
                        'preview_type' => 'original_book_introduction_pdf',
                        'inventory_note' => 'Tồn kho ban đầu = 0 (chưa nhập kho thực tế).',
                    ];
                }
                if ($extraBookFields !== []) {
                    $book->update($extraBookFields);
                }

                // 5. Đồng bộ thẻ mô tả dùng chung (`book_tags`)
                if ($assignedTags !== [] && Schema::hasTable('book_tags') && Schema::hasTable('book_tag')) {
                    $tagIds = [];
                    foreach ($assignedTags as $tagName) {
                        $normalizedTag = UnicodeText::normalizeString($tagName);
                        $tagSlug = Str::slug($normalizedTag, '-', 'vi');
                        if ($tagSlug === '') {
                            continue;
                        }
                        $tag = BookTag::query()->firstOrCreate(
                            ['slug' => $tagSlug],
                            ['name' => Str::limit($normalizedTag, 95, ''), 'is_active' => true],
                        );
                        $tagIds[] = $tag->id;
                    }
                    if ($tagIds !== []) {
                        $book->tags()->syncWithoutDetaching(array_values(array_unique($tagIds)));
                    }
                }

                // 6. Tạo 1 phiên bản Sách in vật lý tương ứng với SKU dễ đọc (`{slug}-mem`) & tồn kho = 0
                $sku = $this->identifiers->generateUniqueEditionSku($book, BookFormat::Printed, 'Bìa mềm', 'Bìa mềm tiêu chuẩn');
                $edition = $this->bookCatalogService->createEdition(
                    book: $book,
                    data: [
                        'format' => BookFormat::Printed->value,
                        'edition_label' => 'Bìa mềm tiêu chuẩn',
                        'sku' => $sku,
                        'isbn' => $isbn,
                        'price_vnd' => $pricing['price_vnd'],
                        'compare_at_price_vnd' => $pricing['compare_at_price_vnd'],
                        'page_count' => $raw['page_count'] ?? null,
                        'cover_type' => 'Bìa mềm',
                        'status' => EditionStatus::Active->value,
                    ],
                );

                // Cập nhật đường dẫn PDF giới thiệu & thông tin nguồn giá/tồn kho = 0
                $editionExtras = ['preview_file_path' => $previewPdfPath];
                if (Schema::hasColumn('book_editions', 'price_source')) {
                    $editionExtras['isbn_10'] = $isbn10;
                    $editionExtras['reference_price_vnd'] = $pricing['reference_price_vnd'];
                    $editionExtras['price_source'] = $pricing['price_source'];
                    $editionExtras['price_verification_status'] = $pricing['price_verification_status'];
                    $editionExtras['price_observed_at'] = $pricing['price_observed_at'];
                    $editionExtras['stock_quantity'] = 0;
                }
                $edition->update($editionExtras);

                // 7. Lưu thư viện ảnh (`book_images`) nếu bảng đã tồn tại
                if ($savedImages !== [] && Schema::hasTable('book_images')) {
                    foreach ($savedImages as $sortOrder => $img) {
                        BookImage::query()->firstOrCreate(
                            [
                                'book_id' => $book->id,
                                'content_hash' => $img['content_hash'],
                            ],
                            [
                                'book_edition_id' => $edition->id,
                                'image_path' => $img['image_path'],
                                'role' => $img['role'],
                                'alt_text' => $title,
                                'mime_type' => $img['mime_type'],
                                'width' => $img['width'],
                                'height' => $img['height'],
                                'size_bytes' => $img['size_bytes'],
                                'source_provider' => $img['source_provider'],
                                'source_url' => $img['source_url'],
                                'sort_order' => $sortOrder,
                            ],
                        );
                    }
                }

                // 8. Cổng kiểm định chất lượng sau khi ghi (Quality Gate)
                $this->verifyPersistedBook($book->refresh(), $edition->refresh(), count($savedImages));

                return [
                    'id' => $book->id,
                    'slug' => $book->slug,
                    'media_directory' => $bookMediaDir,
                    'quality_status' => $qualityStatus,
                    'admin_url' => route('admin.books.show', $book),
                    'title' => $book->title,
                    'authors' => $authors,
                    'publisher' => $publisherName,
                    'isbn' => $isbn,
                    'sku' => $sku,
                    'categories' => $assignedCategories,
                    'tags' => $assignedTags,
                    'price_vnd' => $pricing['price_vnd'],
                    'compare_at_price_vnd' => $pricing['compare_at_price_vnd'],
                    'price_source' => $pricing['price_source'],
                    'price_verification_status' => $pricing['price_verification_status'],
                    'images_saved' => count($savedImages),
                    'saved_image_paths' => array_column($savedImages, 'image_path'),
                    'rejected_images' => $rejectedImages,
                    'image_sources' => array_values(array_unique(array_filter(array_merge(
                        array_column($savedImages, 'source_provider'),
                        $crossSourceProviders,
                    )))),
                    'pdf_preview' => $previewPdfPath,
                    'stock_quantity' => 0,
                    'source_provider' => (string) ($raw['source_provider'] ?? 'unknown'),
                    'warnings' => $warnings,
                ];
            });
        } catch (Throwable $exception) {
            $this->mediaService->cleanupStoredFiles($filesToCleanupOnRollback);

            if ($exception->getMessage() === '__SKIP_INSUFFICIENT_IMAGES__') {
                return [
                    'skipped_insufficient_images' => true,
                    'valid_distinct_images' => $lastMediaStats['valid'],
                    'rejected_images' => $lastMediaStats['rejected'],
                ];
            }

            if ($exception->getMessage() === '__SKIP_NO_COVER__') {
                if ($minimumImages !== null) {
                    return [
                        'skipped_insufficient_images' => true,
                        'valid_distinct_images' => $lastMediaStats['valid'],
                        'rejected_images' => $lastMediaStats['rejected'],
                    ];
                }

                return null;
            }

            throw $exception;
        }
    }

    /**
     * Cổng kiểm định chất lượng sau khi ghi: xác minh bản ghi, chuẩn NFC, SKU, giá bán, ảnh thật và tệp PDF di động.
     *
     * @throws \RuntimeException
     */
    private function verifyPersistedBook(Book $book, BookEdition $edition, int $expectedImages): void
    {
        if (! UnicodeText::isCanonicalNfc($book->title)) {
            throw new \RuntimeException("Kiểm định thất bại: tên sách #{$book->id} chưa chuẩn Unicode NFC.");
        }

        if ($edition->price_vnd <= 0 || trim($edition->sku) === '') {
            throw new \RuntimeException("Kiểm định thất bại: phiên bản sách #{$edition->id} thiếu SKU hoặc giá bán hợp lệ.");
        }

        $publicDisk = Storage::disk('public');
        if (! $edition->preview_file_path || ! $publicDisk->exists($edition->preview_file_path)) {
            throw new \RuntimeException("Kiểm định thất bại: thiếu tệp PDF đọc thử cho sách #{$book->id}.");
        }

        if ($expectedImages > 0 && Schema::hasTable('book_images')) {
            if (! $book->cover_path || $book->coverUrl() === null) {
                throw new \RuntimeException("Kiểm định thất bại: sách #{$book->id} chưa gắn cover_path hoặc URL ảnh bìa chính hợp lệ.");
            }
            $dbImages = BookImage::query()->where('book_id', $book->id)->get();
            if ($dbImages->count() !== $expectedImages) {
                throw new \RuntimeException("Kiểm định thất bại: số bản ghi ảnh không khớp ({$dbImages->count()} vs {$expectedImages}).");
            }
            foreach ($dbImages as $img) {
                if (str_contains($img->image_path, ':') || str_starts_with($img->image_path, '/') || ! $publicDisk->exists($img->image_path)) {
                    throw new \RuntimeException("Kiểm định thất bại: tệp ảnh không tồn tại hoặc không di động ({$img->image_path}).");
                }
                $bytes = (string) $publicDisk->get($img->image_path);
                if ($bytes === '' || ! is_array(@getimagesizefromstring($bytes))) {
                    throw new \RuntimeException("Kiểm định thất bại: tệp ảnh bị lỗi hoặc không đọc được kích thước ({$img->image_path}).");
                }
            }
        }
    }

    /**
     * Làm giàu mô tả tiếng Việt ngắn & khớp thẻ liên quan (dùng Gemini khi khả dụng, fallback an toàn khi lỗi).
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $qDef
     * @return array{summary: string, description: string, tags: list<string>, ai_note: ?string, warnings: list<string>, disable_further_gemini: bool}
     */
    private function enrichCandidateMetadata(array $raw, array $qDef, bool $skipGemini): array
    {
        $title = UnicodeText::normalizeString((string) ($raw['title'] ?? ''));
        $authors = implode(', ', UnicodeText::normalizeList((array) ($raw['authors'] ?? [])));
        $rawDesc = UnicodeText::normalizeString((string) ($raw['description'] ?? ''));
        $lang = strtolower(trim((string) ($raw['language'] ?? 'vi')));
        $isEnglishBook = $lang === 'en';
        $poolTags = (array) ($qDef['candidate_tags'] ?? []);
        $warnings = [];

        if ($isEnglishBook) {
            // Bảo toàn nguyên văn mô tả tiếng Anh gốc; không bịa bản dịch thay thế mô tả gốc
            $fallbackSummary = $rawDesc !== ''
                ? Str::limit($rawDesc, 260)
                : "\"{$title}\" by {$authors}.";
            $fallbackDesc = $rawDesc !== '' ? $rawDesc : $fallbackSummary;
        } else {
            $fallbackSummary = $rawDesc !== ''
                ? Str::limit($rawDesc, 260)
                : "Tác phẩm \"{$title}\" của tác giả {$authors}, thuộc nhóm danh mục {$qDef['parent_name']}.";
            $fallbackDesc = $rawDesc !== '' ? $rawDesc : $fallbackSummary;
        }

        // Khớp thẻ bảo thủ dựa trên bằng chứng từ khóa (không gán bừa tất cả thẻ)
        $haystack = Str::lower($title.' '.$rawDesc.' '.implode(' ', (array) ($raw['categories'] ?? [])));
        $matchedTags = [];
        foreach ($poolTags as $tagName) {
            if (str_contains($haystack, Str::lower($tagName))) {
                $matchedTags[] = $tagName;
            }
        }
        if ($matchedTags === [] && $poolTags !== []) {
            $matchedTags = [reset($poolTags)];
        }

        if ($skipGemini) {
            return [
                'summary' => $fallbackSummary,
                'description' => $fallbackDesc,
                'tags' => array_values(array_unique($matchedTags)),
                'ai_note' => 'Bỏ qua làm giàu Gemini (--without-ai hoặc đang tạm ngưng).',
                'warnings' => $warnings,
                'disable_further_gemini' => false,
            ];
        }

        $prompt = $isEnglishBook
            ? 'Write a brief Vietnamese marketing summary (1-2 sentences, do NOT translate the English book title or invent plot details) and pick up to 3 Vietnamese tags from allowed_tags for this English book: '
                .json_encode([
                    'title' => $title,
                    'authors' => $authors,
                    'category' => $qDef['child_name'] ?: $qDef['parent_name'],
                    'existing_description' => Str::limit($rawDesc, 350),
                    'allowed_tags' => $poolTags,
                ], JSON_UNESCAPED_UNICODE)
                .'. Return JSON: {"summary":"1-2 Vietnamese sentences","tags":["max 3 tags from allowed_tags"]}.'
            : 'Viết giới thiệu ngắn gốc bằng tiếng Việt (không bịa đặt tình tiết, không sao chép nguyên văn) cho sách: '
                .json_encode([
                    'title' => $title,
                    'authors' => $authors,
                    'category' => $qDef['child_name'] ?: $qDef['parent_name'],
                    'existing_description' => Str::limit($rawDesc, 350),
                    'allowed_tags' => $poolTags,
                ], JSON_UNESCAPED_UNICODE)
                .'. Trả về JSON: {"summary":"1-2 câu","description":"3-4 câu","tags":["tối đa 3 thẻ từ allowed_tags"]}.';

        try {
            $result = $this->geminiRouter->generate(
                task: AiTaskType::CatalogEnrichment,
                prompt: $prompt,
                jsonSchema: null,
                options: [
                    'max_output_tokens' => 512,
                    'temperature' => 0.25,
                    'max_retries' => 0,
                    'max_fallbacks' => 2,
                    'max_total_duration_seconds' => 15,
                ],
            );

            $json = $result->json ?? [];
            $aiSummary = is_string($json['summary'] ?? null) && trim($json['summary']) !== ''
                ? UnicodeText::normalizeString($json['summary'])
                : $fallbackSummary;

            // Đối với sách tiếng Anh có mô tả gốc: giữ nguyên mô tả tiếng Anh gốc đã xác thực
            $aiDesc = $isEnglishBook
                ? ($rawDesc !== '' ? $rawDesc : $aiSummary)
                : (is_string($json['description'] ?? null) && trim($json['description']) !== ''
                    ? UnicodeText::normalizeString($json['description'])
                    : $fallbackDesc);

            $aiTags = is_array($json['tags'] ?? null)
                ? array_values(array_intersect(array_map('strval', $json['tags']), $poolTags))
                : $matchedTags;

            return [
                'summary' => $aiSummary,
                'description' => $aiDesc,
                'tags' => $aiTags !== [] ? array_slice(array_values(array_unique($aiTags)), 0, 4) : $matchedTags,
                'ai_note' => "Đã làm giàu bởi {$result->actualModel}",
                'warnings' => $warnings,
                'disable_further_gemini' => false,
            ];
        } catch (AiProviderException $exception) {
            $warnings[] = 'Gemini tạm không khả dụng ('.$exception->category->value.'); đã dùng mô tả thư mục bảo thủ.';

            return [
                'summary' => $fallbackSummary,
                'description' => $fallbackDesc,
                'tags' => array_values(array_unique($matchedTags)),
                'ai_note' => 'Fallback mô tả bảo thủ do Gemini lỗi: '.$exception->category->value,
                'warnings' => $warnings,
                'disable_further_gemini' => true,
            ];
        }
    }

    /**
     * Loại bỏ các tiêu đề danh mục chung chung (không phải tên tác phẩm sách đơn lẻ) khi thiếu ISBN xác thực.
     */
    private function isGenericCategoryHeading(string $title, ?string $isbn): bool
    {
        $slug = Str::slug(UnicodeText::normalizeString($title), '-', 'vi');
        if ($slug === '' || mb_strlen($title) < 2) {
            return true;
        }

        $genericHeadings = [
            'tieu-thuyet-viet-nam',
            'van-hoc-viet-nam',
            'van-hoc',
            'tieu-thuyet',
            'truyen-ngan',
            'kinh-te-hoc',
            'kinh-te',
            'khoa-hoc',
            'lich-su',
            'thieu-nhi',
            'cong-nghe-thong-tin',
            'fiction',
            'literature',
            'history',
            'science',
            'economics',
            'programming',
            'books',
            'novels',
        ];

        if (in_array($slug, $genericHeadings, true) && $isbn === null) {
            return true;
        }

        return false;
    }

    /**
     * Xây dựng danh sách truy vấn tìm kiếm sách theo cây danh mục (hỗ trợ đa ngôn ngữ `all`, `vi`, `en`).
     *
     * @return list<array{query: string, language: string, parent_name: string, parent_slug: string, child_name: string, candidate_tags: list<string>}>
     */
    private function buildDiscoveryQueries(?string $categoryFilter, string $languageFilter = 'all'): array
    {
        $template = CatalogTaxonomyGeneratorService::deterministicTemplate();
        $queries = [];

        foreach ($template as $parent) {
            $parentSlug = Str::slug($parent['name'], '-', 'vi');
            foreach ($parent['children'] as $child) {
                $childSlug = Str::slug($child['name'], '-', 'vi');
                if ($categoryFilter !== null && $categoryFilter !== $parentSlug && $categoryFilter !== $childSlug) {
                    continue;
                }

                foreach ($child['search_queries'] as $q) {
                    $isEnglish = preg_match('/^[A-Za-z0-9\s\-&]+$/', $q) === 1;
                    $queryLang = $isEnglish ? 'en' : 'vi';
                    if ($languageFilter !== 'all' && $languageFilter !== $queryLang) {
                        continue;
                    }

                    $queries[] = [
                        'query' => $q,
                        'language' => $queryLang,
                        'parent_name' => $parent['name'],
                        'parent_slug' => $parentSlug,
                        'child_name' => $child['name'],
                        'candidate_tags' => $child['tags'],
                    ];
                }
            }
        }

        return $queries;
    }

    /**
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function loadExistingCatalogKeys(): array
    {
        $isbns = [];
        $slugs = [];

        if (Schema::hasTable('book_editions')) {
            foreach (BookEdition::query()->whereNotNull('isbn')->pluck('isbn') as $isbn) {
                $clean = preg_replace('/[^0-9Xx]/', '', (string) $isbn) ?? '';
                if ($clean !== '') {
                    $isbns[$clean] = true;
                }
            }
        }

        if (Schema::hasTable('books')) {
            foreach (Book::query()->pluck('slug') as $slug) {
                $slugs[(string) $slug] = true;
            }
        }

        return [$isbns, $slugs];
    }

    private function findOrCreateCategory(string $name, ?int $parentId): BookCategory
    {
        $slug = Str::slug(trim($name));
        $existing = BookCategory::query()->where('slug', $slug)->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createCategory([
            'name' => Str::limit(trim($name), 145, ''),
            'slug' => $slug,
            'parent_id' => $parentId,
            'is_active' => true,
            'sort_order' => 50,
        ]);
    }

    private function findOrCreateAuthor(string $name): Author
    {
        $slug = Str::slug(trim($name));
        $existing = Author::query()->where('slug', $slug)->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createAuthor(['name' => Str::limit(trim($name), 145, '')]);
    }

    private function findOrCreatePublisher(string $name): Publisher
    {
        $slug = Str::slug(trim($name));
        $existing = Publisher::query()->where('slug', $slug)->first();
        if ($existing !== null) {
            return $existing;
        }

        return $this->taxonomyService->createPublisher(['name' => Str::limit(trim($name), 145, '')]);
    }

    private function generateUniqueSku(int $bookId): string
    {
        $base = 'BK-'.str_pad((string) $bookId, 5, '0', STR_PAD_LEFT).'-PRINT';
        $candidate = $base;
        $suffix = 2;

        while (BookEdition::query()->where('sku', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }

    private function checkpointPath(): string
    {
        return storage_path('app/private/catalog_imports/autofill_checkpoint.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadCheckpoint(): ?array
    {
        $path = $this->checkpointPath();
        if (! file_exists($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function saveCheckpoint(int $nextQueryIndex, int $totalQueries, int $lastImportedCount): void
    {
        $path = $this->checkpointPath();
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, json_encode([
            'updated_at' => now()->toIso8601String(),
            'next_query_index' => $nextQueryIndex,
            'total_queries' => $totalQueries,
            'last_imported_count' => $lastImportedCount,
        ], JSON_PRETTY_PRINT));
    }
}

