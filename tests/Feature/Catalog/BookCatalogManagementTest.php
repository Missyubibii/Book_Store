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
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp toàn luồng cho phân hệ Danh mục Sách (Thể loại, Tác giả, NXB, Tác phẩm, Phiên bản in/eBook và Storefront).
 */
class BookCatalogManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    /**
     * Khởi tạo tài khoản Super Admin hiệu lực phục vụ kiểm thử quản trị danh mục.
     */
    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $superAdminRole = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $superAdminRole->id,
        ]);

        return $user;
    }

    public function test_guests_and_customers_cannot_access_admin_catalog_routes(): void
    {
        $this->get(route('admin.books.index'))->assertRedirect(route('login'));
        $this->get(route('admin.catalog.taxonomy.index'))->assertRedirect(route('login'));

        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $this->actingAs($customer)
            ->get(route('admin.books.index'))
            ->assertForbidden();

        $this->actingAs($customer)
            ->get(route('admin.catalog.taxonomy.index'))
            ->assertForbidden();
    }

    public function test_super_admin_can_manage_taxonomy_and_safe_deletion_guards_work(): void
    {
        $admin = $this->createSuperAdmin();

        // 1. Tạo thể loại cha và thể loại con
        $this->actingAs($admin)
            ->post(route('admin.catalog.categories.store'), [
                'name' => 'Văn học',
                'description' => 'Tác phẩm văn học trong và ngoài nước',
                'is_active' => 1,
                'sort_order' => 1,
            ])
            ->assertRedirect(route('admin.catalog.taxonomy.index', ['tab' => 'categories']));

        $parentCategory = BookCategory::query()->where('slug', 'van-hoc')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.catalog.categories.store'), [
                'name' => 'Văn học Việt Nam',
                'parent_id' => $parentCategory->id,
                'is_active' => 1,
                'sort_order' => 2,
            ])
            ->assertRedirect(route('admin.catalog.taxonomy.index', ['tab' => 'categories']));

        $childCategory = BookCategory::query()->where('slug', 'van-hoc-viet-nam')->firstOrFail();

        // Không cho phép tạo vòng lặp cha-con
        $this->actingAs($admin)
            ->patch(route('admin.catalog.categories.update', $parentCategory), [
                'name' => 'Văn học',
                'parent_id' => $childCategory->id,
                'is_active' => 1,
            ])
            ->assertSessionHas('error');

        // Không cho phép xóa thể loại cha khi còn thể loại con
        $this->actingAs($admin)
            ->delete(route('admin.catalog.categories.destroy', $parentCategory))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('book_categories', ['id' => $parentCategory->id]);

        // 2. Tạo Tác giả và Nhà xuất bản
        $this->actingAs($admin)
            ->post(route('admin.catalog.authors.store'), [
                'name' => 'Nguyễn Nhật Ánh',
                'nationality' => 'Việt Nam',
                'bio' => 'Nhà văn chuyên viết cho thanh thiếu niên.',
            ])
            ->assertRedirect(route('admin.catalog.taxonomy.index', ['tab' => 'authors']));

        $this->actingAs($admin)
            ->post(route('admin.catalog.publishers.store'), [
                'name' => 'NXB Trẻ',
                'website' => 'https://nxbtre.com.vn',
                'address' => 'TP. Hồ Chí Minh',
            ])
            ->assertRedirect(route('admin.catalog.taxonomy.index', ['tab' => 'publishers']));

        $this->assertDatabaseHas('authors', ['slug' => 'nguyen-nhat-anh']);
        $this->assertDatabaseHas('publishers', ['slug' => 'nxb-tre']);

        // Hiển thị trang phân loại trên cả 3 tab
        $this->actingAs($admin)
            ->get(route('admin.catalog.taxonomy.index', ['tab' => 'categories']))
            ->assertOk()
            ->assertSeeText('Văn học Việt Nam');

        $this->actingAs($admin)
            ->get(route('admin.catalog.taxonomy.index', ['tab' => 'authors']))
            ->assertOk()
            ->assertSeeText('Nguyễn Nhật Ánh');

        $this->actingAs($admin)
            ->get(route('admin.catalog.taxonomy.index', ['tab' => 'publishers']))
            ->assertOk()
            ->assertSeeText('NXB Trẻ');
    }

    public function test_full_book_work_and_multiformat_editions_lifecycle_with_private_ebook_isolation(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $admin = $this->createSuperAdmin();

        $cat1 = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $cat2 = BookCategory::query()->create(['name' => 'Thiếu nhi', 'slug' => 'thieu-nhi', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Nguyễn Nhật Ánh', 'slug' => 'nguyen-nhat-anh']);
        $publisher = Publisher::query()->create(['name' => 'NXB Trẻ', 'slug' => 'nxb-tre']);

        // 1. Tạo tác phẩm mới (kèm ảnh bìa và nhiều thể loại)
        $cover = UploadedFile::fake()->image('mat-biec.jpg', 400, 600);

        $response = $this->actingAs($admin)->post(route('admin.books.store'), [
            'title' => 'Mắt Biếc',
            'subtitle' => 'Bản in mới',
            'publisher_id' => $publisher->id,
            'publication_year' => 2024,
            'language_code' => 'vi',
            'summary' => 'Câu chuyện tuổi thơ đầy hoài niệm.',
            'description' => 'Mô tả chi tiết tác phẩm Mắt Biếc.',
            'category_ids' => [$cat1->id, $cat2->id],
            'author_ids' => [$author->id],
            'cover' => $cover,
            'is_featured' => 1,
        ]);

        /** @var Book $book */
        $book = Book::query()->where('slug', 'mat-biec')->firstOrFail();
        $response->assertRedirect(route('admin.books.show', $book));

        $this->assertSame(BookStatus::Draft, $book->status);
        $this->assertCount(2, $book->categories);
        $this->assertCount(1, $book->authors);
        $this->assertNotNull($book->cover_path);
        Storage::disk('public')->assertExists($book->cover_path);

        // Không thể phát hành khi chưa có phiên bản đang bán
        $this->actingAs($admin)
            ->patch(route('admin.books.status.update', $book), [
                'status' => BookStatus::Published->value,
            ])
            ->assertSessionHas('error');
        $this->assertSame(BookStatus::Draft, $book->refresh()->status);

        // Khi chưa phát hành, storefront trả 404
        $this->get(route('storefront.books.show', $book))->assertNotFound();

        // 2. Thêm phiên bản Sách in (Printed)
        $printedPreview = UploadedFile::fake()->create('mat-biec-preview.pdf', 120, 'application/pdf');
        $this->actingAs($admin)
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bìa mềm tiêu chuẩn',
                'sku' => 'BK-MB-PRINT',
                'isbn' => '978-604-1-12345-6',
                'price_vnd' => 115000,
                'compare_at_price_vnd' => 135000,
                'page_count' => 300,
                'weight_grams' => 340,
                'dimensions' => '13 x 20.5 cm',
                'cover_type' => 'Bìa mềm',
                'preview_file' => $printedPreview,
                'status' => EditionStatus::Active->value,
            ])
            ->assertRedirect(route('admin.books.show', $book))
            ->assertSessionHas('success');

        // 3. Thêm phiên bản eBook với tệp đọc thử (public) tách biệt tệp nội dung đầy đủ (local private)
        $ebookPreview = UploadedFile::fake()->create('mat-biec-ebook-sample.pdf', 80, 'application/pdf');
        $ebookFull = UploadedFile::fake()->create('mat-biec-ebook-full.pdf', 500, 'application/pdf');

        $this->actingAs($admin)
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Ebook->value,
                'edition_label' => 'eBook PDF Bản quyền',
                'sku' => 'BK-MB-EBOOK',
                'price_vnd' => 65000,
                'page_count' => 300,
                'ebook_file_format' => 'PDF',
                'preview_file' => $ebookPreview,
                'full_content_file' => $ebookFull,
                'status' => EditionStatus::Active->value,
            ])
            ->assertRedirect(route('admin.books.show', $book))
            ->assertSessionHas('success');

        /** @var BookEdition $ebookEdition */
        $ebookEdition = BookEdition::query()->where('sku', 'BK-MB-EBOOK')->firstOrFail();
        $this->assertNotNull($ebookEdition->preview_file_path);
        $this->assertNotNull($ebookEdition->full_content_path);
        Storage::disk('public')->assertExists($ebookEdition->preview_file_path);
        Storage::disk('local')->assertExists($ebookEdition->full_content_path);
        Storage::disk('public')->assertMissing($ebookEdition->full_content_path);

        // Giá so sánh thấp hơn giá bán bị từ chối bởi validation
        $this->actingAs($admin)
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bản lỗi giá',
                'sku' => 'BK-MB-INVALID',
                'price_vnd' => 150000,
                'compare_at_price_vnd' => 100000,
                'status' => EditionStatus::Active->value,
            ])
            ->assertSessionHasErrors('compare_at_price_vnd');

        // 4. Phát hành tác phẩm thành công
        $this->actingAs($admin)
            ->patch(route('admin.books.status.update', $book), [
                'status' => BookStatus::Published->value,
            ])
            ->assertSessionHas('success');
        $this->assertSame(BookStatus::Published, $book->refresh()->status);

        // 5. Kiểm tra danh sách quản trị và bộ lọc
        $this->actingAs($admin)
            ->get(route('admin.books.index', ['search' => '978-604-1-12345-6', 'format' => 'printed']))
            ->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertSeeText('65.000 ₫');

        // 6. Kiểm tra Storefront công khai hiển thị đúng giá VNĐ, bản đọc thử và KHÔNG rò rỉ đường dẫn eBook riêng tư
        $this->get(route('storefront.books.index', ['the_loai' => 'van-hoc']))
            ->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertSeeText('65.000 ₫');

        $detailResponse = $this->get(route('storefront.books.show', $book));
        $detailResponse->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertSeeText('Bìa mềm tiêu chuẩn')
            ->assertSeeText('115.000 ₫')
            ->assertSeeText('eBook PDF Bản quyền')
            ->assertSeeText('65.000 ₫')
            ->assertSeeText('Đọc thử (PDF)')
            ->assertDontSee($ebookEdition->full_content_path);

        // Không thể xóa thể loại/tác giả/NXB khi đã gắn với tác phẩm
        $this->actingAs($admin)
            ->delete(route('admin.catalog.categories.destroy', $cat1))
            ->assertSessionHas('error');
        $this->actingAs($admin)
            ->delete(route('admin.catalog.authors.destroy', $author))
            ->assertSessionHas('error');
        $this->actingAs($admin)
            ->delete(route('admin.catalog.publishers.destroy', $publisher))
            ->assertSessionHas('error');
    }

    public function test_edition_uniqueness_integer_pricing_upload_validation_and_deactivation_guards(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $admin = $this->createSuperAdmin();
        $category = BookCategory::query()->create(['name' => 'Kỹ thuật', 'slug' => 'ky-thuat', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Lê Minh', 'slug' => 'le-minh']);
        $publisher = Publisher::query()->create(['name' => 'NXB Khoa Học', 'slug' => 'nxb-khoa-hoc']);

        // Từ chối tệp ảnh bìa không phải ảnh hợp lệ
        $this->actingAs($admin)
            ->post(route('admin.books.store'), [
                'title' => 'Sách kiểm thử ảnh bìa',
                'publisher_id' => $publisher->id,
                'category_ids' => [$category->id],
                'author_ids' => [$author->id],
                'cover' => UploadedFile::fake()->create('shell.php', 10, 'application/x-php'),
            ])
            ->assertSessionHasErrors('cover');

        /** @var Book $book */
        $book = Book::query()->create([
            'title' => 'Lập trình Laravel 12',
            'slug' => 'lap-trinh-laravel-12',
            'publisher_id' => $publisher->id,
            'language_code' => 'vi',
            'status' => BookStatus::Draft->value,
        ]);
        $book->categories()->sync([$category->id]);
        $book->authors()->sync([$author->id => ['sort_order' => 0]]);

        $firstEdition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-LARAVEL-01',
            'isbn' => '978-604-99-9999-1',
            'price_vnd' => 180000,
            'status' => EditionStatus::Active->value,
        ]);

        // Chặn trùng SKU và ISBN
        $this->actingAs($admin)
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bản trùng mã',
                'sku' => 'SKU-LARAVEL-01',
                'isbn' => '978-604-99-9999-1',
                'price_vnd' => 190000,
                'status' => EditionStatus::Active->value,
            ])
            ->assertSessionHasErrors(['sku', 'isbn']);

        // Chặn giá VNĐ số thực hoặc âm và chặn tệp upload sai định dạng
        $this->actingAs($admin)
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Ebook->value,
                'edition_label' => 'Bản lỗi giá và tệp',
                'sku' => 'SKU-LARAVEL-02',
                'price_vnd' => '150000.50',
                'preview_file' => UploadedFile::fake()->create('bad-preview.txt', 10, 'text/plain'),
                'full_content_file' => UploadedFile::fake()->create('malware.exe', 10, 'application/octet-stream'),
                'status' => EditionStatus::Active->value,
            ])
            ->assertSessionHasErrors(['price_vnd', 'preview_file', 'full_content_file']);

        // Phát hành tác phẩm với 1 phiên bản active
        $this->actingAs($admin)
            ->patch(route('admin.books.status.update', $book), [
                'status' => BookStatus::Published->value,
            ])
            ->assertSessionHas('success');

        // Chặn tạm ngừng hoặc xóa phiên bản đang bán duy nhất của tác phẩm đã phát hành
        $this->actingAs($admin)
            ->patch(route('admin.books.editions.update', [$book, $firstEdition]), [
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bìa mềm',
                'sku' => 'SKU-LARAVEL-01',
                'isbn' => '978-604-99-9999-1',
                'price_vnd' => 180000,
                'status' => EditionStatus::Inactive->value,
            ])
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->delete(route('admin.books.editions.destroy', [$book, $firstEdition]))
            ->assertSessionHas('error');

        // Thêm phiên bản thứ 2 ở trạng thái inactive -> không hiển thị trên storefront
        BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Ebook->value,
            'edition_label' => 'eBook Tạm Ẩn',
            'sku' => 'SKU-LARAVEL-HIDDEN',
            'price_vnd' => 99000,
            'full_content_path' => 'ebooks/content/secret-file.pdf',
            'status' => EditionStatus::Inactive->value,
        ]);

        $this->get(route('storefront.books.show', $book))
            ->assertOk()
            ->assertSeeText('Bìa mềm')
            ->assertDontSeeText('eBook Tạm Ẩn')
            ->assertDontSee('secret-file.pdf');
    }

    public function test_private_ebook_storage_is_isolated_from_public_storage_link(): void
    {
        $links = config('filesystems.links', []);
        $publicRoot = realpath((string) config('filesystems.disks.public.root')) ?: (string) config('filesystems.disks.public.root');
        $privateRoot = realpath((string) config('filesystems.disks.local.root')) ?: (string) config('filesystems.disks.local.root');

        $this->assertNotSame($publicRoot, $privateRoot);
        foreach ($links as $target) {
            $resolvedTarget = realpath((string) $target) ?: (string) $target;
            $this->assertNotSame($privateRoot, $resolvedTarget);
        }

        $edition = new BookEdition([
            'edition_label' => 'eBook Riêng Tư',
            'full_content_path' => 'ebooks/content/private-only.pdf',
        ]);
        $this->assertArrayNotHasKey('full_content_path', $edition->toArray());
    }

    public function test_catalog_demo_seeder_is_idempotent_and_storefront_nav_links_to_catalog(): void
    {
        $this->seed(\Database\Seeders\CatalogDemoSeeder::class);
        $this->seed(\Database\Seeders\CatalogDemoSeeder::class);

        $this->assertSame(7, BookCategory::query()->count());
        $this->assertSame(6, Author::query()->count());
        $this->assertSame(3, Publisher::query()->count());
        $this->assertSame(7, Book::query()->count());
        $this->assertSame(6, Book::query()->where('status', BookStatus::Published->value)->count());
        $this->assertSame(1, Book::query()->where('status', BookStatus::Draft->value)->count());
        $this->assertSame(12, BookEdition::query()->count());

        // Trang chủ hiển thị liên kết trực tiếp tới /sach
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('href="'.route('storefront.books.index').'"', false)
            ->assertSeeText('Danh mục sách');

        // Trang /sach hiển thị sách đã phát hành và ẩn sách bản nháp
        $this->get(route('storefront.books.index'))
            ->assertOk()
            ->assertSeeText('Ký Ức Phố Cổ Hà Nội')
            ->assertSeeText('Kiến Trúc Phần Mềm Hiện Đại Với Laravel')
            ->assertDontSeeText('Cẩm Nang Phân Tích Dữ Liệu Thực Chiến');
    }

    public function test_module2_admin_views_align_with_liquid_white_components_and_closed_taxonomy_modal(): void
    {
        $admin = $this->createSuperAdmin();

        // 1. Trang phân loại danh mục: Modal tạo mới đóng mặc định, bảng chiếm toàn bộ chiều rộng
        $this->actingAs($admin)
            ->get(route('admin.catalog.taxonomy.index'))
            ->assertOk()
            ->assertSeeText('Phân loại danh mục')
            ->assertSeeText('Thêm thể loại')
            ->assertSee('data-ui-modal-open="taxonomy-form-modal"', false)
            ->assertSee('id="taxonomy-form-modal"', false)
            ->assertSee('aria-hidden="true"', false)
            ->assertSee('bs-ad-input', false)
            ->assertDontSee('bs-ui-input', false);

        // 2. Trang danh sách sách khi chưa có dữ liệu: Hiển thị empty state gọn và CTA chuẩn
        $this->actingAs($admin)
            ->get(route('admin.books.index'))
            ->assertOk()
            ->assertSeeText('Quản lý sách')
            ->assertSeeText('Chưa có sách nào')
            ->assertSeeText('Thêm sách mới');

        // 3. Trang tạo sách mới: Đủ các nhóm form chuẩn Liquid White và điều khiển được tạo kiểu
        $this->actingAs($admin)
            ->get(route('admin.books.create'))
            ->assertOk()
            ->assertSeeText('Thêm sách mới')
            ->assertSeeText('Thông tin cơ bản')
            ->assertSeeText('Thông tin xuất bản')
            ->assertSeeText('Hình ảnh bìa')
            ->assertSeeText('Nội dung giới thiệu')
            ->assertSeeText('Hiển thị trên cửa hàng')
            ->assertSeeText('Lưu sách và tiếp tục thêm phiên bản')
            ->assertSee('bs-ad-input', false)
            ->assertSee('bs-ad-select', false)
            ->assertSee('bs-ad-textarea', false)
            ->assertSee('bs-ad-file-input', false)
            ->assertSee('bs-ui-toggle-input', false)
            ->assertDontSee('bs-ui-input', false);
    }
}
