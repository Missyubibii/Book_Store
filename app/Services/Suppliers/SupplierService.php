<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierUser;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ quản lý Nhà cung cấp, liên kết tài khoản đại diện và báo giá nhập hàng.
 *
 * Quy tắc bất biến:
 * - Số lượng khai báo của nhà cung cấp (`declared_available_qty`) KHÔNG bao giờ tác động đến
 *   `book_editions.stock_quantity` hay `inventory_lots` thuộc sở hữu của Book_Store.
 * - Đơn giá nhập báo giá (`quoted_unit_cost_vnd`) KHÔNG bao giờ ghi đè giá bán lẻ `book_editions.price_vnd`.
 * - Tài khoản đại diện nhà cung cấp chỉ được truy cập dữ liệu của chính nhà cung cấp đang liên kết.
 */
class SupplierService
{
    /**
     * Phân trang danh sách nhà cung cấp cho khu vực quản trị.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Supplier>
     */
    public function paginateSuppliers(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));

        $query = Supplier::query()
            ->withCount(['offers', 'purchaseOrders', 'supplierUsers']);

        if ($search !== '') {
            $query->where(static function ($sub) use ($search): void {
                $sub->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('contact_name', 'like', "%{$search}%")
                    ->orWhere('contact_email', 'like', "%{$search}%")
                    ->orWhere('contact_phone', 'like', "%{$search}%");
            });
        }

        if ($status !== '' && in_array($status, SupplierStatus::values(), true)) {
            $query->where('status', $status);
        }

        return $query
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Tạo mới một Nhà cung cấp kèm nhật ký kiểm toán nguyên tử.
     *
     * @param  array<string, mixed>  $data
     */
    public function createSupplier(User $actor, array $data): Supplier
    {
        return DB::transaction(function () use ($actor, $data): Supplier {
            $code = strtoupper(trim((string) ($data['code'] ?? '')));
            if ($code === '') {
                $code = $this->generateSupplierCode();
            }

            $supplier = Supplier::query()->create([
                'code' => $code,
                'name' => trim((string) $data['name']),
                'status' => $data['status'] ?? SupplierStatus::Active->value,
                'contact_name' => $this->nullableTrim($data['contact_name'] ?? null),
                'contact_email' => $this->nullableTrim($data['contact_email'] ?? null),
                'contact_phone' => $this->nullableTrim($data['contact_phone'] ?? null),
                'tax_code' => $this->nullableTrim($data['tax_code'] ?? null),
                'address' => $this->nullableTrim($data['address'] ?? null),
                'notes' => $this->nullableTrim($data['notes'] ?? null),
            ]);

            $this->recordAudit(
                actor: $actor,
                actionName: 'supplier_created',
                subject: $supplier,
                oldValues: null,
                newValues: [
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'status' => $supplier->status->value,
                ],
                reason: 'Tạo mới hồ sơ nhà cung cấp.',
            );

            return $supplier;
        });
    }

    /**
     * Cập nhật thông tin Nhà cung cấp kèm nhật ký kiểm toán.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateSupplier(User $actor, Supplier $supplier, array $data): Supplier
    {
        return DB::transaction(function () use ($actor, $supplier, $data): Supplier {
            $oldValues = [
                'code' => $supplier->code,
                'name' => $supplier->name,
                'status' => $supplier->status->value,
                'contact_name' => $supplier->contact_name,
                'contact_email' => $supplier->contact_email,
                'contact_phone' => $supplier->contact_phone,
                'tax_code' => $supplier->tax_code,
            ];

            $supplier->fill([
                'code' => isset($data['code']) && trim((string) $data['code']) !== ''
                    ? strtoupper(trim((string) $data['code']))
                    : $supplier->code,
                'name' => trim((string) ($data['name'] ?? $supplier->name)),
                'status' => $data['status'] ?? $supplier->status->value,
                'contact_name' => array_key_exists('contact_name', $data) ? $this->nullableTrim($data['contact_name']) : $supplier->contact_name,
                'contact_email' => array_key_exists('contact_email', $data) ? $this->nullableTrim($data['contact_email']) : $supplier->contact_email,
                'contact_phone' => array_key_exists('contact_phone', $data) ? $this->nullableTrim($data['contact_phone']) : $supplier->contact_phone,
                'tax_code' => array_key_exists('tax_code', $data) ? $this->nullableTrim($data['tax_code']) : $supplier->tax_code,
                'address' => array_key_exists('address', $data) ? $this->nullableTrim($data['address']) : $supplier->address,
                'notes' => array_key_exists('notes', $data) ? $this->nullableTrim($data['notes']) : $supplier->notes,
            ]);
            $supplier->save();

            $this->recordAudit(
                actor: $actor,
                actionName: 'supplier_updated',
                subject: $supplier,
                oldValues: $oldValues,
                newValues: [
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'status' => $supplier->status->value,
                    'contact_name' => $supplier->contact_name,
                    'contact_email' => $supplier->contact_email,
                    'contact_phone' => $supplier->contact_phone,
                    'tax_code' => $supplier->tax_code,
                ],
                reason: 'Cập nhật hồ sơ nhà cung cấp.',
            );

            return $supplier->fresh();
        });
    }

    /**
     * Liên kết một tài khoản `User` sẵn có làm đại diện của Nhà cung cấp.
     */
    public function linkUser(
        User $actor,
        Supplier $supplier,
        int $userId,
        string $roleLabel = 'representative',
        bool $isActive = true,
    ): SupplierUser {
        return DB::transaction(function () use ($actor, $supplier, $userId, $roleLabel, $isActive): SupplierUser {
            $user = User::query()->find($userId);
            if ($user === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy tài khoản người dùng để liên kết nhà cung cấp.',
                    'supplier_user_not_found',
                    404,
                );
            }

            $existing = SupplierUser::query()
                ->where('supplier_id', $supplier->id)
                ->where('user_id', $user->id)
                ->first();

            $oldValues = $existing !== null ? [
                'role_label' => $existing->role_label,
                'is_active' => $existing->is_active,
            ] : null;

            $link = SupplierUser::query()->updateOrCreate(
                [
                    'supplier_id' => $supplier->id,
                    'user_id' => $user->id,
                ],
                [
                    'role_label' => trim($roleLabel) !== '' ? trim($roleLabel) : 'representative',
                    'is_active' => $isActive,
                    'assigned_by' => $actor->id,
                    'assigned_at' => now(),
                ],
            );

            $this->recordAudit(
                actor: $actor,
                actionName: 'supplier_updated',
                subject: $supplier,
                oldValues: $oldValues,
                newValues: [
                    'linked_user_id' => $user->id,
                    'linked_user_email' => $user->email,
                    'role_label' => $link->role_label,
                    'is_active' => $link->is_active,
                ],
                reason: sprintf('Liên kết tài khoản %s với nhà cung cấp %s.', $user->email, $supplier->code),
                targetUserId: (int) $user->id,
            );

            return $link->load('user:id,name,email');
        });
    }

    /**
     * Hủy liên kết (hoặc vô hiệu hóa) tài khoản đại diện khỏi Nhà cung cấp.
     */
    public function unlinkUser(User $actor, Supplier $supplier, int $userId): void
    {
        DB::transaction(function () use ($actor, $supplier, $userId): void {
            $link = SupplierUser::query()
                ->where('supplier_id', $supplier->id)
                ->where('user_id', $userId)
                ->first();

            if ($link === null) {
                return;
            }

            $oldValues = [
                'user_id' => $link->user_id,
                'role_label' => $link->role_label,
                'is_active' => $link->is_active,
            ];

            $link->delete();

            $this->recordAudit(
                actor: $actor,
                actionName: 'supplier_updated',
                subject: $supplier,
                oldValues: $oldValues,
                newValues: ['unlinked_user_id' => $userId],
                reason: sprintf('Hủy liên kết tài khoản #%d khỏi nhà cung cấp %s.', $userId, $supplier->code),
                targetUserId: $userId,
            );
        });
    }

    /**
     * Tạo mới hoặc cập nhật báo giá và số lượng khai báo của Nhà cung cấp cho một phiên bản sách in.
     *
     * Bất biến quan trọng:
     * - KHÔNG cập nhật `book_editions.stock_quantity`.
     * - KHÔNG ghi đè `book_editions.price_vnd`.
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertOffer(User $actor, Supplier $supplier, array $data): SupplierOffer
    {
        return DB::transaction(function () use ($actor, $supplier, $data): SupplierOffer {
            $editionId = (int) $data['book_edition_id'];
            $edition = BookEdition::query()->with('book:id,title')->find($editionId);

            if ($edition === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy phiên bản sách tương ứng để lập báo giá.',
                    'supplier_offer_edition_not_found',
                    404,
                );
            }

            if ($edition->format !== BookFormat::Printed) {
                throw new DomainInvariantException(
                    'Chỉ cho phép lập báo giá thu mua cho phiên bản sách in vật lý.',
                    'supplier_offer_printed_only',
                    422,
                );
            }

            $quotedUnitCostVnd = (int) $data['quoted_unit_cost_vnd'];
            $declaredAvailableQty = max(0, (int) ($data['declared_available_qty'] ?? 0));

            if ($quotedUnitCostVnd < 0) {
                throw new DomainInvariantException(
                    'Đơn giá báo giá nhập phải là số nguyên VNĐ không âm.',
                    'supplier_offer_invalid_cost',
                    422,
                );
            }

            $existing = SupplierOffer::query()
                ->where('supplier_id', $supplier->id)
                ->where('book_edition_id', $edition->id)
                ->first();

            $oldValues = $existing !== null ? [
                'quoted_unit_cost_vnd' => (int) $existing->quoted_unit_cost_vnd,
                'declared_available_qty' => (int) $existing->declared_available_qty,
                'lead_time_days' => $existing->lead_time_days,
                'is_active' => (bool) $existing->is_active,
            ] : null;

            $offer = SupplierOffer::query()->updateOrCreate(
                [
                    'supplier_id' => $supplier->id,
                    'book_edition_id' => $edition->id,
                ],
                [
                    'supplier_sku' => $this->nullableTrim($data['supplier_sku'] ?? null),
                    'quoted_unit_cost_vnd' => $quotedUnitCostVnd,
                    'declared_available_qty' => $declaredAvailableQty,
                    'lead_time_days' => isset($data['lead_time_days']) && $data['lead_time_days'] !== ''
                        ? (int) $data['lead_time_days']
                        : null,
                    'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                    'notes' => $this->nullableTrim($data['notes'] ?? null),
                    'last_quoted_at' => now(),
                ],
            );

            $this->recordAudit(
                actor: $actor,
                actionName: 'supplier_offer_updated',
                subject: $offer,
                oldValues: $oldValues,
                newValues: [
                    'supplier_id' => $supplier->id,
                    'book_edition_id' => $edition->id,
                    'quoted_unit_cost_vnd' => (int) $offer->quoted_unit_cost_vnd,
                    'declared_available_qty' => (int) $offer->declared_available_qty,
                    'lead_time_days' => $offer->lead_time_days,
                    'is_active' => (bool) $offer->is_active,
                ],
                reason: sprintf(
                    'Cập nhật báo giá nhà cung cấp %s cho phiên bản #%d.',
                    $supplier->code,
                    $edition->id,
                ),
            );

            return $offer->load('bookEdition.book');
        });
    }

    /**
     * Tìm nhà cung cấp đang hoạt động gắn với tài khoản đại diện.
     */
    public function resolveActiveSupplierForUser(User $user): ?Supplier
    {
        $link = SupplierUser::query()
            ->with('supplier')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('supplier', static fn ($query) => $query->where('status', SupplierStatus::Active->value))
            ->orderBy('id')
            ->first();

        return $link?->supplier;
    }

    /**
     * Lấy danh sách báo giá thuộc duy nhất một Nhà cung cấp.
     *
     * @return Collection<int, SupplierOffer>
     */
    public function getSupplierOffers(Supplier $supplier): Collection
    {
        return SupplierOffer::query()
            ->with(['bookEdition.book:id,title,slug'])
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * Lấy danh sách đơn đặt mua thuộc duy nhất một Nhà cung cấp.
     *
     * @return Collection<int, PurchaseOrder>
     */
    public function getSupplierPurchaseOrders(Supplier $supplier): Collection
    {
        return PurchaseOrder::query()
            ->with(['warehouseBranch:id,code,name', 'items'])
            ->where('supplier_id', $supplier->id)
            ->where('status', '!=', PurchaseOrderStatus::Draft->value)
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Sinh mã nhà cung cấp duy nhất dạng `SUP-XXXX`.
     */
    private function generateSupplierCode(): string
    {
        do {
            $code = 'SUP-'.strtoupper(Str::random(6));
        } while (Supplier::query()->where('code', $code)->exists());

        return $code;
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Ghi nhận nhật ký kiểm toán tập trung trong cùng giao dịch cơ sở dữ liệu.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAudit(
        User $actor,
        string $actionName,
        \Illuminate\Database\Eloquent\Model $subject,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        ?int $targetUserId = null,
    ): void {
        $action = AuditAction::tryFrom($actionName) ?? AuditAction::InventoryAdjusted;

        AuditLog::query()->create([
            'actor_id' => $actor->id,
            'target_user_id' => $targetUserId,
            'action' => $action,
            'subject_type' => $subject::class,
            'subject_id' => $subject->getKey(),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'occurred_at' => now(),
        ]);
    }
}
