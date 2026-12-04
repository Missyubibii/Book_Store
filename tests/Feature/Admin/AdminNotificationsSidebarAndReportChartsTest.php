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
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\BranchAssignment;
use App\Models\BranchRoleAssignment;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Role;
use App\Models\User;
use App\Services\Notifications\AdminNotificationService;
use App\Services\Reporting\CommercialReportingService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Kiểm thử tập trung cho 3 hạng mục nâng cấp:
 * 1. Trung tâm Thông báo bền vững Quản trị (phân quyền người nhận, sở hữu, chống trùng, đọc/chưa đọc).
 * 2. Lưu vị trí cuộn Sidebar Quản trị (markup khởi tạo và script khôi phục sớm).
 * 3. Biểu đồ Báo cáo kinh doanh gọn nhẹ, độ mịn thời gian thích ứng và xử lý dữ liệu bằng 0 / giá vốn chưa xác định.
 */
class AdminNotificationsSidebarAndReportChartsTest extends TestCase
{
    use RefreshDatabase;

    private Branch $centralWarehouse;

    private Branch $branchA;

    private Branch $branchB;

    private User $superAdmin;

    private User $branchAAdmin;

    private User $branchBAdmin;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate', ['--path' => 'database/migrations_production']);

        $this->seed(RoleAndPermissionSeeder::class);

        $this->centralWarehouse = Branch::query()->create([
            'code' => 'CENTRAL_WH',
            'name' => 'Kho trung tâm Book_Store',
            'type' => BranchType::CentralWarehouse,
            'status' => BranchStatus::Active,
        ]);

        $this->branchA = Branch::query()->create([
            'code' => 'HN_01',
            'name' => 'Chi nhánh Hà Nội',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->branchB = Branch::query()->create([
            'code' => 'HCM_01',
            'name' => 'Chi nhánh TP.HCM',
            'type' => BranchType::RetailBranch,
            'status' => BranchStatus::Active,
        ]);

        $this->superAdmin = $this->createStaffUser('Super Admin', 'super@bookstore.test');
        $superRole = Role::query()->where('code', 'super_admin')->firstOrFail();
        DB::table('user_roles')->insert([
            'user_id' => $this->superAdmin->id,
            'role_id' => $superRole->id,
            'role_scope' => RoleScope::Global->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $branchAdminRole = Role::query()->where('code', 'branch_admin')->firstOrFail();

        $this->branchAAdmin = $this->createStaffUser('Quản lý Hà Nội', 'hn@bookstore.test');
        $this->assignBranchRole($this->branchAAdmin, $this->branchA, $branchAdminRole);

        $this->branchBAdmin = $this->createStaffUser('Quản lý TP.HCM', 'hcm@bookstore.test');
        $this->assignBranchRole($this->branchBAdmin, $this->branchB, $branchAdminRole);

        $this->customer = User::factory()->create([
            'name' => 'Khách hàng thử nghiệm',
            'email' => 'customer@bookstore.test',
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::NotApplicable,
        ]);
    }

    public function test_notification_recipients_respect_branch_authorization_and_deduplication(): void
    {
        $order = $this->createOrder($this->branchA, 250000, OrderStatus::PendingConfirmation, PaymentStatus::Unpaid);

        $service = app(AdminNotificationService::class);
        $service->notifyNewCustomerOrder($order);
        // Gọi lặp lần 2 để kiểm tra chống trùng lặp (idempotent dedup_key)
        $service->notifyNewCustomerOrder($order);

        $this->assertSame(1, $this->superAdmin->unreadNotifications()->count());
        $this->assertSame(1, $this->branchAAdmin->unreadNotifications()->count());
        // Nhân sự chi nhánh B tuyệt đối KHÔNG nhận thông báo của chi nhánh A
        $this->assertSame(0, $this->branchBAdmin->unreadNotifications()->count());
        $this->assertSame(0, $this->customer->unreadNotifications()->count());

        $notif = $this->branchAAdmin->notifications()->firstOrFail();
        $this->assertSame('order_placed', $notif->data['event_type']);
        $this->assertSame($order->order_code, $notif->data['reference_code']);
    }

    public function test_notification_ownership_read_unread_filtering_and_mark_all(): void
    {
        $order = $this->createOrder($this->branchA, 320000, OrderStatus::PendingConfirmation, PaymentStatus::Unpaid);
        app(AdminNotificationService::class)->notifyNewCustomerOrder($order);

        $adminANotif = $this->branchAAdmin->notifications()->firstOrFail();

        // Nhân sự chi nhánh B không thể đánh dấu đã đọc thông báo của nhân sự chi nhánh A
        $this->actingAs($this->branchBAdmin)
            ->postJson(route('admin.notifications.read', ['notification' => $adminANotif->id]))
            ->assertNotFound();

        $this->assertNull($adminANotif->fresh()->read_at);

        // Nhân sự chi nhánh A xem summary & đánh dấu đã đọc thành công
        $this->actingAs($this->branchAAdmin)
            ->getJson(route('admin.notifications.summary', ['filter' => 'unread']))
            ->assertOk()
            ->assertJsonPath('table_ready', true)
            ->assertJsonPath('unread_count', 1)
            ->assertJsonCount(1, 'items');

        $this->actingAs($this->branchAAdmin)
            ->postJson(route('admin.notifications.read', ['notification' => $adminANotif->id]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('unread_count', 0);

        $this->assertNotNull($adminANotif->fresh()->read_at);

        // Bộ lọc chưa đọc trả về 0, bộ lọc tất cả vẫn còn 1
        $this->actingAs($this->branchAAdmin)
            ->getJson(route('admin.notifications.summary', ['filter' => 'unread']))
            ->assertOk()
            ->assertJsonCount(0, 'items');

        $this->actingAs($this->branchAAdmin)
            ->get(route('admin.notifications.index'))
            ->assertOk()
            ->assertSeeText('Thông báo vận hành')
            ->assertSeeText($order->order_code);

        // Đánh dấu tất cả đã đọc cho Super Admin
        $this->actingAs($this->superAdmin)
            ->postJson(route('admin.notifications.read-all'))
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        $this->assertSame(0, $this->superAdmin->unreadNotifications()->count());
    }

    public function test_low_stock_notification_fires_only_on_threshold_crossing_and_deduplicates(): void
    {
        $book = Book::query()->create([
            'title' => 'Đắc Nhân Tâm Bìa Cứng',
            'slug' => 'dac-nhan-tam-bia-cung-'.Str::lower(Str::random(5)),
            'status' => BookStatus::Published,
        ]);

        $edition = BookEdition::query()->create([
            'book_id' => $book->id,
            'format' => BookFormat::Printed,
            'edition_label' => 'Bìa cứng',
            'sku' => 'SKU-LOW-001',
            'price_vnd' => 150000,
            'stock_quantity' => 10,
            'status' => EditionStatus::Active,
        ]);

        $service = app(AdminNotificationService::class);

        // Giảm từ 10 xuống 8 (chưa chạm ngưỡng <= 5) -> KHÔNG gửi
        $service->notifyStockThresholdTransition($edition, 10, 8);
        $this->assertSame(0, $this->superAdmin->unreadNotifications()->count());

        // Vượt ngưỡng từ 8 xuống 4 -> GỬI 1 thông báo sắp hết hàng
        $service->notifyStockThresholdTransition($edition, 8, 4);
        $this->assertSame(1, $this->superAdmin->unreadNotifications()->count());

        // Lặp lại cùng ngày -> chống trùng
        $service->notifyStockThresholdTransition($edition, 7, 3);
        $this->assertSame(1, $this->superAdmin->unreadNotifications()->count());

        // Chạm mức 0 (từ 3 xuống 0) -> GỬI thông báo hết hàng (`stock_out`)
        $service->notifyStockThresholdTransition($edition, 3, 0);
        $this->assertSame(2, $this->superAdmin->unreadNotifications()->count());
    }

    public function test_admin_layout_renders_functional_bell_and_persistent_sidebar_scroll_hooks(): void
    {
        $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce'))
            ->assertOk()
            ->assertSee('data-admin-notifications', false)
            ->assertSee('data-notif-trigger', false)
            ->assertSee('data-sidebar-scroll-container', false)
            ->assertSee('data-sidebar-user-id="'.$this->superAdmin->id.'"', false)
            ->assertSee('data-bs-sidebar-scroll-restore', false)
            ->assertDontSee('Trung tâm thông báo sự kiện đang được phát triển');
    }

    public function test_adaptive_granularity_and_partial_period_clamping(): void
    {
        $reporting = app(CommercialReportingService::class);

        // 1–31 ngày -> Theo ngày
        $dayPeriod = $reporting->resolvePeriod(Request::create('/quan-tri/bao-cao-kinh-doanh', 'GET', [
            'period' => 'custom',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-31',
        ]));
        $this->assertSame('day', $dayPeriod['granularity']);

        // 32–90 ngày -> Theo tuần (60 ngày)
        $weekPeriod = $reporting->resolvePeriod(Request::create('/quan-tri/bao-cao-kinh-doanh', 'GET', [
            'period' => 'custom',
            'start_date' => '2026-03-05',
            'end_date' => '2026-05-03',
        ]));
        $this->assertSame('week', $weekPeriod['granularity']);

        $weekSeries = $reporting->getTrendSeries(null, $weekPeriod['start_local'], $weekPeriod['end_local'], $weekPeriod['granularity']);
        $this->assertSame('Theo tuần', $weekSeries['granularity_label']);
        // Tuần đầu tiên không trọn vẹn phải kẹp chặt từ ngày bắt đầu thực tế 05/03/2026
        $this->assertStringContainsString('05/03/2026', $weekSeries['points'][0]['full_label']);

        // > 90 ngày -> Theo tháng (120 ngày)
        $monthPeriod = $reporting->resolvePeriod(Request::create('/quan-tri/bao-cao-kinh-doanh', 'GET', [
            'period' => 'custom',
            'start_date' => '2026-01-15',
            'end_date' => '2026-05-15',
        ]));
        $this->assertSame('month', $monthPeriod['granularity']);

        $monthSeries = $reporting->getTrendSeries(null, $monthPeriod['start_local'], $monthPeriod['end_local'], $monthPeriod['granularity']);
        $this->assertSame('Theo tháng', $monthSeries['granularity_label']);
        $this->assertStringContainsString('15/01', $monthSeries['points'][0]['full_label']);
    }

    public function test_zero_data_report_shows_compact_empty_state_without_misleading_axis_and_reconciles_nonzero(): void
    {
        // Trường hợp không có doanh thu: hiển thị trạng thái trống gọn, KHÔNG hiện trục lặp 1, 1, 1, 0, 0
        $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce', ['period' => '7_days']))
            ->assertOk()
            ->assertSeeText('Chưa phát sinh doanh thu trong kỳ báo cáo.')
            ->assertSeeText('Chưa có đơn hàng trong kỳ báo cáo.')
            ->assertSee('bs-cr-kpi-grid-6', false)
            ->assertSee('bs-cr-secondary-strip', false)
            ->assertSee('bs-cr-overview-charts', false);

        // Tạo đơn hoàn tất có giá vốn xác định & thanh toán đã xác nhận
        $order = $this->createOrder(
            branch: $this->branchA,
            grandTotalVnd: 400000,
            status: OrderStatus::Completed,
            paymentStatus: PaymentStatus::Paid,
            cogsVnd: 250000,
            hasUnknownCost: false,
        );

        $payment = new Payment();
        $payment->forceFill([
            'order_id' => $order->id,
            'payment_code' => 'PAY-'.Str::upper(Str::random(6)),
            'method' => PaymentMethod::Cod,
            'status' => PaymentStatus::Paid,
            'expected_amount_vnd' => 400000,
            'paid_amount_vnd' => 400000,
            'confirmed_at' => now(),
        ])->save();

        // Tạo thêm 1 đơn có giá vốn chưa xác định để kiểm tra minh bạch giá vốn
        $this->createOrder(
            branch: $this->branchA,
            grandTotalVnd: 180000,
            status: OrderStatus::PendingConfirmation,
            paymentStatus: PaymentStatus::Unpaid,
            cogsVnd: null,
            hasUnknownCost: true,
        );

        $reporting = app(CommercialReportingService::class);
        $period = $reporting->resolvePeriod(Request::create('/quan-tri/bao-cao-kinh-doanh', 'GET', ['period' => '7_days']));
        $summary = $reporting->getCommerceAndCogsSummary(null, $period['start_utc'], $period['end_utc']);
        $series = $reporting->getTrendSeries(null, $period['start_local'], $period['end_local'], $period['granularity']);

        $this->assertTrue($series['has_financial_data']);
        // Đối soát tổng chuỗi biểu đồ khớp chính xác với KPI
        $seriesCollectedSum = array_sum(array_column($series['points'], 'collected_revenue_vnd'));
        $seriesProfitSum = array_sum(array_column($series['points'], 'known_gross_profit_vnd'));
        $this->assertSame($summary['collected_revenue_vnd'], $seriesCollectedSum);
        $this->assertSame($summary['gross_profit_vnd'], $seriesProfitSum);

        // Nhãn trục Y hoàn toàn phân biệt (không bao giờ lặp nhãn như 1, 1, 1, 0, 0)
        $tickLabels = array_column($series['y_axis']['ticks'], 'label');
        $this->assertSame(count($tickLabels), count(array_unique($tickLabels)));

        // Giao diện render biểu đồ SVG xu hướng + biểu đồ Donut trạng thái đơn hàng
        $this->actingAs($this->superAdmin)
            ->get(route('admin.reports.commerce', ['period' => '7_days']))
            ->assertOk()
            ->assertSee('bs-cr-svg-chart', false)
            ->assertSee('bs-cr-donut-svg', false)
            ->assertSeeText('Xem bảng chi tiết tất cả trạng thái');
    }

    private function createStaffUser(string $name, string $email): User
    {
        return User::factory()->create([
            'name' => $name,
            'email' => $email,
            'account_status' => AccountStatus::Active,
            'staff_access_status' => StaffAccessStatus::Active,
            'must_change_password' => false,
        ]);
    }

    private function assignBranchRole(User $user, Branch $branch, Role $role): void
    {
        BranchAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'status' => BranchAssignmentStatus::Active,
            'is_primary' => true,
            'assigned_at' => now(),
        ]);

        BranchRoleAssignment::query()->create([
            'user_id' => $user->id,
            'branch_id' => $branch->id,
            'role_id' => $role->id,
            'role_scope' => RoleScope::Branch,
            'assigned_at' => now(),
        ]);
    }

    private function createOrder(
        Branch $branch,
        int $grandTotalVnd,
        OrderStatus $status,
        PaymentStatus $paymentStatus,
        ?int $cogsVnd = null,
        bool $hasUnknownCost = false,
    ): Order {
        $order = new Order();
        $order->forceFill([
            'order_code' => 'ORD-'.Str::upper(Str::random(8)),
            'user_id' => $this->customer->id,
            'fulfillment_branch_id' => $branch->id,
            'status' => $status,
            'payment_method' => PaymentMethod::Cod,
            'payment_status' => $paymentStatus,
            'recipient_name' => 'Nguyễn Văn Test',
            'recipient_phone' => '0901234567',
            'shipping_address' => '123 Đường Sách, Hà Nội',
            'subtotal_vnd' => $grandTotalVnd,
            'shipping_fee_vnd' => 0,
            'discount_vnd' => 0,
            'grand_total_vnd' => $grandTotalVnd,
            'cogs_vnd' => $cogsVnd,
            'has_unknown_cost' => $hasUnknownCost,
            'placed_at' => now(),
        ])->save();

        return $order->refresh();
    }
}
