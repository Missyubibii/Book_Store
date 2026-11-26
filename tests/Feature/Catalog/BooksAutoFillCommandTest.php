<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCatalogService;
use App\Services\CatalogImport\BookAutoFillService;
use App\Services\CatalogImport\BookMediaImportService;
use App\Services\CatalogImport\BookPricingService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện công cụ nhập sách thật `php artisan bookstore:books:auto-fill`:
 * giá bán VNĐ xác thực & đề xuất, tải ảnh chống SSRF/chống trùng SHA-256, tạo PDF Bản giới thiệu sách,
 * tồn kho ban đầu = 0, nhập 1 cuốn & chạy lặp lấy sách mới, cô lập Dev/Prod và rollback dọn tệp.
 */
class BooksAutoFillCommandTest extends TestCase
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

    /**
     * Tạo byte ảnh PNG thật (120x160px) bằng PHP GD phục vụ kiểm định byte ảnh và hash SHA-256.
     */
    private function makeValidPngBytes(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(120, 160);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    /**
     * Tạo byte ảnh JPEG thật (120x160px) bằng PHP GD.
     */
    private function makeValidJpegBytes(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(120, 160);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagejpeg($im, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    /**
     * Tạo byte ảnh WebP thật (120x160px) bằng PHP GD.
     */
    private function makeValidWebpBytes(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(120, 160);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagewebp($im, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public function test_one_book_auto_fill_persists_full_metadata_price_gallery_pdf_and_zero_stock(): void
    {
        $img1 = $this->makeValidPngBytes(30, 77, 59);
        $img2 = $this->makeValidPngBytes(45, 95, 72);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    [
                        'id' => 'gb-autofill-1',
                        'volumeInfo' => [
                            'title' => 'Số Đỏ',
                            'authors' => ['Vũ Trọng Phụng'],
                            'publisher' => 'NXB Văn Học',
                            'publishedDate' => '2021-05-10',
                            'description' => 'Tác phẩm tiểu thuyết hiện thực trào phúng tiêu biểu của văn học Việt Nam.',
                            'categories' => ['Tiểu thuyết'],
                            'language' => 'vi',
                            'pageCount' => 240,
                            'industryIdentifiers' => [
                                ['type' => 'ISBN_13', 'identifier' => '9786049991112'],
                                ['type' => 'ISBN_10', 'identifier' => '604999111X'],
                            ],
                            'imageLinks' => [
                                'large' => 'https://books.google.com/img-front.png',
                                'medium' => 'https://books.google.com/img-back.png',
                                'thumbnail' => 'https://books.google.com/img-front.png', // trùng URL -> phải khử trùng
                            ],
                        ],
                        'saleInfo' => [
                            'country' => 'VN',
                            'retailPrice' => [
                                'amount' => 100000,
                                'currencyCode' => 'VND',
                            ],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'covers.openlibrary.org/b/isbn/*' => Http::response('', 404),
            'books.google.com/img-front.png' => Http::response($img1, 200, ['Content-Type' => 'image/png']),
            'books.google.com/img-back.png' => Http::response($img2, 200, ['Content-Type' => 'image/png']),
        ]);

        $this->artisan('bookstore:books:auto-fill', [
            '--limit' => 1,
            '--category' => 'van-hoc',
            '--profile' => 'relaxed',
            '--without-ai' => true,
        ])
            ->expectsOutputToContain('1 / 1')
            ->expectsOutputToContain('2/5 ảnh')
            ->assertSuccessful();

        /** @var Book $book */
        $book = Book::query()->with(['authors', 'publisher', 'categories', 'tags', 'editions', 'images'])->firstOrFail();

        $this->assertSame('Số Đỏ', $book->title);
        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertSame('google_books', $book->source_provider);
        $this->assertSame('gb-autofill-1', $book->source_identifier);
        $this->assertNotNull($book->cover_path);
        Storage::disk('public')->assertExists($book->cover_path);

        // Kiểm tra thư viện ảnh không nhân bản ảnh trùng và ghi nhận cảnh báo thiếu < 5 ảnh trung thực
        $this->assertCount(2, $book->images);
        $this->assertSame(2, BookImage::query()->where('book_id', $book->id)->count());
        $this->assertSame(5, $book->import_metadata['images_target'] ?? null);
        $warningsText = implode(' | ', (array) ($book->import_metadata['warnings'] ?? []));
        $this->assertStringContainsString('2/5 hình ảnh thật khác nhau', $warningsText);

        // Kiểm tra phiên bản sách in: giá tham chiếu 100.000 ₫ -> bán 95.000 ₫, tồn kho = 0, có PDF Bản giới thiệu sách
        /** @var BookEdition $edition */
        $edition = $book->editions->firstOrFail();
        $this->assertSame(95000, $edition->price_vnd);
        $this->assertSame(100000, $edition->compare_at_price_vnd);
        $this->assertSame('verified_reference', $edition->price_verification_status);
        $this->assertSame(0, $edition->stock_quantity);
        $this->assertNotNull($edition->preview_file_path);
        Storage::disk('public')->assertExists($edition->preview_file_path);

        $pdfBytes = (string) Storage::disk('public')->get($edition->preview_file_path);
        $this->assertStringStartsWith('%PDF-1.4', $pdfBytes);
        $this->assertStringContainsString('BAN GIOI THIEU SACH', $pdfBytes);

        // Bản nháp bị ẩn trên Storefront (/sach/{slug} -> 404) nhưng Super Admin xem được trang chi tiết
        $this->get(route('storefront.books.show', $book))->assertNotFound();
        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.show', $book))
            ->assertOk()
            ->assertSeeText('Số Đỏ')
            ->assertSeeText('95.000 ₫')
            ->assertSeeText('Chưa nhập kho')
            ->assertSeeText('Xem bản giới thiệu sách');
    }

    public function test_pricing_fallback_generates_deterministic_vnd_without_fake_discount_and_ssrf_blocks_untrusted_host(): void
    {
        /** @var BookPricingService $pricing */
        $pricing = app(BookPricingService::class);

        $p1 = $pricing->resolvePrice([
            'title' => 'Kiến Trúc Phần Mềm',
            'parent_category_slug' => 'cong-nghe-thong-tin',
            'page_count' => 360,
        ]);
        $p2 = $pricing->resolvePrice([
            'title' => 'Kiến Trúc Phần Mềm',
            'parent_category_slug' => 'cong-nghe-thong-tin',
            'page_count' => 360,
        ]);

        $this->assertSame($p1['price_vnd'], $p2['price_vnd']); // Tất định, không ngẫu nhiên
        $this->assertGreaterThanOrEqual(129000, $p1['price_vnd']);
        $this->assertLessThanOrEqual(399000, $p1['price_vnd']);
        $this->assertNull($p1['compare_at_price_vnd']); // Tuyệt đối không tạo giá gốc giả
        $this->assertSame('recommended', $p1['price_verification_status']);

        /** @var BookMediaImportService $media */
        $media = app(BookMediaImportService::class);
        $this->assertFalse($media->isTrustedPublicUrl('http://127.0.0.1/secret.png'));
        $this->assertFalse($media->isTrustedPublicUrl('https://evil.example.com/cover.jpg'));
        $this->assertTrue($media->isTrustedPublicUrl('https://covers.openlibrary.org/b/id/123-L.jpg'));
    }

    public function test_repeated_runs_import_new_unique_books_and_production_blocks_command(): void
    {
        $png = $this->makeValidPngBytes(10, 80, 120);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    [
                        'id' => 'gb-repeat-1',
                        'volumeInfo' => [
                            'title' => 'Cuốn Sách Một',
                            'authors' => ['Tác Giả A'],
                            'language' => 'vi',
                            'imageLinks' => ['thumbnail' => 'https://books.google.com/c1.png'],
                        ],
                    ],
                    [
                        'id' => 'gb-repeat-2',
                        'volumeInfo' => [
                            'title' => 'Cuốn Sách Hai',
                            'authors' => ['Tác Giả B'],
                            'language' => 'vi',
                            'imageLinks' => ['thumbnail' => 'https://books.google.com/c2.png'],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'books.google.com/*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        // Đợt 1: nhập 1 cuốn mới (dùng hồ sơ relaxed vì fixture chỉ cấp 1 ảnh bìa)
        $this->artisan('bookstore:books:auto-fill', ['--limit' => 1, '--category' => 'van-hoc', '--profile' => 'relaxed', '--without-ai' => true])
            ->assertSuccessful();
        $this->assertSame(1, Book::query()->count());

        // Đợt 2: bỏ qua cuốn 1 đã tồn tại và nhập thêm 1 cuốn MỚI (tổng = 2)
        $this->artisan('bookstore:books:auto-fill', ['--limit' => 1, '--category' => 'van-hoc', '--profile' => 'relaxed', '--without-ai' => true])
            ->assertSuccessful();
        $this->assertSame(2, Book::query()->count());

        // Production chặn tuyệt đối lệnh auto-fill
        config(['app.env' => 'production', 'bookstore.dev_tools_enabled' => true]);
        $this->artisan('bookstore:books:auto-fill', ['--limit' => 1, '--dry-run' => true])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();
    }

    public function test_rollback_cleans_up_stored_images_and_pdf_when_database_write_fails(): void
    {
        $png = $this->makeValidPngBytes(90, 40, 40);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::sequence()
                ->push([
                    'items' => [
                        [
                            'id' => 'gb-fail-1',
                            'volumeInfo' => [
                                'title' => 'Sách Lỗi Giao Dịch',
                                'authors' => ['Tác Giả Lỗi'],
                                'language' => 'vi',
                                'imageLinks' => ['thumbnail' => 'https://books.google.com/fail.png'],
                            ],
                        ],
                    ],
                ], 200)
                ->whenEmpty(Http::response(['items' => []], 200)),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'books.google.com/fail.png' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $mockBookService = $this->createMock(BookCatalogService::class);
        $mockBookService->expects($this->once())
            ->method('createBook')
            ->willThrowException(new RuntimeException('Giả lập lỗi DB rollback'));
        $this->app->instance(BookCatalogService::class, $mockBookService);

        $report = app(BookAutoFillService::class)->execute($this->superAdmin, [
            'limit' => 1,
            'category' => 'van-hoc',
            'enable_gemini' => false,
            'dry_run' => false,
        ]);

        $this->assertSame(0, $report['imported_count']);
        $this->assertSame(1, $report['failed_count']);
        // Toàn bộ tệp ảnh và PDF tạo tạm đã bị dọn sạch sau rollback
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_five_distinct_images_across_jpeg_png_webp_are_validated_stored_and_rendered_on_admin_and_storefront(): void
    {
        $img1Jpg = $this->makeValidJpegBytes(30, 77, 59);
        $img2Png = $this->makeValidPngBytes(55, 110, 85);
        $img3Webp = $this->makeValidWebpBytes(80, 140, 110);
        $img4Jpg = $this->makeValidJpegBytes(120, 70, 50);
        $img5Png = $this->makeValidPngBytes(40, 90, 150);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    [
                        'id' => 'gb-five-imgs',
                        'volumeInfo' => [
                            'title' => 'Dế Mèn Phiêu Lưu Ký',
                            'authors' => ['Tô Hoài'],
                            'publisher' => 'NXB Kim Đồng',
                            'publishedDate' => '2022',
                            'description' => 'Tác phẩm văn học thiếu nhi kinh điển Việt Nam.',
                            'categories' => ['Thiếu nhi', 'Phiêu lưu'],
                            'language' => 'vi',
                            'pageCount' => 180,
                            'industryIdentifiers' => [
                                ['type' => 'ISBN_13', 'identifier' => '9786042223334'],
                            ],
                            'imageLinks' => [
                                'large' => 'https://books.google.com/dm-1.jpg',
                                'medium' => 'https://books.google.com/dm-2.png',
                                'thumbnail' => 'https://books.google.com/dm-3.webp',
                                'smallThumbnail' => 'https://books.google.com/dm-dup.jpg', // trùng byte với img1 -> bị khử trùng
                            ],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'books.google.com/dm-1.jpg' => Http::response($img1Jpg, 200, ['Content-Type' => 'image/jpeg']),
            'books.google.com/dm-2.png' => Http::response($img2Png, 200, ['Content-Type' => 'image/png']),
            'books.google.com/dm-3.webp' => Http::response($img3Webp, 200, ['Content-Type' => 'image/webp']),
            'books.google.com/dm-dup.jpg' => Http::response($img1Jpg, 200, ['Content-Type' => 'image/jpeg']),
            'covers.openlibrary.org/b/isbn/9786042223334-L.jpg*' => Http::response($img4Jpg, 200, ['Content-Type' => 'image/jpeg']),
            'archive.org/services/img/dm-5.png' => Http::response($img5Png, 200, ['Content-Type' => 'image/png']),
        ]);

        // Kiểm tra trực tiếp BookMediaImportService đủ 5 ảnh thật đa định dạng (JPEG/PNG/WebP), bỏ qua ảnh trùng & SSRF
        /** @var BookMediaImportService $media */
        $media = app(BookMediaImportService::class);
        $mediaCheck = $media->fetchAndStoreImages('de-men-phieu-luu-ky', [
            ['url' => 'https://books.google.com/dm-1.jpg', 'role' => 'front_cover', 'provider' => 'google_books'],
            ['url' => 'http://127.0.0.1/ssrf.png', 'role' => 'back_cover', 'provider' => 'evil'],
            ['url' => 'https://books.google.com/dm-2.png', 'role' => 'back_cover', 'provider' => 'google_books'],
            ['url' => 'https://books.google.com/dm-3.webp', 'role' => 'alternate', 'provider' => 'google_books'],
            ['url' => 'https://books.google.com/dm-dup.jpg', 'role' => 'preview_page', 'provider' => 'google_books'],
            ['url' => 'https://covers.openlibrary.org/b/isbn/9786042223334-L.jpg?default=false', 'role' => 'preview_page', 'provider' => 'open_library_cover'],
            ['url' => 'https://archive.org/services/img/dm-5.png', 'role' => 'gallery', 'provider' => 'archive_org'],
        ]);

        $this->assertCount(5, $mediaCheck['saved']);
        $mimes = array_column($mediaCheck['saved'], 'mime_type');
        $this->assertContains('image/jpeg', $mimes);
        $this->assertContains('image/png', $mimes);
        $this->assertContains('image/webp', $mimes);
        foreach ($mediaCheck['saved'] as $savedImg) {
            Storage::disk('public')->assertExists($savedImg['image_path']);
        }

        // Chạy lệnh CLI với nguồn cung cấp 4 ảnh khác nhau (3 Google Books + 1 Open Library ISBN) ở chế độ relaxed
        $this->artisan('bookstore:books:auto-fill', [
            '--limit' => 1,
            '--category' => 'thieu-nhi',
            '--profile' => 'relaxed',
            '--without-ai' => true,
        ])
            ->expectsOutputToContain('4/5 ảnh')
            ->assertSuccessful();

        /** @var Book $book */
        $book = Book::query()->with(['images', 'editions'])->firstOrFail();
        $this->assertCount(4, $book->images);

        // Bổ sung ảnh thứ 5 thật và xuất bản để xác minh hiển thị trên cả Admin và Storefront
        BookImage::query()->create([
            'book_id' => $book->id,
            'book_edition_id' => $book->editions->first()->id,
            'image_path' => $mediaCheck['saved'][4]['image_path'],
            'role' => 'gallery',
            'alt_text' => $book->title,
            'mime_type' => $mediaCheck['saved'][4]['mime_type'],
            'width' => $mediaCheck['saved'][4]['width'],
            'height' => $mediaCheck['saved'][4]['height'],
            'size_bytes' => $mediaCheck['saved'][4]['size_bytes'],
            'content_hash' => $mediaCheck['saved'][4]['content_hash'],
            'source_provider' => 'archive_org',
            'source_url' => 'https://archive.org/services/img/dm-5.png',
            'sort_order' => 4,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.show', $book))
            ->assertOk()
            ->assertSee('data-bd-gallery', false)
            ->assertSee('data-bd-main-img', false)
            ->assertSee('aria-label="Thư viện hình ảnh sản phẩm"', false);

        $book->update(['status' => BookStatus::Published]);

        $storefrontResponse = $this->get(route('storefront.books.show', $book))
            ->assertOk()
            ->assertSeeText('Dế Mèn Phiêu Lưu Ký')
            ->assertSee('bs-sf-book-gallery-strip', false);

        $this->assertStringNotContainsStringIgnoringCase('demo', $storefrontResponse->getContent());
    }
}
