<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\InventoryLotOrigin;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Enums\SupplierStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierOfferHistory;
use App\Models\User;
use App\Models\GlobalRoleAssignment;
use App\Services\Inventory\WarehouseInventoryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2PricingReplenishmentAndQuotationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $branchManager;

    private Branch $centralWarehouse;

    private Branch $branchVinh;

    private Book $book;

    private BookEdition $edition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->centralWarehouse = Branch::query()->create([
            'code' => 'CENTRAL_WH',
            'name' => 'Kho Trung tâm Book_Store',
            'type' => BranchType::CentralWarehouse,
            'status' => BranchStatus::Active,
        ]);

        $this->branchVinh = Branch::query()->create([
            'code' => 'NA_VINH',
            'name' => 'Book Store Vinh',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->superAdmin = User::factory()->create([
            'name' => 'Super Admin P2',
            'email' => 'super.p2@bookstore.local',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);
        $superRole = Role::query()->where('code', 'super_admin')->where('scope', RoleScope::Global->value)->firstOrFail();
        \Illuminate\Support\Facades\DB::table('user_roles')->insert([
            'user_id' => $this->superAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->branchManager = User::factory()->create([
            'name' => 'Branch Manager Vinh',
            'email' => 'vinh.p2@bookstore.local',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);
        BranchAssignment::query()->create([
            'user_id' => $this->branchManager->id,
            'branch_id' => $this->branchVinh->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
        ]);
        $branchAdminRole = Role::query()->where('code', 'branch_admin')->where('scope', RoleScope::Branch->value)->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $this->branchManager->id,
            'branch_id' => $this->branchVinh->id,
            'role_id' => $branchAdminRole->id,
        ]);

        $this->book = Book::query()->create([
            'title' => 'Treasure Island P2',
            'slug' => 'treasure-island-p2',
            'status' => BookStatus::Published,
            'language_code' => 'vi',
        ]);
        $this->edition = BookEdition::query()->create([
            'book_id' => $this->book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'sku' => 'SKU-P2-001',
            'price_vnd' => 150000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);
    }

    public function test_non_thousand_integer_price_update_and_rounding_calculator_shortcuts(): void
    {
        // 1. Trang danh sách sách & chi tiết sách có lối tắt "Định giá" và input step="1" + bộ chọn làm tròn
        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.index'))
            ->assertOk()
            ->assertSee('Định giá');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.books.show', ['book' => $this->book, 'tab' => 'pricing']))
            ->assertOk()
            ->assertSee('id="commercial-pricing-section"', false)
            ->assertSee('step="1"', false)
            ->assertSee('data-pricing-rounding', false)
            ->assertSee('Làm tròn lên hàng nghìn đồng');

        // 2. Cập nhật giá bán lẻ số nguyên không chia hết cho 1.000 (157143 VNĐ) thành công
        $this->actingAs($this->superAdmin)
            ->patch(route('admin.books.editions.price.update', [$this->book, $this->edition]), [
                'price_vnd' => 157143,
                'reason' => 'Áp dụng giá đề xuất theo biên lợi nhuận gộp 30%',
                '_price_update_form' => '1',
                '_price_update_edition_id' => $this->edition->id,
            ])
            ->assertRedirect();

        $this->assertSame(157143, (int) $this->edition->fresh()->price_vnd);
    }

    public function test_branch_detail_displays_replenishment_cta_and_needs_replenishment_section(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80000,
            'original_quantity' => 50,
            'remaining_quantity' => 50,
            'acquired_at' => now()->subDay(),
        ]);
        $warehouse->syncEditionProjection($this->edition->id);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.branches.show', $this->branchVinh))
            ->assertOk()
            ->assertSee('Bổ sung hàng')
            ->assertSee('Sách cần bổ sung')
            ->assertSee('Treasure Island P2');

        // Verify contextual transfer preselection with source, destination, and edition_id
        $this->actingAs($this->superAdmin)
            ->get(route('admin.transfers.create', [
                'source_branch_id' => $this->centralWarehouse->id,
                'destination_branch_id' => $this->branchVinh->id,
                'edition_id' => $this->edition->id,
            ]))
            ->assertOk()
            ->assertViewHas('initialSelectedItems', function (array $items): bool {
                return count($items) === 1 && (int) ($items[0]['book_edition_id'] ?? 0) === (int) $this->edition->id;
            });
    }

    public function test_quick_supplier_quotation_inside_po_comparison_records_staff_offer_and_history(): void
    {
        $supplier = Supplier::query()->create([
            'code' => 'NCC-P2',
            'name' => 'Nhà cung cấp P2',
            'status' => SupplierStatus::Active,
        ]);

        // Unauthorized branch manager gets 403
        $this->actingAs($this->branchManager)
            ->postJson(route('admin.procurement.quick-offer'), [
                'supplier_id' => $supplier->id,
                'book_edition_id' => $this->edition->id,
                'quoted_unit_cost_vnd' => 85000,
                'declared_available_qty' => 10,
            ])
            ->assertForbidden();

        // Super Admin records quick offer -> staff_recorded + SupplierOffer + SupplierOfferHistory
        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.procurement.quick-offer'), [
                'supplier_id' => $supplier->id,
                'book_edition_id' => $this->edition->id,
                'quoted_unit_cost_vnd' => 85000,
                'declared_available_qty' => 120,
                'lead_time_days' => 3,
            ])
            ->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('offer.unit_cost_vnd', 85000)
            ->assertJsonPath('offer.source_type', 'staff_recorded');

        $this->assertDatabaseHas('supplier_offers', [
            'supplier_id' => $supplier->id,
            'book_edition_id' => $this->edition->id,
            'quoted_unit_cost_vnd' => 85000,
            'declared_available_qty' => 120,
        ]);
        $this->assertGreaterThanOrEqual(1, SupplierOfferHistory::query()->count());
        $this->assertSame(1, SupplierOffer::query()->count());
    }

    public function test_branch_manager_does_not_see_empty_dashboard_heading_or_hardcoded_dashboard_breadcrumb(): void
    {
        $this->actingAs($this->branchManager)
            ->get(route('admin.transfers.index'))
            ->assertOk()
            ->assertDontSee('BẢNG ĐIỀU KHIỂN')
            ->assertDontSee('Tổng quan quản trị');
    }
}
