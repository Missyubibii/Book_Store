<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\StaffAccessStatus;
use App\Enums\StaffApprovalStatus;
use App\Enums\SupplierStatus;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\Order;
use App\Models\StaffActivationProposal;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Branches\BranchAdministrationService;
use App\Services\Reporting\CommercialReportingService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Bảng điều khiển Điều hành Quản trị cấp cao cho Super Administrator.
 *
 * Flow: GET /quan-tri (`admin.dashboard`, middleware `auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> AdminDashboardController::__invoke -> CommercialReportingService (nguồn chuẩn duy nhất)
 * -> View `admin.dashboard`.
 */
class AdminDashboardController extends Controller
{
    public function __invoke(
        Request $request,
        AuthorizationService $authorization,
        BranchAdministrationService $branchAdmin,
        CommercialReportingService $reporting,
    ): View {
        $user = $request->user();

        if ($user === null || ! $authorization->isEffectiveSuperAdmin($user)) {
            abort(403, __('auth.super_admin_required'));
        }

        // 1. Phân giải kỳ báo cáo & phạm vi chi nhánh (kiểm định chặt chẽ phía máy chủ)
        $periodData = $reporting->resolvePeriod($request);
        $branchScope = $reporting->resolveBranchScope($request, null);
        $scopedBranchIds = $branchScope['scoped_branch_ids'];

        // 2. Chỉ số tài chính & thương mại kỳ hiện tại + kỳ so sánh liền kề
        $commerceSummary = $reporting->getCommerceAndCogsSummary(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );
        $previousCommerceSummary = $reporting->getCommerceAndCogsSummary(
            $scopedBranchIds,
            $periodData['prev_start_utc'],
            $periodData['prev_end_utc'],
        );

        $financialKpis = [
            [
                'key' => 'collected_revenue',
                'label' => 'Doanh thu thực thu',
                'value' => $commerceSummary['collected_revenue_vnd'],
                'previous' => $previousCommerceSummary['collected_revenue_vnd'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['collected_revenue_vnd'],
                    $previousCommerceSummary['collected_revenue_vnd'],
                ),
                'format' => 'vnd',
                'tone' => 'success',
                'subtext' => 'Đã xác nhận thu tiền (loại trừ đơn hủy & giao thất bại)',
            ],
            [
                'key' => 'net_completed_sales',
                'label' => 'Giá trị bán hoàn tất',
                'value' => $commerceSummary['net_completed_sales_vnd'],
                'previous' => $previousCommerceSummary['net_completed_sales_vnd'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['net_completed_sales_vnd'],
                    $previousCommerceSummary['net_completed_sales_vnd'],
                ),
                'format' => 'vnd',
                'tone' => 'brand',
                'subtext' => 'Tổng giá trị đơn trạng thái Hoàn tất (không tính hoàn tiền)',
            ],
            [
                'key' => 'completed_orders',
                'label' => 'Đơn hoàn tất',
                'value' => $commerceSummary['completed_orders'],
                'previous' => $previousCommerceSummary['completed_orders'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['completed_orders'],
                    $previousCommerceSummary['completed_orders'],
                ),
                'format' => 'count',
                'tone' => 'neutral',
                'subtext' => number_format($commerceSummary['total_orders'], 0, ',', '.').' đơn phát sinh trong kỳ',
            ],
            [
                'key' => 'gross_profit',
                'label' => 'Lợi nhuận gộp (giá vốn xác định)',
                'value' => $commerceSummary['gross_profit_vnd'],
                'previous' => $previousCommerceSummary['gross_profit_vnd'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['gross_profit_vnd'],
                    $previousCommerceSummary['gross_profit_vnd'],
                ),
                'format' => 'vnd',
                'tone' => $commerceSummary['gross_profit_vnd'] >= 0 ? 'success' : 'danger',
                'subtext' => $commerceSummary['unknown_cost_orders_count'] > 0
                    ? 'Tách riêng '.number_format($commerceSummary['unknown_cost_orders_count'], 0, ',', '.').' đơn chưa rõ giá vốn'
                    : ($commerceSummary['gross_margin_percent'] !== null
                        ? 'Biên gộp '.$commerceSummary['gross_margin_percent'].'% trên '.$commerceSummary['known_cost_orders_count'].' đơn đủ giá vốn FIFO'
                        : 'Chưa có đơn đủ giá vốn FIFO trong kỳ'),
            ],
            [
                'key' => 'unpaid_cod',
                'label' => 'COD chưa thu',
                'value' => $commerceSummary['unpaid_cod_value_vnd'],
                'previous' => $previousCommerceSummary['unpaid_cod_value_vnd'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['unpaid_cod_value_vnd'],
                    $previousCommerceSummary['unpaid_cod_value_vnd'],
                ),
                'format' => 'vnd',
                'tone' => 'warning',
                'subtext' => 'Chưa ghi nhận vào doanh thu thực thu',
            ],
            [
                'key' => 'avg_completed_order',
                'label' => 'Giá trị đơn hoàn tất TB',
                'value' => $commerceSummary['average_completed_order_value_vnd'],
                'previous' => $previousCommerceSummary['average_completed_order_value_vnd'],
                'delta_percent' => $reporting->calculateDeltaPercent(
                    $commerceSummary['average_completed_order_value_vnd'],
                    $previousCommerceSummary['average_completed_order_value_vnd'],
                ),
                'format' => 'vnd',
                'tone' => 'neutral',
                'subtext' => 'Bình quân trên mỗi đơn hàng hoàn tất',
            ],
        ];

        // 3. Biểu đồ xu hướng & phân tích hiệu quả theo chi nhánh
        $trendSeries = $reporting->getTrendSeries(
            $scopedBranchIds,
            $periodData['start_local'],
            $periodData['end_local'],
            $periodData['granularity'],
        );

        $branchPerformance = $reporting->getBranchPerformance(
            $scopedBranchIds,
            $branchScope['branches'],
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        // 4. Tồn kho hiện tại (tách biệt hoàn toàn khỏi bộ lọc ngày) & Tóm tắt vận hành
        $inventorySnapshot = $reporting->getInventorySnapshot(
            $scopedBranchIds,
            $branchScope['selected_branch_id'] === null,
        );

        $operationalSummary = $reporting->getOperationalSummary(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
        );

        // 5. Sách in bán chạy & Đơn hàng gần đây trong kỳ
        $topSellingBooks = $reporting->getTopSellingBooks(
            $scopedBranchIds,
            $periodData['start_utc'],
            $periodData['end_utc'],
            6,
        );

        $recentOrders = collect();
        if (Schema::hasTable('orders')) {
            $recentOrdersQuery = Order::query()
                ->with(['user:id,name,email', 'fulfillmentBranch:id,code,name', 'pickupBranch:id,code,name'])
                ->whereRaw(
                    'COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?',
                    [$periodData['start_utc']->format('Y-m-d H:i:s'), $periodData['end_utc']->format('Y-m-d H:i:s')]
                );

            if ($scopedBranchIds !== null) {
                $hasFulfillment = Schema::hasColumn('orders', 'fulfillment_branch_id');
                $recentOrdersQuery->where(static function ($q) use ($scopedBranchIds, $hasFulfillment): void {
                    if ($hasFulfillment) {
                        $q->whereIn('fulfillment_branch_id', $scopedBranchIds)
                            ->orWhereIn('pickup_branch_id', $scopedBranchIds);
                    } else {
                        $q->whereIn('pickup_branch_id', $scopedBranchIds);
                    }
                });
            }

            $recentOrders = $recentOrdersQuery
                ->orderByRaw('COALESCE(placed_at, created_at) DESC')
                ->orderByDesc('id')
                ->take(6)
                ->get();
        }

        // 6. Thống kê hệ thống thứ cấp (Chi nhánh, Nhà cung cấp, Khách hàng, Danh mục, Nhân sự, Nhật ký)
        $retailBranchesQuery = Branch::query()->where('type', BranchType::RetailBranch);
        $totalBranches = (clone $retailBranchesQuery)->count();
        $activeBranches = (clone $retailBranchesQuery)->where('status', BranchStatus::Active)->count();
        $inactiveBranches = (clone $retailBranchesQuery)->where('status', BranchStatus::Inactive)->count();

        $branchesNeedingAttention = Branch::query()
            ->where('type', BranchType::RetailBranch)
            ->where('status', BranchStatus::Active)
            ->whereDoesntHave('branchAssignments', static fn ($q) => $q->where('status', 'active'))
            ->count();

        $activeStaff = User::query()
            ->where('staff_access_status', StaffAccessStatus::Active)
            ->count();

        $customerQuery = User::query()->where('staff_access_status', StaffAccessStatus::NotApplicable);
        $totalCustomers = (clone $customerQuery)->count();
        $newCustomersPeriod = (clone $customerQuery)
            ->whereBetween('created_at', [$periodData['start_utc'], $periodData['end_utc']])
            ->count();

        $pendingApprovalsCount = StaffActivationProposal::query()
            ->where('status', StaffApprovalStatus::Pending)
            ->count();

        $pendingProposals = StaffActivationProposal::query()
            ->where('status', StaffApprovalStatus::Pending)
            ->with(['user.staffProfile', 'branch'])
            ->latest('proposed_at')
            ->take(5)
            ->get();

        $activeSuppliersCount = Schema::hasTable('suppliers')
            ? Supplier::query()->where('status', SupplierStatus::Active->value)->count()
            : 0;

        $publishedBooksCount = Schema::hasTable('books')
            ? Book::query()->where('status', BookStatus::Published->value)->count()
            : 0;

        $activePhysicalEditionsCount = Schema::hasTable('book_editions')
            ? BookEdition::query()
                ->where('format', BookFormat::Printed->value)
                ->where('status', EditionStatus::Active->value)
                ->count()
            : 0;

        $centralWarehouse = $branchAdmin->getCentralWarehouse();

        $recentActivities = AuditLog::query()
            ->with(['actor.staffProfile', 'targetUser.staffProfile', 'branch'])
            ->latest('occurred_at')
            ->take(6)
            ->get();

        $effectivePermissions = $authorization->effectiveGlobalPermissions($user);

        // 7. Cảnh báo & Công việc quản trị ưu tiên
        $managementAlerts = $reporting->buildManagementAlerts(
            $operationalSummary,
            $inventorySnapshot,
            $commerceSummary,
            $pendingApprovalsCount,
            $branchesNeedingAttention,
        );

        return view('admin.dashboard', [
            'adminUser' => $user,
            'period' => $periodData['period'],
            'periodLabel' => $periodData['label'],
            'previousPeriodLabel' => $periodData['previous_label'],
            'periodPresets' => $reporting->periodPresets(),
            'startDateInput' => $periodData['start_date_input'],
            'endDateInput' => $periodData['end_date_input'],
            'periodError' => $periodData['error'],
            'branchScope' => $branchScope,
            'financialKpis' => $financialKpis,
            'commercialSummary' => $commerceSummary,
            'trendSeries' => $trendSeries,
            'branchPerformance' => $branchPerformance,
            'inventorySnapshot' => $inventorySnapshot,
            'operationalSummary' => $operationalSummary,
            'topSellingBooks' => $topSellingBooks,
            'recentOrders' => $recentOrders,
            'managementAlerts' => $managementAlerts,
            'systemSummary' => [
                'total_branches' => $totalBranches,
                'active_branches' => $activeBranches,
                'inactive_branches' => $inactiveBranches,
                'attention_needed' => $branchesNeedingAttention,
                'active_staff' => $activeStaff,
                'active_suppliers' => $activeSuppliersCount,
                'total_customers' => $totalCustomers,
                'new_customers_period' => $newCustomersPeriod,
                'published_books' => $publishedBooksCount,
                'active_physical_editions' => $activePhysicalEditionsCount,
                'pending_approvals' => $pendingApprovalsCount,
            ],
            'pendingProposals' => $pendingProposals,
            'centralWarehouse' => $centralWarehouse,
            'recentActivities' => $recentActivities,
            'effectiveGlobalPermissionCount' => count($effectivePermissions),
        ]);
    }
}
