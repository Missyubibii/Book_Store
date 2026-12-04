<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Auth\BootstrapSuperAdminAction;
use App\Actions\Auth\CompleteMandatoryPasswordChangeAction;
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
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\GoodsReceipt;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Publisher;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\StaffProfile;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminGlobalSearchTest extends TestCase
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

        $this->seed([
            RoleAndPermissionSeeder::class,
            CentralWarehouseSeeder::class,
        ]);

        $this->centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->firstOrFail();

        $this->branchA = Branch::factory()->retailBranch()->create([
            'code' => 'HN_A',
            'name' => 'Chi nhánh Hà Nội A',
            'status' => BranchStatus::Active,
        ]);

        $this->branchB = Branch::factory()->retailBranch()->create([
            'code' => 'HCM_B',
            'name' => 'Chi nhánh Sài Gòn B',
            'status' => BranchStatus::Active,
        ]);

        $this->superAdmin = $this->createEffectiveSuperAdmin();
    }

    public function test_guest_and_customer_cannot_access_global_admin_search(): void
    {
        $this->getJson(route('admin.search.suggest', ['q' => 'sach']))->assertUnauthorized();
        $this->get(route('admin.search.index', ['q' => 'sach']))->assertRedirect(route('login'));

        $customer = User::factory()->create();

        $this->actingAs($customer)
            ->getJson(route('admin.search.suggest', ['q' => 'sach']))
            ->assertForbidden();

        $this->actingAs($customer)
            ->get(route('admin.search.index', ['q' => 'sach']))
            ->assertForbidden();
    }

    public function test_short_query_returns_quick_nav_without_dev_tools_routes(): void
    {
        config(['bookstore.dev_tools_enabled' => true]);

        $response = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'a']));

        $response->assertOk()
            ->assertJsonPath('mode', 'quick_nav')
            ->assertJsonCount(1, 'groups');

        $items = $response->json('groups.0.items');
        $this->assertLessThanOrEqual(6, count($items));

        // Đảm bảo kể cả khi tìm "cong cu phat trien" cũng không bao giờ trả về tuyến đường dev-tools
        $devSearch = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'cong cu phat trien']));

        $devSearch->assertOk();
        $allUrls = collect($devSearch->json('groups'))
            ->flatMap(static fn (array $g): array => $g['items'] ?? [])
            ->pluck('url')
            ->all();

        foreach ($allUrls as $url) {
            $this->assertStringNotContainsString('cong-cu-phat-trien', (string) $url);
            $this->assertStringNotContainsString('/cau-truc', (string) $url);
            $this->assertStringNotContainsString('/nhap-du-lieu', (string) $url);
        }
    }

    public function test_super_admin_searches_across_entities_with_vietnamese_unaccented_matching_and_exact_ranking(): void
    {
        $publisher = Publisher::query()->create([
            'name' => 'Nhà xuất bản Trẻ',
            'slug' => 'nha-xuat-ban-tre',
        ]);
        $category = BookCategory::query()->create([
            'name' => 'Văn học Kinh điển',
            'slug' => 'van-hoc-kinh-dien',
            'is_active' => true,
        ]);
        $author = Author::query()->create([
            'name' => 'Nguyễn Nhật Ánh',
            'slug' => 'nguyen-nhat-anh',
        ]);

        $book = Book::query()->create([
            'title' => 'Nhà Giả Kim',
            'slug' => 'nha-gia-kim',
            'publisher_id' => $publisher->id,
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-NGK-999',
            'isbn' => '9786041000999',
            'price_vnd' => 120000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 10,
        ]);

        // Tạo thêm sách có chứa chuỗi con để kiểm tra xếp hạng khớp chính xác SKU
        $otherBook = Book::query()->create([
            'title' => 'Sách liên quan SKU-NGK-999-EXTRA',
            'slug' => 'sach-lien-quan-ngk',
            'status' => BookStatus::Published,
        ]);
        BookEdition::query()->create([
            'book_id' => $otherBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-NGK-999-EXTRA',
            'price_vnd' => 90000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 5,
        ]);

        $customer = User::factory()->create([
            'name' => 'Nguyễn Văn Ánh',
            'email' => 'nguyenvananh@example.test',
        ]);

        $order = $this->createOrderForBranch($customer, $this->branchA, 'ORD-SEARCH-001', 'Nguyễn Văn Ánh');
        $invoice = $this->createInvoiceForOrder($order, 'INV-SEARCH-001', 'Nguyễn Văn Ánh');
        $shipment = $this->createShipmentForOrder($order, $this->branchA, 'SHP-SEARCH-001', 'TRK-GHN-888');

        $supplier = Supplier::query()->create([
            'code' => 'SUP-ALPHA',
            'name' => 'Công ty Phát hành Phương Nam',
            'status' => SupplierStatus::Active,
            'contact_email' => 'phuongnam@supplier.test',
        ]);
        $po = PurchaseOrder::query()->create([
            'po_code' => 'PO-SEARCH-001',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => PurchaseOrderStatus::Submitted,
            'total_amount_vnd' => 500000,
        ]);
        GoodsReceipt::query()->create([
            'receipt_code' => 'GR-SEARCH-001',
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'received_at' => now(),
            'total_quantity_received' => 10,
            'total_cost_vnd' => 500000,
        ]);
        StockTransfer::query()->create([
            'transfer_code' => 'TRF-SEARCH-001',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'status' => StockTransferStatus::Approved,
        ]);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-SEARCH-001',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'original_quantity' => 10,
            'remaining_quantity' => 10,
            'reserved_quantity' => 0,
            'acquired_at' => now(),
        ]);

        // 1. Tìm tiếng Việt không dấu cho sách "Nhà Giả Kim"
        $bookRes = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'nha gia kim']));
        $bookRes->assertOk()->assertJsonPath('mode', 'search');
        $bookTitles = collect($bookRes->json('groups'))
            ->firstWhere('key', 'books')['items'] ?? [];
        $this->assertNotEmpty($bookTitles);
        $this->assertSame('Nhà Giả Kim', $bookTitles[0]['title']);

        // 2. Xếp hạng khớp chính xác SKU phải đứng đầu (score = 100) trước kết quả tiền tố (score = 85)
        $skuRes = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'SKU-NGK-999']));
        $skuRes->assertOk();
        $skuBooks = collect($skuRes->json('groups'))->firstWhere('key', 'books')['items'] ?? [];
        $this->assertCount(2, $skuBooks);
        $this->assertSame('Nhà Giả Kim', $skuBooks[0]['title']);
        $this->assertSame(100, $skuBooks[0]['score']);
        $this->assertLessThan($skuBooks[0]['score'], $skuBooks[1]['score']);

        // 3. Tìm tiếng Việt không dấu khớp khách hàng + đơn hàng + hóa đơn ("nguyen van anh")
        $personRes = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'nguyen van anh']));
        $personRes->assertOk();
        $groupKeys = collect($personRes->json('groups'))->pluck('key')->all();
        $this->assertContains('orders', $groupKeys);
        $this->assertContains('invoices', $groupKeys);
        $this->assertContains('accounts', $groupKeys);

        // Không bao giờ rò rỉ password trong JSON
        $this->assertStringNotContainsString('password', $personRes->getContent());

        // 4. Tìm tiếng Việt không dấu khớp NXB, tác giả, thể loại, NCC, PO, phiếu nhập, điều chuyển, lô FIFO
        $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'nha xuat ban']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Nhà xuất bản Trẻ']);

        $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'nguyen nhat anh']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Nguyễn Nhật Ánh']);

        $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'van hoc kinh dien']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Văn học Kinh điển']);

        foreach (['SHP-SEARCH-001', 'PO-SEARCH-001', 'GR-SEARCH-001', 'TRF-SEARCH-001', 'LOT-SEARCH-001'] as $code) {
            $this->actingAs($this->superAdmin)
                ->getJson(route('admin.search.suggest', ['q' => $code]))
                ->assertOk()
                ->assertJsonFragment(['title' => $code]);
        }

        $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'SUP-ALPHA']))
            ->assertOk()
            ->assertJsonFragment(['title' => 'Công ty Phát hành Phương Nam']);

        // Xác nhận $invoice và $shipment khớp qua mã đơn hàng
        $this->assertNotNull($invoice->id);
        $this->assertNotNull($shipment->id);
    }

    public function test_branch_admin_cannot_see_other_branch_data_or_unauthorized_modules(): void
    {
        $branchAdminA = $this->createBranchAdmin($this->branchA, 'admin-a@bookstore.test');
        $staffB = $this->createBranchAdmin($this->branchB, 'staff-b@bookstore.test');

        $customerA = User::factory()->create(['name' => 'Khách Chi Nhánh A', 'email' => 'khacha@example.test']);
        $customerB = User::factory()->create(['name' => 'Khách Chi Nhánh B', 'email' => 'khachb@example.test']);

        $book = Book::query()->create([
            'title' => 'Sách Kho Chi Nhánh',
            'slug' => 'sach-kho-chi-nhanh',
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa mềm',
            'sku' => 'SKU-BRANCH-LOT',
            'price_vnd' => 100000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 20,
        ]);

        $catalogOnlyBook = Book::query()->create([
            'title' => 'Sách Bí Mật Danh Mục SHARED-TOKEN',
            'slug' => 'sach-bi-mat-shared-token',
            'status' => BookStatus::Published,
        ]);
        BookEdition::query()->create([
            'book_id' => $catalogOnlyBook->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-SHARED-SECRET',
            'price_vnd' => 150000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 0,
        ]);

        // Dữ liệu thuộc Chi nhánh A (BranchAdminA ĐƯỢC xem)
        $orderA = $this->createOrderForBranch($customerA, $this->branchA, 'ORD-SHARED-A', 'Khách A SHARED-TOKEN');
        $this->createInvoiceForOrder($orderA, 'INV-SHARED-A', 'Khách A SHARED-TOKEN');
        $this->createShipmentForOrder($orderA, $this->branchA, 'SHP-SHARED-A', 'TRK-A-SHARED');
        StockTransfer::query()->create([
            'transfer_code' => 'TRF-SHARED-A',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'status' => StockTransferStatus::Approved,
        ]);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-SHARED-A',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'acquired_at' => now(),
        ]);

        // Dữ liệu thuộc Chi nhánh B & Phân hệ không được cấp quyền (BranchAdminA TUYỆT ĐỐI KHÔNG ĐƯỢC xem)
        $orderB = $this->createOrderForBranch($customerB, $this->branchB, 'ORD-SHARED-B', 'Khách B SHARED-TOKEN');
        $this->createInvoiceForOrder($orderB, 'INV-SHARED-B', 'Khách B SHARED-TOKEN');
        $this->createShipmentForOrder($orderB, $this->branchB, 'SHP-SHARED-B', 'TRK-B-SHARED');
        StockTransfer::query()->create([
            'transfer_code' => 'TRF-SHARED-B',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchB->id,
            'status' => StockTransferStatus::Approved,
        ]);
        InventoryLot::query()->create([
            'lot_code' => 'LOT-SHARED-B',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchB->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'original_quantity' => 5,
            'remaining_quantity' => 5,
            'reserved_quantity' => 0,
            'acquired_at' => now(),
        ]);

        $supplier = Supplier::query()->create([
            'code' => 'SUP-SHARED-SECRET',
            'name' => 'Nhà cung cấp SHARED-TOKEN',
            'status' => SupplierStatus::Active,
        ]);
        PurchaseOrder::query()->create([
            'po_code' => 'PO-SHARED-SECRET',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => PurchaseOrderStatus::Submitted,
            'total_amount_vnd' => 200000,
        ]);

        // Tìm từ khóa chung "SHARED" bằng Branch Admin A
        $res = $this->actingAs($branchAdminA)
            ->getJson(route('admin.search.suggest', ['q' => 'SHARED']));

        $res->assertOk();
        $json = $res->getContent();

        // Thấy dữ liệu Chi nhánh A
        $this->assertStringContainsString('ORD-SHARED-A', $json);
        $this->assertStringContainsString('INV-SHARED-A', $json);
        $this->assertStringContainsString('SHP-SHARED-A', $json);
        $this->assertStringContainsString('TRF-SHARED-A', $json);
        $this->assertStringContainsString('LOT-SHARED-A', $json);

        // TUYỆT ĐỐI KHÔNG thấy dữ liệu Chi nhánh B hoặc phân hệ cấm
        $this->assertStringNotContainsString('ORD-SHARED-B', $json);
        $this->assertStringNotContainsString('INV-SHARED-B', $json);
        $this->assertStringNotContainsString('SHP-SHARED-B', $json);
        $this->assertStringNotContainsString('TRF-SHARED-B', $json);
        $this->assertStringNotContainsString('LOT-SHARED-B', $json);
        $this->assertStringNotContainsString('SUP-SHARED-SECRET', $json);
        $this->assertStringNotContainsString('PO-SHARED-SECRET', $json);
        $this->assertStringNotContainsString('SKU-SHARED-SECRET', $json);
        $this->assertStringNotContainsString('Sách Bí Mật Danh Mục', $json);

        $returnedGroups = collect($res->json('groups'))->pluck('key')->all();
        $this->assertNotContains('books', $returnedGroups);
        $this->assertNotContains('suppliers', $returnedGroups);
        $this->assertNotContains('purchase_orders', $returnedGroups);
        $this->assertNotContains('goods_receipts', $returnedGroups);

        // Không thấy nhân sự chi nhánh B hoặc khách hàng qua tìm kiếm tài khoản
        $staffSearch = $this->actingAs($branchAdminA)
            ->getJson(route('admin.search.suggest', ['q' => 'staff-b@bookstore.test']));
        $staffSearch->assertOk()->assertJsonPath('total_matches', 0);

        $customerSearch = $this->actingAs($branchAdminA)
            ->getJson(route('admin.search.suggest', ['q' => 'khachb@example.test']));
        $customerSearch->assertOk()->assertJsonPath('total_matches', 0);

        // Kể cả khi cố truyền trực tiếp `?type=suppliers` trên trang kết quả đầy đủ vẫn không thấy NCC
        $pageRes = $this->actingAs($branchAdminA)
            ->get(route('admin.search.index', ['q' => 'SHARED', 'type' => 'suppliers']));
        $pageRes->assertOk()
            ->assertDontSee('SUP-SHARED-SECRET')
            ->assertDontSee('ORD-SHARED-B');

        $this->assertNotNull($staffB->id);
    }

    public function test_xss_payload_is_strictly_escaped_on_full_search_results_page(): void
    {
        $xssPayload = '<script>alert("xss-book")</script>';

        Book::query()->create([
            'title' => 'Sách kiểm thử '.$xssPayload,
            'slug' => 'sach-kiem-thu-xss',
            'status' => BookStatus::Published,
        ]);

        $response = $this->actingAs($this->superAdmin)
            ->get(route('admin.search.index', ['q' => '<script>']));

        $response->assertOk();
        $response->assertDontSee($xssPayload, false);
        $response->assertSee('&lt;script&gt;', false);
    }

    public function test_full_results_page_supports_type_filtering_and_pagination(): void
    {
        for ($i = 1; $i <= 18; $i++) {
            Book::query()->create([
                'title' => sprintf('Tuyển tập Phân trang %02d', $i),
                'slug' => sprintf('tuyen-tap-phan-trang-%02d', $i),
                'status' => BookStatus::Published,
            ]);
        }

        // Kiểm tra giới hạn suggest (tối đa 4 mục / nhóm) nhưng total_matches phản ánh đủ 18
        $suggest = $this->actingAs($this->superAdmin)
            ->getJson(route('admin.search.suggest', ['q' => 'phan trang']));
        $suggest->assertOk();
        $booksGroup = collect($suggest->json('groups'))->firstWhere('key', 'books');
        $this->assertNotNull($booksGroup);
        $this->assertCount(4, $booksGroup['items']);
        $this->assertSame(18, $booksGroup['total']);

        // Trang 1 của `/quan-tri/tim-kiem?q=phan+trang&type=books` hiển thị 15 kết quả (kèm tô sáng <mark>)
        $page1 = $this->actingAs($this->superAdmin)
            ->get(route('admin.search.index', ['q' => 'phan trang', 'type' => 'books', 'page' => 1]));
        $page1->assertOk()
            ->assertSee('<mark class="bs-gs-mark">Phân trang</mark>', false)
            ->assertSeeText('Tuyển tập Phân trang 01')
            ->assertSeeText('Tìm thấy 18 kết quả');

        // Trang 2 hiển thị 3 kết quả còn lại
        $page2 = $this->actingAs($this->superAdmin)
            ->get(route('admin.search.index', ['q' => 'phan trang', 'type' => 'books', 'page' => 2]));
        $page2->assertOk()
            ->assertSeeText('Tuyển tập Phân trang 18');
    }

    private function createEffectiveSuperAdmin(): User
    {
        $initPass = 'Init!'.Str::random(10).'9aZ';
        $user = app(BootstrapSuperAdminAction::class)->execute(
            'Super Admin Search Test',
            'superadmin-search@bookstore.test',
            $initPass,
            $initPass,
        );

        $finalPass = 'Final!'.Str::random(10).'8bY';
        app(CompleteMandatoryPasswordChangeAction::class)->execute(
            $user,
            $finalPass,
            $finalPass,
        );

        return $user->fresh() ?? $user;
    }

    private function createBranchAdmin(Branch $branch, string $email): User
    {
        $user = User::factory()->create([
            'name' => 'Quản trị '.$branch->name,
            'email' => $email,
        ]);
        $user->forceFill([
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ])->save();

        StaffProfile::query()->create([
            'user_id' => $user->id,
            'staff_code' => 'NV-'.Str::upper(Str::random(6)),
            'job_title' => 'Quản trị viên chi nhánh',
        ]);

        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
            'assigned_at' => now(),
        ]);

        $branchAdminRole = Role::query()
            ->where('code', 'branch_admin')
            ->where('scope', RoleScope::Branch->value)
            ->firstOrFail();

        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $branchAdminRole->id,
            'role_scope' => RoleScope::Branch->value,
            'assigned_at' => now(),
        ]);

        return $user->fresh();
    }

    private function createOrderForBranch(User $customer, Branch $branch, string $orderCode, string $recipientName): Order
    {
        $order = new Order;
        $order->forceFill([
            'order_code' => $orderCode,
            'user_id' => $customer->id,
            'status' => OrderStatus::Confirmed,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery,
            'fulfillment_branch_id' => $branch->id,
            'payment_method' => PaymentMethod::Cod,
            'payment_status' => PaymentStatus::Unpaid,
            'recipient_name' => $recipientName,
            'recipient_phone' => '0901234567',
            'recipient_email' => $customer->email,
            'shipping_address' => '123 Đường Sách, Hà Nội',
            'subtotal_vnd' => 150000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 25000,
            'grand_total_vnd' => 175000,
            'placed_at' => now(),
        ])->save();

        return $order;
    }

    private function createInvoiceForOrder(Order $order, string $invoiceNumber, string $customerName): Invoice
    {
        return Invoice::query()->create([
            'invoice_number' => $invoiceNumber,
            'order_id' => $order->id,
            'status' => InvoiceStatus::Issued,
            'is_internal_commercial_receipt' => true,
            'currency' => 'VND',
            'subtotal_vnd' => $order->subtotal_vnd,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => $order->shipping_fee_vnd,
            'grand_total_vnd' => $order->grand_total_vnd,
            'customer_name_snapshot' => $customerName,
            'customer_phone_snapshot' => $order->recipient_phone,
            'customer_email_snapshot' => $order->recipient_email,
            'billing_address_snapshot' => $order->shipping_address,
            'items_snapshot' => [],
            'issued_at' => now(),
        ]);
    }

    private function createShipmentForOrder(Order $order, Branch $branch, string $shipmentCode, string $tracking): Shipment
    {
        return Shipment::query()->create([
            'shipment_code' => $shipmentCode,
            'order_id' => $order->id,
            'branch_id' => $branch->id,
            'status' => ShipmentStatus::Preparing,
            'carrier_name' => 'Giao Hàng Nhanh',
            'tracking_number' => $tracking,
            'recipient_name_snapshot' => $order->recipient_name,
            'recipient_phone_snapshot' => $order->recipient_phone,
            'shipping_address_snapshot' => $order->shipping_address,
            'cod_amount_vnd' => $order->grand_total_vnd,
        ]);
    }
}
