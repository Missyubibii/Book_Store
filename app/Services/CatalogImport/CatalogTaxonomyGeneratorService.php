<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use App\Enums\AiTaskType;
use App\Enums\BookStatus;
use App\Models\BookCategory;
use App\Models\BookTag;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use App\Services\Catalog\CatalogTaxonomyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Dịch vụ xây dựng, xác thực và đối chiếu Cấu trúc Danh mục Sách (Cha -> Con -> Thẻ mô tả dùng chung)
 * trước khi thực hiện thu thập và nhập sách.
 *
 * Luồng xử lý:
 * `bookstore:ai:taxonomy-generate --dry-run` hoặc `CatalogStructureController::generate`
 * -> CatalogTaxonomyGeneratorService::generateProposal()
 * -> Khởi tạo cấu trúc chuẩn tất định (5 cha × 5 con = 25 danh mục con, >= 125 liên kết danh mục-thẻ)
 * -> (Tùy chọn) Nhờ Gemini rà soát đồng nghĩa/bổ sung qua `GeminiModelRouter` (lỗi 503 không chặn quy trình)
 * -> Phát hiện trùng lặp với CSDL hiện có & kiểm tra không vòng lặp -> Ghi tệp Manifest JSON xem trước.
 */
class CatalogTaxonomyGeneratorService
{
    public const DEFAULT_BOOK_TARGET = 10;

    public function __construct(
        private readonly CatalogTaxonomyService $taxonomyService,
        private readonly GeminiModelRouter $geminiRouter,
    ) {}

    /**
     * Bản đồ đồng nghĩa chuẩn hóa tiếng Việt/Anh để tránh tạo danh mục hoặc thẻ trùng ý nghĩa.
     *
     * @return array<string, string>
     */
    public static function synonymMap(): array
    {
        return [
            'it' => 'cong-nghe-thong-tin',
            'cntt' => 'cong-nghe-thong-tin',
            'business' => 'kinh-te',
            'kinh-doanh' => 'quan-tri-kinh-doanh',
            'tieu-thuyet-tinh-cam' => 'tinh-cam',
            'lang-man' => 'tinh-cam',
            'trinh-tham' => 'bi-an',
            'phieu-luu-mao-hiem' => 'phieu-luu',
            'self-help' => 'ky-nang-mem',
            'children' => 'thieu-nhi',
        ];
    }

    /**
     * Khuôn mẫu cấu trúc danh mục hiệu sách chuẩn (5 danh mục cha × 5 danh mục con = 25 con, 125 liên kết danh mục-thẻ).
     *
     * Luôn khả dụng ngay cả khi Gemini gặp lỗi 503 hoặc chưa cấu hình khóa API.
     *
     * @return list<array{
     *     name: string,
     *     description: string,
     *     children: list<array{name: string, description: string, search_queries: list<string>, tags: list<string>}>
     * }>
     */
    public static function deterministicTemplate(): array
    {
        return [
            [
                'name' => 'Văn học',
                'description' => 'Tác phẩm văn học Việt Nam và thế giới giàu giá trị nhân văn, nghệ thuật.',
                'children' => [
                    [
                        'name' => 'Tiểu thuyết',
                        'description' => 'Tiểu thuyết hiện đại, tình cảm, tâm lý xã hội trong và ngoài nước.',
                        'search_queries' => ['tiểu thuyết Việt Nam', 'Nguyễn Nhật Ánh tiểu thuyết'],
                        'tags' => ['Tình cảm', 'Chính kịch', 'Tâm lý', 'Trưởng thành', 'Nhân văn'],
                    ],
                    [
                        'name' => 'Truyện ngắn',
                        'description' => 'Tuyển tập truyện ngắn và tản văn súc tích, giàu cảm xúc.',
                        'search_queries' => ['truyện ngắn Việt Nam', 'tản văn Việt Nam'],
                        'tags' => ['Tình cảm', 'Nhân văn', 'Gia đình', 'Hài hước', 'Tâm lý'],
                    ],
                    [
                        'name' => 'Truyện trinh thám',
                        'description' => 'Tác phẩm phá án, suy luận logic và những câu chuyện bí ẩn hồi hộp.',
                        'search_queries' => ['truyện trinh thám', 'mystery detective novel'],
                        'tags' => ['Bí ẩn', 'Tâm lý', 'Chính kịch', 'Phiêu lưu', 'Phân tích'],
                    ],
                    [
                        'name' => 'Văn học kinh điển',
                        'description' => 'Các kiệt tác vượt thời gian của nền văn học Việt Nam và nhân loại.',
                        'search_queries' => ['văn học kinh điển Việt Nam', 'classic literature'],
                        'tags' => ['Kinh điển', 'Lịch sử', 'Nhân văn', 'Chính kịch', 'Tâm lý'],
                    ],
                    [
                        'name' => 'Văn học thiếu nhi',
                        'description' => 'Truyện dài và truyện kể nuôi dưỡng tâm hồn trẻ thơ và tuổi mới lớn.',
                        'search_queries' => ['văn học thiếu nhi Việt Nam', 'Đoàn Giỏi Tô Hoài'],
                        'tags' => ['Trưởng thành', 'Phiêu lưu', 'Gia đình', 'Hài hước', 'Giả tưởng'],
                    ],
                ],
            ],
            [
                'name' => 'Kinh tế',
                'description' => 'Kiến thức quản trị doanh nghiệp, tài chính, khởi nghiệp và thị trường.',
                'children' => [
                    [
                        'name' => 'Quản trị kinh doanh',
                        'description' => 'Điều hành tổ chức, lãnh đạo đội ngũ và vận hành doanh nghiệp hiệu quả.',
                        'search_queries' => ['quản trị kinh doanh', 'business management'],
                        'tags' => ['Quản lý', 'Chiến lược', 'Thực hành', 'Phân tích', 'Kỹ năng mềm'],
                    ],
                    [
                        'name' => 'Tài chính & Đầu tư',
                        'description' => 'Quản lý tài chính cá nhân, doanh nghiệp và tư duy đầu tư dài hạn.',
                        'search_queries' => ['tài chính cá nhân đầu tư', 'personal finance investing'],
                        'tags' => ['Phân tích', 'Chiến lược', 'Thực hành', 'Tư duy phản biện', 'Cơ bản'],
                    ],
                    [
                        'name' => 'Khởi nghiệp',
                        'description' => 'Xây dựng mô hình kinh doanh, gọi vốn và phát triển sản phẩm từ con số không.',
                        'search_queries' => ['khởi nghiệp đổi mới', 'startup entrepreneurship'],
                        'tags' => ['Đổi mới sáng tạo', 'Chiến lược', 'Truyền cảm hứng', 'Thực hành', 'Quản lý'],
                    ],
                    [
                        'name' => 'Marketing & Bán hàng',
                        'description' => 'Chiến lược thương hiệu, tiếp thị số và kỹ năng chăm sóc khách hàng.',
                        'search_queries' => ['marketing bán hàng', 'digital marketing strategy'],
                        'tags' => ['Chiến lược', 'Tâm lý', 'Đổi mới sáng tạo', 'Thực hành', 'Kỹ năng mềm'],
                    ],
                    [
                        'name' => 'Kinh tế học',
                        'description' => 'Kinh tế vi mô, vĩ mô, lịch sử kinh tế và các quy luật thị trường.',
                        'search_queries' => ['kinh tế học cơ bản', 'economics principles'],
                        'tags' => ['Phân tích', 'Lịch sử', 'Tư duy phản biện', 'Nghiên cứu', 'Kinh điển'],
                    ],
                ],
            ],
            [
                'name' => 'Công nghệ thông tin',
                'description' => 'Lập trình, kiến trúc phần mềm, dữ liệu, trí tuệ nhân tạo và bảo mật.',
                'children' => [
                    [
                        'name' => 'Lập trình & Phát triển phần mềm',
                        'description' => 'Kỹ thuật viết mã sạch, ngôn ngữ lập trình và quy trình xây dựng phần mềm.',
                        'search_queries' => ['lập trình phần mềm', 'Clean Code programming'],
                        'tags' => ['Thực hành', 'Cơ bản', 'Nâng cao', 'Hệ thống', 'Tư duy phản biện'],
                    ],
                    [
                        'name' => 'Kiến trúc hệ thống',
                        'description' => 'Thiết kế hệ thống phân tán, cơ sở dữ liệu và mẫu kiến trúc bền vững.',
                        'search_queries' => ['software architecture design', 'system design database'],
                        'tags' => ['Hệ thống', 'Nâng cao', 'Chiến lược', 'Phân tích', 'Thực hành'],
                    ],
                    [
                        'name' => 'Trí tuệ nhân tạo & Dữ liệu',
                        'description' => 'Học máy, khoa học dữ liệu và ứng dụng AI trong doanh nghiệp.',
                        'search_queries' => ['trí tuệ nhân tạo dữ liệu', 'machine learning data science'],
                        'tags' => ['Dữ liệu', 'Đổi mới sáng tạo', 'Nghiên cứu', 'Phân tích', 'Nâng cao'],
                    ],
                    [
                        'name' => 'An toàn thông tin',
                        'description' => 'Bảo mật ứng dụng web, quản trị rủi ro và phòng chống tấn công mạng.',
                        'search_queries' => ['an toàn thông tin bảo mật', 'cybersecurity web security'],
                        'tags' => ['Hệ thống', 'Phân tích', 'Thực hành', 'Nâng cao', 'Bí ẩn'],
                    ],
                    [
                        'name' => 'Thiết kế sản phẩm số',
                        'description' => 'Thiết kế trải nghiệm người dùng (UI/UX), tư duy thiết kế và quản lý sản phẩm.',
                        'search_queries' => ['thiết kế UI UX sản phẩm', 'product design UX'],
                        'tags' => ['Đổi mới sáng tạo', 'Tâm lý', 'Thực hành', 'Tương tác', 'Kỹ năng mềm'],
                    ],
                ],
            ],
            [
                'name' => 'Khoa học',
                'description' => 'Khám phá tri thức khoa học tự nhiên, xã hội, tâm lý và lịch sử nhân loại.',
                'children' => [
                    [
                        'name' => 'Khoa học phổ thông',
                        'description' => 'Giải thích các hiện tượng khoa học hiện đại bằng ngôn ngữ gần gũi, dễ hiểu.',
                        'search_queries' => ['khoa học phổ thông', 'popular science Sapiens'],
                        'tags' => ['Giáo dục', 'Thiên nhiên', 'Tư duy phản biện', 'Cơ bản', 'Truyền cảm hứng'],
                    ],
                    [
                        'name' => 'Vật lý & Thiên văn',
                        'description' => 'Vũ trụ học, vật lý lượng tử và hành trình chinh phục không gian.',
                        'search_queries' => ['vật lý thiên văn vũ trụ', 'astrophysics physics cosmos'],
                        'tags' => ['Nghiên cứu', 'Thiên nhiên', 'Bí ẩn', 'Giáo dục', 'Nâng cao'],
                    ],
                    [
                        'name' => 'Sinh học & Y học',
                        'description' => 'Sinh học tiến hóa, di truyền học, sức khỏe và y học thường thức.',
                        'search_queries' => ['sinh học y học sức khỏe', 'biology medicine genetics'],
                        'tags' => ['Thiên nhiên', 'Nghiên cứu', 'Giáo dục', 'Thực hành', 'Phân tích'],
                    ],
                    [
                        'name' => 'Tâm lý học',
                        'description' => 'Hành vi con người, cảm xúc, thói quen và nghệ thuật thấu hiểu bản thân.',
                        'search_queries' => ['tâm lý học hành vi', 'Atomic Habits psychology'],
                        'tags' => ['Tâm lý', 'Kỹ năng mềm', 'Tư duy phản biện', 'Trưởng thành', 'Nhân văn'],
                    ],
                    [
                        'name' => 'Lịch sử khoa học',
                        'description' => 'Các phát minh vĩ đại, tiểu sử nhà khoa học và tiến trình lịch sử tri thức.',
                        'search_queries' => ['lịch sử Việt Nam lịch sử khoa học', 'history of science'],
                        'tags' => ['Lịch sử', 'Giáo dục', 'Truyền cảm hứng', 'Kinh điển', 'Nghiên cứu'],
                    ],
                ],
            ],
            [
                'name' => 'Thiếu nhi',
                'description' => 'Sách tranh, truyện cổ tích, kỹ năng và khám phá thế giới dành cho trẻ em.',
                'children' => [
                    [
                        'name' => 'Truyện tranh & Minh họa',
                        'description' => 'Ấn phẩm minh họa sinh động giúp trẻ yêu thích đọc sách từ sớm.',
                        'search_queries' => ['truyện tranh thiếu nhi Việt Nam', 'children picture book'],
                        'tags' => ['Hài hước', 'Giả tưởng', 'Tương tác', 'Gia đình', 'Cơ bản'],
                    ],
                    [
                        'name' => 'Kỹ năng cho trẻ',
                        'description' => 'Rèn luyện thói quen tốt, giao tiếp, tự lập và quản lý cảm xúc cho trẻ.',
                        'search_queries' => ['kỹ năng sống cho trẻ em', 'kids life skills'],
                        'tags' => ['Giáo dục', 'Kỹ năng mềm', 'Trưởng thành', 'Gia đình', 'Thực hành'],
                    ],
                    [
                        'name' => 'Khám phá thế giới',
                        'description' => 'Bách khoa thư mini về động vật, địa lý, văn hóa và thiên nhiên quanh em.',
                        'search_queries' => ['khám phá thế giới thiếu nhi', 'children encyclopedia nature'],
                        'tags' => ['Thiên nhiên', 'Phiêu lưu', 'Giáo dục', 'Tương tác', 'Cơ bản'],
                    ],
                    [
                        'name' => 'Cổ tích & Thần thoại',
                        'description' => 'Kho tàng truyện cổ tích Việt Nam, thần thoại thế giới và truyện ngụ ngôn.',
                        'search_queries' => ['truyện cổ tích Việt Nam', 'fairy tales mythology children'],
                        'tags' => ['Giả tưởng', 'Lịch sử', 'Kinh điển', 'Nhân văn', 'Phiêu lưu'],
                    ],
                    [
                        'name' => 'Khoa học vui',
                        'description' => 'Thí nghiệm đơn giản, câu đố tư duy và kiến thức STEM gần gũi cho trẻ.',
                        'search_queries' => ['khoa học vui thiếu nhi', 'fun science STEM kids'],
                        'tags' => ['Giáo dục', 'Tương tác', 'Hài hước', 'Thực hành', 'Đổi mới sáng tạo'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Tạo tệp đề xuất cấu trúc danh mục (dry-run, không ghi trực tiếp vào CSDL).
     *
     * @param  array{enable_gemini?: bool}  $options
     * @return array<string, mixed>
     */
    public function generateProposal(array $options = []): array
    {
        $enableGemini = (bool) ($options['enable_gemini'] ?? false);
        $manifestId = 'taxonomy_proposal_'.date('Ymd_His').'_'.Str::lower(Str::random(4));

        $existingCategorySlugs = Schema::hasTable('book_categories')
            ? BookCategory::query()->pluck('slug')->map(static fn ($s): string => (string) $s)->all()
            : [];
        $existingTagSlugs = Schema::hasTable('book_tags')
            ? BookTag::query()->pluck('slug')->map(static fn ($s): string => (string) $s)->all()
            : [];

        $existingCatSet = array_fill_keys($existingCategorySlugs, true);
        $existingTagSet = array_fill_keys($existingTagSlugs, true);

        $template = self::deterministicTemplate();
        $parents = [];
        $distinctTags = [];
        $duplicateWarnings = [];
        $childCount = 0;
        $categoryTagAssociations = 0;

        foreach ($template as $parentIdx => $parentDef) {
            $parentSlug = $this->canonicalSlug($parentDef['name']);
            $parentExists = isset($existingCatSet[$parentSlug]);

            if ($parentExists) {
                $duplicateWarnings[] = "Danh mục cha \"{$parentDef['name']}\" ({$parentSlug}) đã tồn tại trong CSDL — sẽ tái sử dụng thay vì tạo trùng.";
            }

            $childrenOut = [];
            foreach ($parentDef['children'] as $childIdx => $childDef) {
                $childSlug = $this->canonicalSlug($childDef['name']);
                $childExists = isset($existingCatSet[$childSlug]);
                $childCount++;

                if ($childSlug === $parentSlug) {
                    throw new RuntimeException("Phát hiện vòng lặp danh mục cha-con trùng slug: {$childSlug}");
                }

                if ($childExists) {
                    $duplicateWarnings[] = "Danh mục con \"{$childDef['name']}\" ({$childSlug}) đã tồn tại trong CSDL — sẽ cập nhật liên kết cha/thẻ.";
                }

                $normalizedTags = [];
                foreach ($childDef['tags'] as $tagName) {
                    $tagSlug = $this->canonicalSlug($tagName);
                    if (in_array($tagSlug, array_column($normalizedTags, 'slug'), true)) {
                        continue;
                    }

                    $normalizedTags[] = [
                        'name' => trim($tagName),
                        'slug' => $tagSlug,
                    ];

                    if (! isset($distinctTags[$tagSlug])) {
                        $distinctTags[$tagSlug] = [
                            'name' => trim($tagName),
                            'slug' => $tagSlug,
                            'exists_in_db' => isset($existingTagSet[$tagSlug]),
                            'mapped_categories_count' => 0,
                        ];
                    }
                    $distinctTags[$tagSlug]['mapped_categories_count']++;
                    $categoryTagAssociations++;
                }

                $childrenOut[] = [
                    'name' => trim($childDef['name']),
                    'slug' => $childSlug,
                    'parent_slug' => $parentSlug,
                    'description' => $childDef['description'],
                    'sort_order' => ($parentIdx + 1) * 10 + ($childIdx + 1),
                    'exists_in_db' => $childExists,
                    'target_books' => self::DEFAULT_BOOK_TARGET,
                    'search_queries' => $childDef['search_queries'],
                    'tags' => $normalizedTags,
                ];
            }

            $parents[] = [
                'name' => trim($parentDef['name']),
                'slug' => $parentSlug,
                'description' => $parentDef['description'],
                'sort_order' => $parentIdx + 1,
                'exists_in_db' => $parentExists,
                'children' => $childrenOut,
            ];
        }

        // Rà soát tùy chọn bằng Gemini (khi bật và Gemini khả dụng; lỗi 503 không bao giờ chặn quy trình)
        $aiReview = [
            'enabled' => $enableGemini,
            'status' => $enableGemini ? 'pending' : 'skipped',
            'model_used' => null,
            'notes' => null,
        ];

        if ($enableGemini) {
            $aiReview = $this->runOptionalGeminiReview($parents, array_values($distinctTags));
        }

        $manifest = [
            'manifest_id' => $manifestId,
            'generated_at' => now()->toIso8601String(),
            'mode' => 'dry_run',
            'summary' => [
                'parent_categories' => count($parents),
                'child_categories' => $childCount,
                'distinct_tags' => count($distinctTags),
                'category_tag_associations' => $categoryTagAssociations,
                'target_books_per_child' => self::DEFAULT_BOOK_TARGET,
                'duplicate_warnings' => count($duplicateWarnings),
            ],
            'ai_review' => $aiReview,
            'duplicate_warnings' => $duplicateWarnings,
            'parents' => $parents,
            'tags' => array_values($distinctTags),
        ];

        $path = $this->saveTaxonomyManifest($manifest);
        $manifest['manifest_path'] = $path;

        return $manifest;
    }

    /**
     * Nhập có kiểm soát một tệp đề xuất cấu trúc danh mục vào CSDL (giao dịch nguyên tử, idempotent).
     *
     * @return array{
     *     manifest_id: string,
     *     parents_created: int,
     *     children_created: int,
     *     tags_created: int,
     *     associations_synced: int
     * }
     */
    public function importTaxonomyManifest(string $manifestIdOrPath): array
    {
        if (! Schema::hasTable('book_tags') || ! Schema::hasTable('book_category_tag')) {
            throw new RuntimeException('Bảng `book_tags` và `book_category_tag` chưa được tạo trong cơ sở dữ liệu. Vui lòng phê duyệt chạy migration 2026_11_19_100003_create_book_tags_tables.php trước.');
        }

        $manifest = $this->loadTaxonomyManifest($manifestIdOrPath);

        return DB::transaction(function () use ($manifest): array {
            $parentsCreated = 0;
            $childrenCreated = 0;
            $tagsCreated = 0;
            $associationsSynced = 0;

            // 1. Khởi tạo hoặc khớp danh mục thẻ dùng chung (`book_tags`)
            $tagIdsBySlug = [];
            foreach ((array) ($manifest['tags'] ?? []) as $tagDef) {
                $slug = (string) $tagDef['slug'];
                $tag = BookTag::query()->where('slug', $slug)->first();
                if ($tag === null) {
                    $tag = BookTag::query()->create([
                        'name' => (string) $tagDef['name'],
                        'slug' => $slug,
                        'is_active' => true,
                    ]);
                    $tagsCreated++;
                }
                $tagIdsBySlug[$slug] = $tag->id;
            }

            // 2. Khởi tạo hoặc khớp cây danh mục cha -> con và ánh xạ danh mục con -> thẻ
            foreach ((array) ($manifest['parents'] ?? []) as $parentDef) {
                $parentSlug = (string) $parentDef['slug'];
                $parent = BookCategory::query()->where('slug', $parentSlug)->first();
                if ($parent === null) {
                    $parent = $this->taxonomyService->createCategory([
                        'name' => (string) $parentDef['name'],
                        'slug' => $parentSlug,
                        'parent_id' => null,
                        'description' => $parentDef['description'] ?? null,
                        'sort_order' => (int) ($parentDef['sort_order'] ?? 0),
                        'is_active' => true,
                    ]);
                    $parentsCreated++;
                }

                foreach ((array) ($parentDef['children'] ?? []) as $childDef) {
                    $childSlug = (string) $childDef['slug'];
                    $child = BookCategory::query()->where('slug', $childSlug)->first();
                    if ($child === null) {
                        $child = $this->taxonomyService->createCategory([
                            'name' => (string) $childDef['name'],
                            'slug' => $childSlug,
                            'parent_id' => $parent->id,
                            'description' => $childDef['description'] ?? null,
                            'sort_order' => (int) ($childDef['sort_order'] ?? 0),
                            'is_active' => true,
                        ]);
                        $childrenCreated++;
                    } elseif ($child->parent_id === null && $child->id !== $parent->id) {
                        $this->taxonomyService->updateCategory($child, [
                            'name' => $child->name,
                            'slug' => $child->slug,
                            'parent_id' => $parent->id,
                            'description' => $child->description,
                            'sort_order' => $child->sort_order,
                            'is_active' => $child->is_active,
                        ]);
                    }

                    $childTagIds = [];
                    foreach ((array) ($childDef['tags'] ?? []) as $tagRef) {
                        $tagSlug = (string) $tagRef['slug'];
                        if (isset($tagIdsBySlug[$tagSlug])) {
                            $childTagIds[] = $tagIdsBySlug[$tagSlug];
                        }
                    }

                    if ($childTagIds !== []) {
                        $child->tags()->syncWithoutDetaching($childTagIds);
                        $associationsSynced += count($childTagIds);
                    }
                }
            }

            return [
                'manifest_id' => (string) $manifest['manifest_id'],
                'parents_created' => $parentsCreated,
                'children_created' => $childrenCreated,
                'tags_created' => $tagsCreated,
                'associations_synced' => $associationsSynced,
            ];
        });
    }

    /**
     * Tính toán bảng độ phủ dữ liệu thực tế cho từng danh mục cha, danh mục con và thẻ mô tả.
     *
     * Quy tắc đếm chính xác:
     * - Sử dụng `DISTINCT book_id` để tuyệt đối không đếm trùng cùng một cuốn sách trong cùng một danh mục hay một thẻ.
     *
     * @return array{
     *     has_tags_table: bool,
     *     target_per_node: int,
     *     parents: list<array<string, mixed>>,
     *     tags: list<array<string, mixed>>
     * }
     */
    public function coverageSummary(int $targetPerNode = self::DEFAULT_BOOK_TARGET): array
    {
        $hasTagsTable = Schema::hasTable('book_tags') && Schema::hasTable('book_tag') && Schema::hasTable('book_category_tag');
        $parentsOut = [];

        if (Schema::hasTable('book_categories')) {
            $parentCategories = BookCategory::query()
                ->whereNull('parent_id')
                ->with(['children' => static fn ($q) => $q->orderBy('sort_order')->orderBy('name')])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get();

            foreach ($parentCategories as $parent) {
                $childIds = $parent->children->pluck('id')->all();
                $allBranchCategoryIds = array_merge([$parent->id], $childIds);

                // Đếm DISTINCT sách thuộc danh mục cha hoặc bất kỳ danh mục con nào của nó
                $parentStats = $this->distinctBookStatsForCategories($allBranchCategoryIds);

                $childrenStats = [];
                foreach ($parent->children as $child) {
                    $cStats = $this->distinctBookStatsForCategories([$child->id]);
                    $childTags = $hasTagsTable ? $child->tags()->pluck('name')->all() : [];

                    $childrenStats[] = [
                        'id' => $child->id,
                        'name' => $child->name,
                        'slug' => $child->slug,
                        'distinct_books' => $cStats['total'],
                        'published_books' => $cStats['published'],
                        'draft_books' => $cStats['draft'],
                        'target_books' => $targetPerNode,
                        'remaining_gap' => max(0, $targetPerNode - $cStats['total']),
                        'tags' => $childTags,
                    ];
                }

                $parentsOut[] = [
                    'id' => $parent->id,
                    'name' => $parent->name,
                    'slug' => $parent->slug,
                    'distinct_books' => $parentStats['total'],
                    'published_books' => $parentStats['published'],
                    'draft_books' => $parentStats['draft'],
                    'target_books' => $targetPerNode * max(1, count($childrenStats)),
                    'remaining_gap' => max(0, ($targetPerNode * max(1, count($childrenStats))) - $parentStats['total']),
                    'children' => $childrenStats,
                ];
            }
        }

        $tagsOut = [];
        if ($hasTagsTable) {
            $tags = BookTag::query()->orderBy('name')->get();
            foreach ($tags as $tag) {
                $total = (int) DB::table('book_tag')
                    ->where('book_tag_id', $tag->id)
                    ->distinct('book_id')
                    ->count('book_id');

                $published = (int) DB::table('book_tag')
                    ->join('books', 'books.id', '=', 'book_tag.book_id')
                    ->where('book_tag.book_tag_id', $tag->id)
                    ->where('books.status', BookStatus::Published->value)
                    ->distinct('book_tag.book_id')
                    ->count('book_tag.book_id');

                $draft = (int) DB::table('book_tag')
                    ->join('books', 'books.id', '=', 'book_tag.book_id')
                    ->where('book_tag.book_tag_id', $tag->id)
                    ->where('books.status', BookStatus::Draft->value)
                    ->distinct('book_tag.book_id')
                    ->count('book_tag.book_id');

                $tagsOut[] = [
                    'id' => $tag->id,
                    'name' => $tag->name,
                    'slug' => $tag->slug,
                    'distinct_books' => $total,
                    'published_books' => $published,
                    'draft_books' => $draft,
                    'target_books' => $targetPerNode,
                    'remaining_gap' => max(0, $targetPerNode - $total),
                ];
            }
        }

        return [
            'has_tags_table' => $hasTagsTable,
            'target_per_node' => $targetPerNode,
            'parents' => $parentsOut,
            'tags' => $tagsOut,
        ];
    }

    /**
     * Liệt kê các tệp đề xuất cấu trúc danh mục đã lưu theo thứ tự mới nhất.
     *
     * @return list<array<string, mixed>>
     */
    public function listTaxonomyManifests(int $limit = 10): array
    {
        $dir = $this->taxonomyDirectory();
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
     * Đọc một tệp đề xuất cấu trúc danh mục theo mã hoặc đường dẫn.
     *
     * @return array<string, mixed>
     */
    public function loadTaxonomyManifest(string $manifestIdOrPath): array
    {
        $path = file_exists($manifestIdOrPath)
            ? $manifestIdOrPath
            : $this->taxonomyManifestPath($manifestIdOrPath);

        if (! file_exists($path)) {
            throw new RuntimeException("Không tìm thấy tệp đề xuất cấu trúc danh mục: {$manifestIdOrPath}");
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded) || ! is_array($decoded['parents'] ?? null)) {
            throw new RuntimeException("Tệp đề xuất cấu trúc danh mục không hợp lệ: {$manifestIdOrPath}");
        }

        $decoded['manifest_path'] = $path;

        return $decoded;
    }

    /**
     * Chuẩn hóa slug và ánh xạ đồng nghĩa về một mã định danh duy nhất.
     */
    public function canonicalSlug(string $name): string
    {
        $slug = Str::slug(trim($name));
        $synonyms = self::synonymMap();

        return $synonyms[$slug] ?? $slug;
    }

    public function taxonomyManifestPath(string $manifestId): string
    {
        $safeId = preg_replace('/[^A-Za-z0-9_\-]/', '', $manifestId) ?? '';
        if ($safeId === '') {
            throw new \InvalidArgumentException('Mã đề xuất cấu trúc danh mục không hợp lệ.');
        }

        return $this->taxonomyDirectory().DIRECTORY_SEPARATOR.$safeId.'.json';
    }

    public function taxonomyDirectory(): string
    {
        return storage_path('app/private/catalog_taxonomy');
    }

    /**
     * Đếm số lượng sách DISTINCT (tổng, đã phát hành, bản nháp) cho một tập ID danh mục.
     *
     * @param  list<int>  $categoryIds
     * @return array{total: int, published: int, draft: int}
     */
    private function distinctBookStatsForCategories(array $categoryIds): array
    {
        if ($categoryIds === [] || ! Schema::hasTable('book_category') || ! Schema::hasTable('books')) {
            return ['total' => 0, 'published' => 0, 'draft' => 0];
        }

        $total = (int) DB::table('book_category')
            ->whereIn('book_category_id', $categoryIds)
            ->distinct('book_id')
            ->count('book_id');

        $published = (int) DB::table('book_category')
            ->join('books', 'books.id', '=', 'book_category.book_id')
            ->whereIn('book_category.book_category_id', $categoryIds)
            ->where('books.status', BookStatus::Published->value)
            ->distinct('book_category.book_id')
            ->count('book_category.book_id');

        $draft = (int) DB::table('book_category')
            ->join('books', 'books.id', '=', 'book_category.book_id')
            ->whereIn('book_category.book_category_id', $categoryIds)
            ->where('books.status', BookStatus::Draft->value)
            ->distinct('book_category.book_id')
            ->count('book_category.book_id');

        return [
            'total' => $total,
            'published' => $published,
            'draft' => $draft,
        ];
    }

    /**
     * Gọi Gemini rà soát cấu trúc danh mục tùy chọn qua `GeminiModelRouter`; không chặn khi Gemini gặp lỗi.
     *
     * @param  list<array<string, mixed>>  $parents
     * @param  list<array<string, mixed>>  $tags
     * @return array{enabled: bool, status: string, model_used: ?string, notes: ?string}
     */
    private function runOptionalGeminiReview(array $parents, array $tags): array
    {
        $summaryPayload = [
            'parents' => array_map(static fn (array $p): array => [
                'name' => $p['name'],
                'children' => array_column($p['children'], 'name'),
            ], $parents),
            'tags' => array_column($tags, 'name'),
        ];

        $prompt = 'Kiểm tra tính nhất quán tiếng Việt của cấu trúc danh mục hiệu sách sau và trả về JSON {"ok":true,"notes":"nhận xét ngắn tối đa 2 câu"}. Dữ liệu: '
            .json_encode($summaryPayload, JSON_UNESCAPED_UNICODE);

        try {
            $result = $this->geminiRouter->generate(
                task: AiTaskType::CatalogEnrichment,
                prompt: $prompt,
                jsonSchema: null,
                options: [
                    'max_output_tokens' => 256,
                    'temperature' => 0.1,
                    'max_retries' => 0,
                    'max_fallbacks' => 2,
                    'max_total_duration_seconds' => 15,
                ],
            );

            return [
                'enabled' => true,
                'status' => 'completed',
                'model_used' => $result->actualModel,
                'notes' => is_string($result->json['notes'] ?? null) ? trim($result->json['notes']) : 'Đã rà soát cấu trúc danh mục.',
            ];
        } catch (AiProviderException $exception) {
            return [
                'enabled' => true,
                'status' => 'fallback_to_deterministic',
                'model_used' => null,
                'notes' => 'Gemini tạm không khả dụng ('.$exception->category->value.'); đã dùng khuôn mẫu cấu trúc danh mục chuẩn.',
            ];
        }
    }

    /**
     * Lưu tệp JSON đề xuất cấu trúc danh mục vào thư mục riêng tư.
     *
     * @param  array<string, mixed>  $manifest
     */
    private function saveTaxonomyManifest(array $manifest): string
    {
        $dir = $this->taxonomyDirectory();
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $this->taxonomyManifestPath((string) $manifest['manifest_id']);
        file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $path;
    }
}
