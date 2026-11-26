<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookTag;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\CatalogImport\CatalogManifestImportService;
use App\Services\CatalogImport\CatalogManifestService;
use App\Services\CatalogImport\CatalogTaxonomyGeneratorService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện cho xây dựng Cấu trúc Danh mục Sách (Cha -> Con -> Thẻ dùng chung),
 * thu thập sách theo danh mục, đếm độ phủ DISTINCT và phân quyền quản trị trên SQLite cô lập.
 */
class AiTaxonomyAndCoverageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $tempManifestPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
        ]);
        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempManifestPaths as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    public function test_taxonomy_proposal_meets_5_parents_25_children_125_associations_and_reusable_tags(): void
    {
        /** @var CatalogTaxonomyGeneratorService $generator */
        $generator = app(CatalogTaxonomyGeneratorService::class);
        $manifest = $generator->generateProposal(['enable_gemini' => false]);
        $this->tempManifestPaths[] = (string) $manifest['manifest_path'];

        $this->assertFileExists($manifest['manifest_path']);
        $this->assertGreaterThanOrEqual(5, $manifest['summary']['parent_categories']);
        $this->assertGreaterThanOrEqual(25, $manifest['summary']['child_categories']);
        $this->assertGreaterThanOrEqual(125, $manifest['summary']['category_tag_associations']);
        // Thẻ mô tả được tái sử dụng giữa nhiều danh mục nên số thẻ phân biệt nhỏ hơn tổng số liên kết
        $this->assertLessThan($manifest['summary']['category_tag_associations'], $manifest['summary']['distinct_tags']);

        // Chuẩn hóa đồng nghĩa về cùng một slug
        $this->assertSame('cong-nghe-thong-tin', $generator->canonicalSlug('IT'));
        $this->assertSame('tinh-cam', $generator->canonicalSlug('Tiểu thuyết tình cảm'));

        // Dry-run không tự ý ghi vào CSDL
        $this->assertSame(0, BookCategory::query()->count());
        $this->assertSame(0, BookTag::query()->count());
    }

    public function test_taxonomy_generation_falls_back_cleanly_when_gemini_is_unavailable(): void
    {
        config([
            'ai.gemini.api_key' => 'test-key-unavailable',
            'ai.gemini.preferred_model' => 'gemini-2.5-flash',
            'ai.gemini.max_retries' => 0,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/v1beta/models' => Http::response([
                'models' => [
                    [
                        'name' => 'models/gemini-2.5-flash',
                        'displayName' => 'Gemini 2.5 Flash',
                        'supportedGenerationMethods' => ['generateContent'],
                    ],
                ],
            ], 200),
            'generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'Overloaded'],
            ], 503),
        ]);

        $generator = app(CatalogTaxonomyGeneratorService::class);
        $manifest = $generator->generateProposal(['enable_gemini' => true]);
        $this->tempManifestPaths[] = (string) $manifest['manifest_path'];

        $this->assertSame('fallback_to_deterministic', $manifest['ai_review']['status']);
        $this->assertSame(5, $manifest['summary']['parent_categories']);
        $this->assertSame(25, $manifest['summary']['child_categories']);
    }

    public function test_controlled_taxonomy_import_is_idempotent_and_preserves_hierarchy_and_shared_tags(): void
    {
        $generator = app(CatalogTaxonomyGeneratorService::class);
        $manifest = $generator->generateProposal(['enable_gemini' => false]);
        $this->tempManifestPaths[] = (string) $manifest['manifest_path'];

        $report1 = $generator->importTaxonomyManifest((string) $manifest['manifest_id']);
        $this->assertSame(5, $report1['parents_created']);
        $this->assertSame(25, $report1['children_created']);
        $this->assertGreaterThan(0, $report1['tags_created']);
        $this->assertGreaterThanOrEqual(125, $report1['associations_synced']);

        // Chạy lại lần 2 (Idempotent): không tạo trùng bất kỳ danh mục hay thẻ nào
        $report2 = $generator->importTaxonomyManifest((string) $manifest['manifest_id']);
        $this->assertSame(0, $report2['parents_created']);
        $this->assertSame(0, $report2['children_created']);
        $this->assertSame(0, $report2['tags_created']);

        // Kiểm tra tính phân cấp cha-con & chia sẻ thẻ giữa các danh mục
        $vanHoc = BookCategory::query()->where('slug', 'van-hoc')->firstOrFail();
        $tieuThuyet = BookCategory::query()->where('slug', 'tieu-thuyet')->firstOrFail();
        $this->assertSame($vanHoc->id, $tieuThuyet->parent_id);

        $tamLyTag = BookTag::query()->where('slug', 'tam-ly')->firstOrFail();
        $this->assertGreaterThan(1, $tamLyTag->categories()->count());
    }

    public function test_category_aware_discovery_assigns_multiple_categories_tags_and_counts_distinct_books_accurately(): void
    {
        $admin = $this->createSuperAdmin();
        $generator = app(CatalogTaxonomyGeneratorService::class);
        $taxManifest = $generator->generateProposal(['enable_gemini' => false]);
        $this->tempManifestPaths[] = (string) $taxManifest['manifest_path'];
        $generator->importTaxonomyManifest((string) $taxManifest['manifest_id']);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    [
                        'id' => 'gb-vh-1',
                        'volumeInfo' => [
                            'title' => 'Mắt Biếc — Tiểu thuyết tình cảm tuổi trưởng thành',
                            'authors' => ['Nguyễn Nhật Ánh'],
                            'publisher' => 'NXB Trẻ',
                            'publishedDate' => '2020',
                            'description' => 'Câu chuyện tình cảm tâm lý sâu sắc về tuổi trưởng thành.',
                            'language' => 'vi',
                            'industryIdentifiers' => [
                                ['type' => 'ISBN_13', 'identifier' => '9786041155555'],
                            ],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
        ]);

        $manifestService = app(CatalogManifestService::class);
        $bookManifest = $manifestService->collectToManifest([
            'limit' => 1,
            'enable_gemini' => false,
            'taxonomy_manifest_id' => (string) $taxManifest['manifest_id'],
        ]);
        $this->tempManifestPaths[] = (string) $bookManifest['manifest_path'];

        $candidate = $bookManifest['candidates'][0];
        $this->assertContains('Văn học', $candidate['categories']);
        $this->assertContains('Tiểu thuyết', $candidate['categories']);
        $this->assertContains('Tình cảm', $candidate['tags']);
        $this->assertContains('Tâm lý', $candidate['tags']);
        $this->assertContains('Trưởng thành', $candidate['tags']);

        // Nhập vào CSDL ở trạng thái Bản nháp
        $report = app(CatalogManifestImportService::class)->importFromManifest($admin, (string) $bookManifest['manifest_id']);
        $this->assertSame(1, $report['imported']);

        /** @var Book $book */
        $book = Book::query()->firstOrFail();
        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertCount(2, $book->categories); // Văn học + Tiểu thuyết
        $this->assertGreaterThanOrEqual(3, $book->tags->count()); // Tình cảm, Tâm lý, Trưởng thành

        // Kiểm tra đếm DISTINCT: cùng 1 sách gắn cả Cha (Văn học) và Con (Tiểu thuyết) chỉ được đếm là 1 sách tại Văn học!
        $coverage = $generator->coverageSummary(10);
        $vanHocCoverage = collect($coverage['parents'])->firstWhere('slug', 'van-hoc');
        $this->assertNotNull($vanHocCoverage);
        $this->assertSame(1, $vanHocCoverage['distinct_books']);
        $this->assertSame(0, $vanHocCoverage['published_books']);
        $this->assertSame(1, $vanHocCoverage['draft_books']);

        // Sách gắn nhiều thẻ đóng góp 1 vào mỗi thẻ liên quan, không đếm trùng trong cùng 1 thẻ
        $tinhCamCoverage = collect($coverage['tags'])->firstWhere('slug', 'tinh-cam');
        $this->assertSame(1, $tinhCamCoverage['distinct_books']);
        $this->assertSame(9, $tinhCamCoverage['remaining_gap']);
    }

    public function test_structure_admin_ui_enforces_authorization_and_renders_proposal(): void
    {
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $this->get(route('admin.catalog.structure.index'))->assertRedirect(route('login'));
        $this->actingAs($customer)->get(route('admin.catalog.structure.index'))->assertForbidden();

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)
            ->get(route('admin.catalog.structure.index'))
            ->assertOk()
            ->assertSeeText('Cấu trúc danh mục sách')
            ->assertSeeText('Độ phủ sách theo Danh mục hiện có');
    }
}
