<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Auth\BootstrapSuperAdminAction;
use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\FulfillmentMethod;
use App\Enums\InventoryLotOrigin;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\StaffAccessStatus;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierUser;
use App\Models\User;
use App\Services\Reporting\CommercialReportingService;
use Carbon\CarbonImmutable;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class WarehouseAccessAndSupplierProfitabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private Branch $branchA;

    private Role $warehouseManagerRole;

    private Role $branchAdminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);

        $this->seed([
            RoleAndPermissionSeeder::class,
            CentralWarehouseSeeder::class,
        ]);

        $this->superAdmin = app(BootstrapSuperAdminAction::class)->execute(
            'Quản trị viên Hệ thống',
            'superadmin-wh-test@bookstore.test',
            'StrongPass!1234',
            'StrongPass!1234',
        );
        $this->superAdmin->forceFill(['must_change_password' => false])->save();

        $this->centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->firstOrFail();

        $this->branchA = Branch::factory()->create([
            'code' => 'HCM_Q1',
            'name' => 'Chi nhánh Quận 1',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->warehouseManagerRole = Role::query()->where('code', 'warehouse_manager')->firstOrFail();
        $this->branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
    }

    public function test_role_aware_login_redirects_and_storefront_workspace_switcher(): void
    {
        // 1. Warehouse Manager assigned to CENTRAL_WH -> redirects to /quan-tri/kho-trung-tam
        $warehouseManager = User::factory()->staffActive()->create([
            'email' => 'wh-manager@bookstore.test',
            'password' => Hash::make('StrongPass!1234'),
            'must_change_password' => false,
        ]);
        StaffProfile::factory()->activated()->create(['user_id' => $warehouseManager->id]);
        $this->assignRole($warehouseManager, $this->centralWarehouse, $this->warehouseManagerRole);

        $this->post('/dang-nhap', [
            'email' => 'wh-manager@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('admin.central-warehouse.show'));

        // Can access Central Warehouse, sees admin workspace link on storefront, CANNOT access Super Admin /quan-tri
        $this->actingAs($warehouseManager)
            ->get(route('admin.central-warehouse.show'))
            ->assertOk();

        $this->actingAs($warehouseManager)
            ->get(route('home'))
            ->assertOk()
            ->assertSee(route('admin.central-warehouse.show'), false)
            ->assertSeeText('Trang quản trị');

        $this->actingAs($warehouseManager)
            ->get(route('admin.dashboard'))
            ->assertForbidden();

        $this->post('/dang-xuat');

        // 2. Branch Admin assigned to retail Branch A -> redirects to branch workspace
        $branchAdmin = User::factory()->staffActive()->create([
            'email' => 'branch-admin@bookstore.test',
            'password' => Hash::make('StrongPass!1234'),
            'must_change_password' => false,
        ]);
        StaffProfile::factory()->activated()->create(['user_id' => $branchAdmin->id]);
        $this->assignRole($branchAdmin, $this->branchA, $this->branchAdminRole);

        $this->post('/dang-nhap', [
            'email' => 'branch-admin@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('admin.orders.index'));

        $this->actingAs($branchAdmin)
            ->get(route('admin.orders.index'))
            ->assertOk();

        $this->actingAs($branchAdmin)
            ->get(route('admin.dashboard'))
            ->assertForbidden();

        // Branch admin cannot export suppliers FIFO profitability tab
        $this->actingAs($branchAdmin)
            ->get(route('admin.reports.commerce.export', ['tab' => 'suppliers']))
            ->assertForbidden();

        $this->post('/dang-xuat');

        // 3. Supplier representative -> redirects to supplier portal
        $supplier = Supplier::query()->create([
            'code' => 'NCC-LOGIN-01',
            'name' => 'Nhà cung cấp Đăng nhập',
            'status' => SupplierStatus::Active,
        ]);
        $supplierRep = User::factory()->create([
            'email' => 'supplier-rep@bookstore.test',
            'password' => Hash::make('StrongPass!1234'),
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);
        SupplierUser::query()->create([
            'supplier_id' => $supplier->id,
            'user_id' => $supplierRep->id,
            'is_active' => true,
            'is_primary' => true,
        ]);

        $this->post('/dang-nhap', [
            'email' => 'supplier-rep@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('supplier.portal.index'));

        $this->post('/dang-xuat');

        // 4. Super Admin -> redirects to /quan-tri
        $this->post('/dang-nhap', [
            'email' => 'superadmin-wh-test@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('admin.dashboard'));

        $this->post('/dang-xuat');

        // 5. Regular Customer -> redirects to storefront homepage /
        $customer = User::factory()->create([
            'email' => 'reader@bookstore.test',
            'password' => Hash::make('StrongPass!1234'),
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $this->post('/dang-nhap', [
            'email' => 'reader@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('home'));

        $this->post('/dang-xuat');

        // 6. Staff with must_change_password = true still goes to mandatory password change first
        $onboardingStaff = User::factory()->staffActive()->create([
            'email' => 'onboarding-wh@bookstore.test',
            'password' => Hash::make('StrongPass!1234'),
            'must_change_password' => true,
        ]);
        StaffProfile::factory()->activated()->create(['user_id' => $onboardingStaff->id]);
        $this->assignRole($onboardingStaff, $this->centralWarehouse, $this->warehouseManagerRole);

        $this->post('/dang-nhap', [
            'email' => 'onboarding-wh@bookstore.test',
            'password' => 'StrongPass!1234',
        ])->assertRedirect(route('staff.onboarding.password.edit'));
    }

    public function test_section_33_exact_fifo_supplier_profitability_and_historical_invariance(): void
    {
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $supplierA = Supplier::query()->create([
            'code' => 'SUP-A',
            'name' => 'Nhà cung cấp A',
            'status' => SupplierStatus::Active,
        ]);
        $supplierB = Supplier::query()->create([
            'code' => 'SUP-B',
            'name' => 'Nhà cung cấp B',
            'status' => SupplierStatus::Active,
        ]);

        $book = Book::query()->create([
            'title' => 'Kinh Tế Học Vĩ Mô',
            'slug' => 'kinh-te-hoc-vi-mo-s33',
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng Tiêu chuẩn',
            'sku' => 'S33-FIFO-001',
            'price_vnd' => 150_000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 150,
        ]);

        // Initial active supplier offers (strictly for estimated reporting, NEVER altering FIFO history)
        $offerA = SupplierOffer::query()->create([
            'supplier_id' => $supplierA->id,
            'book_edition_id' => $edition->id,
            'quoted_unit_cost_vnd' => 110_000,
            'declared_available_qty' => 500,
            'is_active' => true,
            'last_quoted_at' => now()->subDays(2),
        ]);
        $offerB = SupplierOffer::query()->create([
            'supplier_id' => $supplierB->id,
            'book_edition_id' => $edition->id,
            'quoted_unit_cost_vnd' => 105_000,
            'declared_available_qty' => 400,
            'is_active' => true,
            'last_quoted_at' => now()->subDay(),
        ]);

        // Exact Section 33 FIFO lots:
        // LOT-001: Supplier A, 100 units @ 100,000 VND (fully consumed)
        // LOT-002: Supplier B, 100 units @ 110,000 VND (fully consumed)
        // LOT-003: Supplier A, 100 units @ 110,000 VND (50 consumed, 50 remaining)
        // LOT-004: Supplier B, 100 units @ 105,000 VND (0 consumed, 100 remaining)
        $lot1 = InventoryLot::query()->create([
            'lot_code' => 'LOT-001',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierA->id,
            'unit_cost_vnd' => 100_000,
            'original_quantity' => 100,
            'remaining_quantity' => 0,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(10),
        ]);
        $lot2 = InventoryLot::query()->create([
            'lot_code' => 'LOT-002',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierB->id,
            'unit_cost_vnd' => 110_000,
            'original_quantity' => 100,
            'remaining_quantity' => 0,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(8),
        ]);
        $lot3 = InventoryLot::query()->create([
            'lot_code' => 'LOT-003',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierA->id,
            'unit_cost_vnd' => 110_000,
            'original_quantity' => 100,
            'remaining_quantity' => 50,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(6),
        ]);
        $lot4 = InventoryLot::query()->create([
            'lot_code' => 'LOT-004',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierB->id,
            'unit_cost_vnd' => 105_000,
            'original_quantity' => 100,
            'remaining_quantity' => 100,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(4),
        ]);

        // Sell 250 units @ 150,000 VND = 37,500,000 VND, completed at Retail Branch A, no discounts/refunds
        $order = Order::query()->forceCreate([
            'order_code' => 'BS-S33-0001',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 37_500_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 37_500_000,
            'cogs_vnd' => 26_500_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách Hàng S33',
            'recipient_phone' => '0901234567',
            'placed_at' => now()->subDays(2),
            'completed_at' => now()->subDay(),
        ]);

        $orderItem = OrderItem::query()->forceCreate([
            'order_id' => $order->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 150_000,
            'quantity' => 250,
            'discount_vnd' => 0,
            'line_total_vnd' => 37_500_000,
        ]);

        OrderItemLotAllocation::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lot1->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 100,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 100_000,
            'total_cost_vnd' => 10_000_000,
            'allocated_at' => now()->subDays(2),
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lot2->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 100,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 110_000,
            'total_cost_vnd' => 11_000_000,
            'allocated_at' => now()->subDays(2),
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lot3->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 50,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 110_000,
            'total_cost_vnd' => 5_500_000,
            'allocated_at' => now()->subDays(2),
        ]);

        $reporting = app(CommercialReportingService::class);
        $startUtc = CarbonImmutable::now('UTC')->subDays(20);
        $endUtc = CarbonImmutable::now('UTC')->addHour();

        $assertExactSection33 = function (array $report) use ($supplierA, $supplierB): void {
            $summary = $report['summary'];
            $this->assertSame(250, $summary['total_net_sold_quantity']);
            $this->assertSame(37_500_000, $summary['total_allocated_merchandise_sales_vnd']);
            $this->assertSame(26_500_000, $summary['total_known_fifo_cogs_vnd']);
            $this->assertSame(11_000_000, $summary['total_matched_gross_profit_vnd']);
            $this->assertSame(150, $summary['total_remaining_stock_qty']);
            $this->assertSame(16_000_000, $summary['total_remaining_stock_value_vnd']);
            $this->assertSame(400, $summary['total_received_quantity']);

            $byId = collect($report['suppliers'])->keyBy('supplier_id');

            $rowA = $byId->get($supplierA->id);
            $this->assertNotNull($rowA);
            $this->assertSame(150, $rowA['net_sold_quantity']);
            $this->assertSame(22_500_000, $rowA['allocated_merchandise_sales_vnd']);
            $this->assertSame(15_500_000, $rowA['known_fifo_cogs_vnd']);
            $this->assertSame(7_000_000, $rowA['matched_gross_profit_vnd']);
            $this->assertSame(50, $rowA['remaining_stock_qty']);
            $this->assertSame(5_500_000, $rowA['remaining_stock_value_vnd']);
            $this->assertSame(200, $rowA['received_quantity']);

            $rowB = $byId->get($supplierB->id);
            $this->assertNotNull($rowB);
            $this->assertSame(100, $rowB['net_sold_quantity']);
            $this->assertSame(15_000_000, $rowB['allocated_merchandise_sales_vnd']);
            $this->assertSame(11_000_000, $rowB['known_fifo_cogs_vnd']);
            $this->assertSame(4_000_000, $rowB['matched_gross_profit_vnd']);
            $this->assertSame(100, $rowB['remaining_stock_qty']);
            $this->assertSame(10_500_000, $rowB['remaining_stock_value_vnd']);
            $this->assertSame(200, $rowB['received_quantity']);
        };

        // Initial exact check
        $initialReport = $reporting->getSupplierProfitabilityReport(null, $startUtc, $endUtc);
        $assertExactSection33($initialReport);
        $this->assertSame('Ước tính từ báo giá hiện tại', $initialReport['estimated_basis_label']);

        // Mutate 1: Update supplier quotations & retail price -> estimated changes, realized FIFO stays 100% invariant!
        $offerA->update(['quoted_unit_cost_vnd' => 80_000]);
        $offerB->update(['quoted_unit_cost_vnd' => 140_000]);
        $edition->update(['price_vnd' => 200_000]);

        $afterPriceUpdate = $reporting->getSupplierProfitabilityReport(null, $startUtc, $endUtc);
        $assertExactSection33($afterPriceUpdate);

        $estBySup = collect($afterPriceUpdate['estimated_offers'])->keyBy('supplier_id');
        $this->assertSame(120_000, $estBySup[$supplierA->id]['estimated_unit_profit_vnd']);
        $this->assertSame(60.0, $estBySup[$supplierA->id]['estimated_margin_percent']);
        $this->assertSame(60_000, $estBySup[$supplierB->id]['estimated_unit_profit_vnd']);
        $this->assertSame(30.0, $estBySup[$supplierB->id]['estimated_margin_percent']);

        // Mutate 2: Internal transfer of 20 units from LOT-003 (CENTRAL_WH -> Branch A)
        StockTransfer::query()->create([
            'transfer_code' => 'TRF-S33-0001',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'status' => StockTransferStatus::Received,
            'received_at' => now()->subHours(2),
        ]);
        $lot3->update(['remaining_quantity' => 30]);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-003-TRF',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'supplier_id' => $supplierA->id,
            'source_lot_id' => $lot3->id,
            'unit_cost_vnd' => 110_000,
            'original_quantity' => 20,
            'remaining_quantity' => 20,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subHours(2),
        ]);

        $afterTransfer = $reporting->getSupplierProfitabilityReport(null, $startUtc, $endUtc);
        $assertExactSection33($afterTransfer);

        // Verify Branch Performance attributes sales to Retail Branch A, NEVER to CENTRAL_WH
        $branchPerf = collect($reporting->getBranchPerformance(
            null,
            collect([$this->centralWarehouse, $this->branchA]),
            $startUtc,
            $endUtc,
        ))->keyBy('branch_id');

        $this->assertSame(0, $branchPerf[$this->centralWarehouse->id]['orders_count']);
        $this->assertSame(0, $branchPerf[$this->centralWarehouse->id]['net_completed_sales_vnd']);
        $this->assertSame(1, $branchPerf[$this->branchA->id]['orders_count']);
        $this->assertSame(37_500_000, $branchPerf[$this->branchA->id]['net_completed_sales_vnd']);

        // Verify HTTP UI & CSV export for tab=suppliers (both Super Admin and Warehouse Manager)
        $response = $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce', ['period' => '30_days', 'tab' => 'suppliers']));
        $response->assertOk()
            ->assertSeeText('Hiệu quả lợi nhuận thực tế theo Nhà cung cấp (FIFO)')
            ->assertSeeText('Ước tính lợi nhuận theo báo giá hiện tại')
            ->assertSeeText('Ước tính từ báo giá hiện tại')
            ->assertSeeText('Nhà cung cấp A')
            ->assertSeeText('Nhà cung cấp B');

        $html = $response->getContent();
        $canvasStart = strpos($html, '<div class="bs-cr-canvas"');
        $mainEnd = strpos($html, '</main>');
        $this->assertNotFalse($canvasStart);
        $this->assertNotFalse($mainEnd);
        $canvasHtml = substr($html, $canvasStart, $mainEnd - $canvasStart);
        $this->assertStringNotContainsString('x-data=', $canvasHtml);
        $this->assertStringNotContainsString('bs-ad-btn-', $canvasHtml);
        $this->assertStringNotContainsString('<style', $html);

        $csvResp = $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce.export', ['period' => '30_days', 'tab' => 'suppliers']));
        $csvResp->assertOk();
        $csvContent = $csvResp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString('SUP-A', $csvContent);
        $this->assertStringContainsString('SUP-B', $csvContent);
        $this->assertStringContainsString('22500000', $csvContent);
        $this->assertStringContainsString('15500000', $csvContent);
    }

    public function test_supplier_profitability_handles_discounts_shipping_partial_returns_unknown_cost_and_missing_supplier(): void
    {
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        $supplierA = Supplier::query()->create([
            'code' => 'SUP-EDGE-A',
            'name' => 'NCC Biên A',
            'status' => SupplierStatus::Active,
        ]);
        $supplierB = Supplier::query()->create([
            'code' => 'SUP-EDGE-B',
            'name' => 'NCC Biên B',
            'status' => SupplierStatus::Active,
        ]);

        $book = Book::query()->create([
            'title' => 'Tác Phẩm Kiểm Thử Biên',
            'slug' => 'tac-pham-kiem-thu-bien',
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'EDGE-001',
            'price_vnd' => 100_000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 10,
        ]);

        $lotA = InventoryLot::query()->create([
            'lot_code' => 'LOT-EDGE-A',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierA->id,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 10,
            'remaining_quantity' => 8,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(5),
        ]);
        $lotB = InventoryLot::query()->create([
            'lot_code' => 'LOT-EDGE-B',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplierB->id,
            'unit_cost_vnd' => 70_000,
            'original_quantity' => 10,
            'remaining_quantity' => 9,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(4),
        ]);
        $lotUnknownSupplierAndCost = InventoryLot::query()->create([
            'lot_code' => 'LOT-EDGE-UNK',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
            'supplier_id' => null,
            'unit_cost_vnd' => null,
            'original_quantity' => 5,
            'remaining_quantity' => 4,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(3),
        ]);

        // Order 1: 3 units @ 100,000 = 300,000 subtotal, 10,000 order-level discount, 35,000 shipping fee (excluded!)
        // Net merchandise revenue = 290,000 across 3 units (2 from Supplier A, 1 from Supplier B).
        // Exact deterministic integer split of 290,000 across [2, 1]:
        //   290,000 * 2 / 3 = 193,333 rem 1; 290,000 * 1 / 3 = 96,666 rem 2 -> B gets +1 => A=193,333, B=96,667 (sum = 290,000 exact!)
        $order1 = Order::query()->forceCreate([
            'order_code' => 'BS-EDGE-0001',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 300_000,
            'discount_vnd' => 10_000,
            'shipping_fee_vnd' => 35_000,
            'grand_total_vnd' => 325_000,
            'cogs_vnd' => 190_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách Chiết Khấu',
            'recipient_phone' => '0901112223',
            'placed_at' => now()->subDay(),
            'completed_at' => now()->subHours(5),
        ]);
        $item1 = OrderItem::query()->forceCreate([
            'order_id' => $order1->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 100_000,
            'quantity' => 3,
            'discount_vnd' => 0,
            'line_total_vnd' => 300_000,
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order1->id,
            'order_item_id' => $item1->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lotA->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 2,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'total_cost_vnd' => 120_000,
            'allocated_at' => now()->subDay(),
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order1->id,
            'order_item_id' => $item1->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lotB->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 1,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 70_000,
            'total_cost_vnd' => 70_000,
            'allocated_at' => now()->subDay(),
        ]);

        // Order 2: 2 units from Supplier A, 1 unit partially returned (restored_quantity = 1) -> net 1 unit = 100,000 sales, 60,000 COGS
        $order2 = Order::query()->forceCreate([
            'order_code' => 'BS-EDGE-0002',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 200_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 200_000,
            'cogs_vnd' => 60_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách Hoàn Một Phần',
            'recipient_phone' => '0901112224',
            'placed_at' => now()->subDay(),
            'completed_at' => now()->subHours(4),
        ]);
        $item2 = OrderItem::query()->forceCreate([
            'order_id' => $order2->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 100_000,
            'quantity' => 2,
            'discount_vnd' => 0,
            'line_total_vnd' => 200_000,
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order2->id,
            'order_item_id' => $item2->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lotA->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 2,
            'restored_quantity' => 1,
            'unit_cost_vnd' => 60_000,
            'total_cost_vnd' => 120_000,
            'allocated_at' => now()->subDay(),
        ]);

        // Order 3: 1 unit from unknown-supplier + unknown-cost opening lot
        $order3 = Order::query()->forceCreate([
            'order_code' => 'BS-EDGE-0003',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 100_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 100_000,
            'cogs_vnd' => null,
            'has_unknown_cost' => true,
            'recipient_name' => 'Khách Chưa Rõ Vốn',
            'recipient_phone' => '0901112225',
            'placed_at' => now()->subDay(),
            'completed_at' => now()->subHours(3),
        ]);
        $item3 = OrderItem::query()->forceCreate([
            'order_id' => $order3->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 100_000,
            'quantity' => 1,
            'discount_vnd' => 0,
            'line_total_vnd' => 100_000,
        ]);
        OrderItemLotAllocation::query()->create([
            'order_id' => $order3->id,
            'order_item_id' => $item3->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lotUnknownSupplierAndCost->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 1,
            'restored_quantity' => 0,
            'unit_cost_vnd' => null,
            'total_cost_vnd' => null,
            'allocated_at' => now()->subDay(),
        ]);

        $reporting = app(CommercialReportingService::class);
        $report = $reporting->getSupplierProfitabilityReport(
            null,
            CarbonImmutable::now('UTC')->subDays(10),
            CarbonImmutable::now('UTC')->addHour(),
        );

        $byId = collect($report['suppliers'])->keyBy('supplier_id');
        $rowA = $byId->get($supplierA->id);
        $rowB = $byId->get($supplierB->id);

        // Supplier A: 2 units (193,333) + 1 net unit after partial return (100,000) = 3 units, 293,333 sales, 180,000 COGS, 113,333 profit
        $this->assertSame(3, $rowA['net_sold_quantity']);
        $this->assertSame(293_333, $rowA['allocated_merchandise_sales_vnd']);
        $this->assertSame(180_000, $rowA['known_fifo_cogs_vnd']);
        $this->assertSame(113_333, $rowA['matched_gross_profit_vnd']);

        // Supplier B: 1 unit (96,667), 70,000 COGS, 26,667 profit
        $this->assertSame(1, $rowB['net_sold_quantity']);
        $this->assertSame(96_667, $rowB['allocated_merchandise_sales_vnd']);
        $this->assertSame(70_000, $rowB['known_fifo_cogs_vnd']);
        $this->assertSame(26_667, $rowB['matched_gross_profit_vnd']);

        // Zero rounding drift: Order 1 A + B = 290,000 exact (shipping 35,000 excluded!)
        $this->assertSame(390_000, $rowA['allocated_merchandise_sales_vnd'] + $rowB['allocated_merchandise_sales_vnd']);

        // Unknown supplier & unknown cost isolated cleanly
        $unknown = $report['unknown_supplier'];
        $this->assertNotNull($unknown);
        $this->assertTrue($unknown['is_unknown_supplier']);
        $this->assertSame('Chưa gắn nhà cung cấp', $unknown['supplier_name']);
        $this->assertSame(1, $unknown['net_sold_quantity']);
        $this->assertSame(1, $unknown['unknown_cost_sold_quantity']);
        $this->assertSame(100_000, $unknown['allocated_merchandise_sales_vnd']);
        $this->assertSame(0, $unknown['known_fifo_cogs_vnd']);
        $this->assertSame(0, $unknown['matched_gross_profit_vnd']);
        $this->assertNull($unknown['gross_margin_percent']);
    }

    private function assignRole(User $user, Branch $branch, Role $role): void
    {
        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'is_primary' => true,
            'status' => BranchAssignmentStatus::Active,
            'assigned_at' => now(),
        ]);
        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'assigned_at' => now(),
        ]);
    }
}
