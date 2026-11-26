<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookStatus;
use App\Enums\EnrichmentStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCatalogService;
use App\Services\CatalogImport\CatalogManifestImportService;
use App\Services\CatalogImport\CatalogManifestService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Kiểm thử toàn luồng thu thập siêu dữ liệu sách tách biệt khỏi Gemini, tạo Manifest và nhập phê duyệt.
 *
 * 100% giả lập HTTP (`Http::fake()`), không tiêu thụ quota thật và không chạm cơ sở dữ liệu phát triển.
 */
class CatalogPopulationPipelineTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $createdManifestPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);

        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
            'ai.gemini.api_key' => 'test-catalog-import-key',
            'ai.gemini.preferred_model' => 'gemini-2.5-flash-lite',
            'ai.gemini.fallback_models' => ['gemini-2.5-flash'],
            'ai.gemini.max_retries' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->createdManifestPaths as $path) {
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

    /**
     * Phản hồi giả lập chuẩn từ Google Books API.
     *
     * @return array<string, mixed>
     */
    private function fakeGoogleBooksResponse(): array
    {
        return [
            'items' => [
                [
                    'id' => 'gb-001',
                    'volumeInfo' => [
                        'title' => 'Đất Rừng Phương Nam',
                        'authors' => ['Đoàn Giỏi'],
                        'publisher' => 'NXB Kim Đồng',
                        'publishedDate' => '2022',
                        'description' => 'Tác phẩm văn học kinh điển về thiên nhiên và con người Nam Bộ.',
                        'categories' => ['Văn học Việt Nam'],
                        'language' => 'vi',
                        'pageCount' => 304,
                        'industryIdentifiers' => [
                            ['type' => 'ISBN_13', 'identifier' => '9786042234561'],
                        ],
                        'imageLinks' => [
                            'thumbnail' => 'http://books.google.com/thumb-1.jpg',
                        ],
                    ],
                ],
                [
                    'id' => 'gb-002-missing',
                    'volumeInfo' => [
                        'title' => 'Sách Thiếu Tác Giả Và Mô Tả',
                        'language' => 'vi',
                    ],
                ],
            ],
        ];
    }

    /**
     * Phản hồi giả lập chuẩn từ Open Library API (có 1 trùng ISBN và 1 bản ghi mới).
     *
     * @return array<string, mixed>
     */
    private function fakeOpenLibraryResponse(): array
    {
        return [
            'docs' => [
                [
                    'key' => '/works/OL1W',
                    'title' => 'Đất Rừng Phương Nam',
                    'author_name' => ['Đoàn Giỏi'],
                    'publisher' => ['NXB Kim Đồng'],
                    'isbn' => ['9786042234561'],
                    'first_publish_year' => 2022,
                    'language' => ['vie'],
                    'subject' => ['Văn học Việt Nam'],
                ],
                [
                    'key' => '/works/OL2W',
                    'title' => 'Clean Code',
                    'author_name' => ['Robert C. Martin'],
                    'publisher' => ['Prentice Hall'],
                    'isbn' => ['9780132350884'],
                    'first_publish_year' => 2008,
                    'language' => ['eng'],
                    'subject' => ['Software Engineering'],
                    'cover_i' => 12345,
                ],
            ],
        ];
    }

    public function test_metadata_only_collection_succeeds_without_gemini_and_flags_duplicates_and_warnings(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response($this->fakeGoogleBooksResponse(), 200),
            'openlibrary.org/search.json*' => Http::response($this->fakeOpenLibraryResponse(), 200),
        ]);

        /** @var CatalogManifestService $service */
        $service = app(CatalogManifestService::class);
        $manifest = $service->collectToManifest([
            'limit' => 10,
            'enable_gemini' => false,
            'queries' => [
                ['query' => 'văn học Việt Nam', 'language' => 'vi', 'topic' => 'Văn học'],
            ],
        ]);
        $this->createdManifestPaths[] = (string) $manifest['manifest_path'];

        $this->assertFileExists($manifest['manifest_path']);
        $this->assertSame(4, $manifest['summary']['collected']);
        $this->assertSame(2, $manifest['summary']['valid']); // Đất Rừng Phương Nam + Clean Code
        $this->assertSame(1, $manifest['summary']['duplicates']); // OL1W trùng ISBN
        $this->assertSame(4, $manifest['summary']['gemini_skipped']);
        $this->assertGreaterThanOrEqual(2, $manifest['summary']['requires_manual_review']);
        $this->assertSame(0, Book::query()->count()); // Dry-run không ghi CSDL

        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_gemini_unavailable_does_not_discard_valid_collected_metadata(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response($this->fakeGoogleBooksResponse(), 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'generativelanguage.googleapis.com/v1beta/models' => Http::response([
                'models' => [
                    [
                        'name' => 'models/gemini-2.5-flash-lite',
                        'displayName' => 'Gemini 2.5 Flash-Lite',
                        'supportedGenerationMethods' => ['generateContent'],
                    ],
                ],
            ], 200),
            'generativelanguage.googleapis.com/v1beta/models/*:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'High demand'],
            ], 503),
        ]);

        $service = app(CatalogManifestService::class);
        $manifest = $service->collectToManifest([
            'limit' => 5,
            'enable_gemini' => true,
            'queries' => [
                ['query' => 'văn học', 'language' => 'vi', 'topic' => 'Văn học'],
            ],
        ]);
        $this->createdManifestPaths[] = (string) $manifest['manifest_path'];

        $this->assertSame(2, $manifest['summary']['collected']);
        $this->assertSame(1, $manifest['summary']['valid']);
        $this->assertSame(2, $manifest['summary']['gemini_failed']);
        $this->assertNotNull($manifest['ai_enrichment']['warning']);
        $this->assertSame('Đất Rừng Phương Nam', $manifest['candidates'][0]['title']);
        $this->assertSame(EnrichmentStatus::Failed->value, $manifest['candidates'][0]['ai_enrichment_status']);
    }

    public function test_partial_provider_failure_still_produces_valid_manifest(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => 'Rate limited'], 429),
            'openlibrary.org/search.json*' => Http::response($this->fakeOpenLibraryResponse(), 200),
        ]);

        $service = app(CatalogManifestService::class);
        $manifest = $service->collectToManifest([
            'limit' => 5,
            'enable_gemini' => false,
            'queries' => [
                ['query' => 'Clean Code', 'language' => 'en', 'topic' => 'CNTT'],
            ],
        ]);
        $this->createdManifestPaths[] = (string) $manifest['manifest_path'];

        $this->assertSame(2, $manifest['summary']['valid']);
        $this->assertNotEmpty($manifest['provider_warnings']);
        $this->assertStringContainsString('HTTP 429', $manifest['provider_warnings'][0]);
    }

    public function test_approved_import_creates_draft_books_without_fake_prices_and_is_idempotent(): void
    {
        $admin = $this->createSuperAdmin();

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response($this->fakeGoogleBooksResponse(), 200),
            'openlibrary.org/search.json*' => Http::response($this->fakeOpenLibraryResponse(), 200),
        ]);

        $manifestService = app(CatalogManifestService::class);
        $manifest = $manifestService->collectToManifest([
            'limit' => 10,
            'enable_gemini' => false,
            'queries' => [
                ['query' => 'văn học', 'language' => 'vi', 'topic' => 'Văn học'],
            ],
        ]);
        $this->createdManifestPaths[] = (string) $manifest['manifest_path'];

        // Lần nhập phê duyệt 1: nhập 2 sách hợp lệ ở trạng thái Bản nháp, không tự bịa đặt phiên bản/giá bán
        $importService = app(CatalogManifestImportService::class);
        $report1 = $importService->importFromManifest($admin, (string) $manifest['manifest_id']);

        $this->assertSame(2, $report1['imported']);
        $this->assertSame(2, $report1['skipped']); // 1 thiếu tác giả + 1 trùng ISBN
        $this->assertSame(0, $report1['failed']);
        $this->assertSame(2, Book::query()->where('status', BookStatus::Draft->value)->count());
        $this->assertSame(0, BookEdition::query()->count());

        // Lần nhập lại (Idempotent): 0 nhập mới, tất cả đều được bỏ qua an toàn
        $report2 = $importService->importFromManifest($admin, (string) $manifest['manifest_id']);
        $this->assertSame(0, $report2['imported']);
        $this->assertSame(4, $report2['skipped']);
        $this->assertSame(2, Book::query()->count());
    }

    public function test_interrupted_batch_resumes_cleanly_from_checkpoint(): void
    {
        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response($this->fakeGoogleBooksResponse(), 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
        ]);

        $service = app(CatalogManifestService::class);
        $manifestPath = $service->manifestPath('resume_checkpoint_demo');
        @mkdir(dirname($manifestPath), 0755, true);
        file_put_contents($manifestPath, json_encode([
            'manifest_id' => 'resume_checkpoint_demo',
            'checkpoint' => [
                'status' => 'interrupted',
                'next_query_index' => 1,
                'total_queries' => 2,
            ],
            'candidates' => [
                [
                    'candidate_id' => 'prev001',
                    'source_provider' => 'open_library',
                    'source_id' => '/works/OL99W',
                    'title' => 'Sách Đợt Trước',
                    'authors' => ['Tác Giả Trước'],
                    'publisher' => 'NXB Trẻ',
                    'categories' => ['Văn học'],
                    'isbn' => '9786041000999',
                    'language' => 'vi',
                    'dedupe_key' => 'sach-dot-truoc|tac-gia-truoc',
                    'duplicate_status' => 'unique',
                    'is_valid' => true,
                    'requires_manual_review' => false,
                    'validation_warnings' => [],
                    'ai_enrichment_status' => EnrichmentStatus::Skipped->value,
                ],
            ],
            'provider_warnings' => [],
        ]));
        $this->createdManifestPaths[] = $manifestPath;

        $resumed = $service->collectToManifest([
            'limit' => 10,
            'enable_gemini' => false,
            'resume_manifest_id' => 'resume_checkpoint_demo',
            'queries' => [
                ['query' => 'đợt 1 đã chạy', 'language' => 'vi', 'topic' => 'A'],
                ['query' => 'đợt 2 tiếp tục', 'language' => 'vi', 'topic' => 'B'],
            ],
        ]);

        $this->assertSame('completed', $resumed['checkpoint']['status']);
        $this->assertSame(2, $resumed['checkpoint']['next_query_index']);
        $this->assertSame(3, $resumed['summary']['collected']); // 1 cũ + 2 mới từ đợt 2
        $this->assertSame(2, $resumed['summary']['valid']);
    }

    public function test_import_transaction_rolls_back_cleanly_when_book_creation_fails(): void
    {
        $admin = $this->createSuperAdmin();

        $service = app(CatalogManifestService::class);
        $manifestPath = $service->manifestPath('rollback_test_manifest');
        @mkdir(dirname($manifestPath), 0755, true);
        file_put_contents($manifestPath, json_encode([
            'manifest_id' => 'rollback_test_manifest',
            'candidates' => [
                [
                    'title' => 'Sách Gây Lỗi Rollback',
                    'authors' => ['Tác Giả Rollback Duy Nhất'],
                    'publisher' => 'NXB Rollback Duy Nhất',
                    'categories' => ['Thể Loại Rollback Duy Nhất'],
                    'duplicate_status' => 'unique',
                    'is_valid' => true,
                ],
            ],
        ]));
        $this->createdManifestPaths[] = $manifestPath;

        $mockBookService = $this->createMock(BookCatalogService::class);
        $mockBookService->expects($this->once())
            ->method('createBook')
            ->willThrowException(new RuntimeException('Giả lập lỗi ghi CSDL'));
        $this->app->instance(BookCatalogService::class, $mockBookService);

        $report = app(CatalogManifestImportService::class)->importFromManifest($admin, 'rollback_test_manifest');

        $this->assertSame(0, $report['imported']);
        $this->assertSame(1, $report['failed']);
        // Giao dịch đã rollback hoàn toàn: không để lại tác giả/NXB/thể loại mồ côi
        $this->assertDatabaseMissing('authors', ['name' => 'Tác Giả Rollback Duy Nhất']);
        $this->assertDatabaseMissing('publishers', ['name' => 'NXB Rollback Duy Nhất']);
        $this->assertDatabaseMissing('book_categories', ['name' => 'Thể Loại Rollback Duy Nhất']);
    }

    public function test_admin_catalog_import_ui_enforces_authorization_and_renders_manifest_preview(): void
    {
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $this->get(route('admin.catalog.import.index'))->assertRedirect(route('login'));
        $this->actingAs($customer)->get(route('admin.catalog.import.index'))->assertForbidden();

        $admin = $this->createSuperAdmin();
        $this->actingAs($admin)
            ->get(route('admin.catalog.import.index'))
            ->assertOk()
            ->assertSeeText('Thu thập & Nhập dữ liệu sách')
            ->assertSeeText('Thu thập manifest xem trước');

        // Kiểm tra CLI --approved yêu cầu chỉ định manifest rõ ràng
        $this->artisan('bookstore:ai:catalog-import', ['--approved' => true])
            ->expectsOutputToContain('--manifest=')
            ->assertFailed();
    }
}
