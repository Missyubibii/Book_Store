<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookImage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\CatalogImport\BookAutoFillService;
use App\Services\CatalogImport\BookMediaImportService;
use App\Services\CatalogImport\BookMediaRepairService;
use App\Services\CatalogImport\MultiSourceBookDiscoveryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử pipeline khám phá sách & thu thập ảnh đa nguồn (Apple Books, Internet Archive, Gutendex, Open Library, Google Books).
 */
class MultiSourceBookDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Storage::fake('public');
        Storage::fake('local');

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
    }

    public function test_auto_fill_falls_back_to_apple_books_and_collects_cross_source_images_when_google_books_returns_429(): void
    {
        $admin = $this->createSuperAdmin();

        $coverA = $this->createPatternedImageBytes(260, 380, 'stripes_vertical');
        $coverB = $this->createPatternedImageBytes(260, 380, 'checker_blocks');

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => ['code' => 429]], 429),
            'openlibrary.org/search.json*' => Http::response(['error' => 'Service unavailable'], 503),
            'itunes.apple.com/search*' => Http::response([
                'results' => [
                    [
                        'trackId' => 987654321,
                        'trackName' => 'Mắt Biếc',
                        'artistName' => 'Nguyễn Nhật Ánh',
                        'description' => 'Câu chuyện tình yêu tuổi học trò sâu lắng tại làng Đo Đo.',
                        'releaseDate' => '2019-06-01T00:00:00Z',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Publication1/v4/aa/bb/cc/100x100bb.jpg',
                        'price' => 95000,
                        'currency' => 'VND',
                        'genres' => ['Tiểu thuyết', 'Văn học'],
                    ],
                ],
            ], 200),
            'archive.org/advancedsearch.php*' => Http::response([
                'response' => [
                    'docs' => [
                        [
                            'identifier' => 'mat-biec-nguyen-nhat-anh',
                            'title' => 'Mắt Biếc',
                            'creator' => ['Nguyễn Nhật Ánh'],
                            'publisher' => ['Nhà xuất bản Trẻ'],
                            'year' => 2019,
                            'language' => ['vie'],
                        ],
                    ],
                ],
            ], 200),
            'gutendex.com/books*' => Http::response(['results' => []], 200),
            'is1-ssl.mzstatic.com/*' => Http::response($coverA, 200, ['Content-Type' => 'image/png']),
            'archive.org/services/img/*' => Http::response($coverB, 200, ['Content-Type' => 'image/png']),
        ]);

        /** @var BookAutoFillService $service */
        $service = app(BookAutoFillService::class);
        $report = $service->execute($admin, [
            'limit' => 1,
            'language' => 'vi',
            'enable_gemini' => false,
            'require_primary_cover' => true,
            'dry_run' => false,
            'budget_seconds' => 30,
        ]);

        $this->assertSame(1, $report['imported_count']);
        $this->assertContains('apple_books', $report['sources_used']);
        $this->assertContains('internet_archive', $report['sources_used']);

        $book = Book::query()->with('images')->firstOrFail();
        $this->assertSame('Mắt Biếc', $book->title);
        $this->assertCount(2, $book->images);
        $this->assertNotNull($book->cover_path);
        $this->assertTrue(Storage::disk('public')->exists($book->cover_path));
        $this->assertStringStartsWith("books/{$book->id}-", $book->cover_path);

        // Xác minh route ảnh bìa và ảnh thư viện trả về HTTP 200
        $this->assertNotNull($book->coverUrl());
        $this->actingAs($admin)
            ->get($book->coverUrl())
            ->assertOk();

        foreach ($book->images as $img) {
            $this->actingAs($admin)
                ->get($img->url())
                ->assertOk();
        }
    }

    public function test_cross_source_confidence_matching_rejects_wrong_edition_and_wrong_author(): void
    {
        /** @var MultiSourceBookDiscoveryService $discovery */
        $discovery = app(MultiSourceBookDiscoveryService::class);

        // Khớp ISBN chính xác
        $this->assertTrue($discovery->matchesBookConfidence(
            'Clean Code',
            ['Robert C. Martin'],
            ['9780132350884'],
            [
                'title' => 'Clean Code: A Handbook of Agile Software Craftsmanship',
                'authors' => ['Robert C. Martin'],
                'isbn' => '9780132350884',
            ],
        ));

        // Xung đột ISBN -> từ chối ngay kể cả cùng tiêu đề
        $this->assertFalse($discovery->matchesBookConfidence(
            'Clean Code',
            ['Robert C. Martin'],
            ['9780132350884'],
            [
                'title' => 'Clean Code',
                'authors' => ['Robert C. Martin'],
                'isbn' => '9780137081073',
            ],
        ));

        // Khớp tiêu đề nhưng sai tác giả -> từ chối
        $this->assertFalse($discovery->matchesBookConfidence(
            'Số Đỏ',
            ['Vũ Trọng Phụng'],
            [],
            [
                'title' => 'Số Đỏ',
                'authors' => ['Tác Giả Hoàn Toàn Khác'],
            ],
        ));

        // Sai tiêu đề -> từ chối
        $this->assertFalse($discovery->matchesBookConfidence(
            'Đất Rừng Phương Nam',
            ['Đoàn Giỏi'],
            [],
            [
                'title' => 'Tắt Đèn',
                'authors' => ['Đoàn Giỏi'],
            ],
        ));
    }

    public function test_perceptual_visual_hash_prevents_saving_resized_duplicate_cover_images(): void
    {
        $largeJpeg = $this->createPatternedImageBytes(300, 420, 'stripes_vertical', 'jpeg');
        $smallPng = $this->createPatternedImageBytes(180, 252, 'stripes_vertical', 'png');

        $this->assertNotSame(hash('sha256', $largeJpeg), hash('sha256', $smallPng));

        Http::fake([
            'is1-ssl.mzstatic.com/cover-large.jpg' => Http::response($largeJpeg, 200, ['Content-Type' => 'image/jpeg']),
            'archive.org/services/img/cover-small.png' => Http::response($smallPng, 200, ['Content-Type' => 'image/png']),
        ]);

        /** @var BookMediaImportService $media */
        $media = app(BookMediaImportService::class);
        $result = $media->fetchAndStoreImages('sach-kiem-thu', [
            ['url' => 'https://is1-ssl.mzstatic.com/cover-large.jpg', 'role' => 'front_cover', 'provider' => 'apple_books'],
            ['url' => 'https://archive.org/services/img/cover-small.png', 'role' => 'back_cover', 'provider' => 'internet_archive'],
        ], 'books/99-sach-kiem-thu');

        // Hai ảnh khác byte SHA-256 nhưng giống hệt nhau về thị giác -> chỉ lưu 1 ảnh duy nhất
        $this->assertCount(1, $result['saved']);
        $this->assertSame('apple_books', $result['saved'][0]['source_provider']);
    }

    public function test_media_repair_discovers_cover_from_apple_books_when_primary_sources_fail(): void
    {
        $author = Author::query()->create(['name' => 'Nguyễn Nhật Ánh', 'slug' => 'nguyen-nhat-anh']);
        $book = Book::query()->create([
            'title' => 'Cho Tôi Xin Một Vé Đi Tuổi Thơ',
            'slug' => 'cho-toi-xin-mot-ve-di-tuoi-tho',
            'language_code' => 'vi',
            'status' => BookStatus::Draft->value,
            'cover_path' => null,
        ]);
        $book->authors()->attach($author->id);

        $coverBytes = $this->createPatternedImageBytes(260, 380, 'checker_blocks');

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => ['code' => 429]], 429),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'itunes.apple.com/search*' => Http::response([
                'results' => [
                    [
                        'trackId' => 11223344,
                        'trackName' => 'Cho Tôi Xin Một Vé Đi Tuổi Thơ',
                        'artistName' => 'Nguyễn Nhật Ánh',
                        'artworkUrl100' => 'https://is1-ssl.mzstatic.com/image/thumb/Book/100x100bb.jpg',
                    ],
                ],
            ], 200),
            'archive.org/advancedsearch.php*' => Http::response(['response' => ['docs' => []]], 200),
            'is1-ssl.mzstatic.com/*' => Http::response($coverBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        /** @var BookMediaRepairService $repair */
        $repair = app(BookMediaRepairService::class);
        $report = $repair->repairBooks([
            'book_id' => $book->id,
            'dry_run' => false,
        ]);

        $this->assertSame(1, $report['repaired_count']);
        $this->assertSame(1, $report['results'][0]['images_added']);

        $book->refresh();
        $this->assertNotNull($book->cover_path);
        $this->assertTrue(Storage::disk('public')->exists($book->cover_path));
        $this->assertSame(1, BookImage::query()->where('book_id', $book->id)->count());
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
     * Tạo ảnh thật có họa tiết tương phản cao để kiểm thử chuẩn xác cả SHA-256 lẫn perceptual hash.
     */
    private function createPatternedImageBytes(int $width, int $height, string $pattern, string $format = 'png'): string
    {
        $img = imagecreatetruecolor($width, $height);
        $white = imagecolorallocate($img, 245, 245, 245);
        $navy = imagecolorallocate($img, 20, 45, 90);
        $coral = imagecolorallocate($img, 210, 70, 50);

        imagefilledrectangle($img, 0, 0, $width, $height, $white);

        if ($pattern === 'stripes_vertical') {
            imagefilledrectangle($img, 0, 0, (int) ($width * 0.45), $height, $navy);
            imagefilledrectangle($img, (int) ($width * 0.65), (int) ($height * 0.2), $width, (int) ($height * 0.8), $coral);
        } else {
            imagefilledrectangle($img, 0, 0, (int) ($width / 2), (int) ($height / 2), $navy);
            imagefilledrectangle($img, (int) ($width / 2), (int) ($height / 2), $width, $height, $coral);
        }

        ob_start();
        if ($format === 'jpeg') {
            imagejpeg($img, null, 85);
        } else {
            imagepng($img);
        }
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }
}
