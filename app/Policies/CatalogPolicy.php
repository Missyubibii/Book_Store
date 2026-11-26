<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Services\Authorization\AuthorizationService;

/**
 * Chính sách phân quyền cho phân hệ Danh mục sách (Thể loại, Tác giả, Nhà xuất bản, Tác phẩm và Phiên bản).
 *
 * Luồng xử lý:
 * Controller / Blade `@can` -> CatalogPolicy -> AuthorizationService::isEffectiveSuperAdmin()
 *
 * Quy tắc bảo mật:
 * - Khách hàng, tài khoản bị khóa, nhân sự chưa kích hoạt hoặc nhân sự chi nhánh không có quyền toàn cục luôn bị từ chối.
 * - Quản trị viên cấp cao hiệu lực được quyền xem và quản trị danh mục sách toàn hệ thống.
 */
class CatalogPolicy
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Kiểm tra quyền xem danh sách danh mục sách trong khu vực quản trị.
     */
    public function viewAny(User $actor): bool
    {
        return $this->authorization->isEffectiveSuperAdmin($actor);
    }

    /**
     * Kiểm tra quyền xem chi tiết một đối tượng danh mục sách.
     */
    public function view(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    /**
     * Kiểm tra quyền tạo mới đối tượng danh mục sách.
     */
    public function create(User $actor): bool
    {
        return $this->authorization->isEffectiveSuperAdmin($actor);
    }

    /**
     * Kiểm tra quyền cập nhật đối tượng danh mục sách.
     */
    public function update(User $actor): bool
    {
        return $this->authorization->isEffectiveSuperAdmin($actor);
    }

    /**
     * Kiểm tra quyền xóa đối tượng danh mục sách (khi thỏa điều kiện ràng buộc dữ liệu).
     */
    public function delete(User $actor): bool
    {
        return $this->authorization->isEffectiveSuperAdmin($actor);
    }
}
