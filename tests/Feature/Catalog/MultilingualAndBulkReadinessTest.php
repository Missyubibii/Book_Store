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
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCatalogService;
use App\Services\Catalog\CatalogTaxonomyService;
use App\Services\CatalogImport\BookAutoFillService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử danh mục đa ngôn ngữ (Tiếng Việt & Tiếng Anh), cổng chất lượng nhập hàng loạt
 * (loại tiêu đề chung chung, yêu cầu ảnh bìa thật, mạch ngắt HTTP 429) và lệnh chuẩn hóa Unicode.
 */
class MultilingualAndBulkReadinessTest extends TestCase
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

    private function makePng(int $r, int $g, int $b): string
    {
        $im = imagecreatetruecolor(150, 200);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    public function test_multilingual_vietnamese_english_malformed_unicode_and_accented_latin_import(): void
    {
        $png1 = $this->makePng(30, 77, 59);
        $png2 = $this->makePng(40, 80, 120);
        $png3 = $this->makePng(120, 60, 40);
        $png4 = $this->makePng(90, 90, 90);

        Http::fake([
            'www.googleapis.com/books/v1/volumes*' => Http::response([
                'items' => [
                    // 1. Sách tiếng Việt chuẩn
                    [
                        'id' => 'gb-vi-1',
                        'volumeInfo' => [
                            'title' => 'Đất Rừng Phương Nam',
                            'authors' => ['Đoàn Giỏi'],
                            'publisher' => 'NXB Kim Đồng',
                            'publishedDate' => '2020',
                            'description' => 'Tác phẩm kinh điển về thiên nhiên và con người Nam Bộ.',
                            'language' => 'vi',
                            'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9786042111111']],
                            'imageLinks' => ['large' => 'https://books.google.com/vi1.png'],
                        ],
                    ],
                    // 2. Sách tiếng Việt lỗi tổ hợp dấu MARC-8
                    [
                        'id' => 'gb-vi-marc8',
                        'volumeInfo' => [
                            'title' => "Ti\u{1EBB}\u{0302}u thuy\u{00E9}\u{0302}t Mi\u{1EBB}\u{0302}n T\u{00E2}y",
                            'authors' => ['Chu Lai'],
                            'publisher' => "Nh\u{00E0} xu\u{00E1}\u{0302}t b\u{1EA3}n H\u{1ED9}i nh\u{00E0} v\u{0103}n",
                            'publishedDate' => '2019',
                            'language' => 'vi',
                            'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9786042111112']],
                            'imageLinks' => ['large' => 'https://books.google.com/vi2.png'],
                        ],
                    ],
                    // 3. Sách tiếng Anh chuẩn (phải giữ nguyên tiêu đề & mô tả tiếng Anh gốc)
                    [
                        'id' => 'gb-en-1',
                        'volumeInfo' => [
                            'title' => 'Clean Code: A Handbook of Agile Software Craftsmanship',
                            'authors' => ['Robert C. Martin'],
                            'publisher' => 'Prentice Hall',
                            'publishedDate' => '2008',
                            'description' => 'A practical guide to writing readable, maintainable software.',
                            'language' => 'en',
                            'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9780132350884']],
                            'imageLinks' => ['large' => 'https://books.google.com/en1.png'],
                        ],
                    ],
                    // 4. Sách tiếng Anh có ký tự dấu câu & dấu Latin (Émile Zola, Café)
                    [
                        'id' => 'gb-en-accent',
                        'volumeInfo' => [
                            'title' => 'Café & Résumé: Stories from Paris',
                            'authors' => ['Émile Zola'],
                            'publisher' => 'Penguin Classics',
                            'publishedDate' => '2015',
                            'description' => 'Collected essays on urban life and literature.',
                            'language' => 'en',
                            'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9780140449136']],
                            'imageLinks' => ['large' => 'https://books.google.com/en2.png'],
                        ],
                    ],
                ],
            ], 200),
            'openlibrary.org/search.json*' => Http::response(['docs' => []], 200),
            'books.google.com/vi1.png' => Http::response($png1, 200, ['Content-Type' => 'image/png']),
            'books.google.com/vi2.png' => Http::response($png2, 200, ['Content-Type' => 'image/png']),
            'books.google.com/en1.png' => Http::response($png3, 200, ['Content-Type' => 'image/png']),
            'books.google.com/en2.png' => Http::response($png4, 200, ['Content-Type' => 'image/png']),
            'covers.openlibrary.org/*' => Http::response('', 404),
        ]);

        $report = app(BookAutoFillService::class)->execute($this->superAdmin, [
            'limit' => 4,
            'language' => 'all',
            'enable_gemini' => false,
            'require_primary_cover' => true,
            'dry_run' => false,
        ]);

        $this->assertSame(4, $report['imported_count']);

        $viFixed = Book::query()->where('slug', 'tieu-thuyet-mien-tay')->with('publisher')->firstOrFail();
        $this->assertSame('Tiểu thuyết Miển Tây', $viFixed->title);
        $this->assertSame('Nhà xuất bản Hội nhà văn', $viFixed->publisher?->name);
        $this->assertSame('vi', $viFixed->language_code);

        $enBook = Book::query()->where('slug', 'clean-code-a-handbook-of-agile-software-craftsmanship')->with('editions')->firstOrFail();
        $this->assertSame('Clean Code: A Handbook of Agile Software Craftsmanship', $enBook->title);
        $this->assertSame('en', $enBook->language_code);
        $this->assertStringContainsString('maintainable software', (string) $enBook->description);
        $this->assertStringStartsWith('clean-code-a-handbook-of-agile', $enBook->editions->firstOrFail()->sku);

        // PDF giới thiệu sách tiếng Anh dùng khung tiếng Anh chuẩn
        $enPdf = (string) Storage::disk('public')->get((string) $enBook->editions->firstOrFail()->preview_file_path);
        $this->assertStringContainsString('ORIGINAL BOOK INTRODUCTION SHEET', $enPdf);

        // Sách có dấu Latin giữ nguyên tên và tác giả
        $accentBook = Book::query()->where('title', 'Café & Résumé: Stories from Paris')->with('authors')->firstOrFail();
        $this->assertSame('Émile Zola', $accentBook->authors->firstOrFail()->name);

        // Tìm kiếm theo tiêu đề tiếng Anh hoạt động chính xác
        $searchRes = app(BookCatalogService::class)->paginateBooks(['search' => 'Clean Code']);
        $this->assertSame(1, $searchRes->total());
    }

    public function test_quality_gate_skips_generic_headings_missing_covers_and_handles_google_429(): void
    {
        $png = $this->makePng(25, 70, 55);

        Http::fake([
            // Google Books trả 429 -> kích hoạt cooldown & chuyển sang Open Library
            'www.googleapis.com/books/v1/volumes*' => Http::response(['error' => 'rateLimitExceeded'], 429),
            'openlibrary.org/search.json*' => Http::sequence()
                ->push([
                    'docs' => [
                        // 1. Tiêu đề danh mục chung chung không có ISBN -> phải bị loại
                        [
                            'key' => '/works/OL-GEN',
                            'title' => "Ti\u{1EBB}\u{0302}u thuy\u{00E9}\u{0302}t Vi\u{1EC7}t Nam",
                            'author_name' => ['Chu Lai'],
                            'language' => ['vie'],
                        ],
                        // 2. Sách có tác giả nhưng KHÔNG có ảnh bìa tải được -> phải bị bỏ qua
                        [
                            'key' => '/works/OL-NOCOVER',
                            'title' => 'Cuốn Sách Thiếu Ảnh Bìa',
                            'author_name' => ['Tác Giả A'],
                            'language' => ['vie'],
                        ],
                        // 3. Sách hợp lệ có ảnh bìa thật từ Open Library -> được nhập
                        [
                            'key' => '/works/OL-VALID',
                            'title' => 'Dế Mèn Phiêu Lưu Ký',
                            'author_name' => ['Tô Hoài'],
                            'publisher' => ['NXB Kim Đồng'],
                            'cover_i' => 123456,
                            'language' => ['vie'],
                        ],
                    ],
                ], 200)
                ->whenEmpty(Http::response(['docs' => []], 200)),
            'covers.openlibrary.org/b/id/123456-L.jpg*' => Http::response($png, 200, ['Content-Type' => 'image/png']),
        ]);

        $report = app(BookAutoFillService::class)->execute($this->superAdmin, [
            'limit' => 1,
            'category' => 'van-hoc',
            'enable_gemini' => false,
            'require_primary_cover' => true,
            'dry_run' => false,
        ]);

        $this->assertSame(1, $report['imported_count']);
        $this->assertGreaterThanOrEqual(1, $report['skipped_invalid']);
        $this->assertGreaterThanOrEqual(1, $report['skipped_no_cover']);
        $this->assertTrue(Cache::get('catalog_import:google_books:rate_limited') === true);
        $this->assertDatabaseHas('books', ['title' => 'Dế Mèn Phiêu Lưu Ký']);
        $this->assertDatabaseMissing('books', ['title' => 'Cuốn Sách Thiếu Ảnh Bìa']);
    }

    public function test_normalize_unicode_command_preserves_id_slug_sku_price_and_fixes_malformed_records(): void
    {
        // Chèn trực tiếp bản ghi lỗi giống Book ID 1 & Publisher ID 1 thật
        $pubId = DB::table('publishers')->insertGetId([
            'name' => "Nh\u{00E0} xu\u{00E1}\u{0302}t b\u{1EA3}n H\u{1ED9}i nh\u{00E0} v\u{0103}n",
            'slug' => 'nha-xuat-ban-hoi-nha-van',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $bookId = DB::table('books')->insertGetId([
            'title' => "Ti\u{1EBB}\u{0302}u thuy\u{00E9}\u{0302}t Vi\u{1EC7}t Nam",
            'slug' => 'tieu-thuyet-viet-nam',
            'publisher_id' => $pubId,
            'language_code' => 'vi',
            'status' => BookStatus::Draft->value,
            'is_featured' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $edId = DB::table('book_editions')->insertGetId([
            'book_id' => $bookId,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'sku' => 'BK-00001-PRINT',
            'price_vnd' => 189000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Mặc định DRY-RUN không thay đổi CSDL
        $this->artisan('bookstore:catalog:normalize-unicode')
            ->expectsOutputToContain('DRY-RUN')
            ->assertSuccessful();
        $this->assertSame("Ti\u{1EBB}\u{0302}u thuy\u{00E9}\u{0302}t Vi\u{1EC7}t Nam", Book::query()->findOrFail($bookId)->title);

        // 2. Chạy với --apply: chuẩn hóa chính xác và bảo toàn ID, slug, SKU, giá, tồn kho
        $this->artisan('bookstore:catalog:normalize-unicode', ['--apply' => true])
            ->expectsOutputToContain('Đã chuẩn hóa thành công')
            ->assertSuccessful();

        $fixedBook = Book::query()->findOrFail($bookId);
        $fixedPub = Publisher::query()->findOrFail($pubId);
        $fixedEd = BookEdition::query()->findOrFail($edId);

        $this->assertSame('Tiểu thuyết Việt Nam', $fixedBook->title);
        $this->assertSame('tieu-thuyet-viet-nam', $fixedBook->slug);
        $this->assertSame('Nhà xuất bản Hội nhà văn', $fixedPub->name);
        $this->assertSame('BK-00001-PRINT', $fixedEd->sku);
        $this->assertSame(189000, $fixedEd->price_vnd);
        $this->assertSame(0, $fixedEd->stock_quantity);

        // 3. Chạy lại lần 2 bất biến (idempotent)
        $this->artisan('bookstore:catalog:normalize-unicode', ['--apply' => true])
            ->expectsOutputToContain('đã đạt chuẩn Unicode NFC')
            ->assertSuccessful();

        // 4. Kiểm tra CatalogTaxonomyService cũng chuẩn hóa tự động khi tạo mới
        $newPub = app(CatalogTaxonomyService::class)->createPublisher([
            'name' => "Nh\u{00E0} xu\u{00E1}\u{0302}t b\u{1EA3}n Tr\u{1EBB}",
        ]);
        $this->assertSame('Nhà xuất bản Trẻ', $newPub->name);
    }
}
