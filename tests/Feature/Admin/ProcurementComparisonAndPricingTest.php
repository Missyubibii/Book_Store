<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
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
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierOfferHistory;
use App\Models\SupplierUser;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Procurement\ProcurementService;
use App\Services\Suppliers\SupplierService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp cho:
 * 1. Lịch sử báo giá bất biến (`supplier_offer_histories`) & phân biệt `supplier_confirmed` vs `staff_recorded`.
 * 2. Xếp hạng & so sánh báo giá Nhà cung cấp Top-3 tăng tiến (`admin.procurement.supplier-comparison`).
 * 3. Tạo nhanh Nhà cung cấp trên màn hình lập PO (`admin.procurement.quick-supplier`).
 * 4. Phân tích giá vốn, công thức biên lợi nhuận gộp đề xuất giá bán lẻ & cập nhật giá bán có kiểm toán (`admin.books.editions.price.update`).
 */
class ProcurementComparisonAndPricingTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private Branch $retailBranch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->superAdmin = $this->createSuperAdmin();
        $this->centralWarehouse = $this->createBranch('WH-CENTRAL', 'Kho trung tâm Book_Store', BranchType::CentralWarehouse);
        $this->retailBranch = $this->createBranch('BR-Q1', 'Chi nhánh Quận 1', BranchType::RetailBranch);
    }

    public function test_supplier_offer_history_appends_immutably_and_distinguishes_staff_vs_supplier_source(): void
    {
        $edition = $this->createPrintedEdition('Sách Lịch Sử Báo Giá', 150_000, 10);
        $supplier = $this->createSupplier('NCC-HIST-01', 'Nhà cung cấp Lịch Sử');

        $supplierPortalUser = User::factory()->create([
            'name' => 'Đại diện NCC Lịch Sử',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);

        SupplierUser::query()->create([
            'supplier_id' => $supplier->id,
            'user_id' => $supplierPortalUser->id,
            'role_label' => 'representative',
            'is_active' => true,
            'assigned_by' => $this->superAdmin->id,
            'assigned_at' => now(),
        ]);

        // Tạo sẵn 1 lô FIFO lịch sử và 1 PO đã xác nhận để chứng minh cập nhật báo giá KHÔNG ghi đè dữ liệu lịch sử
        $historicalLot = InventoryLot::query()->create([
            'lot_code' => 'LOT-HIST-01',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplier->id,
            'unit_cost_vnd' => 70_000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(5),
        ]);

        /** @var ProcurementService $procurementService */
        $procurementService = app(ProcurementService::class);
        $po = $procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [
                ['book_edition_id' => $edition->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 72_000],
            ],
        ]);
        $poItem = $po->items()->firstOrFail();

        /** @var SupplierService $supplierService */
        $supplierService = app(SupplierService::class);

        // 1. Nhân sự quản trị ghi nhận báo giá -> BẮT BUỘC `staff_recorded` (kể cả khi cố truyền `supplier_confirmed`)
        $supplierService->upsertOffer(
            actor: $this->superAdmin,
            supplier: $supplier,
            data: [
                'book_edition_id' => $edition->id,
                'quoted_unit_cost_vnd' => 75_000,
                'declared_available_qty' => 20,
                'lead_time_days' => 4,
                'notes' => 'Nhân sự ghi nhận qua điện thoại',
            ],
            sourceType: SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED,
        );

        // 2. Đại diện NCC tự cập nhật báo giá -> `supplier_confirmed`
        $supplierService->upsertOffer(
            actor: $supplierPortalUser,
            supplier: $supplier,
            data: [
                'book_edition_id' => $edition->id,
                'quoted_unit_cost_vnd' => 78_000,
                'declared_available_qty' => 35,
                'lead_time_days' => 2,
                'notes' => 'NCC xác nhận trực tiếp',
            ],
        );

        $histories = SupplierOfferHistory::query()
            ->where('supplier_id', $supplier->id)
            ->where('book_edition_id', $edition->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $histories);
        $this->assertSame(SupplierOfferHistory::SOURCE_STAFF_RECORDED, $histories[0]->source_type);
        $this->assertSame(75_000, (int) $histories[0]->unit_cost_vnd);
        $this->assertSame(20, (int) $histories[0]->declared_stock_quantity);
        $this->assertSame($this->superAdmin->id, (int) $histories[0]->recorded_by);

        $this->assertSame(SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED, $histories[1]->source_type);
        $this->assertSame(78_000, (int) $histories[1]->unit_cost_vnd);
        $this->assertSame(35, (int) $histories[1]->declared_stock_quantity);
        $this->assertSame($supplierPortalUser->id, (int) $histories[1]->recorded_by);

        // Bất biến: giá vốn lô FIFO, đơn giá PO đã lập và giá bán lẻ KHÔNG bị thay đổi
        $this->assertSame(70_000, (int) $historicalLot->fresh()->unit_cost_vnd);
        $this->assertSame(72_000, (int) $poItem->fresh()->unit_cost_vnd);
        $this->assertSame(150_000, (int) $edition->fresh()->price_vnd);
    }

    public function test_supplier_comparison_ranks_deterministically_supports_top3_pagination_and_exposes_selected_supplier(): void
    {
        $edition = $this->createPrintedEdition('Sách So Sánh NCC', 120_000, 0);

        $supCheapestLowStock = $this->createSupplier('NCC-01', 'NCC Giá Rẻ Thiếu Hàng');
        $supCheapestSufficientFast = $this->createSupplier('NCC-02', 'NCC Giá Rẻ Đủ Hàng Nhanh');
        $supCheapestSufficientSlow = $this->createSupplier('NCC-03', 'NCC Giá Rẻ Đủ Hàng Chậm');
        $supMidUnknownStock = $this->createSupplier('NCC-04', 'NCC Giá Trung Bình Chưa Khai Báo');
        $supExpensiveSelected = $this->createSupplier('NCC-05', 'NCC Đang Chọn Giá Cao');
        $supInactive = $this->createSupplier('NCC-INACTIVE', 'NCC Tạm Ngừng', SupplierStatus::Inactive);

        // Cùng giá thấp nhất 60.000₫: NCC-02 (đủ 15 cuốn, 2 ngày) > NCC-03 (đủ 20 cuốn, 5 ngày) > NCC-01 (chỉ 5 cuốn < 10)
        $this->createOffer($supCheapestLowStock, $edition, 60_000, 5, 1);
        $this->createOffer($supCheapestSufficientFast, $edition, 60_000, 15, 2);
        $this->createOffer($supCheapestSufficientSlow, $edition, 60_000, 20, 5);
        $this->createOffer($supMidUnknownStock, $edition, 70_000, 0, null);
        $this->createOffer($supExpensiveSelected, $edition, 85_000, 50, 1);
        // Không hợp lệ: NCC tạm ngừng + báo giá tạm ngưng
        $this->createOffer($supInactive, $edition, 40_000, 100, 1);

        // Trang 1 (Top 3) với selected_supplier_id = NCC-05 (hạng #5 nằm ngoài Top 3)
        $page1 = $this->actingAs($this->superAdmin)->getJson(route('admin.procurement.supplier-comparison', [
            'book_edition_id' => $edition->id,
            'requested_qty' => 10,
            'selected_supplier_id' => $supExpensiveSelected->id,
            'offset' => 0,
            'limit' => 3,
        ]));

        $page1->assertOk();
        $page1->assertJsonPath('ok', true);
        $page1->assertJsonPath('data.total_count', 5);
        $page1->assertJsonPath('data.has_more', true);
        $page1->assertJsonCount(3, 'data.items');

        // Kiểm tra thứ tự xếp hạng tất định
        $page1->assertJsonPath('data.items.0.supplier_id', $supCheapestSufficientFast->id);
        $page1->assertJsonPath('data.items.0.is_lowest_price', true);
        $page1->assertJsonPath('data.items.0.is_sufficient_supply', true);
        $page1->assertJsonPath('data.items.0.estimated_gross_profit_vnd', 60_000);
        $page1->assertJsonPath('data.items.0.estimated_gross_margin_percent', 50);

        $page1->assertJsonPath('data.items.1.supplier_id', $supCheapestSufficientSlow->id);
        $page1->assertJsonPath('data.items.2.supplier_id', $supCheapestLowStock->id);
        $page1->assertJsonPath('data.items.2.is_lowest_price', true);
        $page1->assertJsonPath('data.items.2.is_sufficient_supply', false);
        $this->assertStringContainsString('thấp hơn nhu cầu đặt', (string) $page1->json('data.items.2.supply_warning'));

        // NCC đang chọn trên PO (hạng #5) vẫn được nhận diện rõ dù ngoài lát cắt Top 3
        $page1->assertJsonPath('data.selected_supplier_offer.supplier_id', $supExpensiveSelected->id);
        $page1->assertJsonPath('data.selected_supplier_offer.rank', 5);

        // Trang 2 (Xem thêm 3)
        $page2 = $this->actingAs($this->superAdmin)->getJson(route('admin.procurement.supplier-comparison', [
            'book_edition_id' => $edition->id,
            'requested_qty' => 10,
            'selected_supplier_id' => $supExpensiveSelected->id,
            'offset' => 3,
            'limit' => 3,
        ]));

        $page2->assertOk();
        $page2->assertJsonCount(2, 'data.items');
        $page2->assertJsonPath('data.has_more', false);
        $page2->assertJsonPath('data.items.0.supplier_id', $supMidUnknownStock->id);
        $page2->assertJsonPath('data.items.0.declared_stock_label', 'Chưa khai báo');
        $page2->assertJsonPath('data.items.0.lead_time_label', 'Chưa khai báo');
        $page2->assertJsonPath('data.items.1.supplier_id', $supExpensiveSelected->id);

        // Nhân viên chi nhánh bán lẻ không có quyền thu mua bị chặn 403
        $branchStaff = $this->createRetailBranchStaff($this->retailBranch);
        $this->actingAs($branchStaff)
            ->getJson(route('admin.procurement.supplier-comparison', ['book_edition_id' => $edition->id]))
            ->assertForbidden();
    }

    public function test_quick_supplier_creation_validates_creates_audited_supplier_without_portal_user_and_po_create_renders_clean_ui(): void
    {
        $poCreate = $this->actingAs($this->superAdmin)->get(route('admin.procurement.create'));
        $poCreate->assertOk();
        $poCreate->assertSee('data-po-comparison-url=', false);
        $poCreate->assertSee('data-po-quick-supplier-url=', false);
        $poCreate->assertSee('data-po-quick-supplier-open', false);
        $poCreate->assertSee('data-po-compare-btn', false);
        $poCreate->assertSee('id="po-supplier-comparison-modal"', false);
        $poCreate->assertSee('id="po-supplier-switch-modal"', false);
        $poCreate->assertSee('id="po-quick-supplier-modal"', false);
        $poCreate->assertDontSee('x-data="adminPurchaseOrderForm', false);
        $poCreate->assertDontSee('x-for=', false);
        $poCreate->assertDontSee('x-cloak', false);

        // Lỗi xác thực trả JSON 422 với thông báo tiếng Việt
        $invalidRes = $this->actingAs($this->superAdmin)->postJson(route('admin.procurement.quick-supplier'), [
            'name' => '',
            'contact_email' => 'sai-dinh-dang',
        ]);
        $invalidRes->assertStatus(422);
        $invalidRes->assertJsonValidationErrors(['name', 'contact_email']);

        $usersBefore = User::query()->count();
        $supplierUsersBefore = SupplierUser::query()->count();

        // Tạo nhanh hợp lệ trả JSON 201, ghi AuditLog, KHÔNG tạo tài khoản đăng nhập NCC
        $validRes = $this->actingAs($this->superAdmin)->postJson(route('admin.procurement.quick-supplier'), [
            'code' => 'NCC-QUICK-01',
            'name' => 'Nhà cung cấp Tạo Nhanh Test',
            'contact_name' => 'Nguyễn Văn A',
            'contact_phone' => '0909123456',
            'contact_email' => 'quick-supplier@example.com',
        ]);

        $validRes->assertCreated();
        $validRes->assertJsonPath('ok', true);
        $validRes->assertJsonPath('supplier.code', 'NCC-QUICK-01');
        $validRes->assertJsonPath('supplier.name', 'Nhà cung cấp Tạo Nhanh Test');

        $supplier = Supplier::query()->where('code', 'NCC-QUICK-01')->first();
        $this->assertNotNull($supplier);
        $this->assertSame(SupplierStatus::Active, $supplier->status);
        $this->assertSame($usersBefore, User::query()->count());
        $this->assertSame($supplierUsersBefore, SupplierUser::query()->count());

        $this->assertTrue(
            AuditLog::query()
                ->where('action', AuditAction::SupplierCreated->value)
                ->where('subject_id', $supplier->id)
                ->exists()
        );

        // Phân quyền: nhân viên chi nhánh bán lẻ bị chặn 403
        $branchStaff = $this->createRetailBranchStaff($this->retailBranch);
        $this->actingAs($branchStaff)
            ->postJson(route('admin.procurement.quick-supplier'), ['name' => 'Không được phép'])
            ->assertForbidden();
    }

    public function test_edition_pricing_analysis_and_audited_retail_price_update_preserve_historical_orders(): void
    {
        $edition = $this->createPrintedEdition('Sách Phân Tích Giá Bán', 100_000, 35);
        $book = $edition->book;

        $supplier = $this->createSupplier('NCC-PRICE-01', 'NCC Phân Tích Giá');
        $this->createOffer($supplier, $edition, 75_000, 40, 3);

        // Lô 1 (FIFO kế tiếp): 10 cuốn @ 60.000₫
        $lot1 = InventoryLot::query()->create([
            'lot_code' => 'LOT-PRICE-01',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplier->id,
            'unit_cost_vnd' => 60_000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(10),
        ]);

        // Lô 2 (mới nhất & cao nhất): 20 cuốn @ 90.000₫
        InventoryLot::query()->create([
            'lot_code' => 'LOT-PRICE-02',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'supplier_id' => $supplier->id,
            'unit_cost_vnd' => 90_000,
            'original_quantity' => 20,
            'remaining_quantity' => 20,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(2),
        ]);

        // Lô 3: 5 cuốn tồn đầu kỳ chưa xác định giá vốn
        InventoryLot::query()->create([
            'lot_code' => 'LOT-PRICE-03-UNK',
            'book_edition_id' => $edition->id,
            'branch_id' => null,
            'origin_type' => InventoryLotOrigin::OpeningBalanceUnallocated,
            'unit_cost_vnd' => null,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(1),
        ]);

        /** @var ProcurementService $procurementService */
        $procurementService = app(ProcurementService::class);
        $analysis = $procurementService->analyzeEditionPricing($edition, 'weighted_avg', 30.0);

        // Bình quân gia quyền trên 30 cuốn đã biết giá vốn: (10*60.000 + 20*90.000)/30 = 80.000₫
        $this->assertSame(80_000, $analysis['weighted_avg_known_cost_vnd']);
        $this->assertSame(90_000, $analysis['latest_acquisition_cost_vnd']);
        $this->assertSame(90_000, $analysis['highest_known_lot_cost_vnd']);
        $this->assertSame(60_000, $analysis['next_fifo_lot_cost_vnd']);
        $this->assertSame(75_000, $analysis['best_supplier_quote_vnd']);
        $this->assertSame(30, $analysis['known_cost_remaining_units']);
        $this->assertSame(5, $analysis['unknown_cost_remaining_units']);
        // Công thức biên lợi nhuận gộp (KHÔNG phải markup): ceil(80.000 / (1 - 0.30)) = 114.286₫
        $this->assertSame(114_286, $analysis['suggested_retail_price_vnd']);
        $this->assertFalse($analysis['is_below_cost']);
        $this->assertTrue($analysis['is_below_target_margin']);
        $this->assertNotEmpty($analysis['warnings']);

        // Biên lợi nhuận gộp mục tiêu >= 95% hoặc < 0% bị từ chối
        try {
            $procurementService->analyzeEditionPricing($edition, 'weighted_avg', 95.0);
            $this->fail('Phải ném DomainInvariantException khi biên lợi nhuận gộp mục tiêu >= 95%.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame('pricing_invalid_target_margin', $exception->invariantCode);
        }

        // Tạo 1 đơn hàng lịch sử với đơn giá 100.000₫ để chứng minh cập nhật giá bán KHÔNG sửa đơn cũ
        $customer = User::factory()->create([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);
        $order = new Order();
        $order->order_code = 'ORD-HIST-PRICE-01';
        $order->user_id = $customer->id;
        $order->status = OrderStatus::Completed;
        $order->fulfillment_method = FulfillmentMethod::StandardDelivery;
        $order->payment_method = PaymentMethod::Cod;
        $order->payment_status = PaymentStatus::Paid;
        $order->recipient_name = 'Khách Lịch Sử';
        $order->recipient_phone = '0909000111';
        $order->recipient_email = 'hist@example.com';
        $order->shipping_address = 'TP.HCM';
        $order->subtotal_vnd = 100_000;
        $order->discount_vnd = 0;
        $order->shipping_fee_vnd = 0;
        $order->grand_total_vnd = 100_000;
        $order->placed_at = now()->subDay();
        $order->save();

        $orderItem = OrderItem::query()->create([
            'order_id' => $order->id,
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

        // Trang chi tiết sách hiển thị đủ 6 tab tiến tiến & công cụ phân tích giá bán
        $bookShow = $this->actingAs($this->superAdmin)->get(route('admin.books.show', $book));
        $bookShow->assertOk();
        $bookShow->assertSee('data-book-commercial-analysis', false);
        $bookShow->assertSee('Tổng quan');
        $bookShow->assertSee('Tồn kho theo địa điểm');
        $bookShow->assertSee('Nhà cung cấp và báo giá');
        $bookShow->assertSee('Lô FIFO');
        $bookShow->assertSee('Phân tích giá bán');
        $bookShow->assertSee('Hiệu quả kinh doanh');
        $bookShow->assertSee('data-pricing-calculator', false);
        $bookShow->assertSee('id="admin-state-confirm-modal"', false);

        // Thiếu lý do điều chỉnh giá bị chặn validation
        $missingReason = $this->actingAs($this->superAdmin)
            ->from(route('admin.books.show', $book))
            ->patch(route('admin.books.editions.price.update', [$book, $edition]), [
                'price_vnd' => 125_000,
                'reason' => '',
            ]);
        $missingReason->assertSessionHasErrors(['reason']);
        $this->assertSame(100_000, (int) $edition->fresh()->price_vnd);

        // Cập nhật giá bán lẻ hợp lệ kèm lý do -> ghi AuditLog, giữ nguyên đơn hàng & lô FIFO cũ
        $updateRes = $this->actingAs($this->superAdmin)
            ->patch(route('admin.books.editions.price.update', [$book, $edition]), [
                'price_vnd' => 125_000,
                'reason' => 'Điều chỉnh giá bán theo giá vốn bình quân mới để đảm bảo biên lợi nhuận gộp 30%.',
            ]);
        $updateRes->assertRedirect();
        $this->assertSame(125_000, (int) $edition->fresh()->price_vnd);
        $this->assertSame(100_000, (int) $orderItem->fresh()->unit_price_vnd);
        $this->assertSame(60_000, (int) $lot1->fresh()->unit_cost_vnd);

        $audit = AuditLog::query()
            ->where('action', AuditAction::BookEditionUpdated->value)
            ->where('subject_type', 'book_edition')
            ->where('subject_id', $edition->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame(100_000, $audit->old_values['price_vnd'] ?? null);
        $this->assertSame(125_000, $audit->new_values['price_vnd'] ?? null);
        $this->assertStringContainsString('biên lợi nhuận gộp 30%', (string) $audit->reason);

        // Nhân viên chi nhánh bán lẻ không có quyền sửa danh mục bị chặn 403
        $branchStaff = $this->createRetailBranchStaff($this->retailBranch);
        $this->actingAs($branchStaff)
            ->patch(route('admin.books.editions.price.update', [$book, $edition]), [
                'price_vnd' => 99_000,
                'reason' => 'Thử sửa giá trái phép',
            ])
            ->assertForbidden();
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Thu mua & Giá bán',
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

    private function createRetailBranchStaff(Branch $branch): User
    {
        $user = User::factory()->create([
            'name' => 'Nhân viên Chi nhánh Bán lẻ',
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
            'role_scope' => RoleScope::Branch,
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

    private function createSupplier(string $code, string $name, SupplierStatus $status = SupplierStatus::Active): Supplier
    {
        return Supplier::query()->create([
            'code' => $code,
            'name' => $name,
            'status' => $status,
        ]);
    }

    private function createOffer(
        Supplier $supplier,
        BookEdition $edition,
        int $costVnd,
        int $declaredQty,
        ?int $leadTimeDays,
        bool $isActive = true,
    ): SupplierOffer {
        return SupplierOffer::query()->create([
            'supplier_id' => $supplier->id,
            'book_edition_id' => $edition->id,
            'quoted_unit_cost_vnd' => $costVnd,
            'declared_available_qty' => $declaredQty,
            'lead_time_days' => $leadTimeDays,
            'is_active' => $isActive,
            'last_quoted_at' => now(),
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
            'edition_label' => 'Bìa mềm tiêu chuẩn',
            'sku' => 'SKU-'.strtoupper(uniqid()),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $initialStock,
            'status' => EditionStatus::Active,
        ]);
    }
}
