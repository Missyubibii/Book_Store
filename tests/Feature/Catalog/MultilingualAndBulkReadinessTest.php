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
use App\Services\Catalog\CatalogTaxonomyService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kiểm thử lệnh chuẩn hóa Unicode tiếng Việt NFC và tính toàn vẹn danh mục đa ngôn ngữ.
 */
class MultilingualAndBulkReadinessTest extends TestCase
{
    use RefreshDatabase;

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
