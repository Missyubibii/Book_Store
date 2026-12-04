<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StaffAccessStatus;
use App\Enums\SupplierStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierOffer;
use App\Models\SupplierOfferHistory;
use App\Models\SupplierUser;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
     * - KHÔNG ghi đè `book_editions.price_vnd`, giá vốn lô FIFO lịch sử hay đơn giá PO đã lập.
     * - Luôn ghi nối tiếp (append-only) một bản ghi lịch sử vào `supplier_offer_histories` (nếu bảng tồn tại),
     *   phân biệt rạch ròi `supplier_confirmed` (đại diện NCC xác nhận) với `staff_recorded` (nhân sự ghi nhận).
     *
     * @param  array<string, mixed>  $data
     */
    public function upsertOffer(
        User $actor,
        Supplier $supplier,
        array $data,
        ?string $sourceType = null,
    ): SupplierOffer {
        return DB::transaction(function () use ($actor, $supplier, $data, $sourceType): SupplierOffer {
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
            $hasExplicitDeclaredQty = array_key_exists('declared_available_qty', $data)
                && $data['declared_available_qty'] !== null
                && $data['declared_available_qty'] !== '';
            $declaredAvailableQty = $hasExplicitDeclaredQty
                ? max(0, (int) $data['declared_available_qty'])
                : 0;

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

            $now = now();
            $resolvedSourceType = $this->resolveOfferHistorySourceType($actor, $supplier, $sourceType);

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
                    'last_quoted_at' => $now,
                ],
            );

            if (Schema::hasTable('supplier_offer_histories')) {
                SupplierOfferHistory::query()->create([
                    'supplier_offer_id' => $offer->id,
                    'supplier_id' => $supplier->id,
                    'book_edition_id' => $edition->id,
                    'unit_cost_vnd' => (int) $offer->quoted_unit_cost_vnd,
                    'declared_stock_quantity' => $hasExplicitDeclaredQty ? (int) $offer->declared_available_qty : null,
                    'lead_time_days' => $offer->lead_time_days,
                    'source_type' => $resolvedSourceType,
                    'recorded_by' => $actor->id,
                    'effective_at' => $now,
                    'notes' => $offer->notes,
                ]);
            }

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
                    'source_type' => $resolvedSourceType,
                ],
                reason: sprintf(
                    'Cập nhật báo giá nhà cung cấp %s cho phiên bản #%d (%s).',
                    $supplier->code,
                    $edition->id,
                    $resolvedSourceType === SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED
                        ? 'Nhà cung cấp xác nhận'
                        : 'Nhân sự thu mua ghi nhận',
                ),
            );

            return $offer->load('bookEdition.book');
        });
    }

    /**
     * Xác định chính xác nguồn ghi nhận lịch sử báo giá.
     *
     * Bất biến: Nhân sự quản trị ghi nhận giá TUYỆT ĐỐI không bao giờ được gắn nhãn `supplier_confirmed`.
     */
    private function resolveOfferHistorySourceType(User $actor, Supplier $supplier, ?string $requestedSourceType): string
    {
        $isLinkedSupplierUser = SupplierUser::query()
            ->where('supplier_id', $supplier->id)
            ->where('user_id', $actor->id)
            ->where('is_active', true)
            ->exists();

        if ($requestedSourceType === SupplierOfferHistory::SOURCE_STAFF_RECORDED) {
            return SupplierOfferHistory::SOURCE_STAFF_RECORDED;
        }

        if ($requestedSourceType === SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED) {
            return $isLinkedSupplierUser
                ? SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED
                : SupplierOfferHistory::SOURCE_STAFF_RECORDED;
        }

        $isSupplierPortalRoute = request()->routeIs('supplier.portal.*');
        if ($isSupplierPortalRoute && $isLinkedSupplierUser) {
            return SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED;
        }

        if ($isLinkedSupplierUser && $actor->staff_access_status !== StaffAccessStatus::Active) {
            return SupplierOfferHistory::SOURCE_SUPPLIER_CONFIRMED;
        }

        return SupplierOfferHistory::SOURCE_STAFF_RECORDED;
    }

    /**
     * Lấy danh sách tất cả nhà cung cấp đang hoạt động gắn với tài khoản đại diện.
     *
     * Bảo đảm cách ly đa nhà cung cấp: chỉ trả về nhà cung cấp có `supplier_users.is_active = true`
     * và `suppliers.status = active`.
     *
     * @return Collection<int, Supplier>
     */
    public function resolveActiveSuppliersForUser(User $user): Collection
    {
        $links = SupplierUser::query()
            ->with('supplier')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('supplier', static fn ($query) => $query->where('status', SupplierStatus::Active->value))
            ->orderBy('id')
            ->get();

        $suppliers = $links
            ->pluck('supplier')
            ->filter(static fn (mixed $supplier): bool => $supplier instanceof Supplier)
            ->unique('id')
            ->values();

        return new Collection($suppliers->all());
    }

    /**
     * Tìm nhà cung cấp đang hoạt động gắn với tài khoản đại diện.
     *
     * Nếu `$selectedSupplierId` được truyền và thuộc danh sách liên kết hợp lệ của người dùng,
     * trả về đúng nhà cung cấp đó; ngược lại tự động rơi về nhà cung cấp hợp lệ đầu tiên.
     */
    public function resolveActiveSupplierForUser(User $user, ?int $selectedSupplierId = null): ?Supplier
    {
        $suppliers = $this->resolveActiveSuppliersForUser($user);

        if ($suppliers->isEmpty()) {
            return null;
        }

        if ($selectedSupplierId !== null && $selectedSupplierId > 0) {
            $matched = $suppliers->firstWhere('id', $selectedSupplierId);
            if ($matched instanceof Supplier) {
                return $matched;
            }
        }

        $first = $suppliers->first();

        return $first instanceof Supplier ? $first : null;
    }

    /**
     * Lấy danh sách báo giá thuộc duy nhất một Nhà cung cấp.
     *
     * @return Collection<int, SupplierOffer>
     */
    public function getSupplierOffers(Supplier $supplier): Collection
    {
        return SupplierOffer::query()
            ->with(['bookEdition.book:id,title,slug,cover_path'])
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('updated_at')
            ->get();
    }

    /**
     * Phân trang danh sách báo giá thuộc duy nhất một Nhà cung cấp cho Cổng đối tác.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, SupplierOffer>
     */
    public function paginateSupplierOffers(Supplier $supplier, array $filters = [], int $perPage = 12): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));

        $query = SupplierOffer::query()
            ->with(['bookEdition.book:id,title,slug,cover_path'])
            ->where('supplier_id', $supplier->id);

        if ($search !== '') {
            $query->where(static function ($sub) use ($search): void {
                $sub->where('supplier_sku', 'like', "%{$search}%")
                    ->orWhereHas('bookEdition', static function ($editionQuery) use ($search): void {
                        $editionQuery->where('edition_label', 'like', "%{$search}%")
                            ->orWhere('sku', 'like', "%{$search}%")
                            ->orWhere('isbn', 'like', "%{$search}%")
                            ->orWhereHas('book', static function ($bookQuery) use ($search): void {
                                $bookQuery->where('title', 'like', "%{$search}%");
                            });
                    });
            });
        }

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        return $query
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Lấy danh sách đơn đặt mua thuộc duy nhất một Nhà cung cấp (loại trừ bản nháp).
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
     * Phân trang danh sách đơn đặt mua thuộc duy nhất một Nhà cung cấp (luôn loại trừ trạng thái `draft`).
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, PurchaseOrder>
     */
    public function paginateSupplierPurchaseOrders(Supplier $supplier, array $filters = [], int $perPage = 12): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));

        $allowedStatuses = array_values(array_filter(
            PurchaseOrderStatus::values(),
            static fn (string $value): bool => $value !== PurchaseOrderStatus::Draft->value,
        ));

        $query = PurchaseOrder::query()
            ->with(['warehouseBranch:id,code,name', 'items'])
            ->withCount(['items', 'goodsReceipts'])
            ->where('supplier_id', $supplier->id)
            ->where('status', '!=', PurchaseOrderStatus::Draft->value);

        if ($search !== '') {
            $query->where('po_code', 'like', "%{$search}%");
        }

        if ($status !== '' && in_array($status, $allowedStatuses, true)) {
            $query->where('status', $status);
        }

        if ($dateFrom !== '') {
            $query->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
        }

        if ($dateTo !== '') {
            $query->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
        }

        return $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Phân trang lịch sử phiếu nhập kho (Goods Receipts) thuộc duy nhất một Nhà cung cấp.
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, GoodsReceipt>
     */
    public function paginateSupplierTransactions(Supplier $supplier, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));

        $query = GoodsReceipt::query()
            ->with([
                'purchaseOrder:id,po_code,status,total_amount_vnd',
                'warehouseBranch:id,code,name',
                'inventoryLots:id,goods_receipt_id,book_edition_id,unit_cost_vnd,original_quantity',
            ])
            ->where('supplier_id', $supplier->id);

        if ($search !== '') {
            $query->where(static function ($sub) use ($search): void {
                $sub->where('receipt_code', 'like', "%{$search}%")
                    ->orWhereHas('purchaseOrder', static function ($poQuery) use ($search): void {
                        $poQuery->where('po_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($dateFrom !== '') {
            $query->where('received_at', '>=', Carbon::parse($dateFrom)->startOfDay());
        }

        if ($dateTo !== '') {
            $query->where('received_at', '<=', Carbon::parse($dateTo)->endOfDay());
        }

        return $query
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Tổng hợp chỉ số vận hành thực tế cho trang Tổng quan Cổng Nhà cung cấp.
     *
     * Tách biệt rõ:
     * - Giá trị đơn đặt mua (PO đã gửi/xác nhận/nhận hàng, loại trừ nháp và đã hủy).
     * - Giá trị hàng đã nhập kho thực tế (từ `goods_receipts.total_cost_vnd`).
     *
     * @return array<string, mixed>
     */
    public function getPortalOverviewData(Supplier $supplier): array
    {
        $poBaseQuery = PurchaseOrder::query()
            ->where('supplier_id', $supplier->id)
            ->where('status', '!=', PurchaseOrderStatus::Draft->value);

        $statusCounts = (clone $poBaseQuery)
            ->selectRaw('status, COUNT(*) as aggregate_count, COALESCE(SUM(total_amount_vnd), 0) as aggregate_value')
            ->groupBy('status')
            ->get()
            ->keyBy(static fn (PurchaseOrder $row): string => $row->status->value);

        $submittedCount = (int) ($statusCounts->get(PurchaseOrderStatus::Submitted->value)?->aggregate_count ?? 0);
        $confirmedCount = (int) ($statusCounts->get(PurchaseOrderStatus::SupplierConfirmed->value)?->aggregate_count ?? 0);
        $partiallyReceivedCount = (int) ($statusCounts->get(PurchaseOrderStatus::PartiallyReceived->value)?->aggregate_count ?? 0);
        $receivedCount = (int) ($statusCounts->get(PurchaseOrderStatus::Received->value)?->aggregate_count ?? 0);
        $cancelledCount = (int) ($statusCounts->get(PurchaseOrderStatus::Cancelled->value)?->aggregate_count ?? 0);

        $totalPoValueVnd = (int) (clone $poBaseQuery)
            ->where('status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->sum('total_amount_vnd');

        $totalReceivedValueVnd = (int) GoodsReceipt::query()
            ->where('supplier_id', $supplier->id)
            ->sum('total_cost_vnd');

        $totalReceiptsCount = (int) GoodsReceipt::query()
            ->where('supplier_id', $supplier->id)
            ->count();

        $activeOffersCount = (int) SupplierOffer::query()
            ->where('supplier_id', $supplier->id)
            ->where('is_active', true)
            ->count();

        $totalOffersCount = (int) SupplierOffer::query()
            ->where('supplier_id', $supplier->id)
            ->count();

        $pendingActionPos = (clone $poBaseQuery)
            ->with(['warehouseBranch:id,code,name', 'items'])
            ->where('status', PurchaseOrderStatus::Submitted->value)
            ->orderBy('expected_delivery_date')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        $recentPos = (clone $poBaseQuery)
            ->with(['warehouseBranch:id,code,name', 'items'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $upcomingDeliveries = (clone $poBaseQuery)
            ->with(['warehouseBranch:id,code,name'])
            ->whereIn('status', [
                PurchaseOrderStatus::Submitted->value,
                PurchaseOrderStatus::SupplierConfirmed->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ])
            ->whereNotNull('expected_delivery_date')
            ->orderBy('expected_delivery_date')
            ->limit(5)
            ->get();

        $recentOffers = SupplierOffer::query()
            ->with(['bookEdition.book:id,title,cover_path'])
            ->where('supplier_id', $supplier->id)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get();

        // Tóm tắt giá trị PO và giá trị đã nhập kho theo 6 tháng gần nhất (tính bằng PHP để tương thích SQLite/MySQL)
        $sixMonthsAgo = now()->startOfMonth()->subMonths(5);
        $periodPos = (clone $poBaseQuery)
            ->where('status', '!=', PurchaseOrderStatus::Cancelled->value)
            ->where('created_at', '>=', $sixMonthsAgo)
            ->get(['id', 'total_amount_vnd', 'created_at']);

        $periodReceipts = GoodsReceipt::query()
            ->where('supplier_id', $supplier->id)
            ->where('received_at', '>=', $sixMonthsAgo)
            ->get(['id', 'total_cost_vnd', 'total_quantity_received', 'received_at']);

        $monthlyMap = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = now()->startOfMonth()->subMonths($i);
            $key = $month->format('Y-m');
            $monthlyMap[$key] = [
                'month_key' => $key,
                'label' => 'Tháng '.$month->format('m/Y'),
                'po_count' => 0,
                'po_value_vnd' => 0,
                'received_value_vnd' => 0,
                'received_quantity' => 0,
            ];
        }

        foreach ($periodPos as $po) {
            if ($po->created_at === null) {
                continue;
            }
            $key = $po->created_at->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['po_count']++;
                $monthlyMap[$key]['po_value_vnd'] += (int) $po->total_amount_vnd;
            }
        }

        foreach ($periodReceipts as $receipt) {
            if ($receipt->received_at === null) {
                continue;
            }
            $key = $receipt->received_at->format('Y-m');
            if (isset($monthlyMap[$key])) {
                $monthlyMap[$key]['received_value_vnd'] += (int) $receipt->total_cost_vnd;
                $monthlyMap[$key]['received_quantity'] += (int) $receipt->total_quantity_received;
            }
        }

        $monthlySummary = array_values(array_filter(
            $monthlyMap,
            static fn (array $row): bool => $row['po_count'] > 0 || $row['received_value_vnd'] > 0,
        ));

        return [
            'kpis' => [
                'submitted_po_count' => $submittedCount,
                'confirmed_po_count' => $confirmedCount,
                'partially_received_po_count' => $partiallyReceivedCount,
                'received_po_count' => $receivedCount,
                'cancelled_po_count' => $cancelledCount,
                'active_offers_count' => $activeOffersCount,
                'total_offers_count' => $totalOffersCount,
                'total_po_value_vnd' => $totalPoValueVnd,
                'total_received_value_vnd' => $totalReceivedValueVnd,
                'total_receipts_count' => $totalReceiptsCount,
            ],
            'pending_action_pos' => $pendingActionPos,
            'recent_pos' => $recentPos,
            'upcoming_deliveries' => $upcomingDeliveries,
            'recent_offers' => $recentOffers,
            'monthly_summary' => $monthlySummary,
        ];
    }

    /**
     * Chuẩn hóa nhãn vai trò tài khoản đại diện nhà cung cấp sang tiếng Việt tự nhiên.
     */
    public static function formatSupplierRoleLabel(?string $roleLabel): string
    {
        $normalized = strtolower(trim((string) $roleLabel));

        return match ($normalized) {
            '', 'representative' => 'Người đại diện',
            'manager' => 'Quản lý cung ứng',
            'sales' => 'Nhân viên kinh doanh',
            'accountant' => 'Kế toán đối soát',
            'coordinator' => 'Điều phối đơn hàng',
            default => trim((string) $roleLabel),
        };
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
