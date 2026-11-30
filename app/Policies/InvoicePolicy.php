<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

/**
 * Chính sách phân quyền cho Hóa đơn thương mại nội bộ (`invoices`).
 *
 * Luồng xử lý:
 * Controller / Gate -> InvoicePolicy -> AuthorizationService::isEffectiveSuperAdmin()
 *
 * Quy tắc bảo mật:
 * - Khách hàng chỉ được xem hóa đơn thuộc chính đơn hàng của tài khoản mình (`$invoice->order->user_id === $user->id`).
 * - Chỉ Super Admin hiệu lực mới có quyền xem toàn bộ danh sách, phát hành hoặc hủy hóa đơn.
 */
class InvoicePolicy
{
    public function __construct(
        private readonly AuthorizationService $auth,
    ) {}

    /**
     * Quyền xem danh sách hóa đơn trong khu vực quản trị (Super Admin, Quản lý Kho trung tâm, hoặc Quản trị viên chi nhánh).
     */
    public function viewAny(User $user): bool
    {
        $accessible = $this->auth->accessibleCommerceBranchIds($user);

        return $accessible === null || $accessible !== [];
    }

    /**
     * Quyền xem chi tiết một hóa đơn cụ thể (chủ đơn hàng, Super Admin, hoặc nhân sự quản lý chi nhánh phụ trách đơn).
     */
    public function view(User $user, Invoice $invoice): bool
    {
        if ($this->auth->isEffectiveSuperAdmin($user)) {
            return true;
        }

        $order = $invoice->relationLoaded('order')
            ? $invoice->order
            : $invoice->order()->first();

        if ($order !== null && (int) $order->user_id === (int) $user->id) {
            return true;
        }

        return $this->manage($user, $invoice);
    }

    /**
     * Quyền phát hành, hủy hoặc quản lý hóa đơn trong khu vực quản trị theo phạm vi chi nhánh.
     */
    public function manage(User $user, ?Invoice $invoice = null): bool
    {
        if ($this->auth->isEffectiveSuperAdmin($user)) {
            return true;
        }

        if ($invoice === null) {
            return $this->auth->accessibleCommerceBranchIds($user) !== [];
        }

        $order = $invoice->relationLoaded('order')
            ? $invoice->order
            : $invoice->order()->first();

        $branchId = $order?->fulfillment_branch_id ?? $order?->pickup_branch_id;
        if ($branchId === null) {
            return $this->auth->canAccessCentralWarehouse($user);
        }

        return $this->auth->canManageBranchCommerce($user, (int) $branchId);
    }
}
