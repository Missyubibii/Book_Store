<?php

declare(strict_types=1);

namespace Tests\Feature\Commerce;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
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
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItemLotAllocation;
use App\Models\OrderReturn;
use App\Models\Role;
use App\Models\Supplier;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PhysicalBookLifecycleEndToEndTest extends TestCase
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

    public function test_scenario_a_supplier_offer_separation_po_confirm_and_idempotent_fifo_receipt(): void
    {
        $edition = $this->createPrintedEdition('Đắc Nhân Tâm', 120_000, 0);
        $supplierService = app(SupplierService::class);
        $procurementService = app(ProcurementService::class);

        $supplier = $supplierService->createSupplier($this->superAdmin, [
            'code' => 'NCC-ALPHA',
            'name' => 'Công ty Phát hành Alpha',
            'status' => SupplierStatus::Active->value,
        ]);

        $supplierRep = $this->createCustomer('rep-alpha@example.com');
        $supplierService->linkUser($this->superAdmin, $supplier, (int) $supplierRep->id);

        // Supplier offer MUST NOT change Book_Store stock or overwrite selling price
        $offer = $supplierService->upsertOffer($supplierRep, $supplier, [
            'book_edition_id' => $edition->id,
            'quoted_unit_cost_vnd' => 70_000,
            'declared_available_qty' => 200,
            'lead_time_days' => 3,
        ]);

        $edition->refresh();
        $this->assertSame(200, $offer->declared_available_qty);
        $this->assertSame(70_000, $offer->quoted_unit_cost_vnd);
        $this->assertSame(0, (int) $edition->stock_quantity);
        $this->assertSame(120_000, (int) $edition->price_vnd);
        $this->assertSame(0, InventoryLot::query()->where('book_edition_id', $edition->id)->count());

        // PO -> Submit -> Supplier Confirm (stock MUST remain 0!)
        $po = $procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [
                [
                    'book_edition_id' => $edition->id,
                    'ordered_quantity' => 10,
                    'unit_cost_vnd' => 70_000,
                ],
            ],
        ]);

        $this->actingAs($supplierRep)
            ->post(route('supplier.portal.purchase-orders.confirm', $po), [
                'supplier_note' => 'Xác nhận giao đúng hẹn.',
            ])
            ->assertRedirect(route('supplier.portal.index'));

        $po->refresh();
        $edition->refresh();
        $this->assertSame(PurchaseOrderStatus::SupplierConfirmed, $po->status);
        $this->assertSame(0, (int) $edition->stock_quantity);
        $this->assertSame(0, InventoryLot::query()->where('book_edition_id', $edition->id)->count());

        // Receive goods into Central Warehouse -> FIFO lot + cost recorded once
        $poItem = $po->items()->firstOrFail();
        $receipt1 = $procurementService->receiveGoods(
            actor: $this->superAdmin,
            po: $po,
            receivedItems: [$poItem->id => 10],
            idempotencyKey: 'gr-scenario-a-001',
        );

        // Duplicate receipt with same idempotency_key is idempotent
        $receipt2 = $procurementService->receiveGoods(
            actor: $this->superAdmin,
            po: $po,
            receivedItems: [$poItem->id => 10],
            idempotencyKey: 'gr-scenario-a-001',
        );

        $this->assertSame($receipt1->id, $receipt2->id);
        $edition->refresh();
        $this->assertSame(10, (int) $edition->stock_quantity);

        $lots = InventoryLot::query()->where('book_edition_id', $edition->id)->get();
        $this->assertCount(1, $lots);
        $this->assertSame($this->centralWarehouse->id, $lots[0]->branch_id);
        $this->assertSame(70_000, $lots[0]->unit_cost_vnd);
        $this->assertSame(10, $lots[0]->remaining_quantity);
        $this->assertSame(InventoryLotOrigin::Procurement, $lots[0]->origin_type);
    }

    public function test_scenario_b_central_to_retail_transfer_preserves_provenance_and_conserves_inventory(): void
    {
        $edition = $this->createPrintedEdition('Nhà Giả Kim', 110_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $acquiredAt = now()->subDays(5)->startOfSecond();

        $sourceLot = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 65_000,
            'original_quantity' => 10,
            'acquired_at' => $acquiredAt,
        ]);

        $transfer = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->centralWarehouse->id,
            destBranchId: $this->branchA->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 4]],
        );

        $transfer = $warehouse->approveTransfer($this->superAdmin, $transfer);
        $transfer = $warehouse->dispatchTransfer($this->superAdmin, $transfer, 'disp-b-1');

        $this->assertSame(StockTransferStatus::InTransit, $transfer->status);
        $this->assertSame(6, $warehouse->getEditionAvailability($edition->id, $this->centralWarehouse->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));
        $this->assertSame(4, $warehouse->getTotalInTransitUnits());

        $transfer = $warehouse->receiveTransfer($this->superAdmin, $transfer, null, 'recv-b-1');

        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $this->assertSame(6, $warehouse->getEditionAvailability($edition->id, $this->centralWarehouse->id));
        $this->assertSame(4, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));
        $this->assertSame(0, $warehouse->getTotalInTransitUnits());
        $this->assertSame(10, (int) $edition->fresh()->stock_quantity);

        $destLot = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('branch_id', $this->branchA->id)
            ->firstOrFail();

        $this->assertSame($sourceLot->id, $destLot->source_lot_id);
        $this->assertSame(65_000, $destLot->unit_cost_vnd);
        $this->assertTrue($destLot->acquired_at->equalTo($acquiredAt));
    }

    public function test_scenario_c_retail_branch_to_central_warehouse_return_transfer(): void
    {
        $edition = $this->createPrintedEdition('Tuổi Trẻ Đáng Giá Bao Nhiêu', 95_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $acquiredAt = now()->subDays(4)->startOfSecond();

        $branchLot = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 55_000,
            'original_quantity' => 5,
            'acquired_at' => $acquiredAt,
        ]);

        $transfer = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->branchA->id,
            destBranchId: $this->centralWarehouse->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 3]],
        );

        $warehouse->approveTransfer($this->superAdmin, $transfer);
        $warehouse->dispatchTransfer($this->superAdmin, $transfer, 'disp-c-1');
        $warehouse->receiveTransfer($this->superAdmin, $transfer, null, 'recv-c-1');

        $this->assertSame(2, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));
        $this->assertSame(3, $warehouse->getEditionAvailability($edition->id, $this->centralWarehouse->id));

        $centralLot = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('branch_id', $this->centralWarehouse->id)
            ->firstOrFail();

        $this->assertSame($branchLot->id, $centralLot->source_lot_id);
        $this->assertSame(55_000, $centralLot->unit_cost_vnd);
        $this->assertTrue($centralLot->acquired_at->equalTo($acquiredAt));
    }

    public function test_scenario_d_direct_branch_to_branch_rejected_and_two_hop_via_central_succeeds(): void
    {
        $edition = $this->createPrintedEdition('Cây Cam Ngọt Của Tôi', 108_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $acquiredAt = now()->subDays(6)->startOfSecond();

        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 6,
            'acquired_at' => $acquiredAt,
        ]);

        // Direct Branch A -> Branch B MUST be rejected
        try {
            $warehouse->createTransfer(
                actor: $this->superAdmin,
                sourceBranchId: $this->branchA->id,
                destBranchId: $this->branchB->id,
                items: [['book_edition_id' => $edition->id, 'quantity' => 2]],
            );
            $this->fail('Expected DomainInvariantException for direct branch-to-branch transfer.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame(422, $exception->statusCode);
        }

        // Linked 2-hop Branch A -> Central -> Branch B MUST succeed preserving provenance & cost
        $legs = $warehouse->createLinkedBranchToBranchTransfer(
            actor: $this->superAdmin,
            sourceRetailBranchId: $this->branchA->id,
            destRetailBranchId: $this->branchB->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 2]],
        );

        $leg1 = $legs['leg1'];
        $leg2 = $legs['leg2'];
        $this->assertSame($leg1->id, $leg2->parent_transfer_id);
        $this->assertSame($this->centralWarehouse->id, $leg1->destination_branch_id);
        $this->assertSame($this->centralWarehouse->id, $leg2->source_branch_id);

        // Execute Leg 1
        $warehouse->approveTransfer($this->superAdmin, $leg1);
        $warehouse->dispatchTransfer($this->superAdmin, $leg1, 'disp-d-leg1');
        $warehouse->receiveTransfer($this->superAdmin, $leg1, null, 'recv-d-leg1');

        // Execute Leg 2
        $warehouse->approveTransfer($this->superAdmin, $leg2);
        $warehouse->dispatchTransfer($this->superAdmin, $leg2, 'disp-d-leg2');
        $warehouse->receiveTransfer($this->superAdmin, $leg2, null, 'recv-d-leg2');

        $this->assertSame(4, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($edition->id, $this->centralWarehouse->id));
        $this->assertSame(2, $warehouse->getEditionAvailability($edition->id, $this->branchB->id));

        $branchBLot = InventoryLot::query()
            ->where('book_edition_id', $edition->id)
            ->where('branch_id', $this->branchB->id)
            ->firstOrFail();

        $this->assertSame(60_000, $branchBLot->unit_cost_vnd);
        $this->assertTrue($branchBLot->acquired_at->equalTo($acquiredAt));
        $this->assertNotNull($branchBLot->source_lot_id);
    }

    public function test_scenario_e_fifo_sale_across_two_lots_computes_exact_cogs(): void
    {
        $edition = $this->createPrintedEdition('Sapiens Lược Sử Loài Người', 150_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $customer = $this->createCustomer('fifo-buyer@example.com');

        // Lot A: 5 @ 70,000₫ (older)
        $lotA = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 70_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(3),
        ]);

        // Lot B: 10 @ 80,000₫ (newer)
        $lotB = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80_000,
            'original_quantity' => 10,
            'acquired_at' => now()->subDay(),
        ]);

        $order = $this->placePhysicalCodOrder($orderService, $customer, [$edition->id => 7], 'idem-fifo-e');

        // 5 * 70,000 + 2 * 80,000 = 350,000 + 160,000 = 510,000₫
        $this->assertSame(510_000, (int) $order->cogs_vnd);
        $this->assertFalse((bool) $order->has_unknown_cost);
        $this->assertSame(0, $lotA->fresh()->remaining_quantity);
        $this->assertSame(8, $lotB->fresh()->remaining_quantity);
        $this->assertSame(8, (int) $edition->fresh()->stock_quantity);

        $allocations = OrderItemLotAllocation::query()
            ->where('order_id', $order->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $allocations);
        $this->assertSame($lotA->id, $allocations[0]->inventory_lot_id);
        $this->assertSame(5, $allocations[0]->quantity);
        $this->assertSame($lotB->id, $allocations[1]->inventory_lot_id);
        $this->assertSame(2, $allocations[1]->quantity);
    }

    public function test_scenario_f_full_customer_purchase_lifecycle_invoice_cod_reconcile_report_and_ebook_block(): void
    {
        $printedEdition = $this->createPrintedEdition('Tư Duy Nhanh Và Chậm', 200_000, 0);
        $ebookEdition = $this->createEbookEdition($printedEdition->book, 80_000);
        $warehouse = app(WarehouseInventoryService::class);
        $customer = $this->createCustomer('full-buyer@example.com');

        $warehouse->createLot([
            'book_edition_id' => $printedEdition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 110_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(2),
        ]);

        // eBook add-to-cart MUST be blocked with Vietnamese message
        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $ebookEdition->id,
                'quantity' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Physical book add-to-cart + COD checkout
        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $printedEdition->id,
                'quantity' => 2,
            ])
            ->assertRedirect();

        $this->actingAs($customer)
            ->post(route('storefront.checkout.store'), [
                'recipient_name' => 'Nguyễn Văn An',
                'recipient_phone' => '0901234567',
                'recipient_email' => $customer->email,
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '123 Lê Lợi, Quận 1, TP.HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => 'checkout-scenario-f-001',
            ])
            ->assertRedirect();

        $order = Order::query()->where('user_id', $customer->id)->latest('id')->firstOrFail();
        $this->assertSame($this->branchA->id, $order->fulfillment_branch_id);
        $this->assertSame(220_000, (int) $order->cogs_vnd);
        $this->assertFalse((bool) $order->has_unknown_cost);

        // Admin confirms order -> auto-issues commercial invoice
        $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.confirm', $order))
            ->assertRedirect(route('admin.orders.show', $order));

        $invoice = Invoice::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertSame(InvoiceStatus::Issued, $invoice->status);
        $this->assertTrue((bool) $invoice->is_internal_commercial_receipt);

        // Customer can view their own commercial invoice
        $this->actingAs($customer)
            ->get(route('storefront.invoices.show', $invoice->invoice_number))
            ->assertOk()
            ->assertSee($invoice->invoice_number);

        // Admin creates shipment -> dispatches -> delivers
        $this->actingAs($this->superAdmin)
            ->post(route('admin.shipments.store', $order), [
                'carrier_name' => 'Giao Hàng Nhanh',
                'tracking_number' => 'GHN-998877',
            ])
            ->assertRedirect(route('admin.orders.show', $order));

        $shipment = $order->shipments()->firstOrFail();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.shipments.dispatch', $shipment))
            ->assertRedirect();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.shipments.deliver', $shipment))
            ->assertRedirect();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);

        // Admin confirms COD payment & reconciles COD & completes order
        $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.confirm-cod', $order), [
                'collected_amount_vnd' => $order->grand_total_vnd,
                'collection_reference' => 'COD-REF-001',
            ])
            ->assertRedirect(route('admin.orders.show', $order));

        $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.reconcile-cod', $order))
            ->assertRedirect(route('admin.orders.show', $order));

        $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.complete', $order))
            ->assertRedirect(route('admin.orders.show', $order));

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertSame(PaymentStatus::Paid, $order->payment_status);
        $this->assertSame('reconciled', $order->latestPayment->reconciliation_status);

        // Commercial report shows accurate revenue, COGS (220.000₫) and gross profit (400.000 - 220.000 = 180.000₫)
        $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce'))
            ->assertOk()
            ->assertSee('220.000')
            ->assertSee('180.000');
    }

    public function test_scenario_g_pending_consolidation_blocks_shipping_until_consolidated(): void
    {
        $edition = $this->createPrintedEdition('Lược Sử Thời Gian', 140_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $fulfillmentService = app(FulfillmentService::class);
        $customer = $this->createCustomer('consolidation@example.com');

        // Split stock: 3 at Branch A, 3 at Branch B (neither single branch has 5!)
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 75_000,
            'original_quantity' => 3,
            'acquired_at' => now()->subDays(2),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchB->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 75_000,
            'original_quantity' => 3,
            'acquired_at' => now()->subDay(),
        ]);

        $order = $this->placePhysicalCodOrder($orderService, $customer, [$edition->id => 5], 'idem-consolidation-g');
        $this->assertSame('pending_consolidation', $order->consolidation_status);

        $orderService->confirmOrder($this->superAdmin, $order);
        $orderService->markProcessing($this->superAdmin, $order->fresh());

        // Premature shipment creation MUST be blocked
        try {
            $fulfillmentService->createShipment($order->fresh(), $this->superAdmin);
            $this->fail('Expected DomainInvariantException while order is pending_consolidation.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame('fulfillment.pending_consolidation', $exception->invariantCode);
        }

        // Premature markShipping MUST be blocked
        try {
            $orderService->markShipping($this->superAdmin, $order->fresh());
            $this->fail('Expected DomainInvariantException on markShipping while pending_consolidation.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame(422, $exception->statusCode);
        }

        // Physically consolidate 3 units from Branch A + 2 units from Branch B to Central Warehouse via linked transfers
        $transferA = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->branchA->id,
            destBranchId: $this->centralWarehouse->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 3]],
            linkedOrderId: $order->id,
            notes: 'Gom 3 cuốn từ Chi nhánh A về Kho trung tâm',
        );
        $warehouse->approveTransfer($this->superAdmin, $transferA);
        $warehouse->dispatchTransfer($this->superAdmin, $transferA);
        $warehouse->receiveTransfer($this->superAdmin, $transferA->fresh());

        $transferB = $warehouse->createTransfer(
            actor: $this->superAdmin,
            sourceBranchId: $this->branchB->id,
            destBranchId: $this->centralWarehouse->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 2]],
            linkedOrderId: $order->id,
            notes: 'Gom 2 cuốn từ Chi nhánh B về Kho trung tâm',
        );
        $warehouse->approveTransfer($this->superAdmin, $transferB);
        $warehouse->dispatchTransfer($this->superAdmin, $transferB);
        $warehouse->receiveTransfer($this->superAdmin, $transferB->fresh());

        // Mark consolidated to Central Warehouse -> shipping & delivery succeed
        $this->actingAs($this->superAdmin)
            ->post(route('admin.orders.mark-consolidated', $order), [
                'fulfillment_branch_id' => $this->centralWarehouse->id,
            ])
            ->assertRedirect(route('admin.orders.show', $order));

        $order->refresh();
        $this->assertSame('consolidated', $order->consolidation_status);
        $this->assertSame($this->centralWarehouse->id, $order->fulfillment_branch_id);

        $shipment = $fulfillmentService->createShipment($order, $this->superAdmin);
        $fulfillmentService->dispatchShipment($shipment, $this->superAdmin, 'Viettel Post', 'VTP-123');
        $fulfillmentService->confirmDelivery($shipment->fresh(), $this->superAdmin);

        $this->assertSame(OrderStatus::Delivered, $order->fresh()->status);
    }

    public function test_scenario_h_order_cancellation_restores_exact_original_fifo_lots_once(): void
    {
        $edition = $this->createPrintedEdition('Muôn Kiếp Nhân Sinh', 168_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $customer = $this->createCustomer('cancel-fifo@example.com');

        $lot1 = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 85_000,
            'original_quantity' => 2,
            'acquired_at' => now()->subDays(3),
        ]);
        $lot2 = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 90_000,
            'original_quantity' => 4,
            'acquired_at' => now()->subDay(),
        ]);

        $order = $this->placePhysicalCodOrder($orderService, $customer, [$edition->id => 3], 'idem-cancel-h');
        $this->assertSame(0, $lot1->fresh()->remaining_quantity);
        $this->assertSame(3, $lot2->fresh()->remaining_quantity);

        $orderService->cancelByCustomer($customer, $order, 'Đổi ý không mua nữa');
        $this->assertSame(2, $lot1->fresh()->remaining_quantity);
        $this->assertSame(4, $lot2->fresh()->remaining_quantity);
        $this->assertSame(6, (int) $edition->fresh()->stock_quantity);

        // Calling restore again MUST NOT over-restore
        $restoredAgain = $warehouse->restoreOrderLotAllocations(
            order: $order->fresh(),
            actor: $this->superAdmin,
        );
        $this->assertSame(0, $restoredAgain);
        $this->assertSame(2, $lot1->fresh()->remaining_quantity);
        $this->assertSame(4, $lot2->fresh()->remaining_quantity);
    }

    public function test_scenario_i_delivery_failure_does_not_restore_stock_and_return_splits_sellable_vs_damaged(): void
    {
        $edition = $this->createPrintedEdition('Hoàng Tử Bé', 85_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $fulfillmentService = app(FulfillmentService::class);
        $customer = $this->createCustomer('return-split@example.com');

        $lot = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 45_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(2),
        ]);

        $order = $this->placePhysicalCodOrder($orderService, $customer, [$edition->id => 2], 'idem-return-i');
        $orderService->confirmOrder($this->superAdmin, $order);

        $shipment = $fulfillmentService->createShipment($order->fresh(), $this->superAdmin);
        $fulfillmentService->dispatchShipment($shipment, $this->superAdmin);

        // Stock after order = 3
        $this->assertSame(3, $lot->fresh()->remaining_quantity);

        // Delivery failure MUST NOT restore stock while in transit
        $fulfillmentService->markDeliveryFailed($shipment->fresh(), $this->superAdmin, 'Khách không nghe máy 3 lần');
        $this->assertSame(ShipmentStatus::DeliveryFailed, $shipment->fresh()->status);
        $this->assertSame(OrderStatus::DeliveryFailed, $order->fresh()->status);
        $this->assertSame(3, $lot->fresh()->remaining_quantity);
        $this->assertSame(3, (int) $edition->fresh()->stock_quantity);

        // Receive return: sellable = 1, damaged = 1 -> ONLY 1 restored to original lot!
        $orderReturn = $fulfillmentService->receiveReturn(
            order: $order->fresh(),
            actor: $this->superAdmin,
            sellableQty: 1,
            damagedQty: 1,
            reason: '1 cuốn nguyên vẹn, 1 cuốn móp bìa',
            receivingBranchId: $this->branchA->id,
            shipmentId: $shipment->id,
        );

        $this->assertInstanceOf(OrderReturn::class, $orderReturn);
        $this->assertSame(1, $orderReturn->sellable_quantity);
        $this->assertSame(1, $orderReturn->damaged_quantity);
        $this->assertSame(4, $lot->fresh()->remaining_quantity);
        $this->assertSame(4, (int) $edition->fresh()->stock_quantity);
    }

    public function test_scenario_j_security_isolation_for_suppliers_customers_and_admin_routes(): void
    {
        $edition = $this->createPrintedEdition('Chiến Binh Cầu Vồng', 115_000, 0);
        $supplierService = app(SupplierService::class);
        $procurementService = app(ProcurementService::class);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $invoiceService = app(InvoiceService::class);

        $supplierA = $supplierService->createSupplier($this->superAdmin, ['code' => 'NCC-SEC-A', 'name' => 'NCC A']);
        $supplierB = $supplierService->createSupplier($this->superAdmin, ['code' => 'NCC-SEC-B', 'name' => 'NCC B']);

        $userSupplierA = $this->createCustomer('sup-a@example.com');
        $userSupplierB = $this->createCustomer('sup-b@example.com');
        $supplierService->linkUser($this->superAdmin, $supplierA, (int) $userSupplierA->id);
        $supplierService->linkUser($this->superAdmin, $supplierB, (int) $userSupplierB->id);

        $poForB = $procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplierB->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 60_000]],
        ]);

        // Supplier A CANNOT see Supplier B's PO in portal and CANNOT confirm it (403)
        $this->actingAs($userSupplierA)
            ->get(route('supplier.portal.index'))
            ->assertOk()
            ->assertDontSee($poForB->po_code);

        $this->actingAs($userSupplierA)
            ->post(route('supplier.portal.purchase-orders.confirm', $poForB))
            ->assertForbidden();

        // Customer A CANNOT view Customer B's invoice (403)
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 3,
            'acquired_at' => now()->subDay(),
        ]);

        $customerA = $this->createCustomer('cust-a@example.com');
        $customerB = $this->createCustomer('cust-b@example.com');
        $orderB = $this->placePhysicalCodOrder($orderService, $customerB, [$edition->id => 1], 'idem-sec-b');
        $invoiceB = $invoiceService->issueForOrder($orderB, $this->superAdmin);

        $this->actingAs($customerA)
            ->get(route('storefront.invoices.show', $invoiceB->invoice_number))
            ->assertForbidden();

        // Non-admin CANNOT access admin M06/M07/M08/Reporting routes (403)
        foreach ([
            '/quan-tri/nha-cung-cap',
            '/quan-tri/nhap-hang',
            '/quan-tri/dieu-chuyen',
            '/quan-tri/bao-cao-kinh-doanh',
        ] as $adminPath) {
            $this->actingAs($customerA)->get($adminPath)->assertForbidden();
        }
    }

    public function test_scenario_k_concurrency_and_idempotency_across_orders_receipts_transfers_invoices_and_cod(): void
    {
        $edition = $this->createPrintedEdition('Bố Già', 175_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $invoiceService = app(InvoiceService::class);
        $paymentService = app(OrderPaymentService::class);
        $supplierService = app(SupplierService::class);
        $procurementService = app(ProcurementService::class);

        // 1. Idempotent goods receipt
        $supplier = $supplierService->createSupplier($this->superAdmin, ['code' => 'NCC-IDEM', 'name' => 'NCC Idem']);
        $rep = $this->createCustomer('rep-idem@example.com');
        $supplierService->linkUser($this->superAdmin, $supplier, (int) $rep->id);
        $po = $procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 1, 'unit_cost_vnd' => 95_000]],
        ]);
        $procurementService->confirmBySupplier($rep, $po);
        $poItem = $po->items()->firstOrFail();

        $r1 = $procurementService->receiveGoods($this->superAdmin, $po, [$poItem->id => 1], 'idem-k-gr');
        $r2 = $procurementService->receiveGoods($this->superAdmin, $po, [$poItem->id => 1], 'idem-k-gr');
        $this->assertSame($r1->id, $r2->id);
        $this->assertSame(1, (int) $edition->fresh()->stock_quantity);

        // 2. Idempotent transfer dispatch & receive
        $transfer = $warehouse->createTransfer(
            $this->superAdmin,
            $this->centralWarehouse->id,
            $this->branchA->id,
            [['book_edition_id' => $edition->id, 'quantity' => 1]],
        );
        $warehouse->approveTransfer($this->superAdmin, $transfer);
        $d1 = $warehouse->dispatchTransfer($this->superAdmin, $transfer, 'idem-k-disp');
        $d2 = $warehouse->dispatchTransfer($this->superAdmin, $transfer, 'idem-k-disp');
        $this->assertSame($d1->id, $d2->id);
        $this->assertSame(StockTransferStatus::InTransit, $d2->status);

        $rc1 = $warehouse->receiveTransfer($this->superAdmin, $transfer, null, 'idem-k-recv');
        $rc2 = $warehouse->receiveTransfer($this->superAdmin, $transfer, null, 'idem-k-recv');
        $this->assertSame($rc1->id, $rc2->id);
        $this->assertSame(1, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));

        // 3. Competing orders for the last 1 unit
        $buyer1 = $this->createCustomer('race-1@example.com');
        $buyer2 = $this->createCustomer('race-2@example.com');
        $order1 = $this->placePhysicalCodOrder($orderService, $buyer1, [$edition->id => 1], 'idem-k-ord-1');
        $this->assertSame(0, (int) $edition->fresh()->stock_quantity);

        try {
            $this->placePhysicalCodOrder($orderService, $buyer2, [$edition->id => 1], 'idem-k-ord-2');
            $this->fail('Expected DomainInvariantException when ordering out-of-stock last unit.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame(422, $exception->statusCode);
        }
        $this->assertSame(0, (int) $edition->fresh()->stock_quantity);

        // 4. Idempotent invoice issuance
        $inv1 = $invoiceService->issueForOrder($order1, $this->superAdmin);
        $inv2 = $invoiceService->issueForOrder($order1, $this->superAdmin);
        $this->assertSame($inv1->id, $inv2->id);
        $this->assertSame(1, Invoice::query()->where('order_id', $order1->id)->count());

        // 5. Idempotent COD reconciliation (requires order to be Delivered/Shipping before confirming COD)
        $orderService->confirmOrder($this->superAdmin, $order1);
        $orderService->markProcessing($this->superAdmin, $order1->fresh());
        $orderService->markShipping($this->superAdmin, $order1->fresh());
        $orderService->markDelivered($this->superAdmin, $order1->fresh());

        $orderService->confirmCodPayment($this->superAdmin, $order1->fresh(), (int) $order1->grand_total_vnd);
        $p1 = $paymentService->reconcileCodPayment($order1, $this->superAdmin);
        $p2 = $paymentService->reconcileCodPayment($order1, $this->superAdmin);
        $this->assertSame($p1->id, $p2->id);
        $this->assertSame(
            1,
            AuditLog::query()
                ->where('subject_type', Order::class)
                ->where('subject_id', $order1->id)
                ->where('action', AuditAction::CodReconciled->value)
                ->count(),
        );
    }

    public function test_scenario_l_opening_balance_reconciliation_never_fabricates_cost_and_report_separates_unknown_cost(): void
    {
        $edition = $this->createPrintedEdition('Tắt Đèn (Bản Tồn Đầu Kỳ)', 100_000, 0);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $customer = $this->createCustomer('opening-buyer@example.com');

        // Unallocated opening-balance lot with unknown cost (`branch_id = null`, `unit_cost_vnd = null`)
        $unallocatedLot = $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => null,
            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
            'unit_cost_vnd' => null,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(10),
        ]);

        // Excluded from retail branch availability until reconciled
        $this->assertSame(0, $warehouse->getEditionAvailability($edition->id, $this->branchA->id));

        // Reconcile 3 units to Branch A -> MUST keep unit_cost_vnd = null (never fabricate 0!)
        $reconciledLot = $warehouse->reconcileUnallocatedLot(
            lot: $unallocatedLot,
            targetBranchId: $this->branchA->id,
            quantity: 3,
            actor: $this->superAdmin,
            reason: 'Kiểm kê phân bổ tồn đầu kỳ về Chi nhánh Quận 1',
        );

        $this->assertSame($this->branchA->id, $reconciledLot->branch_id);
        $this->assertNull($reconciledLot->unit_cost_vnd);
        $this->assertSame(3, $reconciledLot->remaining_quantity);
        $this->assertSame(2, $unallocatedLot->fresh()->remaining_quantity);

        // Customer buys 2 copies from Branch A, pays COD & completes order
        $order = $this->placePhysicalCodOrder($orderService, $customer, [$edition->id => 2], 'idem-opening-l');
        $this->assertTrue((bool) $order->has_unknown_cost);

        $orderService->confirmOrder($this->superAdmin, $order);
        $orderService->markProcessing($this->superAdmin, $order->fresh());
        $orderService->markShipping($this->superAdmin, $order->fresh());
        $orderService->markDelivered($this->superAdmin, $order->fresh());
        $orderService->confirmCodPayment($this->superAdmin, $order->fresh(), (int) $order->grand_total_vnd);
        $orderService->completeOrder($this->superAdmin, $order->fresh());

        // Commercial report MUST exclude unknown-cost order from gross profit and display warning
        $response = $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce'))
            ->assertOk()
            ->assertSee('Cảnh báo minh bạch giá vốn');

        /** @var array<string, mixed> $summary */
        $summary = $response->viewData('commerceSummary');
        $this->assertSame(0, $summary['known_cost_orders_count']);
        $this->assertSame(0, $summary['gross_profit_vnd']);
        $this->assertSame(1, $summary['unknown_cost_orders_count']);
        $this->assertSame((int) $order->grand_total_vnd, $summary['unknown_cost_revenue_vnd']);
    }

    public function test_regression_branch_scoped_fifo_deduction_and_storefront_ebook_disabled_ui(): void
    {
        $printedEdition = $this->createPrintedEdition('Chiến Tranh Và Hòa Bình', 250_000, 0);
        $this->createEbookEdition($printedEdition->book, 99_000);
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $customer = $this->createCustomer('branch-fifo-regression@example.com');

        // Central Warehouse holds an OLDER lot (5 @ 100,000₫); Branch A holds a NEWER lot (5 @ 120,000₫)
        $centralLot = $warehouse->createLot([
            'book_edition_id' => $printedEdition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 100_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(10),
        ]);
        $branchALot = $warehouse->createLot([
            'book_edition_id' => $printedEdition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 120_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(2),
        ]);

        // 1a. BranchPickup at Branch A MUST deduct ONLY Branch A's lot (even though Central's lot is older!)
        $pickupOrder = $orderService->placeOrder(
            customer: $customer,
            validatedCartLines: [
                ['book_edition_id' => $printedEdition->id, 'quantity' => 2],
            ],
            checkoutData: [
                'recipient_name' => $customer->name,
                'recipient_phone' => '0909111222',
                'recipient_email' => $customer->email,
                'fulfillment_method' => FulfillmentMethod::BranchPickup->value,
                'pickup_branch_id' => $this->branchA->id,
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => 'reg-branch-pickup-a',
            ],
        );

        $this->assertSame($this->branchA->id, $pickupOrder->fulfillment_branch_id);
        $this->assertSame(240_000, (int) $pickupOrder->cogs_vnd);
        $this->assertSame(5, $centralLot->fresh()->remaining_quantity);
        $this->assertSame(3, $branchALot->fresh()->remaining_quantity);

        // 1b. StandardDelivery assigned to Branch A MUST also deduct ONLY Branch A's lot
        $deliveryOrder = $this->placePhysicalCodOrder($orderService, $customer, [$printedEdition->id => 1], 'reg-std-delivery-a');
        $this->assertSame($this->branchA->id, $deliveryOrder->fulfillment_branch_id);
        $this->assertSame(120_000, (int) $deliveryOrder->cogs_vnd);
        $this->assertSame(5, $centralLot->fresh()->remaining_quantity);
        $this->assertSame(2, $branchALot->fresh()->remaining_quantity);

        // 2. Storefront Book Detail renders disabled Vietnamese deferred-purchase notice for eBook edition
        $this->get(route('storefront.books.show', $printedEdition->book->slug))
            ->assertOk()
            ->assertSeeText('Tạm hoãn mở bán eBook')
            ->assertSeeText('Hiện chỉ hỗ trợ đặt mua sách in vật lý');
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Cấp cao',
            'email' => 'superadmin-m678@example.com',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $superAdminRole = Role::query()
            ->where('code', 'super_admin')
            ->where('scope', RoleScope::Global->value)
            ->firstOrFail();

        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $superAdminRole->id,
        ]);

        return $user;
    }

    private function createBranch(string $code, string $name, BranchType $type): Branch
    {
        return Branch::query()->create([
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'status' => BranchStatus::Active,
            'address' => 'TP. Hồ Chí Minh',
            'phone' => '02812345678',
        ]);
    }

    private function createCustomer(string $email): User
    {
        return User::factory()->create([
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);
    }

    private function createPrintedEdition(string $title, int $priceVnd, int $initialStock): BookEdition
    {
        $book = Book::query()->create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.uniqid(),
            'status' => BookStatus::Published,
            'published_at' => now(),
        ]);

        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-'.strtoupper(uniqid()),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $initialStock,
            'status' => EditionStatus::Active,
        ]);
    }

    private function createEbookEdition(Book $book, int $priceVnd): BookEdition
    {
        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Ebook,
            'edition_label' => 'eBook PDF',
            'sku' => 'EBOOK-'.strtoupper(uniqid()),
            'price_vnd' => $priceVnd,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);
    }

    /**
     * @param  array<int, int>  $editionQuantities
     */
    private function placePhysicalCodOrder(
        OrderService $orderService,
        User $customer,
        array $editionQuantities,
        string $idempotencyKey,
    ): Order {
        $lines = [];
        foreach ($editionQuantities as $editionId => $quantity) {
            $lines[] = [
                'book_edition_id' => (int) $editionId,
                'quantity' => (int) $quantity,
            ];
        }

        $order = $orderService->placeOrder(
            customer: $customer,
            validatedCartLines: $lines,
            checkoutData: [
                'recipient_name' => $customer->name,
                'recipient_phone' => '0909000111',
                'recipient_email' => $customer->email,
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '456 Nguyễn Huệ, Quận 1, TP.HCM',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => $idempotencyKey,
            ],
        );

        return $order->fresh();
    }
}
