<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookImage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\CatalogImport\BookAutoFillService;
use App\Services\CatalogImport\BookDeepResearchService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện pipeline Plan-First -> Nghiên cứu sâu -> Cổng 5 ảnh -> Kiểm định tên tác giả Việt -> Lưu nguyên tử & Checkpoint.
 */
class PlanFirstDeepResearchPipelineTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('public');
        Storage::fake('local');

        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
        ]);

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);

        $this->superAdmin = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);
        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create(['user_id' => $this->superAdmin->id, 'role_id' => $role->id]);
    }

    public function test_phase_a_plan_only_creates_resumable_manifest_without_writing_books(): void
    {
        Http::fake([
            'itunes.apple.com/search*' => Http::response([
                'results' => [
                    [
                        'trackId' => 101,
                        'trackName' => 'Mắt Biếc',
                        'artistName' => 'Nguyễn Nhật Ánh',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/100x100bb.jpg',
                    ],
                    [
                        'trackId' => 102,
                        'trackName' => 'Pride and Prejudice',
                        'artistName' => 'Jane Austen',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/200x200bb.jpg',
                    ],
                ],
            ], 200),
            'www.googleapis.com/books/v1/volumes*' => Http::response(['items' => []], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => []]], 200),
            'gutendex.com/books*' => Http::response(['results' => []], 200),
        ]);

        $this->artisan('bookstore:books:auto-fill', [
            '--limit' => 2,
            '--lang' => 'all',
            '--plan-only' => true,
            '--without-ai' => true,
        ])->assertSuccessful();

        $this->assertSame(0, Book::query()->count());
        $this->assertTrue(Storage::disk('local')->exists(BookDeepResearchService::MANIFEST_PATH));

        $manifest = app(BookDeepResearchService::class)->loadManifest();
        $this->assertIsArray($manifest);
        $this->assertGreaterThanOrEqual(2, count($manifest['candidates']));
        $this->assertSame('strict', $manifest['options']['profile']);
        $this->assertSame(5, $manifest['options']['minimum_images']);
    }

    public function test_strict_five_image_gate_rejects_one_image_book_and_commits_five_image_open_access_book(): void
    {
        $img1 = $this->makeDistinctPatternedPng(260, 380, 1);
        $img2 = $this->makeDistinctPatternedPng(260, 380, 2);
        $img3 = $this->makeDistinctPatternedPng(260, 380, 3);
        $img4 = $this->makeDistinctPatternedPng(260, 380, 4);
        $img5 = $this->makeDistinctPatternedPng(260, 380, 5);
        $imgSingle = $this->makeDistinctPatternedPng(260, 380, 6);

        Http::fake([
            // Ứng viên 1 (Apple Books): chỉ có 1 ảnh bìa -> phải bị Cổng 5 ảnh từ chối & rollback sạch tệp
            'itunes.apple.com/search*' => Http::response([
                'results' => [
                    [
                        'trackId' => 5001,
                        'trackName' => 'Sách Chỉ Có Một Bìa',
                        'artistName' => 'Nguyễn Văn A',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/single-cover/100x100bb.jpg',
                    ],
                ],
            ], 200),
            // Ứng viên 2 (Internet Archive open-access): có 5 trang ảnh thật khác biệt -> ĐẠT Cổng 5 ảnh
            'archive.org/advancedsearch.php*' => Http::response([
                'response' => [
                    'docs' => [
                        [
                            'identifier' => 'prideprejudice00aust',
                            'title' => 'Pride and Prejudice',
                            'creator' => ['Jane Austen'],
                            'publisher' => ['T. Egerton'],
                            'year' => 1918,
                            'language' => ['eng'],
                        ],
                    ],
                ],
            ], 200),
            'archive.org/metadata/prideprejudice00aust' => Http::response([
                'd1' => 'ia600609.us.archive.org',
                'dir' => '/7/items/prideprejudice00aust',
                'metadata' => [
                    'access-restricted-item' => 'false',
                    'imagecount' => 120,
                ],
                'files' => [
                    ['name' => 'prideprejudice00aust_jp2.zip'],
                ],
            ], 200),
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => ['code' => 429]], 429),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'gutendex.com/books*' => Http::response(['results' => []], 200),
            'commons.wikimedia.org/w/api.php*' => Http::response(['query' => ['pages' => []]], 200),
            'is1-ssl.mzstatic.com/*' => Http::response($imgSingle, 200, ['Content-Type' => 'image/png']),
            'archive.org/services/img/prideprejudice00aust' => Http::response($img1, 200, ['Content-Type' => 'image/png']),
            'ia600609.us.archive.org/BookReader/BookReaderImages.php*' => Http::sequence()
                ->push($img2, 200, ['Content-Type' => 'image/png'])
                ->push($img3, 200, ['Content-Type' => 'image/png'])
                ->push($img4, 200, ['Content-Type' => 'image/png'])
                ->push($img5, 200, ['Content-Type' => 'image/png'])
                ->push($img1, 200, ['Content-Type' => 'image/png']),
        ]);

        /** @var BookAutoFillService $service */
        $service = app(BookAutoFillService::class);
        $report = $service->executePlanFirst($this->superAdmin, [
            'limit' => 2,
            'language' => 'all',
            'profile' => 'strict',
            'minimum_images' => 5,
            'enable_gemini' => false,
            'dry_run' => false,
            'budget_seconds' => 30,
        ]);

        // Chỉ cuốn đủ 5 ảnh thật mới được lưu; cuốn 1 ảnh bị từ chối sạch
        $this->assertSame(1, $report['imported_count']);
        $this->assertGreaterThanOrEqual(1, $report['skipped_insufficient_images']);

        $this->assertSame(1, Book::query()->count());
        $book = Book::query()->with(['images', 'editions'])->firstOrFail();
        $this->assertSame('Pride and Prejudice', $book->title);
        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertCount(5, $book->images);
        $this->assertSame(0, (int) $book->editions->first()->stock_quantity);

        // Không còn tệp ảnh mồ côi của sách bị từ chối trên đĩa public
        foreach (Storage::disk('public')->allFiles('books') as $filePath) {
            $this->assertStringStartsWith("books/{$book->id}-", $filePath);
        }

        // Kiểm tra --resume không đếm lại sách đã nhập hoặc đã từ chối
        $resumeReport = $service->executePlanFirst($this->superAdmin, [
            'limit' => 2,
            'language' => 'all',
            'profile' => 'strict',
            'minimum_images' => 5,
            'enable_gemini' => false,
            'resume' => true,
            'dry_run' => false,
            'budget_seconds' => 30,
        ]);
        $this->assertSame(0, $resumeReport['imported_count']);
        $this->assertSame(1, Book::query()->count());
    }

    public function test_phase_d_detects_and_resolves_reversed_vietnamese_author_names(): void
    {
        /** @var BookDeepResearchService $research */
        $research = app(BookDeepResearchService::class);

        $this->assertTrue($research->looksLikeReversedVietnameseName('Sat Nguyen'));
        $this->assertTrue($research->looksLikeReversedVietnameseName('Quan Nguyen'));
        $this->assertFalse($research->looksLikeReversedVietnameseName('Nguyễn Nhật Ánh'));
        $this->assertFalse($research->looksLikeReversedVietnameseName('Jane Austen'));

        // Khi không có nguồn đối khớp có dấu -> gắn cảnh báo, không âm thầm coi là đã xác minh
        $unverified = $research->verifyAuthorOrderAndMetadata(['Sat Nguyen'], []);
        $this->assertTrue($unverified['has_unverified_reversed_author']);
        $this->assertNotEmpty($unverified['warnings']);

        // Khi có nguồn đối khớp có dấu tiếng Việt -> khôi phục tên chuẩn xác
        $verified = $research->verifyAuthorOrderAndMetadata(['Quan Nguyen'], ['Nguyễn Quân']);
        $this->assertFalse($verified['has_unverified_reversed_author']);
        $this->assertSame(['Nguyễn Quân'], $verified['authors']);
    }

    /**
     * Tạo 6 mẫu họa tiết tương phản khác biệt rõ rệt để cả SHA-256 lẫn perceptual hash đều nhận diện là ảnh độc lập.
     */
    private function makeDistinctPatternedPng(int $width, int $height, int $variant): string
    {
        $im = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($im, 245, 245, 245);
        $dark = imagecolorallocate($im, 15, 35, 75);
        $accent = imagecolorallocate($im, 205, 65, 45);
        imagefilledrectangle($im, 0, 0, $width, $height, $bg);

        match ($variant) {
            1 => imagefilledrectangle($im, 0, 0, (int) ($width * 0.5), $height, $dark),
            2 => imagefilledrectangle($im, (int) ($width * 0.5), 0, $width, $height, $dark),
            3 => imagefilledrectangle($im, 0, 0, $width, (int) ($height * 0.5), $accent),
            4 => imagefilledrectangle($im, 0, (int) ($height * 0.5), $width, $height, $accent),
            5 => (function () use ($im, $width, $height, $dark, $accent): void {
                imagefilledrectangle($im, 0, 0, (int) ($width * 0.5), (int) ($height * 0.5), $dark);
                imagefilledrectangle($im, (int) ($width * 0.5), (int) ($height * 0.5), $width, $height, $accent);
            })(),
            default => imagefilledellipse($im, (int) ($width / 2), (int) ($height / 2), (int) ($width * 0.7), (int) ($height * 0.6), $dark),
        };

        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }
}
