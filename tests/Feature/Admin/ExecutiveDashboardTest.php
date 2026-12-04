<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Auth\BootstrapSuperAdminAction;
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
use App\Enums\PurchaseOrderStatus;
use App\Enums\ShipmentStatus;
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
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\StaffProfile;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Reporting\CommercialReportingService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExecutiveDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private Branch $branchA;

    private Branch $branchB;

    private Branch $inactiveBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);

        $this->seed([
            RoleAndPermissionSeeder::class,
            CentralWarehouseSeeder::class,
        ]);

        $this->superAdmin = app(BootstrapSuperAdminAction::class)->execute(
            'Quản trị viên Điều hành',
            'exec-superadmin@bookstore.test',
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

        $this->branchB = Branch::factory()->create([
            'code' => 'HN_HK',
            'name' => 'Chi nhánh Hoàn Kiếm',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->inactiveBranch = Branch::factory()->create([
            'code' => 'DN_OLD',
            'name' => 'Chi nhánh Tạm Đóng',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Inactive,
        ]);
    }

    public function test_authorization_restricts_executive_dashboard_to_effective_super_admin(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));

        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('admin.dashboard'))->assertForbidden();

        $branchAdmin = User::factory()->staffActive()->create(['must_change_password' => false]);
        StaffProfile::factory()->activated()->create(['user_id' => $branchAdmin->id]);
        BranchAssignment::query()->create([
            'user_id' => $branchAdmin->id,
            'branch_id' => $this->branchA->id,
            'is_primary' => true,
            'status' => BranchAssignmentStatus::Active,
            'assigned_at' => now(),
        ]);
        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $branchAdmin->id,
            'branch_id' => $this->branchA->id,
            'role_id' => $branchAdminRole->id,
            'assigned_at' => now(),
        ]);

        $this->actingAs($branchAdmin)->get(route('admin.dashboard'))->assertForbidden();

        $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewIs('admin.dashboard');
    }

    public function test_period_presets_delta_safety_and_custom_validation(): void
    {
        $reporting = app(CommercialReportingService::class);
        $this->assertNull($reporting->calculateDeltaPercent(500_000, 0));
        $this->assertNull($reporting->calculateDeltaPercent(500_000, -100));
        $this->assertSame(50.0, $reporting->calculateDeltaPercent(150_000, 100_000));
        $this->assertSame(-25.0, $reporting->calculateDeltaPercent(75_000, 100_000));

        foreach ([
            'today' => 'Hôm nay',
            '7_days' => '7 ngày qua',
            '30_days' => '30 ngày qua',
            'this_month' => 'Tháng này',
            'last_month' => 'Tháng trước',
            'this_year' => 'Năm nay',
        ] as $preset => $expectedLabel) {
            $this->actingAs($this->superAdmin)
                ->get(route('admin.dashboard', ['period' => $preset]))
                ->assertOk()
                ->assertSeeText($expectedLabel);
        }

        // Invalid custom date range falls back cleanly with Vietnamese error
        $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard', [
                'period' => 'custom',
                'start_date' => now()->toDateString(),
                'end_date' => now()->subDays(3)->toDateString(),
            ]))
            ->assertOk()
            ->assertSeeText('Ngày bắt đầu phải trước hoặc bằng ngày kết thúc');
    }

    public function test_canonical_financial_metrics_parity_between_dashboard_and_commerce_report_and_honest_exclusions(): void
    {
        $customer = User::factory()->create(['staff_access_status' => StaffAccessStatus::NotApplicable]);
        $book = Book::query()->create([
            'title' => 'Nhà Giả Kim',
            'slug' => 'nha-gia-kim-exec',
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm 2026',
            'sku' => 'NGK-EXEC-01',
            'price_vnd' => 120_000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 3,
        ]);

        // Inventory lot at Branch A (3 available, 1 reserved, known unit cost 60k)
        InventoryLot::query()->create([
            'lot_code' => 'LOT-EXEC-001',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 4,
            'remaining_quantity' => 4,
            'reserved_quantity' => 1,
            'acquired_at' => now()->subDays(5),
        ]);

        // 1. Completed & Paid order with known FIFO cost (subtotal 240k, discount 20k, shipping 30k, grand_total 250k, cogs 120k => gross profit 100k)
        $orderKnown = Order::query()->forceCreate([
            'order_code' => 'BS-EXEC-0001',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 240_000,
            'discount_vnd' => 20_000,
            'shipping_fee_vnd' => 30_000,
            'grand_total_vnd' => 250_000,
            'cogs_vnd' => 120_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Nguyễn Văn A',
            'recipient_phone' => '0901111111',
            'placed_at' => now()->subDay(),
            'completed_at' => now()->subHours(5),
        ]);

        OrderItem::query()->forceCreate([
            'order_id' => $orderKnown->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 120_000,
            'quantity' => 2,
            'discount_vnd' => 20_000,
            'line_total_vnd' => 220_000,
        ]);

        Payment::query()->create([
            'payment_code' => 'PAY-EXEC-0001',
            'order_id' => $orderKnown->id,
            'method' => PaymentMethod::Cod,
            'status' => PaymentStatus::Paid,
            'expected_amount_vnd' => 250_000,
            'paid_amount_vnd' => 250_000,
            'reconciliation_status' => 'pending',
            'confirmed_at' => now()->subHours(5),
        ]);

        // 2. Paid order with unknown cost (must be excluded from gross profit, disclosed separately)
        Order::query()->forceCreate([
            'order_code' => 'BS-EXEC-0002',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchB->id,
            'subtotal_vnd' => 150_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 150_000,
            'cogs_vnd' => null,
            'has_unknown_cost' => true,
            'recipient_name' => 'Trần Thị B',
            'recipient_phone' => '0902222222',
            'placed_at' => now()->subDay(),
            'completed_at' => now()->subHours(4),
        ]);

        // 3. Unpaid COD pending order
        Order::query()->forceCreate([
            'order_code' => 'BS-EXEC-0003',
            'user_id' => $customer->id,
            'status' => OrderStatus::PendingConfirmation->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Unpaid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 180_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 20_000,
            'grand_total_vnd' => 200_000,
            'recipient_name' => 'Lê Văn C',
            'recipient_phone' => '0903333333',
            'placed_at' => now()->subHours(2),
        ]);

        // 4. Cancelled order (excluded from revenue and unpaid COD)
        Order::query()->forceCreate([
            'order_code' => 'BS-EXEC-0004',
            'user_id' => $customer->id,
            'status' => OrderStatus::Cancelled->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Cancelled->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 500_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 500_000,
            'recipient_name' => 'Phạm Thị D',
            'recipient_phone' => '0904444444',
            'placed_at' => now()->subHours(3),
        ]);

        // 5. Internal stock transfer (NEVER counted as revenue!)
        StockTransfer::query()->create([
            'transfer_code' => 'TRF-EXEC-0001',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'status' => StockTransferStatus::Received,
            'received_at' => now()->subHours(2),
        ]);

        // 6. Supplier + PO in period + Failed shipment
        $supplier = Supplier::query()->create([
            'code' => 'NCC-EXEC',
            'name' => 'Nhà cung cấp Phát hành Sách',
            'status' => SupplierStatus::Active,
        ]);
        $po = PurchaseOrder::query()->create([
            'po_code' => 'PO-EXEC-0001',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => PurchaseOrderStatus::SupplierConfirmed,
            'subtotal_vnd' => 600_000,
            'total_amount_vnd' => 600_000,
        ]);
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'ordered_quantity' => 10,
            'received_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'line_total_vnd' => 600_000,
        ]);

        Shipment::query()->create([
            'shipment_code' => 'SHP-EXEC-0001',
            'order_id' => $orderKnown->id,
            'branch_id' => $this->branchA->id,
            'status' => ShipmentStatus::DeliveryFailed,
            'recipient_name_snapshot' => 'Nguyễn Văn A',
            'recipient_phone_snapshot' => '0901111111',
            'cod_amount_vnd' => 0,
        ]);

        // Verify Executive Dashboard (30_days includes all orders above)
        $dashResponse = $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard', ['period' => '30_days']));

        $dashResponse->assertOk()
            ->assertSee('Tổng quan Thương mại &amp; Doanh thu COD', false)
            ->assertSeeText('400.000 ₫')
            ->assertSeeText('100.000 ₫')
            ->assertSeeText('200.000 ₫')
            ->assertSeeText('Minh bạch giá vốn FIFO')
            ->assertSeeText('Nhà Giả Kim')
            ->assertSeeText('600.000 ₫');

        $dashCommerce = $dashResponse->viewData('commercialSummary');
        $reportResponse = $this->actingAs($this->superAdmin)->get(route('admin.reports.commerce'));
        $reportResponse->assertOk();
        $reportCommerce = $reportResponse->viewData('commerceSummary');

        // Exact parity between Executive Dashboard and Commercial Report!
        $this->assertSame(400_000, $dashCommerce['collected_revenue_vnd']);
        $this->assertSame($reportCommerce['collected_revenue_vnd'], $dashCommerce['collected_revenue_vnd']);
        $this->assertSame(100_000, $dashCommerce['gross_profit_vnd']);
        $this->assertSame($reportCommerce['gross_profit_vnd'], $dashCommerce['gross_profit_vnd']);
        $this->assertSame(1, $dashCommerce['known_cost_orders_count']);
        $this->assertSame(1, $dashCommerce['unknown_cost_orders_count']);
        $this->assertSame(150_000, $dashCommerce['unknown_cost_revenue_vnd']);
        $this->assertSame(200_000, $dashCommerce['unpaid_cod_value_vnd']);
        $this->assertSame(4, $dashCommerce['total_orders']);

        // Mutually exclusive order status distribution sums exactly to total_orders
        $statusSum = array_sum(array_column($dashCommerce['status_distribution'], 'count'));
        $this->assertSame($dashCommerce['total_orders'], $statusSum);

        // Inventory snapshot is unaffected by date filter (last_month still shows current 3 available, 1 reserved)
        $lastMonthResponse = $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard', ['period' => 'last_month']));
        $lastMonthResponse->assertOk();
        $lastMonthInventory = $lastMonthResponse->viewData('inventorySnapshot');
        $this->assertSame(3, $lastMonthInventory['available_units']);
        $this->assertSame(1, $lastMonthInventory['reserved_units']);
        $this->assertSame(1, $lastMonthInventory['low_stock_editions_count']);
        $this->assertSame(0, $lastMonthResponse->viewData('commercialSummary')['total_orders']);

        // Branch filter scopes correctly to Branch A only (excludes Branch B's 150k order)
        $branchAResponse = $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard', ['period' => '30_days', 'branch_id' => $this->branchA->id]));
        $branchAResponse->assertOk();
        $branchACommerce = $branchAResponse->viewData('commercialSummary');
        $this->assertSame(250_000, $branchACommerce['collected_revenue_vnd']);
        $this->assertSame(0, $branchACommerce['unknown_cost_orders_count']);

        // Invalid or inactive branch_id safely resets to all branches
        $invalidBranchResponse = $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard', ['period' => '30_days', 'branch_id' => $this->inactiveBranch->id]));
        $invalidBranchResponse->assertOk();
        $this->assertNull($invalidBranchResponse->viewData('branchScope')['selected_branch_id']);
        $this->assertSame(400_000, $invalidBranchResponse->viewData('commercialSummary')['collected_revenue_vnd']);

        // UI hygiene: no inline <style>, no href="#", no Alpine x-data inside executive dashboard canvas, no undefined bs-ad-btn classes
        $html = $dashResponse->getContent();
        $canvasStart = strpos($html, '<div class="bs-ex-canvas">');
        $mainEnd = strpos($html, '</main>');
        $this->assertNotFalse($canvasStart);
        $this->assertNotFalse($mainEnd);
        $canvasHtml = substr($html, $canvasStart, $mainEnd - $canvasStart);

        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('href="#"', $html);
        $this->assertStringNotContainsString('x-data=', $canvasHtml);
        $this->assertStringNotContainsString('bs-ad-btn-', $canvasHtml);
    }
}
