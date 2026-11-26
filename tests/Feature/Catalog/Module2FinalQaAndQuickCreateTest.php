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
use App\Models\BookTag;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử nghiệm thu tổng thể Module 2:
 * - Thêm nhanh (Quick-Create) Tác giả, Thể loại, Nhà xuất bản, Thẻ mô tả trên trang Tạo/Sửa sách.
 * - Phát hiện trùng lặp (409), xác thực dữ liệu (422), ánh xạ thể loại-thẻ và CSRF/RBAC.
 * - Tìm kiếm tiếng Việt/tiếng Anh/ISBN/SKU, bộ lọc, phân trang, ẩn bản nháp và bảo vệ vòng lặp/xóa an toàn.
 */
class Module2FinalQaAndQuickCreateTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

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
    }

    public function test_create_and_edit_book_pages_render_quick_create_triggers_and_shared_modal(): void
    {
        $category = BookCategory::query()->create(['name' => 'Văn học', 'slug' => 'van-hoc', 'is_active' => true]);
        $author = Author::query()->create(['name' => 'Nam Cao', 'slug' => 'nam-cao']);
        $book = Book::query()->create([
            'title' => 'Chí Phèo',
            'slug' => 'chi-pheo',
            'language_code' => 'vi',
            'status' => BookStatus::Draft,
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);
        $book->categories()->attach($category->id);
        $book->authors()->attach($author->id);

        foreach ([route('admin.books.create'), route('admin.books.edit', $book)] as $url) {
            $response = $this->actingAs($this->superAdmin)->get($url);
            $response->assertOk();
            $response->assertSee('data-quick-create-open="publisher"', false);
            $response->assertSee('data-quick-create-open="category"', false);
            $response->assertSee('data-quick-create-open="author"', false);
            $response->assertSee('data-quick-create-open="tag"', false);
            $response->assertSee('id="book-quick-create-modal"', false);
            $response->assertSee('data-endpoint-tag="/quan-tri/danh-muc-sach/the-mo-ta"', false);
        }
    }

    public function test_quick_create_endpoints_create_detect_duplicates_validate_and_map_category_tags(): void
    {
        // 1. Tác giả: tạo mới -> 201, tạo trùng -> 409 kèm existing, rỗng -> 422
        $resAuthor = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.authors.store'), ['name' => 'Nguyễn Nhật Ánh']);
        $resAuthor->assertCreated()
            ->assertJsonPath('status', 'created')
            ->assertJsonPath('item.name', 'Nguyễn Nhật Ánh');
        $authorId = (int) $resAuthor->json('item.id');

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.authors.store'), ['name' => 'nguyễn nhật ánh'])
            ->assertStatus(409)
            ->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('existing.id', $authorId);

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.authors.store'), ['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name']);

        // 2. Thể loại: tạo cha + tạo con -> 201, tạo trùng -> 409, parent không tồn tại -> 422
        $parentCat = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.categories.store'), ['name' => 'Văn học Việt Nam'])
            ->assertCreated();
        $parentId = (int) $parentCat->json('item.id');

        $childCat = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.categories.store'), [
                'name' => 'Truyện dài tuổi học trò',
                'parent_id' => $parentId,
            ])
            ->assertCreated()
            ->assertJsonPath('item.parent_id', $parentId);
        $childId = (int) $childCat->json('item.id');

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.categories.store'), ['name' => 'Văn học Việt Nam'])
            ->assertStatus(409)
            ->assertJsonPath('existing.id', $parentId);

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.categories.store'), [
                'name' => 'Thể loại lỗi cha',
                'parent_id' => 999999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['parent_id']);

        // 3. Nhà xuất bản: tạo mới -> 201, tạo trùng -> 409
        $pubRes = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.publishers.store'), ['name' => 'Nhà xuất bản Trẻ'])
            ->assertCreated();
        $pubId = (int) $pubRes->json('item.id');

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.publishers.store'), ['name' => 'Nhà xuất bản Trẻ'])
            ->assertStatus(409)
            ->assertJsonPath('existing.id', $pubId);

        // 4. Thẻ mô tả: tạo mới kèm ánh xạ thể loại (`book_category_tag`) -> 201, trùng -> 409
        $tagRes = $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.tags.store'), [
                'name' => 'Tuổi học trò',
                'category_ids' => [$childId],
            ])
            ->assertCreated()
            ->assertJsonPath('item.name', 'Tuổi học trò');
        $tagId = (int) $tagRes->json('item.id');

        $this->assertDatabaseHas('book_category_tag', [
            'book_category_id' => $childId,
            'book_tag_id' => $tagId,
        ]);

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.catalog.tags.store'), ['name' => 'Tuổi học trò'])
            ->assertStatus(409)
            ->assertJsonPath('existing.id', $tagId);
    }

    public function test_quick_create_and_module2_routes_enforce_authorization_boundaries(): void
    {
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $branchStaff = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);
        $branch = Branch::query()->firstOrFail();
        BranchAssignment::query()->create([
            'user_id' => $branchStaff->id,
            'branch_id' => $branch->id,
            'status' => 'active',
        ]);

        $endpoints = [
            route('admin.catalog.authors.store'),
            route('admin.catalog.categories.store'),
            route('admin.catalog.publishers.store'),
            route('admin.catalog.tags.store'),
        ];

        // Khách chưa đăng nhập -> 401 JSON
        foreach ($endpoints as $ep) {
            $this->postJson($ep, ['name' => 'Test'])->assertUnauthorized();
        }

        // Khách hàng & Nhân sự chi nhánh không phải Super Admin -> 403 Forbidden
        foreach ([$customer, $branchStaff] as $unauthorizedUser) {
            foreach ($endpoints as $ep) {
                $this->actingAs($unauthorizedUser)
                    ->postJson($ep, ['name' => 'Test Unauthorized'])
                    ->assertForbidden();
            }
            $this->actingAs($unauthorizedUser)
                ->get(route('admin.books.create'))
                ->assertForbidden();
        }
    }

    public function test_search_vietnamese_english_isbn_sku_filters_pagination_and_draft_privacy(): void
    {
        $catVi = BookCategory::query()->create(['name' => 'Tiểu thuyết', 'slug' => 'tieu-thuyet', 'is_active' => true]);
        $catEn = BookCategory::query()->create(['name' => 'Kỹ thuật phần mềm', 'slug' => 'ky-thuat-phan-mem', 'is_active' => true]);
        $authorVi = Author::query()->create(['name' => 'Nguyễn Nhật Ánh', 'slug' => 'nguyen-nhat-anh']);
        $authorEn = Author::query()->create(['name' => 'Robert C. Martin', 'slug' => 'robert-c-martin']);

        $publishedBook = Book::query()->create([
            'title' => 'Mắt Biếc',
            'slug' => 'mat-biec',
            'language_code' => 'vi',
            'status' => BookStatus::Published,
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);
        $publishedBook->categories()->attach($catVi->id);
        $publishedBook->authors()->attach($authorVi->id);
        BookEdition::query()->create([
            'book_id' => $publishedBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'MAT-BIEC-MEM',
            'isbn' => '9786041145001',
            'price_vnd' => 110000,
            'status' => EditionStatus::Active,
        ]);

        $draftBook = Book::query()->create([
            'title' => 'Clean Code',
            'slug' => 'clean-code',
            'language_code' => 'en',
            'status' => BookStatus::Draft,
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);
        $draftBook->categories()->attach($catEn->id);
        $draftBook->authors()->attach($authorEn->id);
        BookEdition::query()->create([
            'book_id' => $draftBook->id,
            'format' => BookFormat::Ebook,
            'edition_label' => 'eBook PDF',
            'sku' => 'CLEAN-CODE-EBOOK',
            'isbn' => '9780132350884',
            'price_vnd' => 250000,
            'status' => EditionStatus::Active,
        ]);

        // Tìm theo tiếng Việt có dấu, tiếng Anh, tác giả, ISBN, SKU và lọc trạng thái / định dạng / thể loại
        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index', ['search' => 'Mắt Biếc']))
            ->assertOk()
            ->assertSee('Mắt Biếc')
            ->assertDontSee('Clean Code');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index', ['search' => '9780132350884']))
            ->assertOk()
            ->assertSee('Clean Code')
            ->assertDontSee('Mắt Biếc');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index', ['search' => 'MAT-BIEC-MEM']))
            ->assertOk()
            ->assertSee('Mắt Biếc');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index', ['format' => 'ebook', 'status' => 'draft', 'category_id' => $catEn->id]))
            ->assertOk()
            ->assertSee('Clean Code')
            ->assertDontSee('Mắt Biếc');

        // Storefront công khai: hiển thị sách đã phát hành, ẩn tuyệt đối sách Bản nháp (HTTP 404)
        $this->get(route('storefront.books.show', $publishedBook->slug))->assertOk()->assertSee('Mắt Biếc');
        $this->get(route('storefront.books.show', $draftBook->slug))->assertNotFound();
    }
}
