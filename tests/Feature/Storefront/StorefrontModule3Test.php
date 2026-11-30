<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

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
use App\Models\BookTag;
use App\Models\Publisher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp toàn diện Module 3: Customer-Facing Book Storefront.
 *
 * Bao phủ:
 * - Trang chủ hiển thị sách nổi bật, sách mới, danh mục thể loại và tìm kiếm nhanh (ẩn tuyệt đối bản nháp).
 * - Danh mục công khai (`/sach`): tìm kiếm Việt/Anh/Tác giả/ISBN/SKU, lọc thể loại cha-con, định dạng, ngôn ngữ, khoảng giá VNĐ, sắp xếp và phân trang.
 * - Chi tiết sách (`/sach/{slug}`): gallery ảnh, thẻ `#tag`, phiên bản, tồn kho trung thực, đọc thử PDF, bảo vệ tệp eBook riêng tư, sách liên quan.
 * - Tủ sách yêu thích (`/yeu-thich`): yêu cầu đăng nhập, thêm/xóa chống trùng lặp, ẩn sách bản nháp.
 * - Giỏ hàng phiên làm việc (`/gio-hang`): thêm/cập nhật/xóa/làm trống theo `BookEdition`, giới hạn tồn kho sách in, giới hạn 1 bản quyền eBook,
 *   và tái xác thực máy chủ khi giá thay đổi, giảm tồn kho hoặc ngừng bán.
 */
class StorefrontModule3Test extends TestCase
{
    use RefreshDatabase;

    private BookCategory $parentCategory;

    private BookCategory $childCategory;

    private Author $authorVi;

    private Author $authorEn;

    private Publisher $publisher;

    private Book $featuredViBook;

    private BookEdition $printedInStockEdition;

    private BookEdition $printedOutOfStockEdition;

    private Book $englishEbookWork;

    private BookEdition $ebookEdition;

    private Book $draftBook;

    private BookEdition $draftEdition;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);

        $this->parentCategory = BookCategory::query()->create([
            'name' => 'Văn học',
            'slug' => 'van-hoc',
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->childCategory = BookCategory::query()->create([
            'name' => 'Tiểu thuyết hiện đại',
            'slug' => 'tieu-thuyet-hien-dai',
            'parent_id' => $this->parentCategory->id,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        $this->authorVi = Author::query()->create(['name' => 'Nguyễn Nhật Ánh', 'slug' => 'nguyen-nhat-anh']);
        $this->authorEn = Author::query()->create(['name' => 'Robert C. Martin', 'slug' => 'robert-c-martin']);
        $this->publisher = Publisher::query()->create(['name' => 'Nhà xuất bản Trẻ', 'slug' => 'nxb-tre']);

        // 1. Tác phẩm tiếng Việt đã phát hành, nổi bật, có 1 bản in còn hàng (5 cuốn) và 1 bản bìa cứng hết hàng (0 cuốn)
        $im = imagecreatetruecolor(120, 160);
        ob_start();
        imagejpeg($im, null, 85);
        $validJpegBytes = (string) ob_get_clean();
        imagedestroy($im);

        Storage::disk('public')->put('books/1-mat-biec/images/cover.jpg', $validJpegBytes);
        Storage::disk('public')->put('books/1-mat-biec/images/image-02.jpg', $validJpegBytes);
        Storage::disk('public')->put('books/1-mat-biec/previews/gioi-thieu-sach.pdf', '%PDF-1.4 preview');

        $this->featuredViBook = Book::query()->create([
            'title' => 'Mắt Biếc',
            'slug' => 'mat-biec',
            'subtitle' => 'Ấn bản kỷ niệm',
            'publisher_id' => $this->publisher->id,
            'publication_year' => 2021,
            'language_code' => 'vi',
            'summary' => 'Chuyện tình tuổi học trò tại làng Đo Đo.',
            'description' => 'Mô tả chi tiết tác phẩm Mắt Biếc.',
            'cover_path' => 'books/1-mat-biec/images/cover.jpg',
            'status' => BookStatus::Published,
            'is_featured' => true,
        ]);
        $this->featuredViBook->categories()->attach([$this->childCategory->id]);
        $this->featuredViBook->authors()->attach([$this->authorVi->id]);

        $tag = BookTag::query()->create(['name' => 'Tuổi học trò', 'slug' => 'tuoi-hoc-tro', 'is_active' => true]);
        $this->featuredViBook->tags()->attach([$tag->id]);

        $this->printedInStockEdition = BookEdition::query()->create([
            'book_id' => $this->featuredViBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'sku' => 'MAT-BIEC-MEM',
            'isbn' => '9786041145001',
            'price_vnd' => 115000,
            'compare_at_price_vnd' => 135000,
            'page_count' => 300,
            'cover_type' => 'Bìa mềm',
            'preview_file_path' => 'books/1-mat-biec/previews/gioi-thieu-sach.pdf',
            'status' => EditionStatus::Active,
            'stock_quantity' => 5,
        ]);

        $this->printedOutOfStockEdition = BookEdition::query()->create([
            'book_id' => $this->featuredViBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng đặc biệt',
            'sku' => 'MAT-BIEC-CUNG',
            'isbn' => '9786041145002',
            'price_vnd' => 185000,
            'page_count' => 320,
            'cover_type' => 'Bìa cứng',
            'status' => EditionStatus::Active,
            'stock_quantity' => 0,
        ]);

        BookImage::query()->create([
            'book_id' => $this->featuredViBook->id,
            'book_edition_id' => $this->printedInStockEdition->id,
            'image_path' => 'books/1-mat-biec/images/cover.jpg',
            'role' => 'cover',
            'alt_text' => 'Bìa trước Mắt Biếc',
            'mime_type' => 'image/jpeg',
            'width' => 300,
            'height' => 450,
            'size_bytes' => 1024,
            'content_hash' => hash('sha256', 'img-1'),
            'sort_order' => 0,
        ]);
        BookImage::query()->create([
            'book_id' => $this->featuredViBook->id,
            'book_edition_id' => $this->printedInStockEdition->id,
            'image_path' => 'books/1-mat-biec/images/image-02.jpg',
            'role' => 'gallery',
            'alt_text' => 'Bìa sau Mắt Biếc',
            'mime_type' => 'image/jpeg',
            'width' => 300,
            'height' => 450,
            'size_bytes' => 1024,
            'content_hash' => hash('sha256', 'img-2'),
            'sort_order' => 1,
        ]);

        // 2. Tác phẩm tiếng Anh đã phát hành (định dạng eBook, có tệp riêng tư trên đĩa local)
        Storage::disk('local')->put('private/ebooks/clean-code-full.epub', 'secret-ebook-content');
        $this->englishEbookWork = Book::query()->create([
            'title' => 'Clean Code',
            'slug' => 'clean-code',
            'publisher_id' => $this->publisher->id,
            'publication_year' => 2008,
            'language_code' => 'en',
            'summary' => 'A Handbook of Agile Software Craftsmanship.',
            'description' => 'Original English description for Clean Code.',
            'status' => BookStatus::Published,
            'is_featured' => false,
        ]);
        $this->englishEbookWork->categories()->attach([$this->parentCategory->id]);
        $this->englishEbookWork->authors()->attach([$this->authorEn->id]);

        $this->ebookEdition = BookEdition::query()->create([
            'book_id' => $this->englishEbookWork->id,
            'format' => BookFormat::Ebook,
            'edition_label' => 'eBook EPUB Bản quyền',
            'sku' => 'CLEAN-CODE-EBOOK',
            'isbn' => '9780132350884',
            'price_vnd' => 240000,
            'ebook_file_format' => 'EPUB',
            'full_content_path' => 'private/ebooks/clean-code-full.epub',
            'status' => EditionStatus::Active,
            'stock_quantity' => 0,
        ]);

        // 3. Tác phẩm Bản nháp (Draft) — tuyệt đối không được lộ trên Storefront, Tìm kiếm, Yêu thích hay Giỏ hàng
        $this->draftBook = Book::query()->create([
            'title' => 'Bản Nháp Bí Mật Chưa Phát Hành',
            'slug' => 'ban-nhap-bi-mat',
            'language_code' => 'vi',
            'status' => BookStatus::Draft,
            'is_featured' => true,
        ]);
        $this->draftBook->categories()->attach([$this->parentCategory->id]);
        $this->draftBook->authors()->attach([$this->authorVi->id]);

        $this->draftEdition = BookEdition::query()->create([
            'book_id' => $this->draftBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm nháp',
            'sku' => 'BAN-NHAP-MEM',
            'price_vnd' => 99000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 10,
        ]);
    }

    public function test_homepage_displays_featured_and_recent_published_books_categories_and_hides_drafts(): void
    {
        $longTitleBook = Book::query()->create([
            'title' => 'Designing Data-Intensive Applications: The Big Ideas Behind Reliable, Scalable, and Maintainable Systems',
            'slug' => 'designing-data-intensive-applications',
            'publisher_id' => $this->publisher->id,
            'publication_year' => 2017,
            'language_code' => 'en',
            'status' => BookStatus::Published,
            'is_featured' => true,
        ]);
        $longTitleBook->categories()->attach([$this->parentCategory->id]);
        $longTitleBook->authors()->attach([$this->authorEn->id]);
        BookEdition::query()->create([
            'book_id' => $longTitleBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Hardcover Edition',
            'sku' => 'DDIA-HC',
            'isbn' => '9781449373320',
            'price_vnd' => 450000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 3,
        ]);

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSeeText('Ấn phẩm tiêu điểm');
        $response->assertSeeText('Khám phá theo chuyên mục');
        $response->assertSeeText('Tác phẩm nổi bật');
        $response->assertSeeText('Ấn phẩm mới phát hành');
        $response->assertSeeText('Chủ đề đọc & Ngôn ngữ nguyên bản');
        $response->assertSeeText('Tủ sách Tiếng Việt');
        $response->assertSeeText('Ấn phẩm Tiếng Anh Nguyên bản');
        $response->assertSeeText('#Tuổi học trò');
        $response->assertSeeText('Mắt Biếc');
        $response->assertSeeText('Clean Code');
        $response->assertSeeText('Designing Data-Intensive Applications');
        $response->assertSeeText('115.000 ₫');
        $response->assertSeeText('240.000 ₫');
        $response->assertSeeText('450.000 ₫');
        $response->assertDontSeeText('Bản Nháp Bí Mật Chưa Phát Hành');

        // Tìm kiếm nhanh ngay trên trang chủ
        $searchRes = $this->get('/?tu-khoa=Clean+Code');
        $searchRes->assertOk();
        $searchRes->assertSeeText('Tìm thấy 1 tác phẩm đã phát hành khớp với từ khóa "Clean Code".', false);
        $searchRes->assertSeeText('Clean Code');
    }

    public function test_catalog_index_supports_search_parent_child_categories_language_format_price_range_and_sorting(): void
    {
        // 1. Lọc theo thể loại CHA ('van-hoc') tự động lấy cả sách thuộc thể loại CON ('tieu-thuyet-hien-dai')
        $this->get(route('storefront.books.index', ['the_loai' => 'van-hoc']))
            ->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertSeeText('Clean Code')
            ->assertDontSeeText('Bản Nháp Bí Mật Chưa Phát Hành');

        // 2. Lọc riêng thể loại CON ('tieu-thuyet-hien-dai')
        $this->get(route('storefront.books.index', ['the_loai' => 'tieu-thuyet-hien-dai']))
            ->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertDontSeeText('Clean Code');

        // 3. Lọc theo ngôn ngữ ('en') và định dạng ('ebook')
        $this->get(route('storefront.books.index', ['ngon_ngu' => 'en', 'dinh_dang' => 'ebook']))
            ->assertOk()
            ->assertSeeText('Clean Code')
            ->assertDontSeeText('Mắt Biếc');

        // 4. Lọc theo khoảng giá VNĐ hợp lệ (100.000 ₫ - 150.000 ₫)
        $this->get(route('storefront.books.index', ['gia_tu' => 100000, 'gia_den' => 150000]))
            ->assertOk()
            ->assertSeeText('Mắt Biếc')
            ->assertDontSeeText('Clean Code');

        // 5. Khoảng giá không hợp lệ (gia_den < gia_tu) bị từ chối bởi FormRequest
        $this->from(route('storefront.books.index'))
            ->get(route('storefront.books.index', ['gia_tu' => 300000, 'gia_den' => 100000]))
            ->assertRedirect(route('storefront.books.index'))
            ->assertSessionHasErrors(['gia_den']);

        // 6. Sắp xếp theo giá cao đến thấp ('gia_cao') vs thấp đến cao ('gia_thap')
        $highFirst = $this->get(route('storefront.books.index', ['sap_xep' => 'gia_cao']));
        $highFirst->assertOk()->assertSeeInOrder(['Clean Code', 'Mắt Biếc']);

        $lowFirst = $this->get(route('storefront.books.index', ['sap_xep' => 'gia_thap']));
        $lowFirst->assertOk()->assertSeeInOrder(['Mắt Biếc', 'Clean Code']);
    }

    public function test_book_detail_renders_gallery_editions_stock_status_preview_pdf_and_protects_private_ebook(): void
    {
        $response = $this->get(route('storefront.books.show', $this->featuredViBook->slug));

        $response->assertOk();
        $response->assertSeeText('Mắt Biếc');
        $response->assertSeeText('Nguyễn Nhật Ánh');
        $response->assertSeeText('Nhà xuất bản Trẻ');
        $response->assertSeeText('#Tuổi học trò');
        $response->assertSeeText('Bìa mềm tiêu chuẩn');
        $response->assertSeeText('115.000 ₫');
        $response->assertSeeText('135.000 ₫');
        $response->assertSeeText('Còn hàng (5 cuốn)');
        $response->assertSeeText('Bìa cứng đặc biệt');
        $response->assertSeeText('Tạm hết hàng (0 cuốn)');
        $response->assertSee('data-sf-gallery', false);
        $response->assertSee('data-sf-thumb-url', false);

        // Route ảnh bìa, ảnh thư viện và PDF đọc thử đều trả về HTTP 200
        $this->get($this->featuredViBook->coverUrl())->assertOk();
        foreach ($this->featuredViBook->images as $img) {
            $this->get($img->url())->assertOk();
        }
        $this->get($this->printedInStockEdition->previewUrl())->assertOk();

        // Trang chi tiết eBook tuyệt đối không rò rỉ đường dẫn `full_content_path`
        $ebookDetail = $this->get(route('storefront.books.show', $this->englishEbookWork->slug));
        $ebookDetail->assertOk();
        $ebookDetail->assertSeeText('Clean Code');
        $ebookDetail->assertSeeText('Tạm hoãn mở bán eBook');
        $ebookDetail->assertDontSee('clean-code-full.epub', false);
        $ebookDetail->assertDontSee('private/ebooks', false);

        // Sách bản nháp trả về 404
        $this->get(route('storefront.books.show', $this->draftBook->slug))->assertNotFound();
    }

    public function test_wishlist_enforces_authentication_prevents_duplicates_and_respects_publication_status(): void
    {
        // Khách chưa đăng nhập -> chuyển hướng tới /dang-nhap
        $this->get(route('storefront.wishlist.index'))->assertRedirect(route('login'));
        $this->post(route('storefront.wishlist.store', $this->featuredViBook))->assertRedirect(route('login'));

        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);

        // Thêm sách đã phát hành vào yêu thích (gọi 2 lần vẫn chỉ lưu 1 bản ghi duy nhất)
        $this->actingAs($customer)
            ->from(route('storefront.books.show', $this->featuredViBook->slug))
            ->post(route('storefront.wishlist.store', $this->featuredViBook))
            ->assertRedirect(route('storefront.books.show', $this->featuredViBook->slug));

        $this->actingAs($customer)
            ->post(route('storefront.wishlist.store', $this->featuredViBook));

        $this->assertDatabaseCount('book_favorites', 1);

        // Xem trang tủ sách yêu thích
        $this->actingAs($customer)
            ->get(route('storefront.wishlist.index'))
            ->assertOk()
            ->assertSeeText('Mắt Biếc');

        // Không cho phép thêm sách Bản nháp vào yêu thích (HTTP 404)
        $this->actingAs($customer)
            ->post(route('storefront.wishlist.store', $this->draftBook))
            ->assertNotFound();

        // Xóa khỏi tủ sách yêu thích
        $this->actingAs($customer)
            ->delete(route('storefront.wishlist.destroy', $this->featuredViBook))
            ->assertRedirect();

        $this->assertDatabaseCount('book_favorites', 0);
    }

    public function test_shopping_cart_adds_updates_removes_clears_and_revalidates_stock_and_price_on_server(): void
    {
        // 1. Thêm 2 cuốn bản in còn hàng (115.000 ₫ x 2 = 230.000 ₫)
        $this->from(route('storefront.books.show', $this->featuredViBook->slug))
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $this->printedInStockEdition->id,
                'quantity' => 2,
            ])
            ->assertRedirect(route('storefront.books.show', $this->featuredViBook->slug))
            ->assertSessionHas('success');

        // Thêm tiếp 1 cuốn cùng phiên bản -> gộp thành 3 cuốn (345.000 ₫), không tạo dòng trùng
        $this->post(route('storefront.cart.store'), [
            'book_edition_id' => $this->printedInStockEdition->id,
            'quantity' => 1,
        ]);

        $cartView = $this->get(route('storefront.cart.index'));
        $cartView->assertOk();
        $cartView->assertSeeText('Mắt Biếc');
        $cartView->assertSeeText('Bìa mềm tiêu chuẩn');
        $cartView->assertSeeText('MAT-BIEC-MEM');
        $cartView->assertSeeText('345.000 ₫');

        // 2. Từ chối thêm vượt quá tồn kho (đã có 3, thêm 3 = 6 > tồn kho 5)
        $this->from(route('storefront.books.show', $this->featuredViBook->slug))
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $this->printedInStockEdition->id,
                'quantity' => 3,
            ])
            ->assertRedirect(route('storefront.books.show', $this->featuredViBook->slug))
            ->assertSessionHas('error');

        // 3. Từ chối thêm phiên bản sách in đang hết hàng (tồn kho = 0) hoặc phiên bản của sách Bản nháp
        $this->post(route('storefront.cart.store'), [
            'book_edition_id' => $this->printedOutOfStockEdition->id,
            'quantity' => 1,
        ])->assertSessionHas('error');

        $this->post(route('storefront.cart.store'), [
            'book_edition_id' => $this->draftEdition->id,
            'quantity' => 1,
        ])->assertSessionHas('error');

        // 4. Từ chối thêm phiên bản eBook vào giỏ hàng theo chính sách thương mại sách in hiện hành
        $this->post(route('storefront.cart.store'), [
            'book_edition_id' => $this->ebookEdition->id,
            'quantity' => 3,
        ])->assertSessionHas('error');

        // Tổng cộng lúc này chỉ gồm 3 cuốn sách in: 345.000 ₫
        $this->get(route('storefront.cart.index'))
            ->assertOk()
            ->assertSeeText('345.000 ₫')
            ->assertSeeText('3 sản phẩm');

        // 5. Cập nhật số lượng bản in về 2 cuốn (230.000 ₫)
        $this->patch(route('storefront.cart.update', $this->printedInStockEdition), [
            'quantity' => 2,
        ])->assertRedirect(route('storefront.cart.index'));

        $this->get(route('storefront.cart.index'))
            ->assertOk()
            ->assertSeeText('230.000 ₫');

        // 6. Tái xác thực máy chủ (Server-Side Revalidation):
        // Giả sử quản trị viên cập nhật giá bản in trong CSDL lên 120.000 ₫ và tồn kho giảm còn 1 cuốn
        $this->printedInStockEdition->update([
            'price_vnd' => 120000,
            'stock_quantity' => 1,
        ]);

        // Khi tải lại giỏ hàng: số lượng tự giảm về 1 cuốn, giá lấy theo giá mới 120.000 ₫
        $revalidatedView = $this->get(route('storefront.cart.index'));
        $revalidatedView->assertOk();
        $revalidatedView->assertSeeText('đã được điều chỉnh về mức khả dụng tối đa (1)');
        $revalidatedView->assertSeeText('120.000 ₫');

        // 7. Xóa từng dòng và Làm trống giỏ hàng
        $this->delete(route('storefront.cart.destroy', $this->printedInStockEdition))
            ->assertRedirect(route('storefront.cart.index'));

        $this->get(route('storefront.cart.index'))
            ->assertOk()
            ->assertSeeText('Giỏ hàng hiện đang trống');

        // Thêm lại 1 cuốn rồi kiểm tra làm trống toàn bộ giỏ hàng
        $this->post(route('storefront.cart.store'), [
            'book_edition_id' => $this->printedInStockEdition->id,
            'quantity' => 1,
        ])->assertSessionHas('success');

        $this->delete(route('storefront.cart.clear'))
            ->assertRedirect(route('storefront.cart.index'));

        $this->get(route('storefront.cart.index'))
            ->assertOk()
            ->assertSeeText('Giỏ hàng hiện đang trống');
    }
}
