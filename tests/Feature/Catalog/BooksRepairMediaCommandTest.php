<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCatalogService;
use App\Services\CatalogImport\BookMediaRepairService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện quy trình sửa chữa & bổ sung hình ảnh sách (`php artisan bookstore:books:repair-media`):
 * sách chưa có ảnh, sách đã có 1 ảnh, lọc trùng SHA-256, từ chối sai ấn bản/tác giả, hỗ trợ JPG/PNG/WebP,
 * fallback Google Books HTTP 429, tính bất biến (idempotent), đường dẫn di động, HTTP 200 media và cô lập Production.
 */
class BooksRepairMediaCommandTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private BookCategory $category;

    private Author $author;

    private Publisher $publisher;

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

        $this->category = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $this->author = Author::query()->create(['name' => 'Tô Hoài', 'slug' => 'to-hoai']);
        $this->publisher = Publisher::query()->create(['name' => 'NXB Kim Đồng', 'slug' => 'nxb-kim-dong']);
    }

    private function makeImageBytes(string $format, int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(150, 200);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        if ($format === 'jpg') {
            imagejpeg($im, null, 90);
        } elseif ($format === 'webp' && function_exists('imagewebp')) {
            imagewebp($im, null, 85);
        } else {
            imagepng($im);
        }
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    private function createBookWithoutImages(string $title = 'Dế Mèn Phiêu Lưu Ký', ?string $isbn = '9786042100001'): Book
    {
        $service = app(BookCatalogService::class);
        $book = $service->createBook($this->superAdmin, [
            'title' => $title,
            'publisher_id' => $this->publisher->id,
            'publication_year' => 2020,
            'language_code' => 'vi',
            'category_ids' => [$this->category->id],
            'author_ids' => [$this->author->id],
        ]);
        $book->update([
            'source_provider' => 'open_library',
            'source_identifier' => '/works/OL99999W',
        ]);
        $service->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'de-men-phieu-luu-ky-mem',
            'isbn' => $isbn,
            'price_vnd' => 75000,
            'status' => EditionStatus::Active->value,
        ]);

        return $book->refresh();
    }

    public function test_repair_media_defaults_to_dry_run_and_apply_saves_jpg_png_webp_with_http_200(): void
    {
        $book = $this->createBookWithoutImages();
        $jpg = $this->makeImageBytes('jpg', 30, 77, 59);
        $png = $this->makeImageBytes('png', 100, 40, 80);
        $webp = $this->makeImageBytes('webp', 45, 90, 140);

        Http::fake([
            'openlibrary.org/works/OL99999W.json*' => Http::response(['covers' => [555111]], 200),
            'openlibrary.org/works/OL99999W/editions.json*' => Http::response(['entries' => []], 200),
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    [
                        'id' => 'gb-dm-1',
                        'volumeInfo' => [
                            'title' => 'Dế Mèn Phiêu Lưu Ký',
                            'authors' => ['Tô Hoài'],
                            'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9786042100001']],
                            'imageLinks' => [
                                'large' => 'https://books.google.com/dm-2.png',
                                'medium' => 'https://books.google.com/dm-3.webp',
                            ],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'covers.openlibrary.org/b/isbn/9786042100001-L.jpg*' => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg']),
            'covers.openlibrary.org/b/id/555111-L.jpg*' => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg']), // trùng byte -> tự khử trùng
            'books.google.com/dm-2.png' => Http::response($png, 200, ['Content-Type' => 'image/png']),
            'books.google.com/dm-3.webp' => Http::response($webp, 200, ['Content-Type' => 'image/webp']),
        ]);

        // 1. Mặc định DRY-RUN không ghi DB hay tệp tin
        $this->artisan('bookstore:books:repair-media', ['--book' => $book->id])
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();
        $this->assertNull($book->refresh()->cover_path);
        $this->assertSame(0, BookImage::query()->where('book_id', $book->id)->count());

        // 2. Chạy với --apply: lưu 3 ảnh thật khác nhau (JPG, PNG, WebP) vào thư mục di động của sách
        $this->artisan('bookstore:books:repair-media', ['--book' => $book->id, '--apply' => true])
            ->expectsOutputToContain('Hoàn tất bổ sung ảnh')
            ->assertSuccessful();

        $book->refresh();
        $expectedPrefix = "books/{$book->id}-de-men-phieu-luu-ky/images/";
        $this->assertNotNull($book->cover_path);
        $this->assertStringStartsWith($expectedPrefix, $book->cover_path);
        $this->assertSame(3, BookImage::query()->where('book_id', $book->id)->count());

        // Không làm thay đổi metadata cốt lõi (tiêu đề, SKU, giá, tồn kho, trạng thái)
        $this->assertSame('Dế Mèn Phiêu Lưu Ký', $book->title);
        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertSame('de-men-phieu-luu-ky-mem', $book->editions->firstOrFail()->sku);
        $this->assertSame(75000, $book->editions->firstOrFail()->price_vnd);

        // Route media Laravel trả về HTTP 200 cho Super Admin
        $this->actingAs($this->superAdmin)->get((string) $book->coverUrl())->assertOk();
        foreach ($book->images as $img) {
            $this->actingAs($this->superAdmin)->get($img->url())->assertOk();
        }

        // 3. Chạy lặp lần 2 phải bất biến (idempotent, không thêm ảnh trùng)
        $repeat = app(BookMediaRepairService::class)->repairSingleBook($book->refresh(), false);
        $this->assertSame(0, $repeat['images_added']);
        $this->assertSame(3, BookImage::query()->where('book_id', $book->id)->count());
    }

    public function test_rejects_wrong_edition_isbn_and_mismatched_author_and_falls_back_on_google_429(): void
    {
        $book = $this->createBookWithoutImages('Dế Mèn Phiêu Lưu Ký', '9786042100001');
        $wrongImg = $this->makeImageBytes('png', 200, 10, 10);
        $rightImg = $this->makeImageBytes('jpg', 10, 120, 40);

        Http::fake([
            'openlibrary.org/works/OL99999W.json*' => Http::response([], 200),
            'openlibrary.org/works/OL99999W/editions.json*' => Http::response(['entries' => []], 200),
            // Google Books trả 429 -> fallback sang Open Library
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => 'rateLimitExceeded'], 429),
            'openlibrary.org/search.json*' => Http::response([
                'docs' => [
                    // Sai ISBN (ấn bản khác / sách khác) -> PHẢI BỊ TỪ CHỐI
                    [
                        'key' => '/works/OL-WRONG',
                        'title' => 'Dế Mèn Phiêu Lưu Ký',
                        'author_name' => ['Tô Hoài'],
                        'isbn' => ['9789999999999'],
                        'cover_i' => 888888,
                    ],
                    // Sai tác giả -> PHẢI BỊ TỪ CHỐI
                    [
                        'key' => '/works/OL-WRONG-AUTHOR',
                        'title' => 'Dế Mèn Phiêu Lưu Ký',
                        'author_name' => ['Tác Giả Hoàn Toàn Khác'],
                        'cover_i' => 777777,
                    ],
                    // Đúng ISBN & đúng tác giả -> ĐƯỢC CHẤP NHẬN
                    [
                        'key' => '/works/OL-RIGHT',
                        'title' => 'Dế Mèn Phiêu Lưu Ký',
                        'author_name' => ['Tô Hoài'],
                        'isbn' => ['9786042100001'],
                        'cover_i' => 666666,
                    ],
                ],
            ], 200),
            'covers.openlibrary.org/b/isbn/9786042100001-L.jpg*' => Http::response('', 404),
            'covers.openlibrary.org/b/id/888888-L.jpg*' => Http::response($wrongImg, 200, ['Content-Type' => 'image/png']),
            'covers.openlibrary.org/b/id/777777-L.jpg*' => Http::response($wrongImg, 200, ['Content-Type' => 'image/png']),
            'covers.openlibrary.org/b/id/666666-L.jpg*' => Http::response($rightImg, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $result = app(BookMediaRepairService::class)->repairSingleBook($book, false);

        $this->assertSame('repaired', $result['status']);
        $this->assertSame(1, $result['images_added']);
        $saved = BookImage::query()->where('book_id', $book->id)->firstOrFail();
        $this->assertStringContainsString('666666', (string) $saved->source_url);
        $this->assertTrue(Cache::get('catalog_import:google_books:rate_limited') === true);
    }

    public function test_preserves_existing_cover_when_appending_images_and_blocks_in_production(): void
    {
        $book = $this->createBookWithoutImages('Đất Rừng Phương Nam', null);
        $existingBytes = $this->makeImageBytes('png', 15, 55, 45);
        $existingPath = "books/{$book->id}-dat-rung-phuong-nam/images/cover.png";
        Storage::disk('public')->put($existingPath, $existingBytes);
        $book->update(['cover_path' => $existingPath]);
        BookImage::query()->create([
            'book_id' => $book->id,
            'image_path' => $existingPath,
            'role' => 'cover',
            'alt_text' => $book->title,
            'mime_type' => 'image/png',
            'width' => 150,
            'height' => 200,
            'size_bytes' => strlen($existingBytes),
            'content_hash' => hash('sha256', $existingBytes),
            'source_provider' => 'manual_upload',
            'sort_order' => 0,
        ]);

        $newBytes = $this->makeImageBytes('jpg', 140, 80, 30);

        Http::fake([
            'openlibrary.org/works/OL99999W.json*' => Http::response(['covers' => [111222]], 200),
            'openlibrary.org/works/OL99999W/editions.json*' => Http::response(['entries' => []], 200),
            'www.googleapis.com/books/v1/volumes*' => Http::response(['items' => []], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'covers.openlibrary.org/b/id/111222-L.jpg*' => Http::response($newBytes, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $result = app(BookMediaRepairService::class)->repairSingleBook($book->refresh(), false);
        $this->assertSame('repaired', $result['status']);
        $this->assertSame(1, $result['images_added']);
        $this->assertSame(2, BookImage::query()->where('book_id', $book->id)->count());
        // Giữ nguyên ảnh bìa chính ban đầu, không ghi đè
        $this->assertSame($existingPath, $book->refresh()->cover_path);

        // Chặn tuyệt đối trong môi trường Production
        config(['app.env' => 'production', 'bookstore.dev_tools_enabled' => true]);
        $this->artisan('bookstore:books:repair-media', ['--book' => $book->id])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();
    }
}
