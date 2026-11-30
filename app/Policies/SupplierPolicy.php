<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierUser;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;

/**
 * Chính sách phân quyền cho Nhà cung cấp, Báo giá và Đơn đặt mua hàng.
 *
 * Quy tắc bảo mật & cách ly dữ liệu:
 * - Super Admin hiệu lực có toàn quyền quản trị nhà cung cấp và đơn đặt mua.
 * - Tài khoản đại diện nhà cung cấp (`supplier_users.is_active = true`) CHỈ được truy cập
 *   cổng nhà cung cấp, cập nhật báo giá và xác nhận đơn đặt mua thuộc đúng nhà cung cấp của mình.
 */
class SupplierPolicy
{
    public function __construct(
        private readonly AuthorizationService $auth,
    ) {}

    /**
     * Quyền xem danh sách toàn bộ nhà cung cấp trong khu vực quản trị.
     * Cho phép Super Admin hiệu lực và Quản lý Kho trung tâm; từ chối quản trị viên chi nhánh bán lẻ.
     */
    public function viewAny(User $user): bool
    {
        return $this->auth->isEffectiveSuperAdmin($user)
            || $this->auth->canAccessCentralWarehouse($user);
    }

    /**
     * Quyền quản trị (tạo, sửa, liên kết tài khoản, nhập báo giá, tạo/nhận/hủy PO).
     */
    public function manage(User $user, ?Supplier $supplier = null): bool
    {
        return $this->auth->isEffectiveSuperAdmin($user)
            || $this->auth->canAccessCentralWarehouse($user);
    }

    /**
     * Quyền xem thông tin nhà cung cấp (Super Admin, Quản lý Kho trung tâm hoặc đại diện đang hoạt động của đúng nhà cung cấp đó).
     */
    public function view(User $user, Supplier $supplier): bool
    {
        if ($this->auth->isEffectiveSuperAdmin($user) || $this->auth->canAccessCentralWarehouse($user)) {
            return true;
        }

        return $this->belongsToSupplier($user, (int) $supplier->id);
    }

    /**
     * Quyền truy cập cổng nhà cung cấp (phải có ít nhất một liên kết nhà cung cấp đang hoạt động).
     */
    public function accessPortal(User $user): bool
    {
        return SupplierUser::query()
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('supplier', static fn ($query) => $query->where('status', 'active'))
            ->exists();
    }

    /**
     * Quyền cập nhật báo giá của nhà cung cấp (Super Admin, Quản lý Kho trung tâm hoặc đại diện đúng nhà cung cấp sở hữu báo giá).
     */
    public function updateOffer(User $user, SupplierOffer $offer): bool
    {
        if ($this->auth->isEffectiveSuperAdmin($user) || $this->auth->canAccessCentralWarehouse($user)) {
            return true;
        }

        return $this->belongsToSupplier($user, (int) $offer->supplier_id);
    }

    /**
     * Quyền xác nhận đơn đặt mua từ phía nhà cung cấp (CHỈ đại diện đang hoạt động của đúng nhà cung cấp).
     */
    public function confirmPurchaseOrder(User $user, PurchaseOrder $purchaseOrder): bool
    {
        return $this->belongsToSupplier($user, (int) $purchaseOrder->supplier_id);
    }

    /**
     * Kiểm tra tài khoản người dùng có thuộc nhà cung cấp chỉ định với trạng thái đang hoạt động hay không.
     */
    private function belongsToSupplier(User $user, int $supplierId): bool
    {
        return SupplierUser::query()
            ->where('user_id', $user->id)
            ->where('supplier_id', $supplierId)
            ->where('is_active', true)
            ->whereHas('supplier', static fn ($query) => $query->where('status', 'active'))
            ->exists();
    }
}
