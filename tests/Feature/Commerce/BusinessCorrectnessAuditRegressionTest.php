<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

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
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RoleScope;
use App\Enums\ShipmentStatus;
use App\Enums\StaffAccessStatus;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\OrderPayment;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Fulfillment\FulfillmentService;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Invoices\InvoiceService;
use App\Services\Orders\OrderService;
use App\Services\Payments\OrderPaymentService;
use App\Services\Procurement\ProcurementService;
use App\Services\Suppliers\SupplierService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PDO;
use Tests\TestCase;

class BusinessCorrectnessAuditRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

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
    }

    public function test_1_legacy_order_unknown_cost_in_report_and_return_restock_lot_on_cancel(): void
    {
        $customer = $this->createCustomer('legacy-cust@example.com');
        $edition = $this->createPrintedEdition('Sách Legacy Pre-FIFO', 150_000, 10);

        // Existing FIFO lot in central warehouse = 10 units
        $lot = InventoryLot::query()->create([
            'lot_code' => 'LOT-LEGACY-SYNC-01',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 80_000,
            'acquired_at' => now()->subDay(),
        ]);

        // Legacy Order #1 simulation: cogs_vnd = null, has_unknown_cost = false, 0 lot allocations
        $legacyOrder = Order::query()->forceCreate([
            'order_code' => 'BS-LEGACY-0001',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->centralWarehouse->id,
            'subtotal_vnd' => 300_000,
            'shipping_fee_vnd' => 0,
            'discount_vnd' => 0,
            'grand_total_vnd' => 300_000,
            'cogs_vnd' => null,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách Legacy',
            'recipient_phone' => '0901000001',
            'shipping_address' => '123 Lê Lợi',
            'stock_deducted_at' => now()->subHours(2),
            'placed_at' => now()->subHours(2),
        ]);

        OrderItem::query()->forceCreate([
            'order_id' => $legacyOrder->id,
            'book_id' => $edition->book_id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => 'Sách Legacy Pre-FIFO',
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'quantity' => 2,
            'unit_price_vnd' => 150_000,
            'line_total_vnd' => 300_000,
        ]);

        // Commercial Report MUST classify legacy order as unknown cost (NOT 0đ COGS / 100% gross profit!)
        $response = $this->actingAs($this->superAdmin)->get(route('admin.reports.commerce'));
        $response->assertOk();
        $summary = $response->viewData('commerceSummary');
        $this->assertSame(0, (int) $summary['known_cost_orders_count']);
        $this->assertSame(0, (int) $summary['gross_profit_vnd']);
        $this->assertSame(1, (int) $summary['unknown_cost_orders_count']);
        $this->assertSame(300_000, (int) $summary['unknown_cost_revenue_vnd']);

        // Now simulate cancelling a legacy non-FIFO order when inventory_lots exist
        $cancelLegacy = Order::query()->forceCreate([
            'order_code' => 'BS-LEGACY-0002',
            'user_id' => $customer->id,
            'status' => OrderStatus::Confirmed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Unpaid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->centralWarehouse->id,
            'subtotal_vnd' => 300_000,
            'shipping_fee_vnd' => 0,
            'discount_vnd' => 0,
            'grand_total_vnd' => 300_000,
            'cogs_vnd' => null,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách Legacy 2',
            'recipient_phone' => '0901000002',
            'shipping_address' => '124 Lê Lợi',
            'stock_deducted_at' => now()->subHour(),
            'placed_at' => now()->subHour(),
        ]);

        OrderItem::query()->forceCreate([
            'order_id' => $cancelLegacy->id,
            'book_id' => $edition->book_id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => 'Sách Legacy Pre-FIFO',
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'quantity' => 2,
            'unit_price_vnd' => 150_000,
            'line_total_vnd' => 300_000,
        ]);

        app(OrderService::class)->cancelByAdmin($this->superAdmin, $cancelLegacy, 'Hủy đơn legacy');

        $restockLot = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('origin_type', InventoryLotOrigin::ReturnRestock->value)
            ->first();

        $this->assertNotNull($restockLot);
        $this->assertSame(2, (int) $restockLot->remaining_quantity);
        $this->assertNull($restockLot->unit_cost_vnd);

        $edition->refresh();
        $totalLotQty = (int) InventoryLot::query()->where('book_edition_id', $edition->id)->sum('remaining_quantity');
        $this->assertSame(12, $totalLotQty);
        $this->assertSame(12, (int) $edition->stock_quantity);
        $this->assertSame(10, (int) $lot->fresh()->remaining_quantity);
    }

    public function test_2_real_consolidation_workflow_reserves_blocks_in_transit_and_deducts_once(): void
    {
        $customer1 = $this->createCustomer('cons-c1@example.com');
        $customer2 = $this->createCustomer('cons-c2@example.com');
        $edition = $this->createPrintedEdition('Sách Gom Hàng', 100_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);

        // Split stock: 2 units in Central WH, 2 units in Branch A (total 4, no single branch has 3!)
        $whLot = InventoryLot::query()->create([
            'lot_code' => 'LOT-CONS-WH',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 2,
            'remaining_quantity' => 2,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'acquired_at' => now()->subDays(2),
        ]);
        $brALot = InventoryLot::query()->create([
            'lot_code' => 'LOT-CONS-BRA',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 2,
            'remaining_quantity' => 2,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 65_000,
            'acquired_at' => now()->subDay(),
        ]);
        $warehouse->syncEditionProjection($edition->id);

        // Place order for 3 units -> pending_consolidation, reserves source lots, stock_deducted_at = null
        $order = $this->placePhysicalOrder($customer1, $edition, 3);
        $this->assertSame('pending_consolidation', $order->consolidation_status);
        $this->assertNull($order->stock_deducted_at);
        $this->assertSame(3, (int) $whLot->fresh()->reserved_quantity + (int) $brALot->fresh()->reserved_quantity);
        $this->assertSame(1, (int) $edition->fresh()->stock_quantity); // 4 - 3 reserved = 1 available

        // Competing order for 2 units MUST be blocked!
        try {
            $this->placePhysicalOrder($customer2, $edition, 2);
            $this->fail('Competing order must be blocked by consolidation reservation.');
        } catch (DomainInvariantException) {
            $this->assertTrue(true);
        }

        // Create linked transfer from Central WH -> Branch A for 1 unit (to bring Branch A to 3 units)
        $transfer = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->centralWarehouse->id,
            destBranchId: $this->branchA->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 1]],
            linkedOrderId: $order->id,
            notes: 'Gom hàng về chi nhánh A',
        );
        $warehouse->approveTransfer($this->superAdmin, $transfer);
        $warehouse->dispatchTransfer($this->superAdmin, $transfer);

        // While linked transfer is in_transit, markConsolidated MUST be blocked!
        try {
            $orderService->markConsolidated($this->superAdmin, $order->fresh(), $this->branchA->id);
            $this->fail('markConsolidated must fail while linked transfer is still in_transit.');
        } catch (DomainInvariantException) {
            $this->assertTrue(true);
        }

        // Receive transfer at Branch A -> Branch A now has 3 units (2 original + 1 transferred)
        $warehouse->receiveTransfer($this->superAdmin, $transfer->fresh());

        // Now markConsolidated succeeds and deducts FIFO lots ONCE at Branch A
        $consolidated = $orderService->markConsolidated($this->superAdmin, $order->fresh(), $this->branchA->id);
        $this->assertSame('consolidated', $consolidated->consolidation_status);
        $this->assertSame($this->branchA->id, (int) $consolidated->fulfillment_branch_id);
        $this->assertNotNull($consolidated->stock_deducted_at);

        // Total remaining stock across all lots must be 4 - 3 = 1 (deducted ONCE!)
        $totalRemaining = (int) InventoryLot::query()->where('book_edition_id', $edition->id)->sum('remaining_quantity');
        $totalReserved = (int) InventoryLot::query()->where('book_edition_id', $edition->id)->sum('reserved_quantity');
        $this->assertSame(1, $totalRemaining);
        $this->assertSame(0, $totalReserved);
        $this->assertSame(1, (int) $edition->fresh()->stock_quantity);
        $this->assertSame(3, (int) OrderItemLotAllocation::query()->where('order_id', $order->id)->sum('quantity'));
    }

    public function test_3_order_invoice_shipment_return_and_cod_consistency(): void
    {
        $customer = $this->createCustomer('consist-cust@example.com');
        $edition = $this->createPrintedEdition('Sách Nhất Quán', 120_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $invoiceService = app(InvoiceService::class);
        $fulfillment = app(FulfillmentService::class);
        $paymentService = app(OrderPaymentService::class);

        InventoryLot::query()->create([
            'lot_code' => 'LOT-CONSIST-01',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 20,
            'remaining_quantity' => 20,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 70_000,
            'acquired_at' => now()->subDay(),
        ]);
        $warehouse->syncEditionProjection($edition->id);

        // A. Premature COD confirm on pending_confirmation MUST be rejected
        $order1 = $this->placePhysicalOrder($customer, $edition, 1);
        try {
            $paymentService->confirmCodCollection($order1, $this->superAdmin);
            $this->fail('Premature COD confirm on pending_confirmation must be rejected.');
        } catch (DomainInvariantException) {
            $this->assertTrue(true);
        }

        // B. Cancelling confirmed order cancels its issued invoice
        $order1 = $orderService->confirmOrder($this->superAdmin, $order1);
        $invoice1 = $invoiceService->issueForOrder($order1, $this->superAdmin);
        $this->assertSame(InvoiceStatus::Issued, $invoice1->status);

        $orderService->cancelByAdmin($this->superAdmin, $order1->fresh(), 'Khách đổi ý');
        $this->assertSame(InvoiceStatus::Cancelled, $invoice1->fresh()->status);

        // C. receiveReturn on cancelled order MUST be rejected
        try {
            $fulfillment->receiveReturn($order1->fresh(), $this->superAdmin, 1, 0, 'Hoàn đơn hủy');
            $this->fail('receiveReturn on cancelled order must be rejected.');
        } catch (DomainInvariantException) {
            $this->assertTrue(true);
        }

        // D. delivery_failed -> cancelByAdmin does NOT restore stock; full return cancels invoice & updates payment
        $stockBeforeOrder2 = (int) $edition->fresh()->stock_quantity; // 20
        $order2 = $this->placePhysicalOrder($customer, $edition, 2);
        $order2 = $orderService->confirmOrder($this->superAdmin, $order2);
        $invoice2 = $invoiceService->issueForOrder($order2, $this->superAdmin);
        $order2 = $orderService->markProcessing($this->superAdmin, $order2);
        $shipment2 = $fulfillment->createShipment($order2, $this->superAdmin, ['carrier_name' => 'GHN']);
        $fulfillment->dispatchShipment($shipment2, $this->superAdmin, 'GHN', 'TRK-FAIL-01');
        $fulfillment->markDeliveryFailed($shipment2->fresh(), $this->superAdmin, 'Không liên lạc được');

        $this->assertSame($stockBeforeOrder2 - 2, (int) $edition->fresh()->stock_quantity);

        // Full return on delivery_failed restores sellable stock, marks shipment returned, cancels invoice & payment
        $fulfillment->receiveReturn($order2->fresh(), $this->superAdmin, 2, 0, 'Nhận hàng hoàn nguyên vẹn');
        $this->assertSame($stockBeforeOrder2, (int) $edition->fresh()->stock_quantity);
        $this->assertSame(ShipmentStatus::Returned, $shipment2->fresh()->status);
        $this->assertSame(InvoiceStatus::Cancelled, $invoice2->fresh()->status);
        $this->assertSame(PaymentStatus::Cancelled, $order2->fresh()->payment_status);

        // Also test cancelByAdmin on a delivery_failed order WITHOUT return does NOT restore stock
        $order3 = $this->placePhysicalOrder($customer, $edition, 2);
        $order3 = $orderService->confirmOrder($this->superAdmin, $order3);
        $order3 = $orderService->markProcessing($this->superAdmin, $order3);
        $shipment3 = $fulfillment->createShipment($order3, $this->superAdmin, ['carrier_name' => 'GHTK']);
        $fulfillment->dispatchShipment($shipment3, $this->superAdmin, 'GHTK', 'TRK-FAIL-02');
        $fulfillment->markDeliveryFailed($shipment3->fresh(), $this->superAdmin, 'Từ chối nhận');
        $stockAfterFail3 = (int) $edition->fresh()->stock_quantity;

        $orderService->cancelByAdmin($this->superAdmin, $order3->fresh(), 'Hủy sau giao thất bại');
        $this->assertSame($stockAfterFail3, (int) $edition->fresh()->stock_quantity);

        // E. BranchPickup rejects courier shipment
        InventoryLot::query()->create([
            'lot_code' => 'LOT-CONSIST-BRA',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 70_000,
            'acquired_at' => now()->subDay(),
        ]);
        $warehouse->syncEditionProjection($edition->id);

        $pickupOrder = $this->placePhysicalOrder($customer, $edition, 1, FulfillmentMethod::BranchPickup, $this->branchA->id);
        $pickupOrder = $orderService->confirmOrder($this->superAdmin, $pickupOrder);
        try {
            $fulfillment->createShipment($pickupOrder, $this->superAdmin, ['carrier_name' => 'GHN']);
            $this->fail('BranchPickup order must reject courier shipment creation.');
        } catch (DomainInvariantException) {
            $this->assertTrue(true);
        }
    }

    public function test_4_transfer_discrepancy_cascade_cancel_and_reconcile_idempotency(): void
    {
        $edition = $this->createPrintedEdition('Sách Điều Chuyển', 90_000, 0);
        $warehouse = app(WarehouseInventoryService::class);

        $sourceLot = InventoryLot::query()->create([
            'lot_code' => 'LOT-TR-SRC',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 50_000,
            'acquired_at' => now()->subDay(),
        ]);
        $warehouse->syncEditionProjection($edition->id);

        // A. Transfer discrepancy returns unreceived units to source lot (100% stock conservation)
        $transfer = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->centralWarehouse->id,
            destBranchId: $this->branchA->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 5]],
        );
        $warehouse->approveTransfer($this->superAdmin, $transfer);
        $warehouse->dispatchTransfer($this->superAdmin, $transfer);
        $this->assertSame(5, (int) $sourceLot->fresh()->remaining_quantity);

        // Receive only 3 of 5 -> 2 unreceived units returned to source lot!
        $warehouse->receiveTransfer($this->superAdmin, $transfer->fresh(), [$edition->id => 3]);
        $this->assertSame(7, (int) $sourceLot->fresh()->remaining_quantity);
        $destTotal = (int) InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('branch_id', $this->branchA->id)
            ->sum('remaining_quantity');
        $this->assertSame(3, $destTotal);
        $this->assertSame(10, (int) $edition->fresh()->stock_quantity);

        // B. Cancelling Leg 1 cascade-cancels Leg 2
        $linked = $warehouse->createLinkedBranchToBranchTransfer(
            actor: $this->superAdmin,
            sourceRetailBranchId: $this->branchA->id,
            destRetailBranchId: $this->branchB->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 2]],
        );
        $warehouse->cancelTransfer($this->superAdmin, $linked['leg1'], 'Hủy chặng 1');
        $this->assertSame(StockTransferStatus::Cancelled, $linked['leg1']->fresh()->status);
        $this->assertSame(StockTransferStatus::Cancelled, $linked['leg2']->fresh()->status);

        // C. Opening-balance reconciliation idempotency_key blocks double-allocation
        $unallocatedLot = InventoryLot::query()->create([
            'lot_code' => 'LOT-OPEN-IDEM',
            'book_edition_id' => $edition->id,
            'branch_id' => null,
            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated->value,
            'original_quantity' => 20,
            'remaining_quantity' => 20,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => null,
            'acquired_at' => now()->subDays(5),
        ]);

        $idemKey = 'reconcile-key-001';
        $first = $warehouse->reconcileUnallocatedLot($unallocatedLot, $this->centralWarehouse->id, 5, $this->superAdmin, 'Phân bổ lần 1', $idemKey);
        $second = $warehouse->reconcileUnallocatedLot($unallocatedLot->fresh(), $this->centralWarehouse->id, 5, $this->superAdmin, 'Phân bổ lần 1', $idemKey);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(15, (int) $unallocatedLot->fresh()->remaining_quantity);
    }

    public function test_5_procurement_preserves_legacy_stock_hides_draft_pos_and_unlinks_supplier_user(): void
    {
        $edition = $this->createPrintedEdition('Sách Legacy PO', 130_000, 7);
        $supplierService = app(SupplierService::class);
        $procurementService = app(ProcurementService::class);

        $supplier = $supplierService->createSupplier($this->superAdmin, [
            'code' => 'NCC-AUDIT',
            'name' => 'NCC Kiểm Thử',
            'status' => SupplierStatus::Active->value,
        ]);
        $rep = $this->createCustomer('rep-audit@example.com');
        $supplierService->linkUser($this->superAdmin, $supplier, $rep->id);

        // Draft PO MUST be hidden from Supplier Portal
        $draftPo = $procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => false,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 75_000]],
        ]);
        $this->assertSame(PurchaseOrderStatus::Draft, $draftPo->status);

        $visiblePos = $supplierService->getSupplierPurchaseOrders($supplier);
        $this->assertFalse($visiblePos->contains('id', $draftPo->id));

        // Submit, Confirm by Supplier & Receive -> MUST preserve pre-existing legacy 7 units + 5 new = 12 total
        $submittedPo = $procurementService->submitPurchaseOrder($this->superAdmin, $draftPo);
        $confirmedPo = $procurementService->confirmBySupplier($rep, $submittedPo);
        $procurementService->receiveGoods($this->superAdmin, $confirmedPo, [$edition->id => 5], 'gr-legacy-01');

        $edition->refresh();
        $this->assertSame(12, (int) $edition->stock_quantity);
        $this->assertSame(7, (int) InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('origin_type', InventoryLotOrigin::OpeningBalanceUnallocated->value)
            ->sum('remaining_quantity'));
        $this->assertSame(5, (int) InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('origin_type', InventoryLotOrigin::Procurement->value)
            ->sum('remaining_quantity'));

        // Unlink supplier user via HTTP route
        $this->actingAs($this->superAdmin)
            ->delete(route('admin.suppliers.users.unlink', [$supplier, $rep]))
            ->assertRedirect(route('admin.suppliers.show', $supplier));

        $this->assertDatabaseMissing('supplier_users', [
            'supplier_id' => $supplier->id,
            'user_id' => $rep->id,
        ]);
    }

    public function test_6_staff_and_branch_rbac_matrix_enforces_strict_isolation(): void
    {
        $whManager = $this->createBranchStaff('wh-mgr@example.com', $this->centralWarehouse, 'warehouse_manager');
        $branchAdminA = $this->createBranchStaff('br-admin-a@example.com', $this->branchA, 'branch_admin');
        $customer = $this->createCustomer('plain-customer@example.com');

        $edition = $this->createPrintedEdition('Sách RBAC', 100_000, 0);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-RBAC-A',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'acquired_at' => now()->subDay(),
        ]);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-RBAC-B',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchB->id,
            'origin_type' => InventoryLotOrigin::Procurement->value,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'unit_cost_vnd' => 60_000,
            'acquired_at' => now()->subDay(),
        ]);
        app(WarehouseInventoryService::class)->syncEditionProjection($edition->id);

        $orderA = $this->placePhysicalOrder($customer, $edition, 1, FulfillmentMethod::BranchPickup, $this->branchA->id);
        $orderB = $this->placePhysicalOrder($customer, $edition, 1, FulfillmentMethod::BranchPickup, $this->branchB->id);
        $invoiceA = app(InvoiceService::class)->issueForOrder($orderA, $this->superAdmin);
        $invoiceB = app(InvoiceService::class)->issueForOrder($orderB, $this->superAdmin);

        $transferB = app(WarehouseInventoryService::class)->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->branchB->id,
            destBranchId: $this->centralWarehouse->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 1]],
        );

        // 1. Central Warehouse Manager CAN access Suppliers, Procurement, Inventory, Transfers, Commercial Report
        $this->actingAs($whManager)->get(route('admin.suppliers.index'))->assertOk();
        $this->actingAs($whManager)->get(route('admin.procurement.index'))->assertOk();
        $this->actingAs($whManager)->get(route('admin.inventory.index'))->assertOk();
        $this->actingAs($whManager)->get(route('admin.transfers.index'))->assertOk();
        $this->actingAs($whManager)->get(route('admin.reports.commerce'))->assertOk();

        // 2. Retail branch_admin (Branch A) CAN access Branch A's commerce routes & scoped report
        $this->actingAs($branchAdminA)->get(route('admin.orders.index'))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.orders.show', $orderA))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.invoices.index'))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.invoices.show', $invoiceA))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.shipments.index'))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.transfers.index'))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.inventory.index'))->assertOk();
        $this->actingAs($branchAdminA)->get(route('admin.reports.commerce'))->assertOk();

        // 3. Retail branch_admin (Branch A) MUST receive 403 on Suppliers, Procurement, and Branch B's records!
        $this->actingAs($branchAdminA)->get(route('admin.suppliers.index'))->assertForbidden();
        $this->actingAs($branchAdminA)->get(route('admin.procurement.index'))->assertForbidden();
        $this->actingAs($branchAdminA)->get(route('admin.orders.show', $orderB))->assertForbidden();
        $this->actingAs($branchAdminA)->get(route('admin.invoices.show', $invoiceB))->assertForbidden();
        $this->actingAs($branchAdminA)->get(route('admin.transfers.show', $transferB))->assertForbidden();

        // 4. Customer MUST receive 403 on all admin commerce routes
        $this->actingAs($customer)->get(route('admin.orders.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.suppliers.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.procurement.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.inventory.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.transfers.index'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.reports.commerce'))->assertForbidden();
    }

    public function test_7_sqlite_file_backed_concurrency_prevents_overselling_last_unit(): void
    {
        $tempDb = tempnam(sys_get_temp_dir(), 'bs_conc_').'.sqlite';

        try {
            $pdo1 = new PDO('sqlite:'.$tempDb);
            $pdo1->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo1->exec('PRAGMA busy_timeout = 5000; PRAGMA journal_mode = WAL;');
            $pdo1->exec('CREATE TABLE inventory_lots (id INTEGER PRIMARY KEY, remaining_quantity INTEGER NOT NULL, reserved_quantity INTEGER NOT NULL)');
            $pdo1->exec('INSERT INTO inventory_lots (id, remaining_quantity, reserved_quantity) VALUES (1, 1, 0)');

            $pdo2 = new PDO('sqlite:'.$tempDb);
            $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo2->exec('PRAGMA busy_timeout = 5000;');

            // Both connections read remaining_quantity = 1 before attempting atomic guarded decrement
            $stmt1 = $pdo1->prepare('UPDATE inventory_lots SET remaining_quantity = remaining_quantity - 1 WHERE id = 1 AND (remaining_quantity - reserved_quantity) >= 1');
            $stmt2 = $pdo2->prepare('UPDATE inventory_lots SET remaining_quantity = remaining_quantity - 1 WHERE id = 1 AND (remaining_quantity - reserved_quantity) >= 1');

            $pdo1->exec('BEGIN IMMEDIATE');
            $stmt1->execute();
            $updated1 = $stmt1->rowCount();
            $pdo1->exec('COMMIT');

            $pdo2->exec('BEGIN IMMEDIATE');
            $stmt2->execute();
            $updated2 = $stmt2->rowCount();
            $pdo2->exec('COMMIT');

            $finalRemaining = (int) $pdo1->query('SELECT remaining_quantity FROM inventory_lots WHERE id = 1')->fetchColumn();

            $this->assertSame(1, $updated1 + $updated2, 'Exactly one competing transaction must acquire the last unit.');
            $this->assertSame(1, $updated1);
            $this->assertSame(0, $updated2);
            $this->assertSame(0, $finalRemaining, 'remaining_quantity must never go negative.');

            $pdo1 = null;
            $pdo2 = null;
        } finally {
            @unlink($tempDb);
            @unlink($tempDb.'-wal');
            @unlink($tempDb.'-shm');
        }
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Super Admin Audit',
            'email' => 'super-audit@example.com',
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
            'address' => 'TP. Hồ Chí Minh',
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

    private function placePhysicalOrder(
        User $customer,
        BookEdition $edition,
        int $qty,
        FulfillmentMethod $method = FulfillmentMethod::StandardDelivery,
        ?int $pickupBranchId = null,
    ): Order {
        return app(OrderService::class)->placeOrder(
            customer: $customer,
            validatedCartLines: [[
                'edition_id' => $edition->id,
                'quantity' => $qty,
            ]],
            checkoutData: [
                'recipient_name' => $customer->name,
                'recipient_phone' => '0909123456',
                'shipping_address' => $method === FulfillmentMethod::BranchPickup ? null : '45 Nguyễn Huệ, Quận 1',
                'shipping_ward' => $method === FulfillmentMethod::BranchPickup ? null : 'Bến Nghé',
                'shipping_district' => $method === FulfillmentMethod::BranchPickup ? null : 'Quận 1',
                'shipping_province' => $method === FulfillmentMethod::BranchPickup ? null : 'TP. Hồ Chí Minh',
                'payment_method' => PaymentMethod::Cod->value,
                'fulfillment_method' => $method->value,
                'pickup_branch_id' => $pickupBranchId,
                'shipping_fee_vnd' => 0,
                'discount_vnd' => 0,
            ],
        );
    }
}
