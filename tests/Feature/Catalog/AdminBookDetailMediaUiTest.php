<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookImage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Catalog\BookCatalogService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử trang Chi tiết Sách Quản trị (`/quan-tri/sach/{book}`):
 * thư viện ảnh tương tác, tải lên nhiều ảnh/trùng lặp/từ chối tệp lỗi, xóa nhanh, đặt ảnh bìa chính,
 * ẩn cảnh báo AI kỹ thuật, modal phiên bản và cô lập chế độ Production.
 */
class AdminBookDetailMediaUiTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $customer;

    private BookCategory $category;

    private Author $author;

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

        $this->category = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $this->author = Author::query()->create(['name' => 'Nguyễn Du', 'slug' => 'nguyen-du']);
    }

    private function makePngFile(string $name, int $r, int $g, int $b): UploadedFile
    {
        $im = imagecreatetruecolor(150, 200);
        $color = imagecolorallocate($im, $r, $g, $b);
        imagefill($im, 0, 0, $color);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    private function createBook(string $title = 'Truyện Kiều Ấn Bản Đặc Biệt'): Book
    {
        return app(BookCatalogService::class)->createBook($this->superAdmin, [
            'title' => $title,
            'summary' => 'Tóm tắt ngắn gọn về kiệt tác văn học Việt Nam.',
            'description' => str_repeat('Nội dung giới thiệu chi tiết về tác phẩm văn học cổ điển Việt Nam. ', 6),
            'category_ids' => [$this->category->id],
            'author_ids' => [$this->author->id],
        ]);
    }

    public function test_detail_page_hides_ai_diagnostics_and_edition_modal_by_default_even_in_production(): void
    {
        config(['app.env' => 'production', 'bookstore.dev_tools_enabled' => false]);

        $book = $this->createBook();
        $book->update([
            'import_metadata' => [
                'warnings' => [
                    'Nguồn chỉ cung cấp 0/5 hình ảnh thật khác nhau (không nhân bản ảnh giả).',
                    'Gemini HTTP 429 fallback diagnostic',
                ],
            ],
        ]);

        $response = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $book));

        $response->assertOk();
        $response->assertSee('Chưa có hình ảnh sản phẩm');
        $response->assertSee('+ Thêm ảnh');
        $response->assertSee('Thêm phiên bản');
        $response->assertSee('Xem thêm');
        $response->assertSee('Chi tiết');
        // Tuyệt đối không hiển thị cảnh báo AI kỹ thuật hay chỉ tiêu 0/5 trên giao diện quản trị thường
        $response->assertDontSee('0/5 ảnh xác thực');
        $response->assertDontSee('không nhân bản ảnh giả');
        $response->assertDontSee('HTTP 429');
        // Modal thêm phiên bản ẩn mặc định
        $response->assertSee('id="book-edition-modal"', false);
        $response->assertSee('bs-ui-modal-backdrop bs-hidden', false);
    }

    public function test_multi_image_json_upload_duplicate_rejection_primary_cover_and_quick_delete(): void
    {
        $book = $this->createBook('Tuyển Tập Văn Học Hiện Đại Việt Nam Rất Dài Để Kiểm Tra Bọc Dòng');
        $otherBook = $this->createBook('Tác Phẩm Khác');

        $img1 = $this->makePngFile('img1.png', 20, 60, 45);
        $img2 = $this->makePngFile('img2.png', 80, 40, 110);
        $img3 = $this->makePngFile('img3.png', 150, 90, 30);

        // 1. Tải lên nhiều ảnh cùng lúc qua AJAX JSON
        $uploadRes = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.books.images.store', $book), [
                'images' => [$img1, $img2, $img3],
            ]);

        $uploadRes->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('uploaded_count', 3)
            ->assertJsonCount(3, 'images');

        $images = BookImage::query()->where('book_id', $book->id)->orderBy('sort_order')->get();
        $this->assertCount(3, $images);
        $this->assertSame($images[0]->image_path, $book->refresh()->cover_path);

        // 2. Từ chối tệp trùng nội dung SHA-256
        $dupRes = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.books.images.store', $book), [
                'images' => [$this->makePngFile('dup.png', 20, 60, 45)],
            ]);
        $dupRes->assertStatus(422)->assertJsonPath('duplicate_count', 1);

        // 3. Từ chối định dạng tệp không hợp lệ
        $badFile = UploadedFile::fake()->create('script.txt', 10, 'text/plain');
        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.books.images.store', $book), ['images' => [$badFile]])
            ->assertStatus(422);

        // 4. Đặt ảnh thứ 2 làm ảnh bìa chính ("Đặt làm ảnh bìa")
        $secondImg = $images[1];
        $primaryRes = $this->actingAs($this->superAdmin)
            ->patchJson(route('admin.books.images.primary', [$book, $secondImg]));

        $primaryRes->assertOk()->assertJsonPath('ok', true);
        $this->assertSame($secondImg->image_path, $book->refresh()->cover_path);
        $this->assertSame('cover', $secondImg->refresh()->role);
        $this->assertSame(0, $secondImg->sort_order);

        // 5. Không cho phép thao tác ảnh của sách khác (404) và chặn khách hàng (403)
        $this->actingAs($this->superAdmin)
            ->patchJson(route('admin.books.images.primary', [$otherBook, $secondImg]))
            ->assertNotFound();
        $this->actingAs($this->customer)
            ->deleteJson(route('admin.books.images.destroy', [$book, $secondImg]))
            ->assertForbidden();

        // 6. Xóa nhanh ảnh bìa chính -> tự động chuyển bìa sang ảnh kế tiếp và xóa tệp vật lý
        $deletedPath = $secondImg->image_path;
        $delRes = $this->actingAs($this->superAdmin)
            ->deleteJson(route('admin.books.images.destroy', [$book, $secondImg]));

        $delRes->assertOk()->assertJsonCount(2, 'images');
        Storage::disk('public')->assertMissing($deletedPath);
        $this->assertNotNull($book->refresh()->cover_path);
        $this->assertNotSame($deletedPath, $book->cover_path);
    }

    public function test_edition_modal_reopens_on_validation_error_and_switches_card_to_table_for_many_editions(): void
    {
        $book = $this->createBook();
        $service = app(BookCatalogService::class);

        // Gửi giá âm -> lỗi xác thực -> quay lại trang chi tiết và tự mở modal
        $this->actingAs($this->superAdmin)
            ->from(route('admin.books.show', $book))
            ->post(route('admin.books.editions.store', $book), [
                'format' => BookFormat::Printed->value,
                'edition_label' => 'Bản lỗi',
                'price_vnd' => -5000,
                'status' => EditionStatus::Active->value,
            ])
            ->assertRedirect(route('admin.books.show', $book))
            ->assertSessionHasErrors('price_vnd');

        // Tạo 3 phiên bản -> giao diện chuyển sang bảng phản hồi gọn gàng
        for ($i = 1; $i <= 3; $i++) {
            $service->createEdition($book, [
                'format' => BookFormat::Printed->value,
                'edition_label' => "Phiên bản #{$i}",
                'price_vnd' => 90000 + ($i * 10000),
                'status' => EditionStatus::Active->value,
            ]);
        }

        $res = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $book));
        $res->assertOk();
        $res->assertSee('Phiên bản bán hàng (3)');
        $res->assertSee('<table class="bs-ad-table">', false);
    }

    public function test_single_imported_image_renders_directly_in_server_html_without_alpine_and_serves_http_200(): void
    {
        $book = $this->createBook('Người Thầy Dạy Búp Bê (Tập Truyện)');
        $img = app(BookCatalogService::class)->addBookImage($book, $this->makePngFile('cover.png', 30, 77, 59), 'cover');

        // 1. Trang chi tiết quản trị phải kết xuất trực tiếp thẻ <img> thật (không ẩn trong <template x-if> hay x-cloak)
        $adminRes = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $book->refresh()));
        $adminRes->assertOk();
        $adminRes->assertSee('data-bd-main-img', false);
        $adminRes->assertSee($img->url(), false);
        $adminRes->assertDontSee('<template x-if', false);
        $adminRes->assertDontSee('x-cloak', false);

        // 2. Tuyến ảnh trả về HTTP 200 cho Super Admin và 404 cho khách vãng lai khi sách ở trạng thái nháp
        $this->actingAs($this->superAdmin)
            ->get($img->url())
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->superAdmin)
            ->get((string) $book->coverUrl())
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        auth()->logout();
        $this->get($img->url())->assertNotFound();
        $this->get((string) $book->coverUrl())->assertNotFound();
    }

    public function test_upload_uses_relative_same_origin_url_sr_only_input_and_conditional_expand_controls(): void
    {
        $shortBook = app(BookCatalogService::class)->createBook($this->superAdmin, [
            'title' => 'Sách Mô Tả Ngắn',
            'description' => 'Một dòng mô tả rất ngắn.',
            'category_ids' => [$this->category->id],
            'author_ids' => [$this->author->id],
        ]);

        $res = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $shortBook));
        $res->assertOk();
        // URL tải ảnh là đường dẫn tương đối cùng nguồn (không dính APP_URL=http://localhost)
        $res->assertSee('"uploadUrl":"\/quan-tri\/sach\/'.$shortBook->id.'\/hinh-anh"', false);
        // Input tệp dùng .bs-sr-only kết nối trực tiếp với <label for="bd-gallery-file-input">
        $res->assertSee('id="bd-gallery-file-input"', false);
        $res->assertSee('for="bd-gallery-file-input"', false);
        // Nút "Xem thêm" ẩn mặc định bằng bs-hidden cho tới khi JS đo tràn dòng thực tế
        $res->assertSee('class="bs-bd-toggle-btn bs-hidden"', false);

        // Sách không có mô tả -> không kết xuất khối Giới thiệu & Mô tả hay nút Xem thêm
        $emptyDescBook = app(BookCatalogService::class)->createBook($this->superAdmin, [
            'title' => 'Sách Không Có Mô Tả',
            'category_ids' => [$this->category->id],
            'author_ids' => [$this->author->id],
        ]);
        $emptyRes = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $emptyDescBook));
        $emptyRes->assertOk();
        $emptyRes->assertDontSee('Giới thiệu &amp; Mô tả tác phẩm', false);
        $emptyRes->assertDontSee('data-label-open="Xem thêm"', false);
    }
}
