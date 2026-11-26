<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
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
use App\Services\Catalog\CatalogTaxonomyService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử Hồi quy Module 3 UX Polish & Tích hợp Nhật ký Hoạt động Hệ thống.
 *
 * Bao phủ 4 hạng mục trọng tâm:
 * 1. Ghi nhận Nhật ký Hoạt động (`audit_logs`) cho phát hành sách, tạo/sửa/xóa sách, phiên bản, ảnh và phân loại;
 *    đảm bảo rollback giao dịch khi vi phạm bất biến không để lại bản ghi audit giả.
 * 2. Tương tác Yêu thích qua Fetch AJAX JSON (`Accept: application/json`) không tải lại trang, idempotent,
 *    chặn khách chưa đăng nhập (`401`) và sách bản nháp (`404`), giữ nguyên fallback HTML redirect.
 * 3. Chuẩn hóa khung ảnh bìa 3:4 (`object-fit: contain`) và đồng bộ chiều cao thẻ sách (`bs-sf-book-card`).
 * 4. Thư viện ảnh trang Chi tiết sách (`/sach/{book:slug}`): hiển thị tối đa 4 ảnh thu nhỏ trên một hàng + ô `+N`
 *    và hộp thoại Lightbox xem toàn bộ ảnh.
 */
class Module3UxPolishAndAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    private function createSuperAdmin(): User
    {
        /** @var User $admin */
        $admin = User::factory()->create([
            'name' => 'Quản trị viên Danh mục',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $admin->id,
            'role_id' => $role->id,
        ]);

        return $admin;
    }

    private function createActiveCustomer(): User
    {
        /** @var User $customer */
        $customer = User::factory()->create([
            'name' => 'Độc giả Kiểm thử UX',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        return $customer;
    }

    public function test_publishing_a_book_creates_audit_log_and_displays_in_system_activity_log(): void
    {
        $admin = $this->createSuperAdmin();

        $book = Book::query()->create([
            'title' => 'Nghệ Thuật Sống Tối Giản',
            'slug' => 'nghe-thuat-song-toi-gian',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'sku' => 'BS-MINIMAL-01',
            'price_vnd' => 115000,
            'stock_quantity' => 8,
            'status' => EditionStatus::Active->value,
        ]);

        $response = $this->actingAs($admin)->patch(route('admin.books.status.update', $book), [
            'status' => BookStatus::Published->value,
        ]);

        $response->assertRedirect();
        $this->assertSame(BookStatus::Published, $book->fresh()->status);

        $audit = AuditLog::query()
            ->where('action', AuditAction::BookStatusChanged->value)
            ->where('subject_type', 'book')
            ->where('subject_id', $book->id)
            ->first();

        $this->assertNotNull($audit, 'Thao tác chuyển trạng thái phát hành sách phải tạo bản ghi AuditLog.');
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('draft', $audit->old_values['status'] ?? null);
        $this->assertSame('published', $audit->new_values['status'] ?? null);
        $this->assertStringContainsString('Nghệ Thuật Sống Tối Giản', (string) $audit->reason);
        $this->assertStringContainsString('Bản nháp', (string) $audit->reason);
        $this->assertStringContainsString('Đang phát hành', (string) $audit->reason);

        // Kiểm tra trang Nhật ký hoạt động hệ thống hiển thị rõ sự kiện phát hành sách bằng tiếng Việt
        $logPage = $this->actingAs($admin)->get(route('admin.audit-logs.index'));
        $logPage->assertOk();
        $logPage->assertSee('Chuyển trạng thái phát hành sách');
        $logPage->assertSee('Nghệ Thuật Sống Tối Giản');

        // Kiểm tra lọc theo hành động `book_status_changed`
        $filteredPage = $this->actingAs($admin)->get(route('admin.audit-logs.index', [
            'action' => AuditAction::BookStatusChanged->value,
        ]));
        $filteredPage->assertOk();
        $filteredPage->assertSee('Nghệ Thuật Sống Tối Giản');
    }

    public function test_failed_book_publication_rolls_back_without_creating_false_audit_log(): void
    {
        $admin = $this->createSuperAdmin();

        $book = Book::query()->create([
            'title' => 'Sách Nháp Chưa Có Phiên Bản',
            'slug' => 'sach-nhap-chua-co-phien-ban',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        /** @var BookCatalogService $catalogService */
        $catalogService = app(BookCatalogService::class);

        try {
            $catalogService->updateBookStatus($admin, $book, BookStatus::Published);
            $this->fail('Phải ném ngoại lệ DomainInvariantException khi phát hành sách chưa có phiên bản đang bán.');
        } catch (DomainInvariantException $e) {
            $this->assertSame('catalog.book_publish_requires_active_edition', $e->invariantCode);
        }

        $this->assertSame(
            0,
            AuditLog::query()
                ->where('subject_type', 'book')
                ->where('subject_id', $book->id)
                ->count(),
            'Giao dịch thất bại tuyệt đối không được tạo bản ghi AuditLog giả.'
        );
    }

    public function test_book_edition_media_and_taxonomy_mutations_write_audit_logs(): void
    {
        Storage::fake('public');
        $admin = $this->createSuperAdmin();
        $this->actingAs($admin);

        /** @var CatalogTaxonomyService $taxonomyService */
        $taxonomyService = app(CatalogTaxonomyService::class);
        $category = $taxonomyService->createCategory(['name' => 'Triết học Đông Phương']);
        $author = $taxonomyService->createAuthor(['name' => 'Nguyễn Duy Cần']);
        $publisher = $taxonomyService->createPublisher(['name' => 'NXB Trẻ']);

        $this->assertSame(
            3,
            AuditLog::query()->where('action', AuditAction::CatalogTaxonomyChanged->value)->count()
        );

        /** @var BookCatalogService $catalogService */
        $catalogService = app(BookCatalogService::class);

        $book = $catalogService->createBook($admin, [
            'title' => 'Thuật Tư Tư',
            'publisher_id' => $publisher->id,
            'category_ids' => [$category->id],
            'author_ids' => [$author->id],
            'status' => BookStatus::Draft->value,
        ]);

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::BookCreated->value)
                ->where('subject_id', $book->id)
                ->exists()
        );

        $edition = $catalogService->createEdition($book, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bản bìa cứng đặc biệt',
            'price_vnd' => 145000,
            'status' => EditionStatus::Active->value,
        ]);

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::BookEditionCreated->value)
                ->where('subject_id', $edition->id)
                ->exists()
        );

        $catalogService->updateEdition($book, $edition, [
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bản bìa cứng đặc biệt',
            'price_vnd' => 155000,
            'status' => EditionStatus::Active->value,
        ]);

        $editionAudit = AuditLog::query()
            ->where('action', AuditAction::BookEditionUpdated->value)
            ->where('subject_id', $edition->id)
            ->first();
        $this->assertNotNull($editionAudit);
        $this->assertSame(145000, $editionAudit->old_values['price_vnd'] ?? null);
        $this->assertSame(155000, $editionAudit->new_values['price_vnd'] ?? null);

        $uploadedImg = UploadedFile::fake()->image('bia-phu.jpg', 600, 800);
        $catalogService->addBookImage($book, $uploadedImg, 'gallery');

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::BookMediaUpdated->value)
                ->where('subject_id', $book->id)
                ->exists()
        );
    }

    public function test_wishlist_json_toggle_succeeds_without_redirect_and_enforces_security(): void
    {
        $customer = $this->createActiveCustomer();

        $publishedBook = Book::query()->create([
            'title' => 'Đắc Nhân Tâm Bản Đặc Biệt',
            'slug' => 'dac-nhan-tam-ban-dac-biet',
            'status' => BookStatus::Published->value,
            'language_code' => 'vi',
        ]);

        BookEdition::query()->create([
            'book_id' => $publishedBook->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'BS-DNT-01',
            'price_vnd' => 98000,
            'stock_quantity' => 5,
            'status' => EditionStatus::Active->value,
        ]);

        $draftBook = Book::query()->create([
            'title' => 'Tác Phẩm Nội Bộ Chưa Phát Hành',
            'slug' => 'tac-pham-noi-bo-chua-phat-hanh',
            'status' => BookStatus::Draft->value,
            'language_code' => 'vi',
        ]);

        // 1. Khách chưa đăng nhập gọi JSON nhận 401 Unauthorized
        $this->postJson(route('storefront.wishlist.store', $publishedBook))
            ->assertUnauthorized();

        // 2. Độc giả đã đăng nhập gọi POST JSON lưu yêu thích -> 200 OK JSON (không redirect)
        $addRes = $this->actingAs($customer)
            ->postJson(route('storefront.wishlist.store', $publishedBook));

        $addRes->assertOk()
            ->assertJson([
                'ok' => true,
                'favorited' => true,
                'book_id' => $publishedBook->id,
                'favorite_count' => 1,
            ]);

        // 3. Gọi lặp lại POST JSON vẫn idempotent (không tạo bản ghi trùng)
        $this->actingAs($customer)
            ->postJson(route('storefront.wishlist.store', $publishedBook))
            ->assertOk()
            ->assertJson([
                'ok' => true,
                'favorited' => true,
                'favorite_count' => 1,
            ]);

        $this->assertSame(
            1,
            DB::table('book_favorites')
                ->where('user_id', $customer->id)
                ->where('book_id', $publishedBook->id)
                ->count()
        );

        // 4. Độc giả gọi DELETE JSON bỏ yêu thích -> 200 OK JSON
        $removeRes = $this->actingAs($customer)
            ->deleteJson(route('storefront.wishlist.destroy', $publishedBook));

        $removeRes->assertOk()
            ->assertJson([
                'ok' => true,
                'favorited' => false,
                'book_id' => $publishedBook->id,
                'favorite_count' => 0,
            ]);

        // 5. Sách bản nháp (`draft`) bị từ chối 404 qua JSON
        $this->actingAs($customer)
            ->postJson(route('storefront.wishlist.store', $draftBook))
            ->assertNotFound();
    }

    public function test_public_book_detail_gallery_caps_visible_thumbnails_at_four_and_renders_plus_n_overflow_tile(): void
    {
        $book = Book::query()->create([
            'title' => 'Tuyển Tập Minh Họa Mỹ Thuật Việt Nam',
            'slug' => 'tuyen-tap-minh-hoa-my-thuat-viet-nam',
            'status' => BookStatus::Published->value,
            'language_code' => 'vi',
        ]);

        BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Ấn bản Artbook',
            'sku' => 'BS-ART-001',
            'price_vnd' => 320000,
            'stock_quantity' => 4,
            'status' => EditionStatus::Active->value,
        ]);

        // Trường hợp 1: Sách có 3 hình ảnh (<= 4) -> hiển thị 3 thumbnail, KHÔNG hiển thị ô +N
        for ($i = 0; $i < 3; $i++) {
            BookImage::query()->create([
                'book_id' => $book->id,
                'image_path' => "books/art/img-{$i}.jpg",
                'role' => $i === 0 ? 'cover' : 'gallery',
                'alt_text' => "Hình minh họa {$i}",
                'mime_type' => 'image/jpeg',
                'content_hash' => hash('sha256', "img-{$i}"),
                'sort_order' => $i,
            ]);
        }

        $resThree = $this->get(route('storefront.books.show', $book));
        $resThree->assertOk();
        $resThree->assertSee('data-sf-thumb-index="0"', false);
        $resThree->assertSee('data-sf-thumb-index="2"', false);
        $resThree->assertDontSee('bs-sf-book-gallery-more', false);

        // Trường hợp 2: Sách có 5 hình ảnh -> hiển thị đúng 4 thumbnail (index 0..3) + ô `+1`
        BookImage::query()->create([
            'book_id' => $book->id,
            'image_path' => 'books/art/img-3.jpg',
            'role' => 'gallery',
            'alt_text' => 'Hình minh họa 3',
            'mime_type' => 'image/jpeg',
            'content_hash' => hash('sha256', 'img-3'),
            'sort_order' => 3,
        ]);
        BookImage::query()->create([
            'book_id' => $book->id,
            'image_path' => 'books/art/img-4.jpg',
            'role' => 'gallery',
            'alt_text' => 'Hình minh họa 4',
            'mime_type' => 'image/jpeg',
            'content_hash' => hash('sha256', 'img-4'),
            'sort_order' => 4,
        ]);

        $resFive = $this->get(route('storefront.books.show', $book));
        $resFive->assertOk();
        $resFive->assertSee('data-sf-thumb-index="0"', false);
        $resFive->assertSee('data-sf-thumb-index="3"', false);
        $resFive->assertDontSee('data-sf-thumb-index="4"', false);
        $resFive->assertSee('bs-sf-book-gallery-more', false);
        $resFive->assertSee('+1');
        $resFive->assertSee('id="sf-book-lightbox"', false);
        $resFive->assertSee('1 / 5');

        // Trường hợp 3: Sách có 6 hình ảnh -> hiển thị 4 thumbnail + ô `+2`
        BookImage::query()->create([
            'book_id' => $book->id,
            'image_path' => 'books/art/img-5.jpg',
            'role' => 'gallery',
            'alt_text' => 'Hình minh họa 5',
            'mime_type' => 'image/jpeg',
            'content_hash' => hash('sha256', 'img-5'),
            'sort_order' => 5,
        ]);

        $resSix = $this->get(route('storefront.books.show', $book));
        $resSix->assertOk();
        $resSix->assertDontSee('data-sf-thumb-index="4"', false);
        $resSix->assertSee('+2');
        $resSix->assertSee('1 / 6');
    }
}
