<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Auth\BootstrapSuperAdminAction;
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
use App\Enums\ShipmentStatus;
use App\Enums\StaffAccessStatus;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierStatus;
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
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\StaffProfile;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\CentralWarehouseSeeder;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialReportsAndCatalogAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $branchAdminA;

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

        $this->superAdmin = app(BootstrapSuperAdminAction::class)->execute(
            'Quản trị viên Báo cáo',
            'reports-superadmin@bookstore.test',
            'StrongPass!1234',
            'StrongPass!1234',
        );
        $this->superAdmin->forceFill(['must_change_password' => false])->save();

        $this->centralWarehouse = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->firstOrFail();

        $this->branchA = Branch::factory()->create([
            'code' => 'HCM_Q1',
            'name' => 'Chi nhánh Quận 1',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->branchB = Branch::factory()->create([
            'code' => 'HN_HK',
            'name' => 'Chi nhánh Hoàn Kiếm',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->branchAdminA = User::factory()->staffActive()->create(['must_change_password' => false]);
        StaffProfile::factory()->activated()->create(['user_id' => $this->branchAdminA->id]);
        BranchAssignment::query()->create([
            'user_id' => $this->branchAdminA->id,
            'branch_id' => $this->branchA->id,
            'is_primary' => true,
            'status' => BranchAssignmentStatus::Active,
            'assigned_at' => now(),
        ]);
        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();
        BranchRoleAssignment::query()->create([
            'user_id' => $this->branchAdminA->id,
            'branch_id' => $this->branchA->id,
            'role_id' => $branchAdminRole->id,
            'assigned_at' => now(),
        ]);
    }

    public function test_commercial_reports_authorization_branch_isolation_and_procurement_gating(): void
    {
        $this->get(route('admin.reports.commerce'))->assertRedirect(route('login'));
        $this->get(route('admin.reports.commerce.export'))->assertRedirect(route('login'));

        $customer = User::factory()->create(['staff_access_status' => StaffAccessStatus::NotApplicable]);
        $this->actingAs($customer)->get(route('admin.reports.commerce'))->assertForbidden();
        $this->actingAs($customer)->get(route('admin.reports.commerce.export'))->assertForbidden();

        // Đơn tại Chi nhánh A (200k) và Chi nhánh B (350k)
        Order::query()->forceCreate([
            'order_code' => 'BS-RPT-A01',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 200_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 200_000,
            'cogs_vnd' => 100_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách A',
            'recipient_phone' => '0901000001',
            'placed_at' => now()->subHours(3),
            'completed_at' => now()->subHour(),
        ]);

        Order::query()->forceCreate([
            'order_code' => 'BS-RPT-B01',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchB->id,
            'subtotal_vnd' => 350_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 350_000,
            'cogs_vnd' => 150_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Khách B',
            'recipient_phone' => '0901000002',
            'placed_at' => now()->subHours(3),
            'completed_at' => now()->subHour(),
        ]);

        // Quản trị Chi nhánh A chỉ thấy số liệu Chi nhánh A (200k), kể cả khi cố truyền branch_id của Chi nhánh B
        $resp = $this->actingAs($this->branchAdminA)
            ->get(route('admin.reports.commerce', ['branch_id' => $this->branchB->id, 'tab' => 'overview']));
        $resp->assertOk();
        $this->assertSame(200_000, $resp->viewData('commerceSummary')['collected_revenue_vnd']);
        $this->assertFalse($resp->viewData('canViewProcurement'));

        // Quản trị Chi nhánh A không được xuất CSV tab Thu mua
        $this->actingAs($this->branchAdminA)
            ->get(route('admin.reports.commerce.export', ['tab' => 'procurement']))
            ->assertForbidden();

        // Quản trị Chi nhánh A được xuất CSV tab Tổng hợp trong đúng phạm vi chi nhánh
        $this->actingAs($this->branchAdminA)
            ->get(route('admin.reports.commerce.export', ['tab' => 'overview']))
            ->assertOk();
    }

    public function test_commercial_reports_seven_tabs_payment_date_semantics_and_csv_formula_neutralization(): void
    {
        $customer = User::factory()->create(['staff_access_status' => StaffAccessStatus::NotApplicable]);

        // Sách có tên bắt đầu bằng `=` để kiểm thử chống CSV Formula Injection
        $book = Book::query()->create([
            'title' => '=SUM(1+1) Nghệ Thuật Đọc Sách',
            'slug' => 'nghe-thuat-doc-sach-rpt',
            'status' => BookStatus::Published,
        ]);
        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng 2026',
            'sku' => '+SKU-RPT-01',
            'price_vnd' => 150_000,
            'status' => EditionStatus::Active,
            'stock_quantity' => 2,
        ]);

        $lot = InventoryLot::query()->create([
            'lot_code' => 'LOT-RPT-001',
            'book_edition_id' => $edition->id,
            'branch_id' => $this->branchA->id,
            'origin_type' => InventoryLotOrigin::Procurement,
            'unit_cost_vnd' => 80_000,
            'original_quantity' => 5,
            'remaining_quantity' => 2,
            'reserved_quantity' => 0,
            'acquired_at' => now()->subDays(10),
        ]);

        // Đơn 1: Đặt 45 ngày trước nhưng COD được xác nhận thu tiền HÔM NAY!
        // -> Trong kỳ `today`: `collected_revenue_vnd` phải = 150_000 (theo ngày thu tiền), `total_orders` = 0 (theo ngày đặt).
        $oldOrderPaidToday = Order::query()->forceCreate([
            'order_code' => 'BS-RPT-OLD-PAID-TODAY',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 150_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 150_000,
            'cogs_vnd' => 80_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Nguyễn Thu Tiền',
            'recipient_phone' => '0909000001',
            'placed_at' => now()->subDays(45),
            'completed_at' => now()->subHours(1),
        ]);

        Payment::query()->create([
            'payment_code' => 'PAY-RPT-TODAY',
            'order_id' => $oldOrderPaidToday->id,
            'method' => PaymentMethod::Cod,
            'status' => PaymentStatus::Paid,
            'expected_amount_vnd' => 150_000,
            'paid_amount_vnd' => 150_000,
            'reconciliation_status' => 'reconciled',
            'confirmed_at' => now()->subMinutes(30),
            'reconciled_at' => now()->subMinutes(10),
        ]);

        // Kiểm chứng tách bạch ngày thu tiền vs ngày đặt đơn với preset `today`
        $todayResp = $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce', ['period' => 'today', 'tab' => 'overview']));
        $todayResp->assertOk();
        $todaySummary = $todayResp->viewData('commerceSummary');
        $this->assertSame(0, $todaySummary['total_orders']);
        $this->assertSame(150_000, $todaySummary['collected_revenue_vnd']);
        $this->assertSame(150_000, $todaySummary['reconciled_cod_vnd']);

        // Đơn 2: Đặt hôm nay với đầy đủ OrderItem, LotAllocation, Invoice, Shipment, Return, PO, GoodsReceipt
        $orderToday = Order::query()->forceCreate([
            'order_code' => 'BS-RPT-TODAY-02',
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cod->value,
            'payment_status' => PaymentStatus::Paid->value,
            'fulfillment_method' => FulfillmentMethod::StandardDelivery->value,
            'fulfillment_branch_id' => $this->branchA->id,
            'subtotal_vnd' => 300_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 300_000,
            'cogs_vnd' => 160_000,
            'has_unknown_cost' => false,
            'recipient_name' => 'Lê Hôm Nay',
            'recipient_phone' => '0909000002',
            'placed_at' => now()->subMinutes(20),
            'completed_at' => now()->subMinutes(5),
        ]);

        $orderItem = OrderItem::query()->forceCreate([
            'order_id' => $orderToday->id,
            'book_id' => $book->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'format_snapshot' => BookFormat::Printed->value,
            'sku_snapshot' => $edition->sku,
            'unit_price_vnd' => 150_000,
            'quantity' => 2,
            'discount_vnd' => 0,
            'line_total_vnd' => 300_000,
        ]);

        OrderItemLotAllocation::query()->create([
            'order_id' => $orderToday->id,
            'order_item_id' => $orderItem->id,
            'book_edition_id' => $edition->id,
            'inventory_lot_id' => $lot->id,
            'branch_id' => $this->branchA->id,
            'quantity' => 2,
            'restored_quantity' => 0,
            'unit_cost_vnd' => 80_000,
            'total_cost_vnd' => 160_000,
            'allocated_at' => now()->subMinutes(15),
        ]);

        Invoice::query()->create([
            'invoice_number' => 'INV-RPT-001',
            'order_id' => $orderToday->id,
            'status' => InvoiceStatus::Issued,
            'is_internal_commercial_receipt' => true,
            'currency' => 'VND',
            'subtotal_vnd' => 300_000,
            'discount_vnd' => 0,
            'shipping_fee_vnd' => 0,
            'grand_total_vnd' => 300_000,
            'customer_name_snapshot' => 'Lê Hôm Nay',
            'customer_phone_snapshot' => '0909000002',
            'items_snapshot' => [],
            'issued_at' => now()->subMinutes(10),
        ]);

        $shipment = Shipment::query()->create([
            'shipment_code' => 'SHP-RPT-001',
            'order_id' => $orderToday->id,
            'branch_id' => $this->branchA->id,
            'status' => ShipmentStatus::Delivered,
            'recipient_name_snapshot' => 'Lê Hôm Nay',
            'recipient_phone_snapshot' => '0909000002',
            'cod_amount_vnd' => 300_000,
            'dispatched_at' => now()->subMinutes(15),
            'delivered_at' => now()->subMinutes(5),
        ]);

        OrderReturn::query()->forceCreate([
            'return_code' => 'RET-RPT-001',
            'order_id' => $orderToday->id,
            'shipment_id' => $shipment->id,
            'receiving_branch_id' => $this->branchA->id,
            'reason' => 'Khách từ chối nhận hàng',
            'sellable_quantity' => 1,
            'damaged_quantity' => 0,
            'received_at' => now()->subMinutes(2),
        ]);

        StockTransfer::query()->create([
            'transfer_code' => 'TRF-RPT-ZERO-REV',
            'source_branch_id' => $this->centralWarehouse->id,
            'destination_branch_id' => $this->branchA->id,
            'status' => StockTransferStatus::Received,
            'received_at' => now()->subMinutes(10),
        ]);

        $supplier = Supplier::query()->create([
            'code' => 'NCC-RPT-01',
            'name' => 'Nhà cung cấp Kiểm thử',
            'status' => SupplierStatus::Active,
        ]);
        $po = PurchaseOrder::query()->create([
            'po_code' => 'PO-RPT-001',
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'status' => PurchaseOrderStatus::Received,
            'subtotal_vnd' => 400_000,
            'total_amount_vnd' => 400_000,
        ]);
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'book_edition_id' => $edition->id,
            'book_title_snapshot' => $book->title,
            'edition_label_snapshot' => $edition->edition_label,
            'ordered_quantity' => 5,
            'received_quantity' => 5,
            'unit_cost_vnd' => 80_000,
            'line_total_vnd' => 400_000,
        ]);
        GoodsReceipt::query()->create([
            'receipt_code' => 'GR-RPT-001',
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'warehouse_branch_id' => $this->centralWarehouse->id,
            'received_at' => now()->subMinutes(10),
            'total_quantity_received' => 5,
            'total_cost_vnd' => 400_000,
        ]);

        // Kiểm tra toàn bộ 7 tab đều render HTTP 200, sạch Alpine và không có class bs-ad-btn- trong canvas
        foreach (['overview', 'sales', 'branches', 'payments', 'inventory', 'procurement', 'fulfillment'] as $tab) {
            $tabResp = $this->actingAs($this->superAdmin)
                ->get(route('admin.reports.commerce', ['period' => '30_days', 'tab' => $tab]));
            $tabResp->assertOk();
            $html = $tabResp->getContent();
            $canvasStart = strpos($html, '<div class="bs-cr-canvas"');
            $mainEnd = strpos($html, '</main>');
            $this->assertNotFalse($canvasStart);
            $this->assertNotFalse($mainEnd);
            $canvasHtml = substr($html, $canvasStart, $mainEnd - $canvasStart);

            $this->assertStringNotContainsString('x-data=', $canvasHtml);
            $this->assertStringNotContainsString('bs-ad-btn-', $canvasHtml);
            $this->assertStringNotContainsString('<style', $html);
        }

        // Kiểm tra CSV export cho tab `sales` có UTF-8 BOM và chống tiêm công thức CSV (`'=SUM...`, `'+SKU...`)
        $csvResp = $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce.export', ['period' => '30_days', 'tab' => 'sales']));
        $csvResp->assertOk();
        $csvContent = $csvResp->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csvContent);
        $this->assertStringContainsString("'=SUM(1+1) Nghệ Thuật Đọc Sách", $csvContent);
        $this->assertStringContainsString("'+SKU-RPT-01", $csvContent);
    }

    public function test_catalog_statistics_distinct_hierarchy_collapsed_defaults_search_and_pagination(): void
    {
        // Tạo 8 danh mục gốc để kiểm thử phân trang 7 danh mục gốc / trang
        $rootParent = BookCategory::query()->create([
            'name' => 'Văn học Việt Nam',
            'slug' => 'van-hoc-viet-nam',
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $childA = BookCategory::query()->create([
            'name' => 'Tiểu thuyết đương đại',
            'slug' => 'tieu-thuyet-duong-dai',
            'parent_id' => $rootParent->id,
            'is_active' => true,
            'sort_order' => 1,
        ]);
        $childB = BookCategory::query()->create([
            'name' => 'Truyện ngắn chọn lọc',
            'slug' => 'truyen-ngan-chon-loc',
            'parent_id' => $rootParent->id,
            'is_active' => true,
            'sort_order' => 2,
        ]);

        // Danh mục chỉ có bản nháp
        $draftOnlyRoot = BookCategory::query()->create([
            'name' => 'Sách sắp phát hành',
            'slug' => 'sach-sap-phat-hanh',
            'is_active' => true,
            'sort_order' => 2,
        ]);

        // 6 danh mục gốc trống thêm vào (tổng 8 danh mục gốc -> trang 1 có 7, trang 2 có 1)
        for ($i = 3; $i <= 8; $i++) {
            BookCategory::query()->create([
                'name' => 'Danh mục trống số '.$i,
                'slug' => 'danh-muc-trong-so-'.$i,
                'is_active' => true,
                'sort_order' => $i,
            ]);
        }

        // 1 cuốn sách phát hành gắn ĐỒNG THỜI vào cả childA và childB -> tại rootParent chỉ được tính DISTINCT = 1!
        $publishedBook = Book::query()->create([
            'title' => 'Cánh Đồng Bất Tận',
            'slug' => 'canh-dong-bat-tan-stat',
            'status' => BookStatus::Published,
        ]);
        $publishedBook->categories()->sync([$childA->id, $childB->id]);

        // 1 cuốn bản nháp gắn vào draftOnlyRoot
        $draftBook = Book::query()->create([
            'title' => 'Bản thảo mới',
            'slug' => 'ban-thao-moi-stat',
            'status' => BookStatus::Draft,
        ]);
        $draftBook->categories()->sync([$draftOnlyRoot->id]);

        // 1 cuốn chưa gắn danh mục nào
        Book::query()->create([
            'title' => 'Sách chưa phân loại',
            'slug' => 'sach-chua-phan-loai-stat',
            'status' => BookStatus::Draft,
        ]);

        $resp = $this->actingAs($this->superAdmin)->get(route('admin.catalog.statistics.index'));
        $resp->assertOk()
            ->assertSeeText('Thống kê danh mục')
            ->assertSeeText('Văn học Việt Nam')
            ->assertSeeText('2 danh mục con')
            ->assertDontSeeText('(Cha)')
            ->assertDontSeeText('MỤC TIÊU')
            ->assertDontSeeText('CÒN THIẾU')
            ->assertDontSeeText('Độ phủ theo Thẻ mô tả')
            ->assertDontSeeText('Công cụ phát triển');

        $kpis = $resp->viewData('kpis');
        $this->assertSame(3, $kpis['total_books']);
        $this->assertSame(1, $kpis['published_books']);
        $this->assertSame(2, $kpis['draft_books']);
        $this->assertSame(8, $kpis['root_categories']);
        $this->assertSame(6, $kpis['empty_categories']);
        $this->assertSame(1, $kpis['draft_only_categories']);
        $this->assertSame(1, $kpis['uncategorized_books']);

        // Kiểm chứng đếm DISTINCT tại danh mục cha: sách gắn 2 danh mục con chỉ tính 1 lần
        $paginator = $resp->viewData('rootPaginator');
        $this->assertCount(7, $paginator->items());
        $firstRoot = $paginator->items()[0];
        $this->assertSame('Văn học Việt Nam', $firstRoot['name']);
        $this->assertSame(1, $firstRoot['distinct_books']);
        $this->assertSame(1, $firstRoot['published_books']);

        // Kiểm chứng dòng con mặc định bị ẩn (`hidden`) và nút toggle có `aria-expanded="false"`
        $html = $resp->getContent();
        $canvasStart = strpos($html, '<div class="bs-cr-canvas"');
        $mainEnd = strpos($html, '</main>');
        $this->assertNotFalse($canvasStart);
        $this->assertNotFalse($mainEnd);
        $canvasHtml = substr($html, $canvasStart, $mainEnd - $canvasStart);

        $this->assertStringContainsString('aria-expanded="false"', $canvasHtml);
        $this->assertStringContainsString('id="cat-row-'.$childA->id.'"', $canvasHtml);
        $this->assertMatchesRegularExpression('/id="cat-row-'.$childA->id.'"[^>]*\bhidden\b/', $canvasHtml);
        $this->assertStringNotContainsString('x-data=', $canvasHtml);
        $this->assertStringNotContainsString('bs-ad-btn-', $canvasHtml);
        $this->assertStringNotContainsString('<style', $html);

        // Kiểm chứng tìm kiếm phía máy chủ tìm được cả danh mục ở trang 2 (`Danh mục trống số 8`)
        $searchResp = $this->actingAs($this->superAdmin)
            ->get(route('admin.catalog.statistics.index', ['q' => 'trống số 8']));
        $searchResp->assertOk()
            ->assertSeeText('Danh mục trống số 8')
            ->assertDontSeeText('Văn học Việt Nam');

        // Kiểm chứng bộ lọc chip `draft_only`
        $draftFilterResp = $this->actingAs($this->superAdmin)
            ->get(route('admin.catalog.statistics.index', ['filter' => 'draft_only']));
        $draftFilterResp->assertOk()
            ->assertSeeText('Sách sắp phát hành')
            ->assertDontSeeText('Văn học Việt Nam');
    }
}
