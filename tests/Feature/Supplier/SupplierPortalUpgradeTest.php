<?php

declare(strict_types=1);

namespace Tests\Feature\Supplier;

use App\Enums\AccountStatus;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Enums\SupplierStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Procurement\ProcurementService;
use App\Services\Suppliers\SupplierService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupplierPortalUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Branch $centralWarehouse;

    private SupplierService $supplierService;

    private ProcurementService $procurementService;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->supplierService = app(SupplierService::class);
        $this->procurementService = app(ProcurementService::class);

        $this->superAdmin = $this->createSuperAdmin('superadmin@bookstore.vn');
        $this->centralWarehouse = $this->createBranch('WH-CENTRAL', 'Kho trung tâm Book_Store', BranchType::CentralWarehouse);
    }

    public function test_workspace_switcher_visibility_follows_policy_and_never_grants_portal_by_email_or_super_admin(): void
    {
        // Khách hàng thường: chỉ thấy Trang chủ Book_Store
        $customer = $this->createUser('supplier-looking-email@example.com');
        $this->actingAs($customer)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertDontSee('Trang quản trị')
            ->assertDontSee('Cổng nhà cung cấp');

        // Super Admin không liên kết supplier_users: thấy Trang quản trị, KHÔNG thấy Cổng nhà cung cấp
        $this->actingAs($this->superAdmin)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertSee('Trang quản trị')
            ->assertDontSee('Cổng nhà cung cấp');

        $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertSee('Trang quản trị')
            ->assertDontSee('Cổng nhà cung cấp');

        // Đại diện nhà cung cấp thuần túy: thấy Trang chủ Book_Store + Cổng nhà cung cấp, KHÔNG thấy Trang quản trị
        $supplier = $this->createSupplier('NCC-WS-01', 'Công ty Sách Minh Long');
        $rep = $this->createUser('partner-rep@example.com');
        $this->supplierService->linkUser($this->superAdmin, $supplier, (int) $rep->id);

        $this->actingAs($rep)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertSee('Cổng nhà cung cấp')
            ->assertDontSee('Trang quản trị');

        // Super Admin được liên kết hoạt động với nhà cung cấp: thấy cả 3 không gian ở cả 3 layout
        $this->supplierService->linkUser($this->superAdmin, $supplier, (int) $this->superAdmin->id);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertSee('Trang quản trị')
            ->assertSee('Cổng nhà cung cấp');

        $this->actingAs($this->superAdmin)
            ->get(route('supplier.portal.index'))
            ->assertOk()
            ->assertSee('Trang chủ Book_Store')
            ->assertSee('Trang quản trị')
            ->assertSee('Cổng nhà cung cấp');
    }

    public function test_multi_supplier_context_switching_and_strict_isolation(): void
    {
        $edition = $this->createPrintedEdition('Nhà Giả Kim', 95_000);

        $supplierA = $this->createSupplier('NCC-A', 'Nhà cung cấp A');
        $supplierB = $this->createSupplier('NCC-B', 'Nhà cung cấp B');
        $supplierC = $this->createSupplier('NCC-C', 'Nhà cung cấp C (Không ủy quyền)');

        $rep = $this->createUser('multi-rep@example.com');
        $this->supplierService->linkUser($this->superAdmin, $supplierA, (int) $rep->id);
        $this->supplierService->linkUser($this->superAdmin, $supplierB, (int) $rep->id);

        $poA = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplierA->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 50_000]],
        ]);
        $poB = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplierB->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 8, 'unit_cost_vnd' => 52_000]],
        ]);
        $poC = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplierC->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 10, 'unit_cost_vnd' => 48_000]],
        ]);

        // Mặc định vào ngữ cảnh NCC-A: thấy PO của A, không thấy PO của B và C, có bộ chọn chuyển NCC
        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders'))
            ->assertOk()
            ->assertSee($supplierA->name)
            ->assertSee($poA->po_code)
            ->assertDontSee($poB->po_code)
            ->assertDontSee($poC->po_code)
            ->assertSee('sp-supplier-context-select');

        // Chuyển ngữ cảnh sang NCC-B
        $this->actingAs($rep)
            ->post(route('supplier.portal.switch-supplier'), ['supplier_id' => $supplierB->id])
            ->assertRedirect(route('supplier.portal.index'))
            ->assertSessionHas('supplier_portal.active_supplier_id', $supplierB->id);

        $this->actingAs($rep)
            ->withSession(['supplier_portal.active_supplier_id' => $supplierB->id])
            ->get(route('supplier.portal.purchase-orders'))
            ->assertOk()
            ->assertSee($poB->po_code)
            ->assertDontSee($poA->po_code)
            ->assertDontSee($poC->po_code);

        // Chuyển sang NCC-C không được ủy quyền -> 403
        $this->actingAs($rep)
            ->post(route('supplier.portal.switch-supplier'), ['supplier_id' => $supplierC->id])
            ->assertForbidden();

        // Phiên làm việc chứa ID cũ/không hợp lệ (NCC-C) -> tự rơi về NCC-A hợp lệ, không lộ dữ liệu NCC-C
        $this->actingAs($rep)
            ->withSession(['supplier_portal.active_supplier_id' => $supplierC->id])
            ->get(route('supplier.portal.purchase-orders'))
            ->assertOk()
            ->assertSee($poA->po_code)
            ->assertDontSee($poC->po_code);
    }

    public function test_portal_overview_purchase_orders_detail_and_draft_exclusion(): void
    {
        $edition = $this->createPrintedEdition('Tư Duy Nhanh Và Chậm', 180_000);
        $supplier = $this->createSupplier('NCC-PO-01', 'Công ty Sách Nhã Nam');
        $otherSupplier = $this->createSupplier('NCC-PO-02', 'Công ty Sách Khác');

        $rep = $this->createUser('nha-nam-rep@example.com');
        $this->supplierService->linkUser($this->superAdmin, $supplier, (int) $rep->id);

        // PO Bản nháp (PHẢI bị ẩn hoàn toàn ở danh sách và trả 403 khi mở chi tiết)
        $draftPo = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => false,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 12, 'unit_cost_vnd' => 90_000]],
        ]);

        // PO đã gửi chờ xác nhận
        $submittedPo = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'expected_delivery_date' => now()->addDays(5)->toDateString(),
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 20, 'unit_cost_vnd' => 95_000]],
        ]);

        // PO của nhà cung cấp khác
        $otherPo = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $otherSupplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 15, 'unit_cost_vnd' => 92_000]],
        ]);

        // Trang Tổng quan: hiển thị KPI thực, tách biệt PO value vs hàng đã nhập kho, không lộ PO nháp
        $overviewResponse = $this->actingAs($rep)->get(route('supplier.portal.index'));
        $overviewResponse
            ->assertOk()
            ->assertSee($supplier->name)
            ->assertSee('Tổng giá trị PO trong kỳ')
            ->assertSee('Giá trị hàng đã nhập kho thực tế:')
            ->assertDontSee('Doanh thu đã nhận')
            ->assertSee($submittedPo->po_code)
            ->assertDontSee($draftPo->po_code)
            ->assertDontSee($otherPo->po_code);

        // Kiểm tra không có Alpine directives hoặc bs-ad-btn* trong layout & view Cổng Nhà cung cấp
        foreach ([
            resource_path('views/layouts/supplier.blade.php'),
            resource_path('views/supplier/portal/index.blade.php'),
            resource_path('views/supplier/portal/purchase-orders.blade.php'),
            resource_path('views/supplier/portal/purchase-order-show.blade.php'),
            resource_path('views/supplier/portal/offers.blade.php'),
            resource_path('views/supplier/portal/transactions.blade.php'),
            resource_path('views/supplier/portal/profile.blade.php'),
        ] as $viewPath) {
            $source = (string) file_get_contents($viewPath);
            $this->assertStringNotContainsString('x-data', $source, $viewPath);
            $this->assertStringNotContainsString('x-show', $source, $viewPath);
            $this->assertStringNotContainsString('x-cloak', $source, $viewPath);
            $this->assertStringNotContainsString('@click', $source, $viewPath);
            $this->assertStringNotContainsString('bs-ad-btn', $source, $viewPath);
        }

        // Chi tiết PO nháp -> 403; chi tiết PO nhà cung cấp khác -> 403
        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders.show', $draftPo))
            ->assertForbidden();

        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders.show', $otherPo))
            ->assertForbidden();

        // Chi tiết PO submitted -> hiển thị nút xác nhận gắn data-confirm-state
        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders.show', $submittedPo))
            ->assertOk()
            ->assertSee($submittedPo->po_code)
            ->assertSee('data-confirm-state', false)
            ->assertSee('Xác nhận đơn đặt mua');

        // Bộ lọc ngày không hợp lệ (date_to < date_from) -> lỗi validation tiếng Việt
        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders', [
                'date_from' => '2026-06-15',
                'date_to' => '2026-06-01',
            ]))
            ->assertRedirect(route('supplier.portal.purchase-orders'))
            ->assertSessionHasErrors('date_to');

        // Xác nhận PO -> chuyển sang supplier_confirmed, tồn kho Book_Store vẫn = 0
        $this->actingAs($rep)
            ->post(route('supplier.portal.purchase-orders.confirm', $submittedPo), [
                'supplier_note' => 'Giao hàng sáng thứ Hai.',
                'redirect_to' => 'show',
            ])
            ->assertRedirect(route('supplier.portal.purchase-orders.show', $submittedPo));

        $submittedPo->refresh();
        $edition->refresh();
        $this->assertSame(PurchaseOrderStatus::SupplierConfirmed, $submittedPo->status);
        $this->assertSame(0, (int) $edition->stock_quantity);
        $this->assertSame(0, InventoryLot::query()->where('book_edition_id', $edition->id)->count());

        // Sau khi xác nhận, trang chi tiết không còn hiển thị nút xác nhận nữa
        $this->actingAs($rep)
            ->get(route('supplier.portal.purchase-orders.show', $submittedPo))
            ->assertOk()
            ->assertDontSee('Xác nhận tiếp nhận đơn đặt mua');
    }

    public function test_offers_transactions_and_profile_sections_respect_invariants_and_isolation(): void
    {
        $edition = $this->createPrintedEdition('Lược Sử Loài Người', 210_000);
        $supplier = $this->createSupplier('NCC-FULL-01', 'Công ty Sách Tri Thức');
        $otherSupplier = $this->createSupplier('NCC-FULL-02', 'Công ty Sách Đối Thủ');

        $rep = $this->createUser('trithuc-rep@example.com');
        $this->supplierService->linkUser($this->superAdmin, $supplier, (int) $rep->id, 'representative', true);

        // Lập PO & nhập kho cho cả 2 nhà cung cấp để kiểm tra cách ly lịch sử giao dịch
        $poOwn = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 10, 'unit_cost_vnd' => 110_000]],
        ]);
        $this->procurementService->confirmBySupplier($rep, $poOwn);
        $receiptOwn = $this->procurementService->receiveGoods(
            actor: $this->superAdmin,
            po: $poOwn,
            receivedItems: [$poOwn->items()->firstOrFail()->id => 10],
            idempotencyKey: 'gr-own-portal-test',
        );

        $otherRep = $this->createUser('other-rep@example.com');
        $this->supplierService->linkUser($this->superAdmin, $otherSupplier, (int) $otherRep->id);
        $poOther = $this->procurementService->createPurchaseOrder($this->superAdmin, [
            'supplier_id' => $otherSupplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'submit_immediately' => true,
            'items' => [['book_edition_id' => $edition->id, 'ordered_quantity' => 5, 'unit_cost_vnd' => 105_000]],
        ]);
        $this->procurementService->confirmBySupplier($otherRep, $poOther);
        $receiptOther = $this->procurementService->receiveGoods(
            actor: $this->superAdmin,
            po: $poOther,
            receivedItems: [$poOther->items()->firstOrFail()->id => 5],
            idempotencyKey: 'gr-other-portal-test',
        );

        $stockBeforeOffer = (int) $edition->fresh()->stock_quantity;

        // Trang Báo giá: có nhãn "Thời gian chuẩn bị hàng (số ngày)" & modal Vanilla JS
        $this->actingAs($rep)
            ->get(route('supplier.portal.offers'))
            ->assertOk()
            ->assertSee('Thời gian chuẩn bị hàng (số ngày)')
            ->assertSee('Thêm báo giá');

        // Gửi báo giá mới -> không thay đổi giá bán lẻ, không đổi tồn kho Book_Store, không đổi giá PO cũ
        $this->actingAs($rep)
            ->post(route('supplier.portal.offers.update'), [
                'book_edition_id' => $edition->id,
                'supplier_sku' => 'TT-SAPIENS-01',
                'quoted_unit_cost_vnd' => 125_000,
                'declared_available_qty' => 300,
                'lead_time_days' => 4,
                'is_active' => 1,
                'redirect_to' => 'offers',
            ])
            ->assertRedirect(route('supplier.portal.offers'));

        $edition->refresh();
        $poOwnItem = $poOwn->items()->firstOrFail()->fresh();
        $this->assertSame(210_000, (int) $edition->price_vnd);
        $this->assertSame($stockBeforeOffer, (int) $edition->stock_quantity);
        $this->assertSame(110_000, (int) $poOwnItem->unit_cost_vnd);

        $this->actingAs($rep)
            ->get(route('supplier.portal.offers'))
            ->assertOk()
            ->assertSee('TT-SAPIENS-01')
            ->assertSee('4 ngày');

        // Trang Lịch sử giao dịch: chỉ thấy phiếu nhập của NCC mình, không thấy của NCC khác
        $this->actingAs($rep)
            ->get(route('supplier.portal.transactions'))
            ->assertOk()
            ->assertSee($receiptOwn->receipt_code)
            ->assertSee($poOwn->po_code)
            ->assertDontSee($receiptOther->receipt_code)
            ->assertDontSee($poOther->po_code);

        // Trang Hồ sơ nhà cung cấp: chỉ đọc, hiển thị vai trò tiếng Việt "Người đại diện"
        $this->actingAs($rep)
            ->get(route('supplier.portal.profile'))
            ->assertOk()
            ->assertSee($supplier->name)
            ->assertSee($supplier->code)
            ->assertSee('Người đại diện')
            ->assertDontSee('>representative<', false);
    }

    private function createSuperAdmin(string $email): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên cấp cao',
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);

        $role = Role::query()->where('code', 'super_admin')->where('scope', RoleScope::Global->value)->firstOrFail();
        UserRole::query()->create([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'assigned_by' => $user->id,
            'assigned_at' => now(),
        ]);

        return $user;
    }

    private function createUser(string $email): User
    {
        return User::factory()->create([
            'name' => 'Người dùng '.Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make('Password123!'),
            'email_verified_at' => now(),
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
            'type' => $type,
            'status' => BranchStatus::Active,
            'address' => 'TP. Hồ Chí Minh',
        ]);
    }

    private function createSupplier(string $code, string $name): Supplier
    {
        return $this->supplierService->createSupplier($this->superAdmin, [
            'code' => $code,
            'name' => $name,
            'status' => SupplierStatus::Active->value,
            'contact_name' => 'Nguyễn Văn A',
            'contact_email' => strtolower($code).'@partner.vn',
            'contact_phone' => '0909123456',
            'tax_code' => '0312345678',
            'address' => '123 Nguyễn Thị Minh Khai, Quận 1, TP.HCM',
        ]);
    }

    private function createPrintedEdition(string $title, int $priceVnd): BookEdition
    {
        $book = Book::query()->create([
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'status' => BookStatus::Published,
            'language_code' => 'vi',
            'created_by' => $this->superAdmin->id,
            'updated_by' => $this->superAdmin->id,
        ]);

        return BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-'.strtoupper(Str::random(6)),
            'isbn' => '978604'.random_int(1000000, 9999999),
            'price_vnd' => $priceVnd,
            'status' => EditionStatus::Active,
            'stock_quantity' => 0,
        ]);
    }
}
