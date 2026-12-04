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
use App\Models\InventoryDocument;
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
 * Kiểm thử toàn diện quy trình Chứng từ kho đặc biệt có kiểm soát phê duyệt (Maker-Checker)
 * và ghi sổ kho đúng một lần (Exactly-Once Posting), đồng thời xác minh khóa các tuyến trực tiếp cũ.
 */
class ControlledInventoryDocumentTest extends TestCase
{
    use RefreshDatabase;

    private Branch $centralWarehouse;

    private Branch $branchVinh;

    private Branch $branchHanoi;

    private User $superAdmin;

    private User $secondSuperAdmin;

    private User $vinhManager;

    private BookEdition $edition;

    private BookEdition $ebookEdition;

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

        $this->superAdmin = $this->createStaff('Super Admin 1', 'super1-doc@bookstore.test');
        DB::table('user_roles')->insert([
            'user_id' => $this->superAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->secondSuperAdmin = $this->createStaff('Super Admin 2', 'super2-doc@bookstore.test');
        DB::table('user_roles')->insert([
            'user_id' => $this->secondSuperAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        $this->vinhManager = $this->createStaff('Quản lý Vinh', 'vinh-doc@bookstore.test');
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
            'title' => 'Số Đỏ Bìa Cứng',
            'slug' => 'so-do-bia-cung-'.Str::lower(Str::random(5)),
            'status' => BookStatus::Published,
        ]);

        $this->edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-DOC-001',
            'price_vnd' => 150000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);

        $this->ebookEdition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Ebook,
            'edition_label' => 'EPUB',
            'sku' => 'SKU-DOC-EB1',
            'price_vnd' => 60000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);
    }

    public function test_draft_pending_approved_and_rejected_documents_never_mutate_stock(): void
    {
        // 1. Tạo phiếu nháp -> tồn kho = 0
        $this->actingAs($this->vinhManager)
            ->post(route('admin.inventory-documents.store'), [
                'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
                'operation_subtype' => 'opening_balance',
                'branch_id' => $this->branchVinh->id,
                'origin_or_recipient' => 'Kho sổ sách đầu kỳ Vinh',
                'reference_code' => 'BB-DK-001',
                'reason' => 'Khai báo tồn đầu kỳ chi nhánh Vinh',
                'lines' => [
                    [
                        'book_edition_id' => $this->edition->id,
                        'quantity' => 15,
                        'cost_mode' => 'known',
                        'unit_cost_vnd' => 85000,
                    ],
                ],
            ])
            ->assertRedirect();

        $doc = InventoryDocument::query()->firstOrFail();
        $this->assertSame(InventoryDocumentStatus::Draft, $doc->status);
        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());

        // 2. Gửi duyệt -> tồn kho vẫn = 0
        $this->actingAs($this->vinhManager)
            ->post(route('admin.inventory-documents.submit', $doc))
            ->assertRedirect();

        $this->assertSame(InventoryDocumentStatus::PendingApproval, $doc->fresh()->status);
        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);

        // 3. Từ chối -> tồn kho vẫn = 0
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.reject', $doc), [
                'rejection_reason' => 'Thiếu chữ ký biên bản kiểm đếm',
            ])
            ->assertRedirect();

        $this->assertSame(InventoryDocumentStatus::Rejected, $doc->fresh()->status);
        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_strict_maker_checker_blocks_self_approval_even_for_super_admin(): void
    {
        $service = app(InventoryDocumentService::class);
        $doc = $service->createDocument($this->superAdmin, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->centralWarehouse->id,
            'origin_or_recipient' => 'NXB Kim Đồng',
            'reference_code' => 'BB-TANG-01',
            'reason' => 'Tiếp nhận sách biếu tặng',
            'lines' => [
                [
                    'book_edition_id' => $this->edition->id,
                    'quantity' => 10,
                    'cost_mode' => 'unknown',
                ],
            ],
        ], submitImmediately: true);

        // Super Admin tự duyệt chứng từ do chính mình lập -> PHẢI bị chặn 403!
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.approve', $doc))
            ->assertForbidden();

        $this->assertSame(InventoryDocumentStatus::PendingApproval, $doc->fresh()->status);
        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);

        // Super Admin khác duyệt -> thành công, nhưng tồn kho vẫn chưa đổi cho tới khi Ghi sổ
        $this->actingAs($this->secondSuperAdmin)
            ->post(route('admin.inventory-documents.approve', $doc))
            ->assertRedirect();

        $this->assertSame(InventoryDocumentStatus::Approved, $doc->fresh()->status);
        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);
    }

    public function test_warehouse_isolation_on_exceptional_issue_and_authorization(): void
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

        // Quản lý Vinh không thể lập chứng từ cho Kho Trung tâm -> 403
        $this->actingAs($this->vinhManager)
            ->post(route('admin.inventory-documents.store'), [
                'document_type' => InventoryDocumentType::ExceptionalIssue->value,
                'operation_subtype' => 'damaged',
                'branch_id' => $this->centralWarehouse->id,
                'reference_code' => 'BB-HONG-99',
                'reason' => 'Cố lập phiếu cho kho không được phân quyền',
                'lines' => [
                    ['book_edition_id' => $this->edition->id, 'quantity' => 5],
                ],
            ])
            ->assertForbidden();

        // Phiếu xuất 15 cuốn tại Vinh (chỉ có 10) -> duyệt xong nhưng khi Ghi sổ PHẢI thất bại, KHÔNG trừ sang Kho TT (200)
        $service = app(InventoryDocumentService::class);
        $overDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalIssue->value,
            'operation_subtype' => 'damaged',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-HONG-01',
            'reason' => 'Xuất hủy sách hỏng tại Vinh',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 15],
            ],
        ], submitImmediately: true);
        $service->approveDocument($overDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $overDoc))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(InventoryDocumentStatus::Approved, $overDoc->fresh()->status);
        $this->assertSame(200, $warehouse->getEditionAvailability($this->edition->id, $this->centralWarehouse->id));
        $this->assertSame(10, $warehouse->getEditionAvailability($this->edition->id, $this->branchVinh->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($this->edition->id, $this->branchHanoi->id));

        // Phiếu xuất hợp lệ 5 cuốn tại Vinh -> ghi sổ thành công, chỉ giảm Vinh 10 -> 5, Kho TT giữ nguyên 200
        $validDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalIssue->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Thư viện trường tiểu học Vinh',
            'reference_code' => 'BB-TANG-02',
            'reason' => 'Biếu tặng sách đọc cộng đồng',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 5],
            ],
        ], submitImmediately: true);
        $service->approveDocument($validDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $validDoc))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(InventoryDocumentStatus::Posted, $validDoc->fresh()->status);
        $this->assertSame(200, $warehouse->getEditionAvailability($this->edition->id, $this->centralWarehouse->id));
        $this->assertSame(5, $warehouse->getEditionAvailability($this->edition->id, $this->branchVinh->id));
        $this->assertSame(0, $warehouse->getEditionAvailability($this->edition->id, $this->branchHanoi->id));
        $this->assertSame(205, (int) $this->edition->fresh()->stock_quantity);
    }

    public function test_per_line_known_unknown_and_zero_cost_are_preserved_without_fake_supplier(): void
    {
        $service = app(InventoryDocumentService::class);

        $book2 = Book::query()->create([
            'title' => 'Tắt Đèn',
            'slug' => 'tat-den-'.Str::lower(Str::random(5)),
            'status' => BookStatus::Published,
        ]);
        $edition2 = BookEdition::query()->create([
            'book_id' => $book2->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-DOC-002',
            'price_vnd' => 90000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);
        $edition3 = BookEdition::query()->create([
            'book_id' => $book2->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-DOC-003',
            'price_vnd' => 140000,
            'stock_quantity' => 0,
            'status' => EditionStatus::Active,
        ]);

        $doc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'gift',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Nhà tài trợ Văn học',
            'reference_code' => 'BB-NT-03',
            'reason' => 'Tiếp nhận 3 phiên bản với 3 chế độ giá vốn',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 10, 'cost_mode' => 'known', 'unit_cost_vnd' => 85000],
                ['book_edition_id' => $edition2->id, 'quantity' => 4, 'cost_mode' => 'unknown'],
                ['book_edition_id' => $edition3->id, 'quantity' => 6, 'cost_mode' => 'known', 'unit_cost_vnd' => 0],
            ],
        ], submitImmediately: true);

        $service->approveDocument($doc, $this->superAdmin);
        $service->postDocument($doc, $this->superAdmin);

        $lot1 = InventoryLot::query()->where('book_edition_id', $this->edition->id)->firstOrFail();
        $lot2 = InventoryLot::query()->where('book_edition_id', $edition2->id)->firstOrFail();
        $lot3 = InventoryLot::query()->where('book_edition_id', $edition3->id)->firstOrFail();

        $this->assertSame(85000, (int) $lot1->unit_cost_vnd);
        $this->assertNull($lot1->supplier_id);
        $this->assertNull($lot1->purchase_order_id);
        $this->assertNull($lot1->goods_receipt_id);

        $this->assertNull($lot2->unit_cost_vnd);
        $this->assertSame(0, (int) $lot3->unit_cost_vnd);
    }

    public function test_inventory_count_surplus_shortage_zero_below_reserved_and_stale_count_revalidation(): void
    {
        $warehouse = app(WarehouseInventoryService::class);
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

        $service = app(InventoryDocumentService::class);

        // 1. Kiểm kê nhỏ hơn giữ chỗ (3 < 4) -> thất bại khi ghi sổ
        $belowReservedDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-01',
            'reason' => 'Kiểm kê thấp hơn giữ chỗ',
            'lines' => [['book_edition_id' => $this->edition->id, 'quantity' => 3]],
        ], submitImmediately: true);
        $service->approveDocument($belowReservedDoc, $this->superAdmin);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $belowReservedDoc))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertSame(10, (int) $vinhLot->fresh()->remaining_quantity);

        // 2. Kiểm kê khớp tồn (10 == 10) -> ghi sổ thành công nhưng không tạo movement giả
        $movementCountBefore = InventoryMovement::query()->count();
        $zeroDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-02',
            'reason' => 'Kiểm kê khớp tồn',
            'lines' => [['book_edition_id' => $this->edition->id, 'quantity' => 10]],
        ], submitImmediately: true);
        $service->approveDocument($zeroDoc, $this->superAdmin);
        $service->postDocument($zeroDoc, $this->superAdmin);

        $this->assertSame(InventoryDocumentStatus::Posted, $zeroDoc->fresh()->status);
        $this->assertSame($movementCountBefore, InventoryMovement::query()->count());

        // 3. Stale-count revalidation: lập phiếu khi tồn = 10, sau đó tồn đổi thành 8 -> khi ghi sổ PHẢI bị từ chối!
        $staleDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-03',
            'reason' => 'Kiểm kê bị lỗi thời',
            'lines' => [['book_edition_id' => $this->edition->id, 'quantity' => 7]],
        ], submitImmediately: true);
        $service->approveDocument($staleDoc, $this->superAdmin);

        // Giả lập tồn kho thay đổi trước lúc ghi sổ
        $vinhLot->remaining_quantity = 8;
        $vinhLot->save();

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $staleDoc))
            ->assertRedirect()
            ->assertSessionHas('error', 'Tồn kho đã thay đổi từ lúc lập phiếu kiểm kê. Vui lòng kiểm kê lại.');

        $this->assertSame(InventoryDocumentStatus::Approved, $staleDoc->fresh()->status);

        // 4. Kiểm kê thiếu hợp lệ (8 -> 6, >= 4 giữ chỗ) và thừa hợp lệ (6 -> 11)
        $shortageDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-04',
            'reason' => 'Kiểm kê thiếu 2 cuốn',
            'lines' => [['book_edition_id' => $this->edition->id, 'quantity' => 6]],
        ], submitImmediately: true);
        $service->approveDocument($shortageDoc, $this->superAdmin);
        $service->postDocument($shortageDoc, $this->superAdmin);
        $this->assertSame(6, (int) $vinhLot->fresh()->remaining_quantity);

        $surplusDoc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::InventoryCount->value,
            'operation_subtype' => 'count_adjustment',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-KK-05',
            'reason' => 'Kiểm kê thừa 5 cuốn',
            'lines' => [['book_edition_id' => $this->edition->id, 'quantity' => 11, 'cost_mode' => 'known', 'unit_cost_vnd' => 92000]],
        ], submitImmediately: true);
        $service->approveDocument($surplusDoc, $this->superAdmin);
        $service->postDocument($surplusDoc, $this->superAdmin);
        $physicalAfterSurplus = (int) InventoryLot::query()
            ->where('branch_id', $this->branchVinh->id)
            ->where('book_edition_id', $this->edition->id)
            ->sum('remaining_quantity');
        $this->assertSame(11, $physicalAfterSurplus);
        $this->assertSame(7, (int) $this->edition->fresh()->stock_quantity); // 11 vật lý - 4 giữ chỗ = 7 khả dụng
    }

    public function test_duplicate_posting_is_idempotent_and_posted_document_cannot_be_cancelled(): void
    {
        $service = app(InventoryDocumentService::class);
        $doc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalReceipt->value,
            'operation_subtype' => 'opening_balance',
            'branch_id' => $this->branchVinh->id,
            'origin_or_recipient' => 'Tồn đầu kỳ Vinh',
            'reference_code' => 'BB-DK-09',
            'reason' => 'Nhập tồn đầu kỳ chống ghi sổ trùng',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 12, 'cost_mode' => 'unknown'],
            ],
        ], submitImmediately: true);

        $service->approveDocument($doc, $this->superAdmin);

        // Ghi sổ lần 1 -> thành công
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $doc))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(12, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::query()->count());

        // Ghi sổ lần 2 -> bị chặn, tồn kho KHÔNG tăng lên 24
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.post', $doc))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(12, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::query()->count());

        // Hủy chứng từ đã ghi sổ -> bị chặn
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory-documents.cancel', $doc))
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(InventoryDocumentStatus::Posted, $doc->fresh()->status);
    }

    public function test_legacy_direct_mutation_routes_are_blocked_without_mutating_stock(): void
    {
        $expectedMessage = 'Thao tác biến động tồn kho trực tiếp đã được thay thế bằng quy trình Chứng từ kho có phê duyệt.';

        // Web redirect + error flash
        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory.receive', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'quantity' => 10,
                'reason' => 'Thử bypass nhập kho trực tiếp',
            ])
            ->assertRedirect(route('admin.inventory-documents.create'))
            ->assertSessionHas('error', $expectedMessage);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory.issue', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'quantity' => 1,
                'reason' => 'Thử bypass xuất kho trực tiếp',
            ])
            ->assertRedirect(route('admin.inventory-documents.create'))
            ->assertSessionHas('error', $expectedMessage);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory.adjust', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'target_quantity' => 5,
                'reason' => 'Thử bypass điều chỉnh trực tiếp',
            ])
            ->assertRedirect(route('admin.inventory-documents.create'))
            ->assertSessionHas('error', $expectedMessage);

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory.bulk-receive'), [
                'branch_id' => $this->centralWarehouse->id,
                'items' => [['book_edition_id' => $this->edition->id, 'quantity' => 5]],
                'reason' => 'Thử bypass nhập hàng loạt trực tiếp',
            ])
            ->assertRedirect(route('admin.inventory-documents.create'))
            ->assertSessionHas('error', $expectedMessage);

        // JSON 422
        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.inventory.receive', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'quantity' => 10,
                'reason' => 'JSON bypass',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', $expectedMessage);

        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_legacy_direct_mutation_endpoints_fail_closed_even_when_inventory_documents_table_is_absent(): void
    {
        \Illuminate\Support\Facades\Schema::dropIfExists('inventory_document_lines');
        \Illuminate\Support\Facades\Schema::dropIfExists('inventory_documents');

        $expectedMessage = 'Thao tác biến động tồn kho trực tiếp đã bị vô hiệu hóa. Quy trình Chứng từ kho có phê duyệt chưa được khởi tạo cơ sở dữ liệu.';

        $this->actingAs($this->superAdmin)
            ->post(route('admin.inventory.receive', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'quantity' => 10,
                'reason' => 'Bypass khi chưa chạy migration',
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error', $expectedMessage);

        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.inventory.issue', $this->edition), [
                'branch_id' => $this->centralWarehouse->id,
                'quantity' => 5,
                'reason' => 'Bypass xuất kho khi chưa chạy migration',
            ])
            ->assertStatus(503)
            ->assertJsonPath('code', 'inventory.document_workflow_not_initialized');

        $this->assertSame(0, (int) $this->edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_multi_lot_fifo_issue_preserves_complete_per_lot_traceability_and_exact_cost(): void
    {
        $warehouse = app(WarehouseInventoryService::class);

        $lot1 = $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->branchVinh->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 70000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'acquired_at' => now()->subDays(5),
        ]);

        $lot2 = $warehouse->createLot([
            'book_edition_id' => $this->edition->id,
            'branch_id' => $this->branchVinh->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80000,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'acquired_at' => now()->subDays(2),
        ]);

        $warehouse->syncEditionProjection($this->edition->id);

        $service = app(InventoryDocumentService::class);
        $doc = $service->createDocument($this->vinhManager, [
            'document_type' => InventoryDocumentType::ExceptionalIssue->value,
            'operation_subtype' => 'damaged',
            'branch_id' => $this->branchVinh->id,
            'reference_code' => 'BB-FIFO-001',
            'reason' => 'Xuất hủy 15 cuốn qua 2 lô FIFO',
            'lines' => [
                ['book_edition_id' => $this->edition->id, 'quantity' => 15],
            ],
        ], submitImmediately: true);

        $service->approveDocument($doc, $this->superAdmin);
        $service->postDocument($doc, $this->superAdmin);

        // Kiểm tra tồn còn lại của từng lô: LOT-1 = 0, LOT-2 = 5
        $this->assertSame(0, (int) $lot1->fresh()->remaining_quantity);
        $this->assertSame(5, (int) $lot2->fresh()->remaining_quantity);
        $this->assertSame(5, (int) $this->edition->fresh()->stock_quantity);

        // Kiểm tra 2 dòng InventoryMovement riêng biệt liên kết trực tiếp về InventoryDocument cho 2 lô FIFO đã tiêu thụ
        $movements = $doc->movements()->orderBy('id')->get();
        $this->assertCount(2, $movements);
        $this->assertSame((int) $lot1->id, (int) $movements[0]->inventory_lot_id);
        $this->assertSame(70000, (int) InventoryLot::query()->findOrFail($movements[0]->inventory_lot_id)->unit_cost_vnd);
        $this->assertSame(-10, (int) $movements[0]->quantity_delta);
        $this->assertSame((int) $lot2->id, (int) $movements[1]->inventory_lot_id);
        $this->assertSame(80000, (int) InventoryLot::query()->findOrFail($movements[1]->inventory_lot_id)->unit_cost_vnd);
        $this->assertSame(-5, (int) $movements[1]->quantity_delta);

        // Kiểm tra AuditLog lưu đầy đủ danh sách lô tiêu thụ và tổng giá vốn = 10*70k + 5*80k = 1.100.000 đ
        $audit = \App\Models\AuditLog::query()
            ->latest('id')
            ->get()
            ->first(static fn ($log): bool => is_array($log->new_values) && isset($log->new_values['consumed_lots']));
        $this->assertNotNull($audit);

        $consumed = $audit->new_values['consumed_lots'] ?? [];
        $this->assertCount(2, $consumed);
        $this->assertSame(1100000, (int) ($audit->new_values['total_cost_vnd'] ?? 0));
    }

    public function test_inventory_index_pending_inbound_po_count_includes_supplier_confirmed_and_partially_received(): void
    {
        $supplier = \App\Models\Supplier::query()->create([
            'code' => 'NCC-INB',
            'name' => 'Nhà cung cấp Inbound',
            'status' => \App\Enums\SupplierStatus::Active,
        ]);

        \App\Models\PurchaseOrder::query()->create([
            'po_code' => 'PO-INB-001',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => \App\Enums\PurchaseOrderStatus::SupplierConfirmed,
            'total_amount_vnd' => 1000000,
            'created_by' => $this->superAdmin->id,
        ]);

        \App\Models\PurchaseOrder::query()->create([
            'po_code' => 'PO-INB-002',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => \App\Enums\PurchaseOrderStatus::PartiallyReceived,
            'total_amount_vnd' => 2000000,
            'created_by' => $this->superAdmin->id,
        ]);

        \App\Models\PurchaseOrder::query()->create([
            'po_code' => 'PO-INB-003',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => \App\Enums\PurchaseOrderStatus::Draft,
            'total_amount_vnd' => 500000,
            'created_by' => $this->superAdmin->id,
        ]);

        $this->actingAs($this->superAdmin)
            ->get(route('admin.inventory.index'))
            ->assertOk()
            ->assertViewHas('pendingInboundPoCount', 2);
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
