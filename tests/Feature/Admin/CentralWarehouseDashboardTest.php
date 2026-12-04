<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Auth\BootstrapSuperAdminAction;
use App\Actions\Auth\CompleteMandatoryPasswordChangeAction;
use App\Enums\BookFormat;
use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RoleScope;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\StockTransferLotAllocation;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Inventory\CentralWarehouseDashboardService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CentralWarehouseDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private Branch $retailBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);

        $this->seed([
            RoleAndPermissionSeeder::class,
            CentralWarehouseSeeder::class,
        ]);

        $this->centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->firstOrFail();

        $this->retailBranch = Branch::factory()->retailBranch()->create([
            'code' => 'HN_TEST_CW',
            'name' => 'Chi nhánh Hà Nội Test',
            'status' => BranchStatus::Active,
        ]);

        $this->superAdmin = $this->createEffectiveSuperAdmin();
    }

    public function test_kpis_compute_authoritatively_from_central_warehouse_inventory_lots_only(): void
    {
        $editionA = $this->createPrintedEdition('Sách A - Tồn dồi dào', 'SKU-CW-A', 999);
        $editionB = $this->createPrintedEdition('Sách B - Sắp hết hàng', 'SKU-CW-B', 888);
        $editionC = $this->createPrintedEdition('Sách C - Hết hàng tại kho', 'SKU-CW-C', 777);

        // Lô tại CENTRAL_WH:
        // Edition A: 20 cuốn còn lại, 4 giữ chỗ -> 16 khả dụng, giá vốn 50.000 đ -> 1.000.000 đ
        $lotA = InventoryLot::query()->create([
            'lot_code' => 'LOT-CW-A1',
            'book_edition_id' => $editionA->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 50000,
            'original_quantity' => 25,
            'remaining_quantity' => 20,
            'reserved_quantity' => 4,
            'acquired_at' => now()->subDays(10),
        ]);

        // Edition B: 3 cuốn còn lại, 0 giữ chỗ -> 3 khả dụng (low stock 1..5), giá vốn NULL (chưa xác định)
        InventoryLot::query()->create([
            'lot_code' => 'LOT-CW-B1',
            'book_edition_id' => $editionB->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::ManualReceipt,
            'unit_cost_vnd' => null,
            'original_quantity' => 3,
            'remaining_quantity' => 3,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(45),
        ]);

        // Lô tại Chi nhánh bán lẻ (KHÔNG được cộng vào tồn vật lý CENTRAL_WH!)
        $retailLot = InventoryLot::query()->create([
            'lot_code' => 'LOT-BR-C1',
            'book_edition_id' => $editionC->id,
            'branch_id' => $this->retailBranch->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 60000,
            'original_quantity' => 50,
            'remaining_quantity' => 50,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(100),
        ]);

        // Đơn PO đang mở về CENTRAL_WH (KHÔNG được cộng vào tồn vật lý!)
        $supplier = Supplier::query()->create([
            'code' => 'NCC_TEST_01',
            'name' => 'Nhà cung cấp Thử nghiệm',
            'status' => SupplierStatus::Active,
        ]);

        $po = PurchaseOrder::query()->create([
            'po_code' => 'PO-CW-001',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => PurchaseOrderStatus::PartiallyReceived,
            'expected_delivery_date' => now()->subDays(2)->toDateString(),
            'created_by' => $this->superAdmin->id,
        ]);

        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'book_edition_id' => $editionA->id,
            'book_title_snapshot' => 'Sách A - Tồn dồi dào',
            'edition_label_snapshot' => 'Bìa mềm',
            'sku_snapshot' => 'SKU-CW-A',
            'ordered_quantity' => 30,
            'received_quantity' => 12,
            'unit_cost_vnd' => 45000,
            'line_total_vnd' => 1350000,
        ]);

        // Điều chuyển chờ xuất từ CENTRAL_WH (approved, 7 cuốn)
        $approvedTransfer = StockTransfer::query()->create([
            'transfer_code' => 'TR-OUT-APP-01',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->retailBranch->id,
            'status' => StockTransferStatus::Approved,
            'created_by' => $this->superAdmin->id,
        ]);
        StockTransferItem::query()->create([
            'stock_transfer_id' => $approvedTransfer->id,
            'book_edition_id' => $editionA->id,
            'requested_quantity' => 7,
        ]);

        // Điều chuyển đang vận chuyển xuất từ CENTRAL_WH (in_transit, 6 cuốn chưa nhận)
        $inTransitOut = StockTransfer::query()->create([
            'transfer_code' => 'TR-OUT-TR-01',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->retailBranch->id,
            'status' => StockTransferStatus::InTransit,
            'created_by' => $this->superAdmin->id,
        ]);
        $outItem = StockTransferItem::query()->create([
            'stock_transfer_id' => $inTransitOut->id,
            'book_edition_id' => $editionA->id,
            'requested_quantity' => 6,
            'dispatched_quantity' => 6,
        ]);
        StockTransferLotAllocation::query()->create([
            'stock_transfer_id' => $inTransitOut->id,
            'stock_transfer_item_id' => $outItem->id,
            'source_lot_id' => $lotA->id,
            'book_edition_id' => $editionA->id,
            'quantity' => 6,
            'received_quantity' => 0,
            'unit_cost_vnd' => 50000,
            'acquired_at' => $lotA->acquired_at,
        ]);

        // Điều chuyển đang vận chuyển về CENTRAL_WH (in_transit, 4 cuốn chưa nhận)
        $inTransitIn = StockTransfer::query()->create([
            'transfer_code' => 'TR-IN-TR-01',
            'source_branch_id' => $this->retailBranch->id,
            'destination_branch_id' => $this->centralWarehouse->id,
            'status' => StockTransferStatus::InTransit,
            'created_by' => $this->superAdmin->id,
        ]);
        $inItem = StockTransferItem::query()->create([
            'stock_transfer_id' => $inTransitIn->id,
            'book_edition_id' => $editionC->id,
            'requested_quantity' => 4,
            'dispatched_quantity' => 4,
        ]);
        StockTransferLotAllocation::query()->create([
            'stock_transfer_id' => $inTransitIn->id,
            'stock_transfer_item_id' => $inItem->id,
            'source_lot_id' => $retailLot->id,
            'book_edition_id' => $editionC->id,
            'quantity' => 4,
            'received_quantity' => 0,
            'unit_cost_vnd' => 60000,
            'acquired_at' => $retailLot->acquired_at,
        ]);

        $service = app(CentralWarehouseDashboardService::class);
        $kpis = $service->getInventoryKpis($this->centralWarehouse);

        $this->assertSame(23, $kpis['on_hand_units']); // 20 + 3 (KHÔNG tính 50 của chi nhánh, KHÔNG tính 18 PO, KHÔNG tính 4 in-transit)
        $this->assertSame(4, $kpis['reserved_units']);
        $this->assertSame(19, $kpis['available_units']); // 16 + 3
        $this->assertSame(2, $kpis['distinct_editions_in_stock']); // A & B
        $this->assertSame(3, $kpis['active_physical_editions_count']);
        $this->assertSame(1, $kpis['low_stock_editions_count']); // B (3 cuốn)
        $this->assertSame(1, $kpis['out_of_stock_editions_count']); // C (0 cuốn tại CENTRAL_WH dù có 50 tại chi nhánh)
        $this->assertSame(1000000, $kpis['known_inventory_value_vnd']); // 20 * 50.000
        $this->assertSame(3, $kpis['unknown_cost_units']); // 3 cuốn của B chưa xác định giá vốn
        $this->assertSame(18, $kpis['expected_inbound_procurement_units']); // 30 - 12
        $this->assertSame(7, $kpis['pending_outbound_transfer_units']);
        $this->assertSame(6, $kpis['in_transit_outbound_units']);
        $this->assertSame(4, $kpis['in_transit_inbound_units']);

        // Kiểm tra tuổi lô FIFO tại CENTRAL_WH
        $aging = $service->getFifoAgingSummary($this->centralWarehouse);
        $this->assertSame(23, $aging['total_units']);
        $bucketsByKey = collect($aging['buckets'])->keyBy('key');
        $this->assertSame(20, $bucketsByKey['0_30']['units']);
        $this->assertSame(3, $bucketsByKey['31_90']['units']);
        $this->assertSame(3, $bucketsByKey['31_90']['unknown_cost_units']);
        $this->assertSame(0, $bucketsByKey['over_90']['units']);

        // Kiểm tra giao diện render đầy đủ cho Super Admin
        $response = $this->actingAs($this->superAdmin)->get(route('admin.central-warehouse.show'));
        $response->assertOk()
            ->assertSeeText('Kho Trung tâm Book_Store')
            ->assertSeeText('CENTRAL_WH')
            ->assertSeeText('Công việc cần xử lý')
            ->assertSeeText('So sánh tồn kho toàn mạng lưới')
            ->assertSeeText('Phân tích tuổi lô FIFO tại Kho trung tâm')
            ->assertSeeText('1.000.000')
            ->assertSeeText('chưa xác định giá vốn')
            ->assertSeeText('PO-CW-001')
            ->assertSeeText('TR-OUT-APP-01')
            ->assertSeeText('LOT-CW-A1')
            ->assertSeeText('Bất biến nghiệp vụ Kho trung tâm')
            ->assertDontSee('<style>', false)
            ->assertDontSee('<script>', false)
            ->assertDontSee('href="#"', false)
            ->assertDontSee('bs-ad-btn-primary', false);

        // Xác nhận trực tiếp tệp Blade Kho trung tâm không chứa bs-ad-btn* hay chỉ thị Alpine
        $bladeSource = (string) file_get_contents(resource_path('views/admin/central-warehouse/show.blade.php'));
        $this->assertStringNotContainsString('bs-ad-btn', $bladeSource);
        $this->assertStringNotContainsString('x-data', $bladeSource);
        $this->assertStringNotContainsString('x-show', $bladeSource);
        $this->assertStringNotContainsString('@click', $bladeSource);
        $this->assertStringNotContainsString('<style', $bladeSource);
        $this->assertStringNotContainsString('<script', $bladeSource);
    }

    public function test_movement_analytics_separates_movement_types_honestly(): void
    {
        $edition = $this->createPrintedEdition('Sách Biến Động', 'SKU-CW-MV', 100);

        $insertMovement = function (InventoryMovementType $type, int $delta, ?string $refType, int $daysAgo) use ($edition): void {
            $movement = new InventoryMovement([
                'book_edition_id' => $edition->id,
                'movement_type' => $type,
                'quantity_delta' => $delta,
                'stock_before' => 0,
                'stock_after' => max(0, $delta),
                'reason' => 'Test movement',
                'occurred_at' => now()->subDays($daysAgo),
            ]);
            $movement->setAttribute('branch_id', $this->centralWarehouse->id);
            $movement->setAttribute('reference_type', $refType);
            $movement->save();
        };

        $insertMovement(InventoryMovementType::ManualReceipt, 15, 'goods_receipt', 1);
        $insertMovement(InventoryMovementType::ManualReceipt, 5, 'stock_transfer_receive', 2);
        $insertMovement(InventoryMovementType::ManualIssue, -8, 'stock_transfer_dispatch', 1);
        $insertMovement(InventoryMovementType::OrderDeduction, -3, 'order', 0);
        $insertMovement(InventoryMovementType::OrderCancellationRestore, 2, 'order', 0);
        // Biến động cũ 15 ngày trước -> chỉ xuất hiện trong 30 ngày, không xuất hiện trong 7 ngày
        $insertMovement(InventoryMovementType::ManualReceipt, 40, 'goods_receipt', 15);

        $service = app(CentralWarehouseDashboardService::class);
        $m7 = $service->getMovementAnalytics($this->centralWarehouse, 7);
        $m30 = $service->getMovementAnalytics($this->centralWarehouse, 30);

        $this->assertSame(15, $m7['totals']['procurement_receipt']);
        $this->assertSame(5, $m7['totals']['transfer_receipt']);
        $this->assertSame(2, $m7['totals']['order_return']);
        $this->assertSame(8, $m7['totals']['transfer_dispatch']);
        $this->assertSame(3, $m7['totals']['order_deduction']);
        $this->assertSame(22, $m7['totals']['inbound']);
        $this->assertSame(11, $m7['totals']['outbound']);

        $this->assertSame(55, $m30['totals']['procurement_receipt']);
        $this->assertSame(62, $m30['totals']['inbound']);
    }

    public function test_independent_seven_row_pagination_preserves_other_table_parameters(): void
    {
        // Tạo 10 phiên bản sách in để bảng Tồn kho hiện tại có 2 trang (7 + 3)
        for ($i = 1; $i <= 10; $i++) {
            $ed = $this->createPrintedEdition("Sách Phân Trang #{$i}", sprintf('SKU-PG-%02d', $i), 10);
            InventoryLot::query()->create([
                'lot_code' => sprintf('LOT-PG-%02d', $i),
                'book_edition_id' => $ed->id,
                'branch_id' => $this->centralWarehouse->id,
                'origin_type' => InventoryLotOrigin::Procurement,
                'unit_cost_vnd' => 40000,
                'original_quantity' => 10,
                'remaining_quantity' => 10,
                'reserved_quantity' => 0,
                'acquired_at' => now()->subDays(12 - $i),
            ]);
        }

        $service = app(CentralWarehouseDashboardService::class);
        $stockPage1 = $service->paginateCentralStock($this->centralWarehouse, ['search' => '', 'status' => 'all']);
        $lotPage1 = $service->paginateFifoLots($this->centralWarehouse, ['search' => '', 'origin' => '', 'status' => 'active']);

        $this->assertSame(7, $stockPage1->perPage());
        $this->assertSame(10, $stockPage1->total());
        $this->assertSame(7, $lotPage1->perPage());
        $this->assertSame(10, $lotPage1->total());

        // Chuyển sang trang 2 của bảng Tồn kho đồng thời giữ tham số cw_lot_page=2
        $response = $this->actingAs($this->superAdmin)
            ->get(route('admin.central-warehouse.show', [
                'tab' => 'stock',
                'cw_stock_page' => 2,
                'cw_lot_page' => 2,
            ]));

        $response->assertOk()
            ->assertSeeText('Hiển thị 8 – 10 / 10 phiên bản')
            ->assertSeeText('Hiển thị 8 – 10 / 10 lô');
    }

    public function test_warehouse_manager_sees_operational_dashboard_without_network_retail_or_audit_logs(): void
    {
        $warehouseManagerRole = Role::query()->where('code', 'warehouse_manager')->firstOrFail();
        $manager = User::factory()->staffActive()->create();
        StaffProfile::factory()->activated()->create(['user_id' => $manager->id]);

        BranchAssignment::query()->create([
            'user_id' => $manager->id,
            'branch_id' => $this->centralWarehouse->id,
            'is_primary' => true,
            'status' => BranchAssignmentStatus::Active,
            'assigned_at' => now(),
        ]);

        BranchRoleAssignment::query()->create([
            'user_id' => $manager->id,
            'branch_id' => $this->centralWarehouse->id,
            'role_id' => $warehouseManagerRole->id,
            'role_scope' => RoleScope::Branch->value,
            'assigned_at' => now(),
        ]);

        $response = $this->actingAs($manager)->get(route('admin.central-warehouse.show'));
        $response->assertOk()
            ->assertSeeText('CENTRAL_WH')
            ->assertSeeText('Cơ cấu tồn kho Kho trung tâm')
            ->assertDontSeeText('So sánh tồn kho toàn mạng lưới')
            ->assertDontSeeText('Chi nhánh Hà Nội Test')
            ->assertDontSeeText('Nhật ký hoạt động')
            ->assertDontSeeText('Xem danh sách chi nhánh bán lẻ');

        // Super Admin vẫn giữ đầy đủ bất biến chỉ đọc, nút xem chi nhánh bán lẻ và ngăn kéo nhật ký kiểm toán
        $superResponse = $this->actingAs($this->superAdmin)->get(route('admin.central-warehouse.show'));
        $superResponse->assertOk()
            ->assertSeeText('Xem danh sách chi nhánh bán lẻ')
            ->assertSeeText('Nhật ký hoạt động gần đây')
            ->assertSee('id="audit-detail-drawer"', false)
            ->assertSeeText('Bất biến nghiệp vụ Kho trung tâm')
            ->assertDontSeeText('Cập nhật thông tin chi nhánh')
            ->assertDontSeeText('Ngừng hoạt động chi nhánh');

        // Branch Admin chi nhánh bán lẻ bị từ chối 403 khi truy cập Kho trung tâm
        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        $branchAdmin = User::factory()->staffActive()->create();
        StaffProfile::factory()->activated()->create(['user_id' => $branchAdmin->id]);
        BranchAssignment::query()->create([
            'user_id' => $branchAdmin->id,
            'branch_id' => $this->retailBranch->id,
            'is_primary' => true,
            'status' => BranchAssignmentStatus::Active,
            'assigned_at' => now(),
        ]);
        BranchRoleAssignment::query()->create([
            'user_id' => $branchAdmin->id,
            'branch_id' => $this->retailBranch->id,
            'role_id' => $branchAdminRole->id,
            'role_scope' => RoleScope::Branch->value,
            'assigned_at' => now(),
        ]);

        $this->actingAs($branchAdmin)
            ->get(route('admin.central-warehouse.show'))
            ->assertForbidden();
    }

    private function createPrintedEdition(string $title, string $sku, int $fakeProjectionStock): BookEdition
    {
        $book = Book::query()->create([
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(6)),
            'status' => 'published',
        ]);

        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => $sku,
            'price_vnd' => 120000,
            'status' => EditionStatus::Active,
            'stock_quantity' => $fakeProjectionStock,
        ]);
    }

    private function createEffectiveSuperAdmin(): User
    {
        $passphrase = 'Init!'.Str::random(10).'9aZ';
        $bootstrapped = app(BootstrapSuperAdminAction::class)->execute(
            'Quản trị viên Kho Trung Tâm',
            'superadmin.cw.dashboard@example.com',
            $passphrase,
            $passphrase,
        );

        $newPassphrase = 'Final!'.Str::random(10).'8bY';
        app(CompleteMandatoryPasswordChangeAction::class)->execute(
            $bootstrapped,
            $newPassphrase,
            $newPassphrase,
        );

        return $bootstrapped->fresh() ?? $bootstrapped;
    }
}
