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
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Orders\OrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InventoryFulfillmentAndTransferGridTest extends TestCase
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

    public function test_warehouse_inventory_surfaces_recently_received_stock_on_page_1_and_keeps_zero_stock_branch_editions_visible(): void
    {
        // Tạo 10 phiên bản hết hàng cũ hơn
        for ($i = 1; $i <= 10; $i++) {
            $ed = $this->createPrintedEdition(sprintf('Sách Hết Hàng %02d', $i), 90_000, 0);
            BookEdition::query()->where('id', $ed->id)->update(['updated_at' => now()->subDays(5)]);
        }

        // Tạo phiên bản mới nhập 100 cuốn tại Kho trung tâm
        $receivedEdition = $this->createPrintedEdition('Sách Vừa Nhập Kho 100 Cuốn', 150_000, 0);
        app(WarehouseInventoryService::class)->createLot([
            'lot_code' => 'LOT-NEW-100',
            'book_edition_id' => $receivedEdition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80_000,
            'original_quantity' => 100,
            'remaining_quantity' => 100,
            'acquired_at' => now(),
        ]);

        // Trang 1 mặc định (sort=updated_desc) phải hiển thị ngay sách vừa nhập 100 cuốn
        $page1 = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index'));
        $page1->assertOk();
        $page1->assertSee('Sách Vừa Nhập Kho 100 Cuốn');

        // Khi lọc theo Chi nhánh A (chưa có lô nào của sách 100 cuốn) + stock_status=out_of_stock:
        // sách 100 cuốn (còn hàng toàn hệ thống nhưng 0 tại Chi nhánh A) VẪN phải xuất hiện là hết hàng tại Chi nhánh A!
        $branchAOutOfStock = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index', [
            'branch_id' => $this->branchA->id,
            'stock_status' => 'out_of_stock',
            'search' => 'Sách Vừa Nhập Kho 100 Cuốn',
        ]));
        $branchAOutOfStock->assertOk();
        $branchAOutOfStock->assertSee('Sách Vừa Nhập Kho 100 Cuốn');
        $branchAOutOfStock->assertSee('Hết hàng (0)');

        // Kiểm tra lot_sort=newest đưa lô mới nhất lên trang 1
        for ($j = 1; $j <= 8; $j++) {
            InventoryLot::query()->create([
                'lot_code' => sprintf('LOT-OLD-%02d', $j),
                'book_edition_id' => $receivedEdition->id,
                'branch_id' => $this->centralWarehouse->id,
                'origin_type' => InventoryLotOrigin::Procurement,
                'unit_cost_vnd' => 70_000,
                'original_quantity' => 5,
                'remaining_quantity' => 5,
                'reserved_quantity' => 0,
                'acquired_at' => now()->subDays(20 - $j),
            ]);
        }

        $newestLots = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index', [
            'lot_sort' => 'newest',
        ]));
        $newestLots->assertOk();
        $newestLots->assertSee('LOT-NEW-100');
    }

    public function test_deterministic_home_delivery_allocation_ranks_by_workload_stock_and_id_and_displays_reason_on_order_detail(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $orderService = app(OrderService::class);
        $customer = $this->createCustomer('alloc-cust@example.com');

        $inactiveBranch = $this->createBranch('BR-INACTIVE', 'Chi nhánh Ngừng Hoạt Động', BranchType::RetailBranch, BranchStatus::Inactive);
        $edition = $this->createPrintedEdition('Nhà Giả Kim Bản Đặc Biệt', 120_000, 0);

        // Chi nhánh ngừng hoạt động và Kho trung tâm có nhiều tồn nhưng phải bị loại khỏi quy kết chi nhánh bán lẻ
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $inactiveBranch->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 50,
            'acquired_at' => now()->subDays(5),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 100,
            'acquired_at' => now()->subDays(4),
        ]);

        // Branch A có 10 cuốn, Branch B có 10 cuốn
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 10,
            'acquired_at' => now()->subDays(3),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchB->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 10,
            'acquired_at' => now()->subDays(2),
        ]);

        // Tạo 2 đơn hàng đang mở tại Branch A -> Branch B có tải đơn thấp hơn (0 vs 2)
        for ($k = 1; $k <= 2; $k++) {
            Order::query()->forceCreate([
                'order_code' => 'BS-OPEN-A-00'.$k,
                'user_id' => $customer->id,
                'status' => OrderStatus::Processing->value,
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'fulfillment_branch_id' => $this->branchA->id,
                'payment_method' => PaymentMethod::Cod->value,
                'payment_status' => PaymentStatus::Unpaid->value,
                'subtotal_vnd' => 120_000,
                'shipping_fee_vnd' => 0,
                'discount_vnd' => 0,
                'grand_total_vnd' => 120_000,
                'recipient_name' => 'Khách A',
                'recipient_phone' => '090111111'.$k,
                'shipping_address' => '123 Lê Lợi',
                'placed_at' => now()->subHour(),
            ]);
        }

        $order = $orderService->placeOrder(
            customer: $customer,
            validatedCartLines: [['book_edition_id' => $edition->id, 'quantity' => 2]],
            checkoutData: [
                'recipient_name' => 'Trần Văn B',
                'recipient_phone' => '0909888777',
                'recipient_email' => $customer->email,
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => '45 Hàng Bài, Hoàn Kiếm, Hà Nội',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => 'det-alloc-workload-1',
            ],
        );

        // Phải chọn Branch B (tải đơn đang mở thấp hơn Branch A)
        $this->assertSame($this->branchB->id, (int) $order->fulfillment_branch_id);

        $audit = AuditLog::query()
            ->where('subject_type', Order::class)
            ->where('subject_id', $order->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($this->branchB->id, (int) ($audit->new_values['fulfillment_branch_id'] ?? 0));
        $this->assertNotEmpty($audit->new_values['allocation_reason'] ?? null);

        // Trang chi tiết đơn hàng phải hiển thị rõ chi nhánh phụ trách, kho xuất và lý do phân bổ
        $showRes = $this->actingAs($this->superAdmin)->get(route('admin.orders.show', $order));
        $showRes->assertOk();
        $showRes->assertSee('Phân bổ chi nhánh và thực hiện đơn');
        $showRes->assertSee($this->branchB->name);
        $showRes->assertSee('Phân bổ tự động cho');
    }

    public function test_transfer_inventory_grid_supports_vietnamese_search_avoids_two_leg_double_count_and_preselects_route(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $category = BookCategory::query()->create([
            'name' => 'Kỹ năng sống',
            'slug' => 'ky-nang-song',
        ]);

        $edition = $this->createPrintedEdition('Đắc Nhân Tâm', 95_000, 0, $category);
        $otherEdition = $this->createPrintedEdition('Lập Trình Laravel 12', 180_000, 0);

        // Central WH có 20 cuốn, Branch A có 5 cuốn, Branch B có 2 cuốn
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 50_000,
            'original_quantity' => 20,
            'acquired_at' => now()->subDays(3),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 50_000,
            'original_quantity' => 5,
            'acquired_at' => now()->subDays(2),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchB->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 50_000,
            'original_quantity' => 2,
            'acquired_at' => now()->subDay(),
        ]);

        // Tạo chuỗi điều chuyển 2 chặng: Branch A -> Central WH -> Branch B (3 cuốn)
        $warehouse->createLinkedBranchToBranchTransfer(
            actor: $this->superAdmin,
            sourceRetailBranchId: $this->branchA->id,
            destRetailBranchId: $this->branchB->id,
            items: [['book_edition_id' => $edition->id, 'quantity' => 3]],
            notes: 'Chuyển 2 chặng kiểm tra không đếm trùng',
        );

        // Truy vấn lưới tồn kho với tìm kiếm tiếng Việt KHÔNG dấu ("dac nhan tam"), target_stock=10
        $gridRes = $this->actingAs($this->superAdmin)->getJson(route('admin.transfers.inventory-grid', [
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchB->id,
            'search' => 'dac nhan tam',
            'category_id' => $category->id,
            'target_stock' => 10,
            'low_stock_threshold' => 5,
            'view' => 'grid',
        ]));

        $gridRes->assertOk();
        $gridRes->assertJsonPath('meta.total', 1);
        $gridRes->assertJsonPath('meta.per_page', 12);
        $gridRes->assertJsonPath('items.0.id', $edition->id);
        $gridRes->assertJsonPath('items.0.source_available', 20);
        $gridRes->assertJsonPath('items.0.dest_available', 2);
        // Hai chặng chỉ được đếm ĐÚNG 1 LẦN (3 cuốn) cho điểm nhận cuối cùng Branch B!
        $gridRes->assertJsonPath('items.0.committed_incoming', 3);
        // Q = min(20, max(0, 10 - 2 - 3)) = 5
        $gridRes->assertJsonPath('items.0.suggested_qty', 5);
        $gridRes->assertJsonPath('items.0.dest_status', 'low_stock');

        // Khi Central WH là destination, chặng 1 trung chuyển đi Branch B KHÔNG được tính là incoming của Central WH
        $hubGrid = $this->actingAs($this->superAdmin)->getJson(route('admin.transfers.inventory-grid', [
            'source_branch_id' => $this->branchA->id,
            'destination_branch_id' => $this->centralWarehouse->id,
            'search' => 'Đắc Nhân Tâm',
            'view' => 'table',
        ]));
        $hubGrid->assertOk();
        $hubGrid->assertJsonPath('meta.per_page', 7);
        $hubGrid->assertJsonPath('items.0.committed_incoming', 0);

        // Preselection ?source_branch_id=&destination_branch_id= trên trang tạo phiếu và tổng ban đầu = 0
        $createRes = $this->actingAs($this->superAdmin)->get(route('admin.transfers.create', [
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchB->id,
        ]));
        $createRes->assertOk();
        $createRes->assertViewHas('initialEffectiveSourceId', (string) $this->centralWarehouse->id);
        $createRes->assertViewHas('initialEffectiveDestId', (string) $this->branchB->id);
        $createRes->assertSee('<strong data-transfer-total-units>0</strong>', false);
        $createRes->assertSee('Chọn theo gợi ý bổ sung');

        // Cách ly quyền truy cập chi nhánh trên API lưới tồn kho
        $branchAStaff = $this->createBranchStaff($this->branchA);
        $this->actingAs($branchAStaff)->getJson(route('admin.transfers.inventory-grid', [
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchB->id,
        ]))->assertForbidden();
    }

    public function test_retail_branch_detail_displays_zero_stock_kpis_tabs_and_authorized_replenishment_link(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $edWithStock = $this->createPrintedEdition('Sách Có Tồn Chi Nhánh', 110_000, 0);
        $edZeroAtBranch = $this->createPrintedEdition('Sách Chỉ Có Ở Kho Tổng', 130_000, 0);

        $warehouse->createLot([
            'book_edition_id' => $edWithStock->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 8,
            'remaining_quantity' => 8,
            'reserved_quantity' => 2, // 6 available
            'acquired_at' => now()->subDays(2),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $edZeroAtBranch->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 70_000,
            'original_quantity' => 15,
            'acquired_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($this->superAdmin)->get(route('admin.branches.show', $this->branchA));
        $response->assertOk();
        $response->assertSee('Tổng quan');
        $response->assertSee('Tồn kho');
        $response->assertSee('Bổ sung hàng và điều chuyển');
        $response->assertSee('Nhân sự');
        $response->assertSee('Lịch sử hoạt động');
        $response->assertSee('Bổ sung hàng');
        $response->assertSee('Sách Chỉ Có Ở Kho Tổng');
        $response->assertSee(
            route('admin.transfers.create', [
                'source_branch_id' => $this->centralWarehouse->id,
                'destination_branch_id' => $this->branchA->id,
            ]),
        );

        $summary = $response->viewData('branchInventorySummary');
        $this->assertSame(2, (int) $summary['total_editions_in_scope']);
        $this->assertSame(8, (int) $summary['physical_units']);
        $this->assertSame(6, (int) $summary['available_units']);
        $this->assertSame(2, (int) $summary['reserved_units']);
        $this->assertSame(1, (int) $summary['out_of_stock_editions']);

        // Người chỉ có quyền branches.view (không có quyền điều chuyển) KHÔNG thấy nút Bổ sung hàng
        $viewer = $this->createGlobalStaffWithPermissions(['branches.view'], 'branch_viewer_only');
        $viewerRes = $this->actingAs($viewer)->get(route('admin.branches.show', $this->branchA));
        $viewerRes->assertOk();
        $viewerRes->assertViewHas('canCreateTransfer', false);
        $viewerRes->assertDontSee('destination_branch_id='.$this->branchA->id, false);
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Hệ thống',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $role = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    private function createBranchStaff(Branch $branch): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị Chi nhánh A',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
            'assigned_at' => now(),
        ]);

        $role = Role::query()->where('code', 'branch_admin')->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'role_scope' => RoleScope::Branch,
        ]);

        return $user;
    }

    /**
     * @param  list<string>  $permissionCodes
     */
    private function createGlobalStaffWithPermissions(array $permissionCodes, string $roleCode): User
    {
        $user = User::factory()->create([
            'name' => 'Nhân sự Chỉ Xem',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $role = Role::query()->firstOrCreate(
            ['code' => $roleCode],
            ['name' => 'Vai trò kiểm thử', 'scope' => RoleScope::Global, 'is_system' => false],
        );

        $permIds = Permission::query()->whereIn('code', $permissionCodes)->pluck('id')->all();
        $role->permissions()->sync($permIds);

        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id]);

        return $user;
    }

    private function createCustomer(string $email): User
    {
        return User::factory()->create([
            'name' => 'Khách hàng Kiểm thử',
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);
    }

    private function createBranch(
        string $code,
        string $name,
        BranchType $type,
        BranchStatus $status = BranchStatus::Active,
    ): Branch {
        return Branch::query()->create([
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'status' => $status,
            'address' => 'TP. Hồ Chí Minh',
            'phone' => '02812345678',
        ]);
    }

    private function createPrintedEdition(
        string $title,
        int $priceVnd,
        int $initialStock,
        ?BookCategory $category = null,
    ): BookEdition {
        $book = Book::query()->create([
            'title' => $title,
            'slug' => str($title)->slug().'-'.uniqid(),
            'status' => BookStatus::Published,
            'published_at' => now(),
        ]);

        if ($category !== null) {
            $book->categories()->attach($category->id);
        }

        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-'.strtoupper(uniqid()),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $initialStock,
            'status' => EditionStatus::Active,
        ]);
    }
}
