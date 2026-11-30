<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\FulfillmentMethod;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\StaffAccessStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Publisher;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Orders\OrderService;
use App\Services\Storefront\ShoppingCartService;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Kiểm thử tích hợp cho phân hệ Quản lý Kho hàng Quản trị & Hợp nhất Phí vận chuyển:
 * - Nhập kho thủ công, xuất kho thủ công, điều chỉnh kiểm kê (kể cả no-op) và nhập kho hàng loạt nguyên tử.
 * - Từ chối thao tác tồn kho trên phiên bản eBook và số lượng không hợp lệ / vượt giới hạn.
 * - Phân quyền Super Admin hiệu lực (khách hàng và nhân sự thường nhận 403 trên mọi tuyến `/quan-tri/kho-hang*`).
 * - Bất biến lũy đẳng chống gửi trùng bằng `idempotency_key`.
 * - Luồng tích hợp đầy đủ: 0 tồn kho -> nhập kho -> giỏ hàng -> đặt hàng COD -> hủy đơn hoàn kho 1 lần -> sổ cái lịch sử kho.
 * - Hợp nhất nguồn chân lý tính phí vận chuyển giữa `ShoppingCartService::calculateShippingFeeVnd()` và `OrderService`.
 */
class AdminInventoryManagementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);
        $this->seed(RoleAndPermissionSeeder::class);
        $this->seed(CentralWarehouseSeeder::class);
    }

    private function createSuperAdmin(): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị viên Kho Cấp cao',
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

    private function createBranchStaff(): User
    {
        $user = User::factory()->create([
            'name' => 'Nhân viên Chi nhánh',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
            'email_verified_at' => now(),
        ]);

        $branch = Branch::query()->create([
            'code' => 'BR-INV-'.Str::upper(Str::random(4)),
            'name' => 'Chi nhánh Kiểm thử Kho',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
            'address' => 'Số 10 Nguyễn Huệ, Quận 1, TP.HCM',
            'phone' => '0281234567',
        ]);

        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
            'assigned_at' => now(),
        ]);

        $branchRole = Role::query()->where('code', 'staff')->first();
        if ($branchRole !== null) {
            BranchRoleAssignment::query()->create([
                'user_id' => $user->id,
                'branch_id' => $branch->id,
                'role_id' => $branchRole->id,
            ]);
        }

        return $user;
    }

    private function createCustomer(string $name = 'Nguyễn Văn Độc Giả'): User
    {
        return User::factory()->create([
            'name' => $name,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
            'email_verified_at' => now(),
        ]);
    }

    /**
     * @return array{book: Book, edition: BookEdition}
     */
    private function createCatalogProduct(
        string $title,
        int $priceVnd,
        int $stockQuantity,
        BookFormat $format = BookFormat::Printed,
        BookStatus $bookStatus = BookStatus::Published,
        EditionStatus $editionStatus = EditionStatus::Active,
        string $editionLabel = 'Bìa mềm',
    ): array {
        $category = BookCategory::query()->firstOrCreate(
            ['slug' => 'van-hoc-kho-hang'],
            ['name' => 'Văn học Kho hàng', 'is_active' => true, 'sort_order' => 1]
        );
        $publisher = Publisher::query()->firstOrCreate(
            ['slug' => 'nxb-kho-hang'],
            ['name' => 'NXB Kho hàng', 'is_active' => true]
        );

        $book = Book::query()->create([
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'primary_category_id' => $category->id,
            'publisher_id' => $publisher->id,
            'language' => 'vi',
            'status' => $bookStatus,
        ]);

        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => $format,
            'edition_label' => $editionLabel,
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price_vnd' => $priceVnd,
            'stock_quantity' => $stockQuantity,
            'status' => $editionStatus,
        ]);

        return ['book' => $book, 'edition' => $edition];
    }

    public function test_manual_stock_receipt_updates_stock_atomically_and_records_movement_and_audit(): void
    {
        $admin = $this->createSuperAdmin();
        $product = $this->createCatalogProduct('Nhà Giả Kim', 120000, 4);
        $edition = $product['edition'];

        $this->actingAs($admin)
            ->get(route('admin.inventory.index'))
            ->assertOk()
            ->assertSee('Quản lý kho hàng')
            ->assertSee('Nhà Giả Kim');

        $response = $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.receive', $edition), [
                'quantity' => 15,
                'reason' => 'Nhập hàng từ nhà phát hành đợt 1',
                'notes' => 'Phiếu nhập PN-001',
                'idempotency_key' => (string) Str::uuid(),
            ]);

        $response->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(19, $edition->fresh()->stock_quantity);

        $movement = InventoryMovement::query()->where('book_edition_id', $edition->id)->first();
        $this->assertNotNull($movement);
        $this->assertNull($movement->order_id);
        $this->assertSame($admin->id, $movement->actor_id);
        $this->assertSame(InventoryMovementType::ManualReceipt, $movement->movement_type);
        $this->assertSame('Nhập kho thủ công', $movement->movement_type->label());
        $this->assertSame(15, $movement->quantity_delta);
        $this->assertSame(4, $movement->stock_before);
        $this->assertSame(19, $movement->stock_after);
        $this->assertStringContainsString('Nhập hàng từ nhà phát hành đợt 1', (string) $movement->reason);

        $audit = AuditLog::query()
            ->where('action', AuditAction::InventoryAdjusted->value)
            ->where('subject_type', 'book_edition')
            ->where('subject_id', $edition->id)
            ->first();

        $this->assertNotNull($audit);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame(4, $audit->old_values['stock_quantity']);
        $this->assertSame(19, $audit->new_values['stock_quantity']);
        $this->assertSame(15, $audit->new_values['delta']);
        $this->assertSame(InventoryMovementType::ManualReceipt->value, $audit->new_values['movement_type']);
    }

    public function test_manual_stock_issue_reduces_stock_and_rejects_negative_final_stock(): void
    {
        $admin = $this->createSuperAdmin();
        $product = $this->createCatalogProduct('Đắc Nhân Tâm', 95000, 5);
        $edition = $product['edition'];

        // 1. Xuất kho hợp lệ: 5 -> 2
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.issue', $edition), [
                'quantity' => 3,
                'reason' => 'Xuất hủy sách hư hại do vận chuyển',
                'notes' => 'Biên bản BB-01',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(2, $edition->fresh()->stock_quantity);

        $movement = InventoryMovement::query()->where('book_edition_id', $edition->id)->first();
        $this->assertNotNull($movement);
        $this->assertNull($movement->order_id);
        $this->assertSame(InventoryMovementType::ManualIssue, $movement->movement_type);
        $this->assertSame('Xuất kho thủ công', $movement->movement_type->label());
        $this->assertSame(-3, $movement->quantity_delta);
        $this->assertSame(5, $movement->stock_before);
        $this->assertSame(2, $movement->stock_after);

        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // 2. Xuất vượt tồn kho hiện có (yêu cầu 3 khi chỉ còn 2): từ chối, không ghi thêm movement/audit
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.issue', $edition), [
                'quantity' => 3,
                'reason' => 'Xuất vượt tồn kho',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error');

        $this->assertSame(2, $edition->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('book_edition_id', $edition->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // 3. Kiểm tra tầng dịch vụ ném ngoại lệ mã 422 khi xuất quá tồn kho
        try {
            app(OrderInventoryService::class)->issueStock($edition, 10, $admin, 'Kiểm tra ngoại lệ 422');
            $this->fail('Phải ném DomainInvariantException khi xuất kho vượt tồn.');
        } catch (DomainInvariantException $exception) {
            $this->assertSame(422, $exception->statusCode);
            $this->assertSame('inventory.insufficient_stock', $exception->invariantCode);
        }
    }

    public function test_stock_count_adjustment_computes_delta_handles_noop_and_rejects_invalid_targets(): void
    {
        $admin = $this->createSuperAdmin();
        $product = $this->createCatalogProduct('Tuổi Trẻ Đáng Giá Bao Nhiêu', 85000, 10);
        $edition = $product['edition'];

        // 1. No-op khi target === current (10 === 10): không ghi movement và không ghi audit
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $edition), [
                'target_quantity' => 10,
                'reason' => 'Kiểm kê định kỳ khớp số liệu',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success', 'Số lượng tồn kho không thay đổi.');

        $this->assertSame(10, $edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // 2. Điều chỉnh giảm (10 -> 7, delta = -3)
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $edition), [
                'target_quantity' => 7,
                'reason' => 'Kiểm kê thực tế hao hụt 3 cuốn',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(7, $edition->fresh()->stock_quantity);

        $downMovement = InventoryMovement::query()->latest('id')->first();
        $this->assertNotNull($downMovement);
        $this->assertSame(InventoryMovementType::ManualAdjustment, $downMovement->movement_type);
        $this->assertSame(-3, $downMovement->quantity_delta);
        $this->assertSame(10, $downMovement->stock_before);
        $this->assertSame(7, $downMovement->stock_after);

        // 3. Điều chỉnh tăng (7 -> 12, delta = +5)
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $edition), [
                'target_quantity' => 12,
                'reason' => 'Tìm thấy 5 cuốn trong thùng dự phòng',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(12, $edition->fresh()->stock_quantity);
        $upMovement = InventoryMovement::query()->latest('id')->first();
        $this->assertSame(5, $upMovement->quantity_delta);
        $this->assertSame(7, $upMovement->stock_before);
        $this->assertSame(12, $upMovement->stock_after);
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // 4. Từ chối số âm và số vượt ngưỡng tối đa
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $edition), [
                'target_quantity' => -1,
                'reason' => 'Giá trị âm không hợp lệ',
            ])
            ->assertSessionHasErrors('target_quantity');

        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $edition), [
                'target_quantity' => OrderInventoryService::MAX_STOCK_QUANTITY + 1,
                'reason' => 'Vượt quá giới hạn tối đa',
            ])
            ->assertSessionHasErrors('target_quantity');

        $this->assertSame(12, $edition->fresh()->stock_quantity);
        $this->assertSame(2, InventoryMovement::query()->count());
    }

    public function test_bulk_stock_receipt_is_atomic_and_rolls_back_entire_batch_on_failure(): void
    {
        $admin = $this->createSuperAdmin();
        $printedA = $this->createCatalogProduct('Sách In A', 100000, 2);
        $printedB = $this->createCatalogProduct('Sách In B', 110000, 3);
        $ebook = $this->createCatalogProduct('Sách Điện Tử C', 60000, 0, BookFormat::Ebook, editionLabel: 'eBook EPUB');

        // 1. Lô chứa 1 sách in hợp lệ + 1 eBook -> phải rollback toàn bộ (Sách In A vẫn là 2, 0 movement, 0 audit)
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.bulk-receive'), [
                'items' => [
                    ['book_edition_id' => $printedA['edition']->id, 'quantity' => 10],
                    ['book_edition_id' => $ebook['edition']->id, 'quantity' => 5],
                ],
                'reason' => 'Nhập kho hàng loạt có lẫn eBook',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error');

        $this->assertSame(2, $printedA['edition']->fresh()->stock_quantity);
        $this->assertSame(0, $ebook['edition']->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // 2. Lô hợp lệ gồm cả 2 sách in -> cập nhật đồng thời và ghi đủ 2 movement + 2 audit
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.bulk-receive'), [
                'items' => [
                    ['book_edition_id' => $printedA['edition']->id, 'quantity' => 8],
                    ['book_edition_id' => $printedB['edition']->id, 'quantity' => 12],
                ],
                'reason' => 'Nhập kho lô hàng đầu tuần',
                'notes' => 'Lô NH-2026-01',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(10, $printedA['edition']->fresh()->stock_quantity);
        $this->assertSame(15, $printedB['edition']->fresh()->stock_quantity);
        $this->assertSame(2, InventoryMovement::query()->count());
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());
    }

    public function test_rejects_ebook_edition_mutations_and_invalid_quantities(): void
    {
        $admin = $this->createSuperAdmin();
        $ebook = $this->createCatalogProduct('Ebook Kỹ Thuật', 75000, 0, BookFormat::Ebook, editionLabel: 'PDF/EPUB');
        $printed = $this->createCatalogProduct('Sách In Kiểm Định', 120000, 5);

        // Từ chối nhập / xuất / điều chỉnh trên eBook
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.receive', $ebook['edition']), [
                'quantity' => 5,
                'reason' => 'Thử nhập kho eBook',
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.issue', $ebook['edition']), [
                'quantity' => 1,
                'reason' => 'Thử xuất kho eBook',
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error');

        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.adjust', $ebook['edition']), [
                'target_quantity' => 10,
                'reason' => 'Thử điều chỉnh eBook',
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('error');

        $this->assertSame(0, $ebook['edition']->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());

        // Từ chối số lượng <= 0 hoặc vượt quá 100.000 trên FormRequest
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.receive', $printed['edition']), [
                'quantity' => 0,
                'reason' => 'Số lượng bằng 0',
            ])
            ->assertSessionHasErrors('quantity');

        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.receive', $printed['edition']), [
                'quantity' => 100001,
                'reason' => 'Số lượng vượt ngưỡng FormRequest',
            ])
            ->assertSessionHasErrors('quantity');

        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.issue', $printed['edition']), [
                'quantity' => -2,
                'reason' => 'Số lượng xuất âm',
            ])
            ->assertSessionHasErrors('quantity');

        $this->assertSame(5, $printed['edition']->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_authorization_blocks_customers_and_non_super_admin_staff_with_403(): void
    {
        $customer = $this->createCustomer();
        $branchStaff = $this->createBranchStaff();
        $printed = $this->createCatalogProduct('Sách Bảo Mật', 130000, 10);
        $edition = $printed['edition'];

        $routes = [
            ['GET', route('admin.inventory.index'), []],
            ['GET', route('admin.inventory.movements'), []],
            ['POST', route('admin.inventory.receive', $edition), ['quantity' => 5, 'reason' => 'Trái phép']],
            ['POST', route('admin.inventory.issue', $edition), ['quantity' => 1, 'reason' => 'Trái phép']],
            ['POST', route('admin.inventory.adjust', $edition), ['target_quantity' => 3, 'reason' => 'Trái phép']],
            ['POST', route('admin.inventory.bulk-receive'), [
                'items' => [['book_edition_id' => $edition->id, 'quantity' => 2]],
                'reason' => 'Trái phép',
            ]],
        ];

        // Khách chưa đăng nhập -> chuyển hướng đăng nhập
        $this->get(route('admin.inventory.index'))->assertRedirect(route('login'));

        foreach ([$customer, $branchStaff] as $unauthorizedUser) {
            foreach ($routes as [$method, $url, $payload]) {
                $response = $this->actingAs($unauthorizedUser)->call($method, $url, $payload);
                $response->assertForbidden();
            }
        }

        $this->assertSame(10, $edition->fresh()->stock_quantity);
        $this->assertSame(0, InventoryMovement::query()->count());
    }

    public function test_duplicate_submission_idempotency_prevents_double_mutation(): void
    {
        $admin = $this->createSuperAdmin();
        $printed = $this->createCatalogProduct('Sách Chống Gửi Trùng', 150000, 10);
        $edition = $printed['edition'];

        $receiveKey = 'idem-receive-'.Str::uuid();

        // Gửi 2 lần cùng idempotency_key cho nhập kho
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($admin)
                ->from(route('admin.inventory.index'))
                ->post(route('admin.inventory.receive', $edition), [
                    'quantity' => 6,
                    'reason' => 'Nhập kho có khóa chống trùng',
                    'idempotency_key' => $receiveKey,
                ])
                ->assertRedirect(route('admin.inventory.index'))
                ->assertSessionHas('success');
        }

        $this->assertSame(16, $edition->fresh()->stock_quantity);
        $this->assertSame(1, InventoryMovement::query()->where('book_edition_id', $edition->id)->count());
        $this->assertSame(1, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());

        // Gửi 2 lần cùng idempotency_key cho nhập kho hàng loạt
        $bulkKey = 'idem-bulk-'.Str::uuid();
        for ($i = 0; $i < 2; $i++) {
            $this->actingAs($admin)
                ->from(route('admin.inventory.index'))
                ->post(route('admin.inventory.bulk-receive'), [
                    'items' => [['book_edition_id' => $edition->id, 'quantity' => 4]],
                    'reason' => 'Nhập kho hàng loạt có khóa chống trùng',
                    'idempotency_key' => $bulkKey,
                ])
                ->assertRedirect(route('admin.inventory.index'))
                ->assertSessionHas('success');
        }

        $this->assertSame(20, $edition->fresh()->stock_quantity);
        $this->assertSame(2, InventoryMovement::query()->where('book_edition_id', $edition->id)->count());
        $this->assertSame(2, AuditLog::query()->where('action', AuditAction::InventoryAdjusted->value)->count());
    }

    public function test_full_storefront_cod_checkout_and_cancellation_integration_with_movement_history(): void
    {
        Notification::fake();

        $admin = $this->createSuperAdmin();
        $customer = $this->createCustomer('Lê Minh Khôi');
        $product = $this->createCatalogProduct('Cây Cam Ngọt Của Tôi', 108000, 0);
        $edition = $product['edition'];

        // 1. Sản phẩm tồn kho = 0 bị chặn thêm vào giỏ hàng
        $this->actingAs($customer)
            ->from(route('storefront.books.show', $product['book']))
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $edition->id,
                'quantity' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, app(ShoppingCartService::class)->getValidatedCart()['total_quantity']);

        // 2. Quản trị viên nhập kho 1 cuốn
        $this->actingAs($admin)
            ->from(route('admin.inventory.index'))
            ->post(route('admin.inventory.receive', $edition), [
                'quantity' => 1,
                'reason' => 'Nhập bổ sung 1 cuốn phục vụ kiểm thử đặt hàng',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect(route('admin.inventory.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, $edition->fresh()->stock_quantity);

        // 3. Storefront cho phép thêm số lượng 1 và chặn số lượng 2
        $this->actingAs($customer)
            ->post(route('storefront.cart.store'), [
                'book_edition_id' => $edition->id,
                'quantity' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($customer)
            ->from(route('storefront.cart.index'))
            ->patch(route('storefront.cart.update', $edition), [
                'quantity' => 2,
            ])
            ->assertRedirect(route('storefront.cart.index'))
            ->assertSessionHas('error');

        $this->assertSame(1, app(ShoppingCartService::class)->getValidatedCart()['total_quantity']);

        // 4. Khách hàng hoàn tất đặt hàng COD -> tồn kho giảm về 0 và ghi sổ order_deduction
        $checkoutResponse = $this->actingAs($customer)
            ->post(route('storefront.checkout.store'), [
                'recipient_name' => 'Lê Minh Khôi',
                'recipient_phone' => '0909123456',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => 'Số 45 Lê Lợi, Phường Bến Nghé, Quận 1, TP. Hồ Chí Minh',
                'delivery_note' => 'Gọi trước khi giao',
                'payment_method' => PaymentMethod::Cod->value,
                'selected_edition_ids' => [$edition->id],
                'idempotency_key' => (string) Str::uuid(),
            ]);

        $order = Order::query()->firstOrFail();
        $checkoutResponse->assertRedirect(route('storefront.checkout.confirmation', ['orderCode' => $order->order_code]));

        $this->assertSame(0, $edition->fresh()->stock_quantity);
        $this->assertNotNull($order->stock_deducted_at);
        $this->assertNull($order->stock_restored_at);

        // 5. Khách hàng hủy đơn -> hoàn kho về 1 đúng 1 lần (order_cancellation_restore)
        $this->actingAs($customer)
            ->post(route('storefront.orders.cancel', ['orderCode' => $order->order_code]), [
                'cancellation_reason' => 'Đổi ý không mua nữa',
            ])
            ->assertRedirect(route('storefront.orders.show', ['orderCode' => $order->order_code]))
            ->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(1, $edition->fresh()->stock_quantity);
        $this->assertNotNull($order->stock_restored_at);

        // Gọi lại hoàn kho lần 2 phải là no-op (không cộng tồn kho lên 2)
        $this->assertFalse(app(OrderInventoryService::class)->restoreForOrder($order, $customer, 'Thử hoàn lại lần 2'));
        $this->assertSame(1, $edition->fresh()->stock_quantity);

        // 6. Kiểm tra thứ tự biến động trong CSDL và trên trang Lịch sử biến động kho
        $movements = InventoryMovement::query()
            ->where('book_edition_id', $edition->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(3, $movements);
        $this->assertSame(InventoryMovementType::ManualReceipt, $movements[0]->movement_type);
        $this->assertSame(1, $movements[0]->quantity_delta);
        $this->assertSame(InventoryMovementType::OrderDeduction, $movements[1]->movement_type);
        $this->assertSame(-1, $movements[1]->quantity_delta);
        $this->assertSame($order->id, $movements[1]->order_id);
        $this->assertSame(InventoryMovementType::OrderCancellationRestore, $movements[2]->movement_type);
        $this->assertSame(1, $movements[2]->quantity_delta);
        $this->assertSame($order->id, $movements[2]->order_id);

        $this->actingAs($admin)
            ->get(route('admin.inventory.movements', ['edition_id' => $edition->id]))
            ->assertOk()
            ->assertSee('Cây Cam Ngọt Của Tôi')
            ->assertSee('Nhập kho thủ công')
            ->assertSee('Trừ kho khi đặt hàng')
            ->assertSee('Hoàn kho khi hủy đơn')
            ->assertSee($order->order_code);
    }

    public function test_shipping_fee_consolidation_matches_between_cart_service_and_order_service(): void
    {
        Notification::fake();

        $customer = $this->createCustomer('Phạm Thu Hà');
        $product = $this->createCatalogProduct('Sách Kiểm Thử Phí Vận Chuyển', 350000, 10);
        $edition = $product['edition'];
        $orderService = app(OrderService::class);

        // Kịch bản A: free_shipping_threshold_vnd = 300000, subtotal = 350000 -> miễn phí ship (0 ₫)
        Config::set('bookstore.checkout.standard_shipping_fee_vnd', 30000);
        Config::set('bookstore.checkout.free_shipping_threshold_vnd', 300000);

        $expectedFreeFee = ShoppingCartService::calculateShippingFeeVnd(350000, true, FulfillmentMethod::StandardDelivery->value);
        $this->assertSame(0, $expectedFreeFee);
        $this->assertSame(30000, ShoppingCartService::calculateShippingFeeVnd(250000, true, FulfillmentMethod::StandardDelivery->value));
        $this->assertSame(0, ShoppingCartService::calculateShippingFeeVnd(250000, true, FulfillmentMethod::BranchPickup->value));
        $this->assertSame(0, ShoppingCartService::calculateShippingFeeVnd(250000, false, FulfillmentMethod::StandardDelivery->value));

        $orderA = $orderService->placeOrder(
            customer: $customer,
            validatedCartLines: [['edition_id' => $edition->id, 'quantity' => 1]],
            checkoutData: [
                'recipient_name' => 'Phạm Thu Hà',
                'recipient_phone' => '0911223344',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => 'Số 10 Trần Hưng Đạo, Hà Nội',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );
        $this->assertSame($expectedFreeFee, $orderA->shipping_fee_vnd);
        $this->assertSame(350000, $orderA->grand_total_vnd);

        // Kịch bản B: free_shipping_threshold_vnd = 0 (tắt miễn phí ship) -> cả hai dịch vụ đều tính 30.000 ₫ dù subtotal = 350.000 ₫
        Config::set('bookstore.checkout.free_shipping_threshold_vnd', 0);

        $expectedStandardFee = ShoppingCartService::calculateShippingFeeVnd(350000, true, FulfillmentMethod::StandardDelivery->value);
        $this->assertSame(30000, $expectedStandardFee);

        $orderB = $orderService->placeOrder(
            customer: $customer,
            validatedCartLines: [['edition_id' => $edition->id, 'quantity' => 1]],
            checkoutData: [
                'recipient_name' => 'Phạm Thu Hà',
                'recipient_phone' => '0911223344',
                'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
                'shipping_address' => 'Số 10 Trần Hưng Đạo, Hà Nội',
                'payment_method' => PaymentMethod::Cod->value,
                'idempotency_key' => (string) Str::uuid(),
            ],
        );
        $this->assertSame($expectedStandardFee, $orderB->shipping_fee_vnd);
        $this->assertSame(380000, $orderB->grand_total_vnd);
    }
}
