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
use App\Enums\FulfillmentMethod;
use App\Enums\InventoryLotOrigin;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RoleScope;
use App\Enums\ShipmentStatus;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\Order;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Fulfillment\FulfillmentService;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Invoices\InvoiceService;
use App\Services\Orders\OrderService;
use App\Services\Payments\OrderPaymentService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ShipmentAndInvoiceManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $branchAdminA;

    private User $customer;

    private Branch $centralWarehouse;

    private Branch $branchA;

    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->superAdmin = $this->createSuperAdmin();
        $this->centralWarehouse = $this->createBranch('WH-CENTRAL', 'Kho trung tâm Book_Store', BranchType::CentralWarehouse);
        $this->branchA = $this->createBranch('BR-HCM-01', 'Chi nhánh Quận 1', BranchType::RetailBranch);
        $this->branchB = $this->createBranch('BR-HN-01', 'Chi nhánh Hoàn Kiếm', BranchType::RetailBranch);

        $this->branchAdminA = $this->createBranchStaff('branch-a-ops@example.com', $this->branchA, 'branch_admin');
        $this->customer = $this->createCustomer('reader-ops@example.com');
    }

    public function test_shipments_index_shows_mutually_exclusive_kpis_filters_and_enforces_branch_isolation(): void
    {
        $edition = $this->createPrintedEdition('Sách Vận Đơn', 120_000, 0);
        $this->seedBranchStock($edition, $this->branchA, 20);
        $this->seedBranchStock($edition, $this->branchB, 20);

        $fulfillment = app(FulfillmentService::class);
        $orderService = app(OrderService::class);

        // Branch A: 1 preparing, 1 dispatched, 1 delivered
        $orderA1 = $this->createConfirmedProcessingOrder($edition, 1, $this->branchA);
        $shpA1 = $fulfillment->createShipment($orderA1, $this->superAdmin, ['branch_id' => $this->branchA->id, 'carrier_name' => 'GHN']);

        $orderA2 = $this->createConfirmedProcessingOrder($edition, 1, $this->branchA);
        $shpA2 = $fulfillment->createShipment($orderA2, $this->superAdmin, ['branch_id' => $this->branchA->id, 'carrier_name' => 'GHTK']);
        $fulfillment->dispatchShipment($shpA2, $this->superAdmin, 'GHTK', 'TRK-A2');

        $orderA3 = $this->createConfirmedProcessingOrder($edition, 1, $this->branchA);
        $shpA3 = $fulfillment->createShipment($orderA3, $this->superAdmin, ['branch_id' => $this->branchA->id, 'carrier_name' => 'ViettelPost']);
        $fulfillment->dispatchShipment($shpA3, $this->superAdmin, 'ViettelPost', 'TRK-A3');
        $fulfillment->confirmDelivery($shpA3->fresh(), $this->superAdmin);

        // Branch B: 1 delivery_failed
        $orderB1 = $this->createConfirmedProcessingOrder($edition, 2, $this->branchB);
        $shpB1 = $fulfillment->createShipment($orderB1, $this->superAdmin, ['branch_id' => $this->branchB->id, 'carrier_name' => 'VNPost']);
        $fulfillment->dispatchShipment($shpB1, $this->superAdmin, 'VNPost', 'TRK-B1');
        $fulfillment->markDeliveryFailed($shpB1->fresh(), $this->superAdmin, 'Khách không nghe máy');

        // Super Admin sees all 4 shipments and mutually exclusive KPI sum === 4
        $superResp = $this->actingAs($this->superAdmin)->get(route('admin.shipments.index'));
        $superResp->assertOk();
        $kpi = $superResp->viewData('kpiSummary');
        $this->assertSame(4, $kpi['total_count']);
        $this->assertSame(1, $kpi['preparing_count']);
        $this->assertSame(1, $kpi['in_transit_count']);
        $this->assertSame(1, $kpi['delivered_count']);
        $this->assertSame(1, $kpi['failed_count']);
        $this->assertSame(0, $kpi['return_count']);
        $this->assertSame(
            $kpi['total_count'],
            $kpi['preparing_count'] + $kpi['in_transit_count'] + $kpi['delivered_count'] + $kpi['failed_count'] + $kpi['return_count']
        );
        $this->assertNoForbiddenFrontendPatterns($superResp->getContent());

        // Search & status filter work
        $filteredResp = $this->actingAs($this->superAdmin)->get(route('admin.shipments.index', [
            'search' => 'TRK-A2',
            'status' => ShipmentStatus::Dispatched->value,
        ]));
        $filteredResp->assertOk();
        $filteredResp->assertSee($shpA2->shipment_code);
        $filteredResp->assertDontSee($shpA1->shipment_code);
        $filteredResp->assertDontSee($shpB1->shipment_code);

        // Branch A Admin sees ONLY Branch A shipments (3), NEVER Branch B even if ?branch_id=branchB is tampered!
        $branchAResp = $this->actingAs($this->branchAdminA)->get(route('admin.shipments.index', [
            'branch_id' => $this->branchB->id,
        ]));
        $branchAResp->assertOk();
        $branchAKpi = $branchAResp->viewData('kpiSummary');
        $this->assertSame(3, $branchAKpi['total_count']);
        $this->assertSame(0, $branchAKpi['failed_count']);
        $branchAResp->assertSee($shpA1->shipment_code);
        $branchAResp->assertDontSee($shpB1->shipment_code);

        // Customer is forbidden
        $this->actingAs($this->customer)->get(route('admin.shipments.index'))->assertForbidden();
    }

    public function test_shipment_detail_enforces_branch_isolation_and_business_invariants(): void
    {
        $edition = $this->createPrintedEdition('Sách Quy Trình Giao', 150_000, 0);
        $this->seedBranchStock($edition, $this->branchA, 10);
        $this->seedBranchStock($edition, $this->branchB, 10);

        $fulfillment = app(FulfillmentService::class);

        $orderA = $this->createConfirmedProcessingOrder($edition, 2, $this->branchA);
        $shpA = $fulfillment->createShipment($orderA, $this->superAdmin, ['branch_id' => $this->branchA->id]);

        $orderB = $this->createConfirmedProcessingOrder($edition, 1, $this->branchB);
        $shpB = $fulfillment->createShipment($orderB, $this->superAdmin, ['branch_id' => $this->branchB->id]);

        // Branch A admin can view Branch A shipment, forbidden on Branch B shipment; Customer forbidden
        $showResp = $this->actingAs($this->branchAdminA)->get(route('admin.shipments.show', $shpA));
        $showResp->assertOk();
        $showResp->assertSee($shpA->shipment_code);
        $showResp->assertSee('Dòng thời gian đã ghi nhận');
        $showResp->assertSee('Xác nhận xuất giao');
        $this->assertNoForbiddenFrontendPatterns($showResp->getContent());

        $this->actingAs($this->branchAdminA)->get(route('admin.shipments.show', $shpB))->assertForbidden();
        $this->actingAs($this->customer)->get(route('admin.shipments.show', $shpA))->assertForbidden();

        // Dispatch -> Delivered must NOT auto-mark payment as paid
        $this->actingAs($this->branchAdminA)
            ->from(route('admin.shipments.show', $shpA))
            ->post(route('admin.shipments.dispatch', $shpA), [
                'carrier_name' => 'GHN Express',
                'tracking_number' => 'GHN-990011',
            ])
            ->assertRedirect(route('admin.shipments.show', $shpA));

        $shpA->refresh();
        $this->assertSame(ShipmentStatus::Dispatched, $shpA->status);
        $this->assertSame('GHN-990011', $shpA->tracking_number);

        $this->actingAs($this->branchAdminA)
            ->from(route('admin.shipments.show', $shpA))
            ->post(route('admin.shipments.deliver', $shpA))
            ->assertRedirect(route('admin.shipments.show', $shpA));

        $shpA->refresh();
        $orderA->refresh();
        $this->assertSame(ShipmentStatus::Delivered, $shpA->status);
        $this->assertSame(PaymentStatus::Unpaid, $orderA->payment_status, 'Delivering shipment must NEVER auto-mark COD order as paid.');

        // Failed delivery must NOT auto-restore stock; return receipt restores ONLY sellable_quantity
        $stockBeforeOrderFail = (int) $edition->fresh()->stock_quantity;
        $orderFail = $this->createConfirmedProcessingOrder($edition, 3, $this->branchA);
        $shpFail = $fulfillment->createShipment($orderFail, $this->superAdmin, ['branch_id' => $this->branchA->id]);
        $fulfillment->dispatchShipment($shpFail, $this->superAdmin, 'GHTK', 'GHTK-FAIL-01');
        $this->assertSame($stockBeforeOrderFail - 3, (int) $edition->fresh()->stock_quantity);

        $this->actingAs($this->branchAdminA)
            ->from(route('admin.shipments.show', $shpFail))
            ->post(route('admin.shipments.fail', $shpFail), [
                'reason' => 'Khách từ chối nhận hàng',
            ])
            ->assertRedirect(route('admin.shipments.show', $shpFail));

        $shpFail->refresh();
        $this->assertSame(ShipmentStatus::DeliveryFailed, $shpFail->status);
        $this->assertSame($stockBeforeOrderFail - 3, (int) $edition->fresh()->stock_quantity, 'Failed delivery must NEVER auto-restore stock.');

        // Receive return: 2 sellable + 1 damaged -> only 2 restored to stock!
        $this->actingAs($this->branchAdminA)
            ->post(route('admin.shipments.receive-return', $orderFail), [
                'shipment_id' => $shpFail->id,
                'return_to_shipment' => 1,
                'sellable_quantity' => 2,
                'damaged_quantity' => 1,
                'receiving_branch_id' => $this->branchA->id,
                'reason' => 'Kiểm đếm hoàn kho: 2 nguyên vẹn, 1 rách bìa',
            ])
            ->assertRedirect(route('admin.shipments.show', $shpFail));

        $this->assertSame($stockBeforeOrderFail - 1, (int) $edition->fresh()->stock_quantity);
        $this->assertSame(ShipmentStatus::Returned, $shpFail->fresh()->status);

        $afterReturnShow = $this->actingAs($this->branchAdminA)->get(route('admin.shipments.show', $shpFail));
        $afterReturnShow->assertOk();
        $afterReturnShow->assertSee('Phiếu tiếp nhận hàng hoàn');
        $afterReturnShow->assertSee('Kiểm đếm hoàn kho: 2 nguyên vẹn, 1 rách bìa');
    }

    public function test_invoices_index_kpis_exclude_cancelled_separate_payment_and_enforce_branch_scope(): void
    {
        $edition = $this->createPrintedEdition('Sách Hóa Đơn', 100_000, 0);
        $this->seedBranchStock($edition, $this->branchA, 20);
        $this->seedBranchStock($edition, $this->branchB, 20);

        $orderService = app(OrderService::class);
        $invoiceService = app(InvoiceService::class);
        $paymentService = app(OrderPaymentService::class);

        // Branch A: 1 issued & paid (200k), 1 issued & unpaid (100k), 1 cancelled (300k)
        $orderA1 = $this->placeBranchOrder($edition, 2, $this->branchA);
        $orderA1 = $orderService->confirmOrder($this->superAdmin, $orderA1);
        $invA1 = $invoiceService->issueForOrder($orderA1, $this->superAdmin);
        $orderA1 = $orderService->markProcessing($this->superAdmin, $orderA1);
        $orderA1 = $orderService->markShipping($this->superAdmin, $orderA1);
        $orderA1 = $orderService->markDelivered($this->superAdmin, $orderA1);
        $paymentService->confirmCodCollection($orderA1->fresh(), $this->superAdmin);

        $orderA2 = $this->placeBranchOrder($edition, 1, $this->branchA);
        $orderA2 = $orderService->confirmOrder($this->superAdmin, $orderA2);
        $invA2 = $invoiceService->issueForOrder($orderA2, $this->superAdmin);

        $orderA3 = $this->placeBranchOrder($edition, 3, $this->branchA);
        $orderA3 = $orderService->confirmOrder($this->superAdmin, $orderA3);
        $invA3 = $invoiceService->issueForOrder($orderA3, $this->superAdmin);
        $invoiceService->cancelInvoice($invA3, $this->superAdmin, 'Hủy để kiểm thử KPI');

        // Branch B: 1 issued & unpaid (400k)
        $orderB1 = $this->placeBranchOrder($edition, 4, $this->branchB);
        $orderB1 = $orderService->confirmOrder($this->superAdmin, $orderB1);
        $invB1 = $invoiceService->issueForOrder($orderB1, $this->superAdmin);

        // Super Admin KPIs: issued=3, cancelled=1, valid_total excludes cancelled invA3!
        $expectedValidTotal = (int) $invA1->grand_total_vnd + (int) $invA2->grand_total_vnd + (int) $invB1->grand_total_vnd;
        $expectedPaidTotal = (int) $invA1->grand_total_vnd;
        $expectedUnpaidTotal = (int) $invA2->grand_total_vnd + (int) $invB1->grand_total_vnd;

        $superResp = $this->actingAs($this->superAdmin)->get(route('admin.invoices.index'));
        $superResp->assertOk();
        $kpi = $superResp->viewData('kpiSummary');
        $this->assertSame(3, $kpi['issued_count']);
        $this->assertSame(1, $kpi['cancelled_count']);
        $this->assertSame($expectedValidTotal, $kpi['valid_total_vnd']);
        $this->assertSame(1, $kpi['paid_count']);
        $this->assertSame($expectedPaidTotal, $kpi['paid_total_vnd']);
        $this->assertSame(2, $kpi['unpaid_count']);
        $this->assertSame($expectedUnpaidTotal, $kpi['unpaid_total_vnd']);
        $this->assertNoForbiddenFrontendPatterns($superResp->getContent());

        // Filter by payment_status=paid shows only invA1
        $paidResp = $this->actingAs($this->superAdmin)->get(route('admin.invoices.index', [
            'payment_status' => PaymentStatus::Paid->value,
        ]));
        $paidResp->assertOk();
        $paidResp->assertSee($invA1->invoice_number);
        $paidResp->assertDontSee($invA2->invoice_number);
        $paidResp->assertDontSee($invB1->invoice_number);

        // Branch A Admin sees ONLY Branch A invoices (excludes cancelled invA3 and Branch B invB1), never Branch B even if branch_id is tampered
        $expectedBranchAValidTotal = (int) $invA1->grand_total_vnd + (int) $invA2->grand_total_vnd;
        $branchAResp = $this->actingAs($this->branchAdminA)->get(route('admin.invoices.index', [
            'branch_id' => $this->branchB->id,
        ]));
        $branchAResp->assertOk();
        $branchAKpi = $branchAResp->viewData('kpiSummary');
        $this->assertSame(2, $branchAKpi['issued_count']);
        $this->assertSame(1, $branchAKpi['cancelled_count']);
        $this->assertSame($expectedBranchAValidTotal, $branchAKpi['valid_total_vnd']);
        $branchAResp->assertSee($invA1->invoice_number);
        $branchAResp->assertDontSee($invB1->invoice_number);
    }

    public function test_invoice_detail_renders_immutable_snapshot_honest_identity_print_and_cancel(): void
    {
        $edition = $this->createPrintedEdition('Sách Ảnh Chụp Giá', 125_000, 0);
        $this->seedBranchStock($edition, $this->branchA, 10);

        $orderService = app(OrderService::class);
        $invoiceService = app(InvoiceService::class);

        $order = $this->placeBranchOrder($edition, 2, $this->branchA);
        $order = $orderService->confirmOrder($this->superAdmin, $order);
        $invoice = $invoiceService->issueForOrder($order, $this->superAdmin);

        // Mutate live catalog price AFTER invoice issuance — invoice MUST still display historical snapshot (125.000 ₫ / 250.000 ₫)!
        $edition->update(['price_vnd' => 999_000]);

        $showResp = $this->actingAs($this->branchAdminA)->get(route('admin.invoices.show', [
            'invoice' => $invoice,
            'print' => 1,
        ]));
        $showResp->assertOk();
        $showResp->assertSee('HÓA ĐƠN THƯƠNG MẠI NỘI BỘ');
        $showResp->assertSee('không phải hóa đơn thuế điện tử');
        $showResp->assertSee('125.000 ₫');
        $showResp->assertSee('250.000 ₫');
        $showResp->assertDontSee('999.000 ₫');
        $showResp->assertSee('data-auto-print="true"', false);
        $showResp->assertSee('data-invoice-print', false);
        $this->assertNoForbiddenFrontendPatterns($showResp->getContent());

        // Cancel invoice preserves record and shows cancellation banner
        $this->actingAs($this->branchAdminA)
            ->post(route('admin.invoices.cancel', $invoice), [
                'reason' => 'Khách đề nghị xuất lại sau khi điều chỉnh địa chỉ',
            ])
            ->assertRedirect(route('admin.invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Cancelled, $invoice->status);
        $this->assertSame('Khách đề nghị xuất lại sau khi điều chỉnh địa chỉ', $invoice->cancel_reason);

        $cancelledShow = $this->actingAs($this->branchAdminA)->get(route('admin.invoices.show', $invoice));
        $cancelledShow->assertOk();
        $cancelledShow->assertSee('HÓA ĐƠN NÀY ĐÃ BỊ HỦY');
        $cancelledShow->assertSee('Khách đề nghị xuất lại sau khi điều chỉnh địa chỉ');
    }

    private function assertNoForbiddenFrontendPatterns(string $html): void
    {
        $matched = preg_match('/<main\b[^>]*id="main-content"[^>]*>(.*?)<\/main>/si', $html, $matches);
        $this->assertSame(1, $matched, 'Expected main content wrapper in rendered admin HTML.');
        $mainHtml = (string) ($matches[1] ?? '');

        $this->assertStringNotContainsString('x-data=', $mainHtml);
        $this->assertStringNotContainsString('x-show=', $mainHtml);
        $this->assertStringNotContainsString('x-cloak', $mainHtml);
        $this->assertStringNotContainsString('@click=', $mainHtml);
        $this->assertStringNotContainsString('x-for=', $mainHtml);
        $this->assertStringNotContainsString('bs-ad-btn', $mainHtml);
    }

    private function createConfirmedProcessingOrder(BookEdition $edition, int $qty, Branch $branch): Order
    {
        $orderService = app(OrderService::class);
        $order = $this->placeBranchOrder($edition, $qty, $branch);
        $order = $orderService->confirmOrder($this->superAdmin, $order);

        return $orderService->markProcessing($this->superAdmin, $order);
    }

    private function placeBranchOrder(BookEdition $edition, int $qty, Branch $branch): Order
    {
        $order = app(OrderService::class)->placeOrder(
            customer: $this->customer,
            validatedCartLines: [[
                'edition_id' => $edition->id,
                'quantity' => $qty,
            ]],
            checkoutData: [
                'recipient_name' => 'Nguyễn Văn Kiểm Thử',
                'recipient_phone' => '0909888777',
                'shipping_address' => '123 Đồng Khởi, Quận 1',
                'shipping_ward' => 'Bến Nghé',
                'shipping_district' => 'Quận 1',
                'shipping_province' => 'TP. Hồ Chí Minh',
                'payment_method' => PaymentMethod::Cod->value,
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_fee_vnd' => 0,
                'discount_vnd' => 0,
            ],
        );

        $order->forceFill([
            'fulfillment_branch_id' => $branch->id,
        ])->save();

        return $order->refresh();
    }

    private function seedBranchStock(BookEdition $edition, Branch $branch, int $qty): void
    {
        InventoryLot::query()->create([
            'lot_code' => 'LOT-'.strtoupper(str()->random(8)),
            'book_edition_id' => $edition->id,
            'branch_id' => $branch->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => $qty,
            'remaining_quantity' => $qty,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'acquired_at' => now()->subDay(),
        ]);

        app(WarehouseInventoryService::class)->syncEditionProjection($edition->id);
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Super Admin Fulfillment',
            'email' => 'super-fulfillment@example.com',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);

        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'role_scope' => RoleScope::Global->value,
        ]);

        return $user;
    }

    private function createBranchStaff(string $email, Branch $branch, string $roleCode): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);

        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active->value,
        ]);

        $role = Role::query()->where('code', $roleCode)->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'role_scope' => RoleScope::Branch->value,
        ]);

        return $user;
    }

    private function createCustomer(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'must_change_password' => false,
        ]);
    }

    private function createBranch(string $code, string $name, BranchType $type): Branch
    {
        return Branch::query()->create([
            'code' => $code,
            'name' => $name,
            'type' => $type->value,
            'status' => BranchStatus::Active->value,
            'address' => '100 Nguyễn Huệ, TP. Hồ Chí Minh',
            'phone' => '02838221111',
        ]);
    }

    private function createPrintedEdition(string $title, int $priceVnd, int $initialStock): BookEdition
    {
        $book = Book::query()->create([
            'title' => $title,
            'slug' => str()->slug($title).'-'.str()->random(6),
            'status' => BookStatus::Published->value,
            'language_code' => 'vi',
            'is_featured' => false,
        ]);

        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed->value,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-'.strtoupper(str()->random(8)),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $initialStock,
            'status' => EditionStatus::Active->value,
        ]);
    }
}
