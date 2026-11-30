<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\AiTaskType;
use App\Enums\AuditAction;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\AI\Data\AiGenerationResult;
use App\Services\AI\GeminiModelRouter;
use App\Services\Catalog\BulkBookPublicationService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp ranh giới Python -> Laravel (`bookstore:books:plan-candidates`, `bookstore:books:commit-manifest`),
 * bảo toàn quy tắc 5 ảnh di động, trạng thái Bản nháp, tồn kho = 0, AuditLog, rollback khi lỗi và cổng Local Dev.
 */
class PythonManifestImportTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
        ]);

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);

        $admin = User::factory()->create([
            'name' => 'Super Admin Kiểm Thử Python',
            'email' => 'py-import-admin@bookstore.local',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create(['user_id' => $admin->id, 'role_id' => $role->id]);

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'bs_py_manifest_'.uniqid();
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tempDir);

        parent::tearDown();
    }

    private function createTestImageFile(string $name, int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(240, 340);
        $col = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $col);
        $path = $this->tempDir.DIRECTORY_SEPARATOR.$name;
        imagepng($im, $path);
        imagedestroy($im);

        return $path;
    }

    public function test_plan_candidates_command_uses_gemini_router_and_enforces_dev_gate(): void
    {
        // 1. Bị chặn trong Production
        config(['app.env' => 'production', 'bookstore.dev_tools_enabled' => true]);
        $this->artisan('bookstore:books:plan-candidates', ['--count' => 3])
            ->assertFailed();

        // 2. Trong Local Dev với GeminiModelRouter mock
        config(['app.env' => 'local', 'bookstore.dev_tools_enabled' => true]);
        $mockRouter = Mockery::mock(GeminiModelRouter::class);
        $mockRouter->shouldReceive('generate')->once()->andReturn(new AiGenerationResult(
            text: '{}',
            json: [
                'candidates' => [
                    [
                        'title' => 'The Mystery of the Blue Train',
                        'authors' => ['Agatha Christie'],
                        'language' => 'en',
                        'search_query' => 'The Mystery of the Blue Train Agatha Christie',
                    ],
                ],
            ],
            taskType: AiTaskType::CatalogEnrichment,
            requestedModel: 'gemini-2.5-flash',
            actualModel: 'gemini-2.5-flash',
            fallbackOccurred: false,
            fallbackCount: 0,
            attempts: 1,
            attemptedModels: ['gemini-2.5-flash'],
            durationMs: 120,
        ));
        $this->app->instance(GeminiModelRouter::class, $mockRouter);

        $exitCode = Artisan::call('bookstore:books:plan-candidates', [
            '--count' => 3,
            '--language' => 'en',
        ]);
        $this->assertSame(0, $exitCode);

        $payload = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($payload);
        $this->assertSame('gemini_ai', $payload['source']);
        $this->assertCount(1, $payload['candidates']);
        $this->assertSame('The Mystery of the Blue Train', $payload['candidates'][0]['title']);
    }

    public function test_commit_manifest_persists_draft_book_five_portable_images_audit_log_and_prevents_duplicates(): void
    {
        $imgFiles = [];
        for ($i = 0; $i < 5; $i++) {
            $path = $this->createTestImageFile("img_{$i}.png", 20 + $i * 40, 60 + $i * 25, 110 + $i * 15);
            $imgFiles[] = [
                'local_path' => $path,
                'role' => $i === 0 ? 'front_cover' : 'gallery',
                'provider' => $i === 0 ? 'google_books' : 'open_library',
                'source_url' => "https://example.org/book/img_{$i}.png",
                'confidence' => 0.92,
                'sha256' => hash_file('sha256', $path),
                'dhash' => str_repeat((string) $i, 16),
                'ahash' => str_repeat((string) $i, 16),
                'crop_dhash' => str_repeat((string) $i, 16),
                'width' => 240,
                'height' => 340,
                'size_bytes' => filesize($path),
                'mime_type' => 'image/png',
            ];
        }

        $manifestPath = $this->tempDir.DIRECTORY_SEPARATOR.'manifest_pybulk_20261127.json';
        file_put_contents($manifestPath, json_encode([
            'batch_id' => 'pybulk_20261127',
            'created_at' => now()->toIso8601String(),
            'target_count' => 1,
            'language' => 'en',
            'books' => [
                [
                    'candidate_id' => 'py_blue_train',
                    'status' => 'COMPLETE',
                    'metadata' => [
                        'source_provider' => 'google_books',
                        'google_volume_id' => 'GB_BLUE_TRAIN_TEST',
                        'title' => 'The Mystery of the Blue Train',
                        'subtitle' => 'A Hercule Poirot Mystery',
                        'authors' => ['Agatha Christie'],
                        'publisher' => 'HarperCollins',
                        'publication_year' => 2011,
                        'language' => 'en',
                        'isbn' => '9780062073587',
                        'isbn_10' => '0062073583',
                        'page_count' => 320,
                        'description' => 'Hercule Poirot investigates a murder aboard the Blue Train.',
                        'reference_price_amount' => 185000,
                        'reference_price_currency' => 'VND',
                        'match_confidence' => 0.96,
                    ],
                    'images' => $imgFiles,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $exitCode = Artisan::call('bookstore:books:commit-manifest', [
            'manifest' => $manifestPath,
            '--no-backup' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $res = json_decode(trim(Artisan::output()), true);
        $this->assertSame(1, $res['imported_count']);
        $this->assertSame(0, $res['skipped_count']);
        $this->assertCount(1, $res['imported_book_ids']);

        $book = Book::query()->with(['authors', 'publisher', 'images', 'editions'])->findOrFail($res['imported_book_ids'][0]);
        $this->assertSame('The Mystery of the Blue Train', $book->title);
        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertSame('google_books', $book->source_provider);
        $this->assertSame('GB_BLUE_TRAIN_TEST', $book->source_identifier);
        $this->assertSame('pybulk_20261127', $book->import_metadata['import_batch_id'] ?? null);
        $this->assertCount(5, $book->images);
        $this->assertNotNull($book->cover_path);
        $this->assertStringStartsWith("books/{$book->id}-", (string) $book->cover_path);
        $this->assertTrue(Storage::disk('public')->exists((string) $book->cover_path));

        // Phiên bản nháp được tạo với tồn kho = 0 và không bịa giá giảm
        $edition = $book->editions->first();
        $this->assertNotNull($edition);
        $this->assertSame(0, $edition->stock_quantity);
        $this->assertSame(185000, $edition->price_vnd);
        $this->assertNull($edition->compare_at_price_vnd);
        $this->assertSame(EditionStatus::Inactive, $edition->status);

        // AuditLog tập trung được ghi chính xác
        $audit = AuditLog::query()
            ->where('action', AuditAction::BookCreated->value)
            ->where('subject_id', $book->id)
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('pybulk_20261127', $audit->new_values['import_batch_id'] ?? null);

        // BulkBookPublicationService tự nhận diện đợt nhập từ CSDL
        $batches = app(BulkBookPublicationService::class)->listAvailableBatches();
        $this->assertNotEmpty($batches);
        $this->assertSame('pybulk_20261127', $batches[0]['batch_id']);

        // Chạy lại cùng manifest: chống trùng lặp tuyệt đối
        $exitCode2 = Artisan::call('bookstore:books:commit-manifest', [
            'manifest' => $manifestPath,
            '--no-backup' => true,
        ]);
        $this->assertSame(0, $exitCode2);
        $res2 = json_decode(trim(Artisan::output()), true);
        $this->assertSame(0, $res2['imported_count']);
        $this->assertSame(1, $res2['skipped_count']);
        $this->assertSame(1, Book::query()->count());
    }

    public function test_commit_manifest_rolls_back_atomically_when_image_file_missing(): void
    {
        $validImg = $this->createTestImageFile('only_one.png', 10, 20, 30);
        $images = [];
        for ($i = 0; $i < 5; $i++) {
            $images[] = [
                'local_path' => $i === 4 ? $this->tempDir.DIRECTORY_SEPARATOR.'missing_file.png' : $validImg,
                'role' => $i === 0 ? 'front_cover' : 'gallery',
                'provider' => 'google_books',
                'source_url' => "https://example.org/img_{$i}.png",
                'sha256' => hash('sha256', (string) $i),
                'width' => 240,
                'height' => 340,
                'size_bytes' => 1000,
                'mime_type' => 'image/png',
            ];
        }

        $manifestPath = $this->tempDir.DIRECTORY_SEPARATOR.'manifest_broken.json';
        file_put_contents($manifestPath, json_encode([
            'batch_id' => 'pybulk_broken',
            'books' => [
                [
                    'candidate_id' => 'py_broken',
                    'status' => 'COMPLETE',
                    'metadata' => [
                        'google_volume_id' => 'GB_BROKEN_1',
                        'title' => 'Broken Manifest Book',
                        'authors' => ['Test Author'],
                        'language' => 'en',
                    ],
                    'images' => $images,
                ],
            ],
        ]));

        Artisan::call('bookstore:books:commit-manifest', [
            'manifest' => $manifestPath,
            '--no-backup' => true,
        ]);
        $res = json_decode(trim(Artisan::output()), true);

        $this->assertSame(0, $res['imported_count']);
        $this->assertNotEmpty($res['errors']);
        $this->assertSame(0, Book::query()->count());
        $this->assertSame(0, BookImage::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::BookCreated->value)->count());
    }
}
