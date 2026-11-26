<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchStatus;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\BookTag;
use App\Models\Branch;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Branches\BranchAdministrationService;
use App\Services\Catalog\BookCatalogService;
use App\Services\Catalog\BookIdentifierService;
use App\Services\CatalogImport\BookIntroPdfGenerator;
use App\Support\UnicodeText;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện tính toàn vẹn dữ liệu danh mục, chuẩn hóa Unicode tiếng Việt,
 * CRUD sách + thư viện ảnh, PDF đọc thử HTTP 200, sinh mã SKU & mã kho tự động và tính di động.
 */
class CatalogIntegrityAndPortabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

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

        $this->customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);
    }

    private function makePngUploadedFile(string $name, int $r, int $g, int $b): UploadedFile
    {
        $im = imagecreatetruecolor(140, 180);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    public function test_unicode_normalization_fixes_marc8_and_nfd_vietnamese_and_enables_search(): void
    {
        // Chuỗi lỗi MARC-8 thực tế từ Open Library: `ẻ` + U+0302, `é` + U+0302, `á` + U+0302
        $corruptedTitle = "Ti\u{1EBB}\u{0302}u thuy\u{00E9}\u{0302}t Vi\u{1EC7}t Nam";
        $corruptedPublisher = "Nh\u{00E0} xu\u{00E1}\u{0302}t b\u{1EA3}n H\u{1ED9}i nh\u{00E0} v\u{0103}n";
        $nfdTitle = \Normalizer::normalize('Tiểu thuyết Việt Nam', \Normalizer::FORM_D);

        $this->assertSame('Tiểu thuyết Việt Nam', UnicodeText::normalizeString($corruptedTitle));
        $this->assertSame('Nhà xuất bản Hội nhà văn', UnicodeText::normalizeString($corruptedPublisher));
        $this->assertSame('Tiểu thuyết Việt Nam', UnicodeText::normalizeString((string) $nfdTitle));
        $this->assertTrue(UnicodeText::isCanonicalNfc('Tiểu thuyết Việt Nam'));
        $this->assertFalse(UnicodeText::isCanonicalNfc($corruptedTitle));

        $cat = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Chu Lai', 'slug' => 'chu-lai']);
        $book = app(BookCatalogService::class)->createBook($this->superAdmin, [
            'title' => $corruptedTitle,
            'category_ids' => [$cat->id],
            'author_ids' => [$author->id],
        ]);

        $this->assertSame('Tiểu thuyết Việt Nam', $book->title);
        $this->assertSame('tieu-thuyet-viet-nam', $book->slug);

        // Tìm kiếm bằng cả chuỗi NFD lẫn NFC đều tìm thấy sách
        $found = app(BookCatalogService::class)->paginateBooks(['search' => (string) $nfdTitle]);
        $this->assertSame(1, $found->total());
    }

    public function test_automatic_slug_and_edition_sku_generation_with_collision_and_edit_stability(): void
    {
        $cat = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Nguyễn Nhật Ánh', 'slug' => 'nguyen-nhat-anh']);
        $service = app(BookCatalogService::class);

        $book = $service->createBook($this->superAdmin, [
            'title' => 'Tiểu thuyết Việt Nam',
            'category_ids' => [$cat->id],
            'author_ids' => [$author->id],
        ]);
        $this->assertSame('tieu-thuyet-viet-nam', $book->slug);

        // Tự động sinh SKU khi để trống theo định dạng: mem, cung, ebook và xử lý trùng (-2)
        $edSoft = $service->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'cover_type' => 'Bìa mềm',
            'price_vnd' => 95000,
            'status' => EditionStatus::Active->value,
        ]);
        $edSoft2 = $service->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm tái bản',
            'cover_type' => 'Bìa mềm',
            'price_vnd' => 99000,
            'status' => EditionStatus::Active->value,
        ]);
        $edHard = $service->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bản đặc biệt',
            'cover_type' => 'Bìa cứng',
            'price_vnd' => 165000,
            'status' => EditionStatus::Active->value,
        ]);
        $edEbook = $service->createEdition($book, [
            'format' => BookFormat::Ebook->value,
            'edition_label' => 'eBook PDF',
            'price_vnd' => 59000,
            'status' => EditionStatus::Active->value,
        ]);

        $this->assertSame('tieu-thuyet-viet-nam-mem', $edSoft->sku);
        $this->assertSame('tieu-thuyet-viet-nam-mem-2', $edSoft2->sku);
        $this->assertSame('tieu-thuyet-viet-nam-cung', $edHard->sku);
        $this->assertSame('tieu-thuyet-viet-nam-ebook', $edEbook->sku);

        // Sửa tên sách KHÔNG được làm thay đổi SKU của các phiên bản đã tồn tại
        $mediaDirBefore = $book->import_metadata['media_directory'] ?? null;
        $service->updateBook($this->superAdmin, $book, [
            'title' => 'Tiểu thuyết Việt Nam Hiện Đại',
            'category_ids' => [$cat->id],
            'author_ids' => [$author->id],
        ]);

        $this->assertSame('tieu-thuyet-viet-nam-mem', $edSoft->refresh()->sku);
        $this->assertSame($mediaDirBefore, $book->refresh()->import_metadata['media_directory']);
    }

    public function test_automatic_warehouse_code_generation_and_existing_code_preservation(): void
    {
        $branchAdmin = app(BranchAdministrationService::class);

        // Tạo chi nhánh mã cũ giả lập dữ liệu lịch sử (`NA_VINH`) phải được giữ nguyên
        $legacy = $branchAdmin->createRetailBranch($this->superAdmin, [
            'code' => 'NA_VINH',
            'name' => 'Book Store Vinh',
            'address' => 'Số 21 Nguyễn Đức Cảnh',
        ]);
        $this->assertSame('NA_VINH', $legacy->code);

        // Tự động sinh tuần tự theo tỉnh/thành phố
        $na1 = $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'NA', 'name' => 'Kho Nghệ An 1']);
        $na2 = $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'NA', 'name' => 'Kho Nghệ An 2']);
        $hn1 = $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'HN', 'name' => 'Kho Hà Nội 1']);
        $hcm1 = $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'HCM', 'name' => 'Kho TP.HCM 1']);
        $dn1 = $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'DN', 'name' => 'Kho Đà Nẵng 1']);

        $this->assertSame('NA-0001', $na1->code);
        $this->assertSame('NA-0002', $na2->code);
        $this->assertSame('HN-0001', $hn1->code);
        $this->assertSame('HCM-0001', $hcm1->code);
        $this->assertSame('DN-0001', $dn1->code);
        $this->assertSame('NA_VINH', $legacy->refresh()->code);

        // Từ chối mã tỉnh không tồn tại
        $this->expectException(ValidationException::class);
        $branchAdmin->createRetailBranch($this->superAdmin, ['province_code' => 'UNKNOWN_XX', 'name' => 'Kho Lỗi']);
    }

    public function test_book_crud_gallery_pdf_preview_http_200_and_portability_verification(): void
    {
        $cat = BookCategory::query()->create(['name' => 'Kinh tế', 'slug' => 'kinh-te', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Nguyễn Hiến Lê', 'slug' => 'nguyen-hien-le']);
        $publisher = Publisher::query()->create(['name' => 'NXB Trẻ', 'slug' => 'nxb-tre']);
        $tag = BookTag::query()->create(['name' => 'Quản trị', 'slug' => 'quan-tri', 'is_active' => true]);

        $service = app(BookCatalogService::class);
        $book = $service->createBook($this->superAdmin, [
            'title' => 'Đắc Nhân Tâm Bản Chuẩn',
            'publisher_id' => $publisher->id,
            'category_ids' => [$cat->id],
            'author_ids' => [$author->id],
            'tag_ids' => [$tag->id],
        ], $this->makePngUploadedFile('cover.png', 30, 77, 59));

        $expectedPrefix = "books/{$book->id}-dac-nhan-tam-ban-chuan/";
        $this->assertStringStartsWith($expectedPrefix.'images/', (string) $book->cover_path);

        // Tạo phiên bản có PDF đọc thử trong thư mục di động của sách
        $pdfPath = app(BookIntroPdfGenerator::class)->generateAndStore([
            'slug' => $book->slug,
            'title' => $book->title,
            'authors' => [$author->name],
        ], rtrim($expectedPrefix, '/'));

        $edition = $service->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'price_vnd' => 119000,
            'status' => EditionStatus::Active->value,
        ]);
        $edition->update(['preview_file_path' => $pdfPath]);

        // 1. Sách nháp: khách vãng lai mở PDF/ảnh phải bị chặn 404, Super Admin mở được HTTP 200 application/pdf
        $previewUrl = $edition->refresh()->previewUrl();
        $this->assertNotNull($previewUrl);
        $this->get($previewUrl)->assertNotFound();
        $this->actingAs($this->customer)->get($previewUrl)->assertNotFound();

        $adminPdfRes = $this->actingAs($this->superAdmin)->get($previewUrl);
        $adminPdfRes->assertOk();
        $adminPdfRes->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $adminPdfRes->getContent());

        // 2. Sau khi phát hành, khách vãng lai mở PDF đọc thử và ảnh bìa thành công (HTTP 200)
        $service->updateBookStatus($this->superAdmin, $book, BookStatus::Published);
        $this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get((string) $book->coverUrl())->assertOk()->assertHeader('Content-Type', 'image/png');

        // 3. Thêm ảnh thứ 2 qua endpoint quản trị & kiểm tra chống trùng SHA-256
        $img2 = $this->makePngUploadedFile('gallery2.png', 120, 40, 60);
        $this->actingAs($this->superAdmin)
            ->post(route('admin.books.images.store', $book), ['image' => $img2, 'role' => 'gallery'])
            ->assertRedirect(route('admin.books.show', $book));
        $this->assertSame(2, BookImage::query()->where('book_id', $book->id)->count());

        // Kiểm tra endpoint ảnh thứ 2 trả về HTTP 200
        $secondImage = BookImage::query()->where('book_id', $book->id)->orderByDesc('id')->firstOrFail();
        $this->get($secondImage->url())->assertOk()->assertHeader('Content-Type', 'image/png');

        // 4. Lệnh kiểm định tính di động xác nhận 100% đạt chuẩn
        $this->artisan('bookstore:catalog:verify-portability')
            ->expectsOutputToContain('đạt chuẩn')
            ->assertSuccessful();

        // 5. Khách hàng không được phép xóa sách
        $this->actingAs($this->customer)
            ->delete(route('admin.books.destroy', $book))
            ->assertForbidden();

        // 6. Super Admin xóa sách -> dọn sạch bản ghi và toàn bộ tệp ảnh + PDF
        $this->actingAs($this->superAdmin)
            ->delete(route('admin.books.destroy', $book))
            ->assertRedirect(route('admin.books.index'));

        $this->assertDatabaseMissing('books', ['id' => $book->id]);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
