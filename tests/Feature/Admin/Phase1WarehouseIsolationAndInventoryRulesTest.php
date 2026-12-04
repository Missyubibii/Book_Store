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
use App\Enums\InventoryDocumentStatus;
use App\Enums\InventoryDocumentType;
use App\Enums\InventoryLotOrigin;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryDocumentService;
use App\Services\Inventory\WarehouseInventoryService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Kiểm thử hồi quy Giai đoạn 1 qua quy trình Chứng từ kho có kiểm soát phê duyệt:
 * - Cô lập địa điểm kho & trừ FIFO nghiêm ngặt theo kho nguồn.
 * - Nhập kho đặc biệt (nhiều dòng, giá vốn xác định / chưa xác định / bằng 0), Xuất kho khác và Điều chỉnh kiểm kê.
 * - Khóa các tuyến biến động tồn kho trực tiếp cũ.
 */
class Phase1WarehouseIsolationAndInventoryRulesTest extends TestCase
{
    use RefreshDatabase;

    private Branch $centralWarehouse;

    private Branch $branchVinh;

    private Branch $branchHanoi;

    private User $superAdmin;

    private User $secondSuperAdmin;

    private User $vinhManager;

    private BookEdition $edition;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);

        $this->centralWarehouse = Branch::query()->create([
            'code' => 'CENTRAL_WH',
            'name' => 'Kho Trung tâm Book_Store',
            'type' => BranchType::CentralWarehouse,
            'status' => BranchStatus::Active,
        ]);

        $this->branchVinh = Branch::query()->create([
            'code' => 'NA_VINH',
            'name' => 'Book Store Vinh',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->branchHanoi = Branch::query()->create([
            'code' => 'HN_01',
            'name' => 'Book Store Hà Nội',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $superRole = Role::query()->where('code', 'super_admin')->firstOrFail();

        $this->superAdmin = $this->createStaff('Super Admin', 'super-p1@bookstore.test');
        DB::table('user_roles')->insert([
            'user_id' => $this->superAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->secondSuperAdmin = $this->createStaff('Super Admin 2', 'super2-p1@bookstore.test');
        DB::table('user_roles')->insert([
            'user_id' => $this->secondSuperAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        $this->vinhManager = $this->createStaff('Quản lý Vinh', 'vinh-p1@bookstore.test');
        BranchAssignment::query()->create([
            'user_id' => $this->vinhManager->id,
            'branch_id' => $this->branchVinh->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
            'assigned_at' => now(),
        ]);
        BranchRoleAssignment::query()->create([
            'user_id' => $this->vinhManager->id,
            'branch_id' => $this->branchVinh->id,
            'role_id' => $branchAdminRole->id,
            'role_scope' => RoleScope::Branch,
            'assigned_at' => now(),
        ]);

        $book = Book::query()->create([
            'title' => 'Dế Mèn Phiêu Lưu Ký Bìa Cứng',
            'slug' => 'de-men-phieu-luu-ky-'.Str::lower(Str::random(5)),
            'status' => BookStatus::Published,
        ]);

        $this->edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-P1-001',
            'price_vnd' => 150000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);
    }

    public function test_location_isolation_blocks_cross_branch_fifo_deduction_and_allows_valid_branch_issue(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80000,
            'original_quantity' => 200,
            'remaining_quantity' => 200,
            'acquired_at' => now()->subDays(5),
        ]);
        $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->branchVinh->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 80000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'acquired_at' => now()->subDays(2),
        ]);
        $warehouse->syncEditionProjection($this->edition->id);

        $docService = app(InventoryDocumentService::class);

        // 1. Nhân sự Vinh lập phiếu xuất 15 cuốn từ Vinh (chỉ có 10) -> ghi sổ PHẢI bị từ chối, KHÔNG trừ sang Kho trung tâm (200)
        $overDoc = $docService->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalIssue->value,
            'operation_subtype' => 'damaged',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-HONG-01',
            'reason' => 'Sách hư hỏng cần xuất xử lý',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 15],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($overDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $overDoc))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(200, $warehouse->getEditionAvailability($this->edition->id, $this->centralWarehouse->id));
        $this->assertSame(10, $warehouse->getEditionAvailability($this->edition->id, $this->branchVinh->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($this->edition->id, $this->branchHanoi->id));
        $this->assertSame(210, (int) $this->edition->fresh()->stock_quantity);

        // 2. Nhân sự Vinh xuất hợp lệ 5 cuốn từ Vinh -> chỉ giảm Vinh 10 -> 5, Kho trung tâm giữ nguyên 200
        $validDoc = $docService->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalIssue->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Thư viện trường tiểu học Vinh',
            'reference_code' => 'BB-TANG-01',
            'reason' => 'Biếu tặng sách đọc cộng đồng',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 5],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($validDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $validDoc))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(200, $warehouse->getEditionAvailability($this->edition->id, $this->centralWarehouse->id));
        $this->assertSame(5, $warehouse->getEditionAvailability($this->edition->id, $this->branchVinh->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($this->edition->id, $this->branchHanoi->id));
        $this->assertSame(205, (int) $this->edition->fresh()->stock_quantity);

        $movement = InventoryMovement::query()->latest('id')->firstOrFail();
        $this->assertSame($this->branchVinh->id, (int) $movement->branch_id);
        $this->assertSame('issue_gift', $movement->reference_type);
        $this->assertSame(-5, (int) $movement->quantity_delta);
    }

    public function test_authorization_blocks_unauthorized_branch_mutation_and_rejects_all_location_scope(): void
    {
        // Quản lý Vinh không thể giả mạo branch_id để lập chứng từ cho Kho Trung tâm
        $this->actingAs($this->vinhManager)
            ->post(route('admin.inventory-documents.store'), [
                'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
                'operation_subtype' => 'opening_balance',
                'branch_id' => $this->centralWarehouse->id,
                'origin_or_recipient' => 'Nguồn giả mạo',
                'reference_code' => 'BB-FAKE-01',
                'reason' => 'Cố nhập vào kho không được phân quyền',
                'lines' => [
                    ['book_edition_id' => $this->edition->id, 'quantity' => 10, 'cost_mode' => 'unknown'],
                ],
            ])
            ->assertForbidden();

        // Super Admin vẫn PHẢI chọn kho cụ thể (không được gửi branch_id = 'all' hoặc rỗng)
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.store'), [
                'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
                'operation_subtype' => 'opening_balance',
                'branch_id' => 'all',
                'origin_or_recipient' => 'Nguồn tất cả địa điểm',
                'reference_code' => 'BB-ALL-01',
                'reason' => 'Nhập ở chế độ tất cả địa điểm',
                'lines' => [
                    ['book_edition_id' => $this->edition->id, 'quantity' => 10, 'cost_mode' => 'unknown'],
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('error');
    }

    public function test_supplementary_stock_in_and_bulk_preserve_known_unknown_and_zero_cost_without_fake_supplier(): void
    {
        $docService = app(InventoryDocumentService::class);

        // 1. Nhập kho đặc biệt có giá vốn xác định (85.000đ)
        $docKnown = $docService->createDocument($this->superAdmin, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'opening_balance',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Tồn đầu kỳ Vinh',
            'reference_code' => 'BB-DK-01',
            'reason' => 'Khai báo tồn đầu kỳ có chứng từ giá vốn',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 12, 'cost_mode' => 'known', 'unit_cost_vnd' => 85000],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($docKnown, $this->secondSuperAdmin);
        $docService->postDocument($docKnown, $this->secondSuperAdmin);

        $knownLot = InventoryLot::query()->latest('id')->firstOrFail();
        $this->assertSame($this->branchVinh->id, (int) $knownLot->branch_id);
        $this->assertSame(85000, (int) $knownLot->unit_cost_vnd);
        $this->assertNull($knownLot->supplier_id);
        $this->assertNull($knownLot->purchase_order_id);
        $this->assertNull($knownLot->goods_receipt_id);

        // 2. Nhập kho đặc biệt chưa xác định giá vốn -> unit_cost_vnd PHẢI là null (không được ghi 0)
        $docUnknown = $docService->createDocument($this->superAdmin, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Độc giả tài trợ',
            'reference_code' => 'BB-TANG-02',
            'reason' => 'Hàng biếu tặng chưa rõ giá vốn',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 4, 'cost_mode' => 'unknown'],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($docUnknown, $this->secondSuperAdmin);
        $docService->postDocument($docUnknown, $this->secondSuperAdmin);

        $unknownLot = InventoryLot::query()->latest('id')->firstOrFail();
        $this->assertNull($unknownLot->unit_cost_vnd);

        // 3. Chứng từ giá vốn bằng 0 hợp lệ (documented zero cost) & chống ghi sổ trùng lặp
        $docZero = $docService->createDocument($this->superAdmin, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->branchHanoi->id,
            'origin_or_recipient' => 'NXB Trẻ tài trợ',
            'reference_code' => 'BB-TANG-03',
            'reason' => 'Nhập sách biếu tặng giá vốn 0đ',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 6, 'cost_mode' => 'known', 'unit_cost_vnd' => 0],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($docZero, $this->secondSuperAdmin);
        $docService->postDocument($docZero, $this->secondSuperAdmin);

        // Thử ghi sổ lần 2 -> không cộng tồn lần 2
        $this->actingAs($this->secondSuperAdmin)
            ->post(route('admin.inventory-documents.post', $docZero))
            ->assertRedirect()
            ->assertSessionHas('error');

        $zeroLot = InventoryLot::query()->where('branch_id', $this->branchHanoi->id)->firstOrFail();
        $this->assertSame(0, (int) $zeroLot->unit_cost_vnd);
        $this->assertSame(6, (int) $zeroLot->remaining_quantity);
        $this->assertSame(22, (int) $this->edition->fresh()->stock_quantity);
    }

    public function test_inventory_count_adjustment_protects_reservations_and_isolates_warehouse(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
        $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->centralWarehouse->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 90000,
            'original_quantity' => 50,
            'remaining_quantity' => 50,
            'acquired_at' => now()->subDays(3),
        ]);
        $vinhLot = $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->branchVinh->id,
            'origin_type' => InventoryLotOrigin::Transfer,
            'unit_cost_vnd' => 90000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 4,
            'acquired_at' => now()->subDays(2),
        ]);
        $warehouse->syncEditionProjection($this->edition->id);

        $docService = app(InventoryDocumentService::class);

        // 1. Kiểm kê nhỏ hơn số lượng đang giữ chỗ (3 < 4) -> PHẢI từ chối, không hủy giữ chỗ
        $belowDoc = $docService->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-01',
            'reason' => 'Kiểm kê thấp hơn giữ chỗ',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 3],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($belowDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $belowDoc))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(10, (int) $vinhLot->fresh()->remaining_quantity);
        $this->assertSame(4, (int) $vinhLot->fresh()->reserved_quantity);

        // 2. Kiểm kê không chênh lệch (10 == 10) -> KHÔNG tạo bản ghi movement giả
        $movementCountBefore = InventoryMovement::query()->count();
        $zeroDoc = $docService->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-02',
            'reason' => 'Kiểm kê khớp tồn',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 10],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($zeroDoc, $this->superAdmin);
        $docService->postDocument($zeroDoc, $this->superAdmin);

        $this->assertSame(InventoryDocumentStatus::Posted, $zeroDoc->fresh()->status);
        $this->assertSame($movementCountBefore, InventoryMovement::query()->count());

        // 3. Kiểm kê thiếu hợp lệ (10 -> 7, vẫn >= 4 giữ chỗ) -> chỉ trừ tại Vinh, Kho TT giữ nguyên 50
        $shortageDoc = $docService->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-09',
            'reason' => 'Kiểm kê thiếu 3 cuốn',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 7],
            ],
        ], submitImmediately: true);
        $docService->approveDocument($shortageDoc, $this->superAdmin);
        $docService->postDocument($shortageDoc, $this->superAdmin);

        $this->assertSame(7, (int) $vinhLot->fresh()->remaining_quantity);
        $this->assertSame(50, $warehouse->getEditionAvailability($this->edition->id, $this->centralWarehouse->id));
        $movement = InventoryMovement::query()->latest('id')->firstOrFail();
        $this->assertSame($this->branchVinh->id, (int) $movement->branch_id);
        $this->assertSame('count_adjustment_shortage', $movement->reference_type);
    }

    private function createStaff(string $name, string $email): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);
    }
}
