<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

/**
 * Chính sách phân quyền cho phân hệ Đơn hàng (cả khách hàng và quản trị viên).
 *
 * Luồng xử lý:
 * Controller / Gate -> OrderPolicy -> AuthorizationService::isEffectiveSuperAdmin()
 *
 * Quy tắc bảo mật:
 * - Khách hàng chỉ được xem đơn hàng thuộc chính tài khoản của mình và chỉ được hủy khi ở trạng thái `pending_confirmation`.
 * - Chỉ Super Admin hiệu lực mới có quyền xem toàn bộ đơn hàng và thực hiện các thao tác xử lý/xác nhận thanh toán COD.
 */
class OrderPolicy
{
    public function __construct(
        private readonly AuthorizationService $auth,
    ) {}

    /**
     * Quyền xem danh sách đơn hàng trong khu vực quản trị (Super Admin, Quản lý Kho trung tâm, hoặc Quản trị viên chi nhánh).
     */
    public function viewAny(User $user): bool
    {
        $accessible = $this->auth->accessibleCommerceBranchIds($user);

        return $accessible === null || $accessible !== [];
    }

    /**
     * Quyền xem chi tiết một đơn hàng cụ thể (chủ đơn hàng, Super Admin, hoặc nhân sự quản lý chi nhánh phụ trách đơn).
     */
    public function view(User $user, Order $order): bool
    {
        if ((int) $order->user_id === (int) $user->id) {
            return true;
        }

        return $this->manage($user, $order);
    }

    /**
     * Quyền tự hủy đơn hàng của khách hàng (chỉ áp dụng khi đơn đang `pending_confirmation`).
     */
    public function cancelAsCustomer(User $user, Order $order): bool
    {
        return (int) $order->user_id === (int) $user->id && $order->status === OrderStatus::PendingConfirmation;
    }

    /**
     * Quyền vận hành và cập nhật trạng thái đơn hàng / xác nhận thu tiền COD trong khu vực quản trị.
     */
    public function manage(User $user, ?Order $order = null): bool
    {
        if ($this->auth->isEffectiveSuperAdmin($user)) {
            return true;
        }

        if ($order === null) {
            return $this->auth->accessibleCommerceBranchIds($user) !== [];
        }

        $branchId = $order->fulfillment_branch_id ?? $order->pickup_branch_id;
        if ($branchId === null) {
            return $this->auth->canAccessCentralWarehouse($user);
        }

        return $this->auth->canManageBranchCommerce($user, (int) $branchId);
    }
}
