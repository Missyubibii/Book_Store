<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kiểm thử cô lập chế độ Development và Production cho các công cụ phát triển danh mục & AI.
 *
 * Bảo đảm trong Production (hoặc khi tắt cờ `BOOKSTORE_DEV_TOOLS_ENABLED`), mọi route phát triển
 * đều trả về HTTP 404, lệnh CLI nhập hàng loạt từ chối chạy, và thanh điều hướng Production hoàn toàn sạch.
 */
class DevelopmentProductionModeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_local_environment_with_dev_tools_disabled_blocks_dev_routes_and_cli(): void
    {
        config([
            'app.env' => 'local',
            'app.debug' => true,
            'bookstore.dev_tools_enabled' => false,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.devtools.index'))
            ->assertNotFound();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.catalog.structure.index'))
            ->assertNotFound();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.catalog.import.index'))
            ->assertNotFound();

        // Sidebar không hiển thị Công cụ phát triển, nhưng vẫn có Thống kê danh mục
        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index'))
            ->assertOk()
            ->assertSeeText('Thống kê danh mục')
            ->assertDontSeeText('Công cụ phát triển');

        $this->artisan('bookstore:ai:catalog-import', ['--dry-run' => true])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();

        $this->artisan('bookstore:ai:taxonomy-generate', ['--dry-run' => true])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();
    }

    public function test_local_environment_with_dev_tools_enabled_allows_super_admin_and_denies_unauthorized_users(): void
    {
        config([
            'app.env' => 'local',
            'bookstore.dev_tools_enabled' => true,
        ]);

        // Khách vãng lai và khách hàng bị từ chối dù dev tools đang bật
        $this->get(route('admin.devtools.index'))->assertRedirect(route('login'));

        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);
        $this->actingAs($customer)->get(route('admin.devtools.index'))->assertForbidden();

        // Super Admin truy cập được trang Công cụ phát triển hợp nhất và thấy mục đơn lẻ trên Sidebar
        $this->actingAs($this->superAdmin)
            ->get(route('admin.devtools.index'))
            ->assertOk()
            ->assertSeeText('Công cụ phát triển')
            ->assertSeeText('Tạo cấu trúc danh mục')
            ->assertSeeText('Thu thập dữ liệu sách')
            ->assertSeeText('Kiểm tra độ phủ')
            ->assertSeeText('Chẩn đoán AI');
    }

    public function test_production_environment_blocks_dev_tools_even_when_flag_and_debug_are_accidentally_enabled(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => true,
            'bookstore.dev_tools_enabled' => true,
        ]);

        // Mọi URL phát triển truy cập trực tiếp đều trả về HTTP 404
        foreach ([
            route('admin.devtools.index'),
            route('admin.catalog.structure.index'),
            route('admin.catalog.import.index'),
        ] as $devUrl) {
            $this->actingAs($this->superAdmin)->get($devUrl)->assertNotFound();
        }

        $this->actingAs($this->superAdmin)
            ->post(route('admin.catalog.structure.generate'))
            ->assertNotFound();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.catalog.import.collect'), ['limit' => 5])
            ->assertNotFound();

        // Lệnh CLI nhập hàng loạt bị chặn trong Production
        $this->artisan('bookstore:ai:catalog-import', ['--dry-run' => true])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();

        $this->artisan('bookstore:ai:taxonomy-generate', ['--dry-run' => true])
            ->expectsOutputToContain('bị vô hiệu hóa')
            ->assertFailed();

        // Trong khi đó các trang quản trị danh mục Production và lệnh chẩn đoán AI vẫn hoạt động bình thường
        $this->actingAs($this->superAdmin)
            ->get(route('admin.catalog.statistics.index'))
            ->assertOk()
            ->assertSeeText('Thống kê danh mục')
            ->assertDontSeeText('Công cụ phát triển')
            ->assertDontSeeText('Phê duyệt nhập cấu trúc vào CSDL');

        config(['ai.gemini.api_key' => 'prod-safe-doctor-key']);
        Http::fake([
            '*/models' => Http::response([
                'models' => [
                    [
                        'name' => 'models/gemini-2.5-flash-lite',
                        'displayName' => 'Gemini 2.5 Flash-Lite',
                        'supportedGenerationMethods' => ['generateContent'],
                    ],
                ],
            ], 200),
        ]);

        $this->artisan('bookstore:ai:doctor', ['--no-probe' => true])
            ->assertSuccessful();
    }
}
