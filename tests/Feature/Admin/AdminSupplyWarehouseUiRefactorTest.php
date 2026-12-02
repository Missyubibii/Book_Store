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
use App\Enums\StaffAccessStatus;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kiểm thử hồi quy UI/UX và tích hợp backend cho 4 phân hệ Quản trị đã tái cấu trúc:
 * - Nhà cung cấp (Modal tạo mới, bảng toàn chiều rộng, giữ input & mở lại modal khi validation lỗi).
 * - Đơn đặt mua hàng / Thu mua (KPI thực tế, nút "Tạo đơn nhập hàng", biểu mẫu đa dòng bảo toàn old()).
 * - Điều chuyển tồn kho nội bộ (MỘT biểu mẫu hợp nhất, 1 chặng / 2 chặng qua Kho trung tâm, đa dòng sách).
 * - Quản lý kho hàng & Lô FIFO (phân trang độc lập 7 dòng/trang `stock_page` & `lot_page`, không `&amp;`, cách ly chi nhánh).
 */
class AdminSupplyWarehouseUiRefactorTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private Branch $branchA;

    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->superAdmin = $this->createSuperAdmin();
        $this->centralWarehouse = $this->createBranch('WH-CENTRAL', 'Kho trung tâm Book_Store', BranchType::CentralWarehouse);
        $this->branchA = $this->createBranch('BR-HCM-01', 'Chi nhánh Quận 1', BranchType::RetailBranch);
        $this->branchB = $this->createBranch('BR-HN-01', 'Chi nhánh Hoàn Kiếm', BranchType::RetailBranch);
    }

    public function test_suppliers_index_hides_creation_modal_by_default_and_opens_on_create_route_or_validation_error(): void
    {
        $indexResponse = $this->actingAs($this->superAdmin)->get(route('admin.suppliers.index'));
        $indexResponse->assertOk();
        $indexResponse->assertSee('data-ui-modal-open="create-supplier-modal"', false);
        $indexResponse->assertSee('id="create-supplier-modal"', false);
        $indexResponse->assertDontSee('id="create-supplier-card"', false);
        $indexResponse->assertDontSee('bs-ad-btn-primary', false);
        $indexResponse->assertSee('class="bs-ui-modal-backdrop bs-hidden"', false);

        $createRouteResponse = $this->actingAs($this->superAdmin)->get(route('admin.suppliers.create'));
        $createRouteResponse->assertOk();
        $createRouteResponse->assertSee('aria-hidden="false"', false);

        $invalidPost = $this->actingAs($this->superAdmin)
            ->from(route('admin.suppliers.index'))
            ->post(route('admin.suppliers.store'), [
                'code' => 'SUP-TEST-ERR',
                'name' => '',
                'contact_email' => 'not-an-email',
            ]);

        $invalidPost->assertRedirect(route('admin.suppliers.index'));
        $invalidPost->assertSessionHasErrors(['name', 'contact_email']);

        $reopenedResponse = $this->actingAs($this->superAdmin)
            ->withSession(session()->all())
            ->get(route('admin.suppliers.index'));
        $reopenedResponse->assertOk();
        $reopenedResponse->assertSee('aria-hidden="false"', false);
        $reopenedResponse->assertSee('SUP-TEST-ERR');
        $reopenedResponse->assertSee('not-an-email');

        $validPost = $this->actingAs($this->superAdmin)->post(route('admin.suppliers.store'), [
            'code' => 'SUP-NEW-01',
            'name' => 'Công ty Phát hành Sách UI Mới',
            'contact_email' => 'ui-new@example.com',
        ]);

        $supplier = Supplier::query()->where('code', 'SUP-NEW-01')->first();
        $this->assertNotNull($supplier);
        $validPost->assertRedirect(route('admin.suppliers.show', $supplier));
    }

    public function test_procurement_index_displays_kpis_and_create_page_supports_multiline_po_with_old_input_preservation(): void
    {
        $supplier = Supplier::query()->create([
            'code' => 'NCC-UI-01',
            'name' => 'Nhà cung cấp Nhập hàng Test',
            'status' => SupplierStatus::Active,
        ]);

        $edition1 = $this->createPrintedEdition('Sách Thu Mua Một', 110_000, 0);
        $edition2 = $this->createPrintedEdition('Sách Thu Mua Hai', 140_000, 0);

        $poIndex = $this->actingAs($this->superAdmin)->get(route('admin.procurement.index'));
        $poIndex->assertOk();
        $poIndex->assertSee('Tạo đơn nhập hàng');
        $poIndex->assertSee('Tổng đơn đặt mua');
        $poIndex->assertSee('Chờ NCC xác nhận');
        $poIndex->assertDontSee('bs-ad-btn', false);

        $poCreate = $this->actingAs($this->superAdmin)->get(route('admin.procurement.create'));
        $poCreate->assertOk();
        $poCreate->assertSee('data-po-form', false);
        $poCreate->assertSee('id="po-item-row-template"', false);
        $poCreate->assertSee('name="items[0][book_edition_id]"', false);
        $poCreate->assertSee('data-po-add-row', false);
        $poCreate->assertSee('id="admin-state-confirm-modal"', false);
        $poCreate->assertDontSee('x-data="adminPurchaseOrderForm', false);
        $poCreate->assertDontSee('x-for=', false);
        $poCreate->assertDontSee('x-cloak', false);
        $poCreate->assertSee('Tổng tiền chỉ mang tính tham khảo trên trình duyệt');

        // Validation failure preserves submitted lines
        $invalidPo = $this->actingAs($this->superAdmin)
            ->from(route('admin.procurement.create'))
            ->post(route('admin.procurement.store'), [
                'supplier_id' => '',
                'items' => [
                    ['book_edition_id' => $edition1->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 60_000],
                    ['book_edition_id' => $edition2->id, 'ordered_quantity' => 3, 'unit_cost_vnd' => 75_000],
                ],
            ]);
        $invalidPo->assertRedirect(route('admin.procurement.create'));
        $invalidPo->assertSessionHasErrors(['supplier_id']);

        $poAfterError = $this->actingAs($this->superAdmin)
            ->withSession(session()->all())
            ->get(route('admin.procurement.create'));
        $poAfterError->assertOk();
        $poAfterError->assertSee((string) $edition2->id, false);
        $poAfterError->assertSee('75000', false);

        // Valid multi-line creation succeeds
        $validPo = $this->actingAs($this->superAdmin)->post(route('admin.procurement.store'), [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'notes' => 'Đơn kiểm thử UI đa dòng',
            'items' => [
                ['book_edition_id' => $edition1->id, 'ordered_quantity' => 4, 'unit_cost_vnd' => 60_000],
                ['book_edition_id' => $edition2->id, 'ordered_quantity' => 2, 'unit_cost_vnd' => 75_000],
            ],
        ]);

        $po = PurchaseOrder::query()->where('supplier_id', $supplier->id)->first();
        $this->assertNotNull($po);
        $this->assertSame(390_000, (int) $po->total_amount_vnd);
        $this->assertSame(2, $po->items()->count());
        $validPo->assertRedirect(route('admin.procurement.show', $po));
    }

    public function test_transfer_create_renders_single_unified_form_and_submits_multiline_single_and_two_leg_transfers(): void
    {
        $edition1 = $this->createPrintedEdition('Sách Điều Chuyển A', 100_000, 10);
        $edition2 = $this->createPrintedEdition('Sách Điều Chuyển B', 120_000, 8);

        InventoryLot::query()->create([
            'lot_code' => 'LOT-TR-WH-1',
            'book_edition_id' => $edition1->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::ManualReceipt,
            'unit_cost_vnd' => 50_000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 3, // 7 available
            'acquired_at' => now()->subDay(),
        ]);

        InventoryLot::query()->create([
            'lot_code' => 'LOT-TR-WH-2',
            'book_edition_id' => $edition2->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::ManualReceipt,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 8,
            'remaining_quantity' => 8,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDay(),
        ]);

        InventoryLot::query()->create([
            'lot_code' => 'LOT-TR-BR1',
            'book_edition_id' => $edition1->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 50_000,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subHours(12),
        ]);

        $createView = $this->actingAs($this->superAdmin)->get(route('admin.transfers.create'));
        $createView->assertOk();
        $createView->assertSee('data-transfer-create-page', false);
        $createView->assertSee('data-transfer-form', false);
        $createView->assertSee('data-transfer-config', false);
        $createView->assertSee('Điều chuyển một chặng');
        $createView->assertSee('Điều chuyển liên chi nhánh');
        $createView->assertSee('data-endpoint-card="source"', false);
        $createView->assertSee('data-endpoint-card="dest"', false);
        $createView->assertSee('data-transfer-swap', false);
        $createView->assertSee('title="Đảo chiều điều chuyển"', false);
        $createView->assertSee('name="items[0][book_edition_id]"', false);
        $createView->assertSee('name="items[0][quantity]"', false);
        $createView->assertSee('Tồn khả dụng: 7 cuốn');
        $createView->assertSee('Tồn khả dụng: 8 cuốn');
        $createView->assertSee('Thêm dòng sách');
        $createView->assertDontSee('id="two-leg-heading"', false);
        $createView->assertDontSee('Hướng điều chuyển');
        $createView->assertDontSee('x-cloak', false);

        // Exactly one unified transfer creation form on the page
        $html = $createView->getContent();
        $this->assertSame(1, substr_count($html, 'data-transfer-form'));
        $this->assertSame(1, substr_count($html, 'name="source_branch_id"'));
        $this->assertSame(1, substr_count($html, 'name="destination_branch_id"'));

        // Validation failure preserves transfer_mode, endpoints, and submitted item lines
        $invalidTwoLeg = $this->actingAs($this->superAdmin)
            ->from(route('admin.transfers.create'))
            ->post(route('admin.transfers.store-branch-to-branch'), [
                'transfer_mode' => 'two_leg',
                'source_branch_id' => $this->branchA->id,
                'destination_branch_id' => $this->branchA->id, // invalid: same branch
                'items' => [
                    ['book_edition_id' => $edition1->id, 'quantity' => 3],
                ],
            ]);
        $invalidTwoLeg->assertRedirect(route('admin.transfers.create'));
        $invalidTwoLeg->assertSessionHasErrors(['destination_branch_id']);

        $reloadedCreate = $this->actingAs($this->superAdmin)
            ->withSession(session()->all())
            ->get(route('admin.transfers.create'));
        $reloadedCreate->assertOk();
        $reloadedCreate->assertSee('value="two_leg"', false);
        $reloadedCreate->assertSee('value="3"', false);

        // Single-leg multi-line transfer succeeds atomically
        $singleResponse = $this->actingAs($this->superAdmin)->post(route('admin.transfers.store'), [
            'transfer_mode' => 'single',
            'transfer_direction' => 'central_to_branch',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'notes' => 'Điều chuyển một chặng đa dòng',
            'items' => [
                ['book_edition_id' => $edition1->id, 'quantity' => 3],
                ['book_edition_id' => $edition2->id, 'quantity' => 2],
            ],
        ]);
        $transfer1 = StockTransfer::query()->where('notes', 'Điều chuyển một chặng đa dòng')->first();
        $this->assertNotNull($transfer1);
        $this->assertSame(2, $transfer1->items()->count());
        $singleResponse->assertRedirect(route('admin.transfers.show', $transfer1));

        // Two-leg branch-to-branch creates linked transfers through Central Warehouse
        $twoLegResponse = $this->actingAs($this->superAdmin)->post(route('admin.transfers.store-branch-to-branch'), [
            'transfer_mode' => 'two_leg',
            'source_branch_id' => $this->branchA->id,
            'destination_branch_id' => $this->branchB->id,
            'notes' => 'Điều chuyển liên chi nhánh qua kho tổng',
            'items' => [
                ['book_edition_id' => $edition1->id, 'quantity' => 2],
            ],
        ]);

        $leg1 = StockTransfer::query()
            ->where('notes', 'like', '%Điều chuyển liên chi nhánh qua kho tổng%')
            ->orderBy('id')
            ->first();
        $this->assertNotNull($leg1);
        $this->assertSame((int) $this->branchA->id, (int) $leg1->source_branch_id);
        $this->assertSame((int) $this->centralWarehouse->id, (int) $leg1->destination_branch_id);
        $leg2 = StockTransfer::query()->where('parent_transfer_id', $leg1->id)->first();
        $this->assertNotNull($leg2);
        $this->assertSame((int) $this->centralWarehouse->id, (int) $leg2->source_branch_id);
        $this->assertSame((int) $this->branchB->id, (int) $leg2->destination_branch_id);
        $twoLegResponse->assertRedirect(route('admin.transfers.show', $leg1));

        // Direct retail-to-retail on store() remains strictly rejected
        $directReject = $this->actingAs($this->superAdmin)
            ->from(route('admin.transfers.create'))
            ->post(route('admin.transfers.store'), [
                'source_branch_id' => $this->branchA->id,
                'destination_branch_id' => $this->branchB->id,
                'items' => [
                    ['book_edition_id' => $edition1->id, 'quantity' => 1],
                ],
            ]);
        $directReject->assertRedirect(route('admin.transfers.create'));
        $directReject->assertSessionHas('error');

        // Also check transfers index and show have no literal &amp;amp; in headings, no invalid <tbody><thead>, and wire global confirmation modal
        $transferShow = $this->actingAs($this->superAdmin)->get(route('admin.transfers.show', $leg1));
        $transferShow->assertOk();
        $transferShow->assertSee('id="admin-state-confirm-modal"', false);
        $transferShow->assertSee('data-confirm-state', false);
        $transferShow->assertDontSee('return confirm(', false);
        $transferShow->assertDontSee('&amp;amp;', false);
        $transferShow->assertDontSee('<tbody><thead>', false);
    }

    public function test_transfer_create_disables_inter_branch_mode_when_fewer_than_two_eligible_retail_branches(): void
    {
        $branchAStaff = $this->createBranchStaff($this->branchA);

        $response = $this->actingAs($branchAStaff)->get(route('admin.transfers.create'));
        $response->assertOk();
        $response->assertViewHas('canUseTwoLeg', false);
        $response->assertViewHas('retailBranches', fn ($branches): bool => $branches->count() === 1 && (int) $branches->first()->id === (int) $this->branchA->id);
        $response->assertSee('Cần tối thiểu 2 chi nhánh bán lẻ đang hoạt động thuộc quyền quản lý');
    }

    public function test_warehouse_index_paginates_stock_and_fifo_lots_independently_at_7_per_page_and_enforces_branch_scope(): void
    {
        $editions = [];
        for ($i = 1; $i <= 9; $i++) {
            $ed = $this->createPrintedEdition(sprintf('Sách Kho %02d', $i), 100_000 + ($i * 1000), 10);
            $editions[] = $ed;

            InventoryLot::query()->create([
                'lot_code' => sprintf('LOT-FIFO-%02d', $i),
                'book_edition_id' => $ed->id,
                'branch_id' => $i <= 7 ? $this->centralWarehouse->id : $this->branchA->id,
                'origin_type' => $i === 1 ? InventoryLotOrigin::OpeningBalanceUnallocated : InventoryLotOrigin::Procurement,
                'unit_cost_vnd' => $i === 1 ? null : (50_000 + $i * 1000),
                'original_quantity' => 10,
                'remaining_quantity' => 10,
                'reserved_quantity' => $i === 2 ? 4 : 0,
                'acquired_at' => now()->subDays(20 - $i),
            ]);
        }

        // Page 1 shows strictly 7 stock rows and 7 FIFO lot rows, natural title without double escaping
        $page1 = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index'));
        $page1->assertOk();
        $page1->assertSee('Phân bổ tồn kho theo địa điểm và lô FIFO');
        $page1->assertDontSee('&amp;amp;', false);
        $page1->assertDontSee('<tbody><thead>', false);
        $page1->assertViewHas('editions', fn ($paginator): bool => $paginator->perPage() === 7 && $paginator->count() === 7 && $paginator->total() === 9);
        $page1->assertViewHas('fifoLots', fn ($paginator): bool => $paginator->perPage() === 7 && $paginator->count() === 7 && $paginator->total() === 9);
        $page1->assertSee('Chưa xác định');
        $page1->assertSee('LOT-FIFO-01');
        $page1->assertDontSee('LOT-FIFO-09');

        // Independent pagination + filter preservation (`stock_page=2`, `lot_page=2`, `branch_id`)
        $page2LotsOnly = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index', [
            'stock_page' => 1,
            'lot_page' => 2,
            'search' => 'Sách Kho',
        ]));
        $page2LotsOnly->assertOk();
        $page2LotsOnly->assertViewHas('editions', fn ($paginator): bool => $paginator->currentPage() === 1 && $paginator->count() === 7);
        $page2LotsOnly->assertViewHas('fifoLots', fn ($paginator): bool => $paginator->currentPage() === 2 && $paginator->count() === 2);
        $page2LotsOnly->assertSee('LOT-FIFO-08');
        $page2LotsOnly->assertSee('LOT-FIFO-09');

        $page2Both = $this->actingAs($this->superAdmin)->get(route('admin.inventory.index', [
            'stock_page' => 2,
            'lot_page' => 2,
        ]));
        $page2Both->assertOk();
        $page2Both->assertViewHas('editions', fn ($paginator): bool => $paginator->currentPage() === 2 && $paginator->count() === 2);
        $page2Both->assertViewHas('fifoLots', fn ($paginator): bool => $paginator->currentPage() === 2 && $paginator->count() === 2);

        // Branch-scoped staff only sees authorized branch lots and gets 403 on unauthorized branch_id
        $branchAStaff = $this->createBranchStaff($this->branchA);

        $authorizedBranchRes = $this->actingAs($branchAStaff)->get(route('admin.inventory.index', [
            'branch_id' => $this->branchA->id,
        ]));
        $authorizedBranchRes->assertOk();
        $authorizedBranchRes->assertViewHas('fifoLots', fn ($paginator): bool => $paginator->total() === 2);

        $unauthorizedBranchRes = $this->actingAs($branchAStaff)->get(route('admin.inventory.index', [
            'branch_id' => $this->branchB->id,
        ]));
        $unauthorizedBranchRes->assertForbidden();
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Hệ thống UI',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $superAdminRole = Role::query()->where('code', 'super_admin')->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $superAdminRole->id,
        ]);

        return $user;
    }

    private function createBranchStaff(Branch $branch): User
    {
        $user = User::factory()->create([
            'name' => 'Nhân viên Kho Chi nhánh',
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

        $branchManagerRole = Role::query()->where('code', 'branch_admin')->firstOrFail();

        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $branchManagerRole->id,
            'role_scope' => \App\Enums\RoleScope::Branch,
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
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-'.strtoupper(uniqid()),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $initialStock,
            'status' => EditionStatus::Active,
        ]);
    }
}
