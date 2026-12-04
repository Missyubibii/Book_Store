<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\AccountStatus;
use App\Enums\BranchAssignmentStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\RoleScope;
use App\Enums\StaffAccessStatus;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\StaffActivationProposal;
use App\Models\StockTransfer;
use App\Models\User;
use App\Notifications\AdminOperationalNotification;
use App\Services\Authorization\AuthorizationService;
use App\Services\Reporting\CommercialReportingService;
use App\Support\Formatters;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Dịch vụ điều phối Thông báo vận hành bền vững (`notifications` chuẩn của Laravel) cho khu vực Quản trị.
 *
 * Luồng xử lý:
 * Canonical Business Service (sau khi nghiệp vụ thành công trong giao dịch)
 * -> AdminNotificationService::notify*() -> DB::afterCommit(...)
 * -> Xác định danh sách người nhận theo đúng quyền RBAC & phạm vi chi nhánh (KHÔNG phát sóng toàn hệ thống)
 * -> Chống trùng lặp bằng `dedup_key` trên từng người nhận
 * -> Gửi `AdminOperationalNotification` đồng bộ vào bảng `notifications` (bắt lỗi an toàn, không làm hỏng giao dịch đã commit).
 */
class AdminNotificationService
{
    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    /**
     * Kiểm tra bảng `notifications` đã sẵn sàng trong CSDL hiện tại hay chưa.
     */
    public function isStorageReady(): bool
    {
        return Schema::hasTable('notifications');
    }

    /**
     * Thông báo khi có đơn hàng mới từ khách hàng.
     */
    public function notifyNewCustomerOrder(Order $order): void
    {
        $orderId = (int) $order->id;
        $branchId = $order->fulfillment_branch_id ?: $order->pickup_branch_id;
        $orderCode = (string) $order->order_code;
        $grandTotal = Formatters::formatVnd((int) $order->grand_total_vnd);

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCommerceRecipients($branchId ? (int) $branchId : null),
            notification: new AdminOperationalNotification(
                eventType: 'order_placed',
                title: "Đơn hàng mới {$orderCode}",
                description: "Khách hàng vừa đặt đơn trị giá {$grandTotal}, đang chờ xác nhận.",
                icon: 'order',
                url: route('admin.orders.show', ['order' => $orderId], false),
                referenceCode: $orderCode,
                branchId: $branchId ? (int) $branchId : null,
                dedupKey: "order_placed:{$orderId}",
                occurredAtIso: ($order->placed_at ?? $order->created_at ?? now())->toIso8601String(),
            ),
            excludeUserId: (int) ($order->user_id ?? 0) ?: null,
        );
    }

    /**
     * Thông báo khi đơn hàng bị hủy (do khách hàng hoặc quản trị viên).
     */
    public function notifyOrderCancelled(Order $order, ?User $actor = null, bool $byCustomer = false): void
    {
        $orderId = (int) $order->id;
        $branchId = $order->fulfillment_branch_id ?: $order->pickup_branch_id;
        $orderCode = (string) $order->order_code;
        $actorText = $byCustomer ? 'Khách hàng đã hủy' : 'Đơn hàng đã bị hủy';

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCommerceRecipients($branchId ? (int) $branchId : null),
            notification: new AdminOperationalNotification(
                eventType: 'order_cancelled',
                title: "Hủy đơn hàng {$orderCode}",
                description: "{$actorText} đơn {$orderCode}. Kiểm tra lại phân bổ tồn kho nếu cần.",
                icon: 'cancel',
                url: route('admin.orders.show', ['order' => $orderId], false),
                referenceCode: $orderCode,
                branchId: $branchId ? (int) $branchId : null,
                dedupKey: "order_cancelled:{$orderId}",
                occurredAtIso: ($order->cancelled_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $byCustomer ? null : ($actor?->id ? (int) $actor->id : null),
        );
    }

    /**
     * Thông báo khi Nhà cung cấp xác nhận Đơn đặt mua hàng (PO).
     */
    public function notifyPurchaseOrderConfirmedBySupplier(PurchaseOrder $po): void
    {
        $poId = (int) $po->id;
        $poNumber = (string) $po->po_code;
        $supplierName = (string) ($po->supplier?->name ?? 'Nhà cung cấp');

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCentralWarehouseRecipients(),
            notification: new AdminOperationalNotification(
                eventType: 'po_supplier_confirmed',
                title: "NCC xác nhận đơn nhập {$poNumber}",
                description: "{$supplierName} đã xác nhận cung ứng đơn {$poNumber}, sẵn sàng lên kế hoạch nhập kho.",
                icon: 'procurement',
                url: route('admin.procurement.show', ['purchaseOrder' => $poId], false),
                referenceCode: $poNumber,
                branchId: $po->warehouse_branch_id ? (int) $po->warehouse_branch_id : null,
                dedupKey: "po_supplier_confirmed:{$poId}",
                occurredAtIso: ($po->supplier_confirmed_at ?? now())->toIso8601String(),
            ),
        );
    }

    /**
     * Thông báo khi có phiếu điều chuyển kho mới đang chờ phê duyệt.
     */
    public function notifyTransferAwaitingApproval(StockTransfer $transfer, ?User $actor = null): void
    {
        $transferId = (int) $transfer->id;
        $transferCode = (string) $transfer->transfer_code;
        $fromName = (string) ($transfer->sourceBranch?->name ?? 'Kho xuất');
        $toName = (string) ($transfer->destinationBranch?->name ?? 'Kho nhận');

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCentralWarehouseRecipients(),
            notification: new AdminOperationalNotification(
                eventType: 'transfer_awaiting_approval',
                title: "Điều chuyển {$transferCode} chờ duyệt",
                description: "Phiếu điều chuyển từ {$fromName} đến {$toName} đang chờ phê duyệt.",
                icon: 'transfer',
                url: route('admin.transfers.show', ['transfer' => $transferId], false),
                referenceCode: $transferCode,
                branchId: $transfer->source_branch_id ? (int) $transfer->source_branch_id : null,
                dedupKey: "transfer_awaiting_approval:{$transferId}",
                occurredAtIso: ($transfer->created_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $actor?->id ? (int) $actor->id : null,
        );
    }

    /**
     * Thông báo khi phiếu điều chuyển đã xuất kho và đang chờ kho đích tiếp nhận.
     */
    public function notifyTransferAwaitingReceipt(StockTransfer $transfer, ?User $actor = null): void
    {
        $transferId = (int) $transfer->id;
        $transferCode = (string) $transfer->transfer_code;
        $toBranchId = (int) $transfer->destination_branch_id;
        $fromName = (string) ($transfer->sourceBranch?->name ?? 'Kho xuất');
        $toName = (string) ($transfer->destinationBranch?->name ?? 'Kho nhận');

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCommerceRecipients($toBranchId),
            notification: new AdminOperationalNotification(
                eventType: 'transfer_awaiting_receipt',
                title: "Điều chuyển {$transferCode} chờ nhận hàng",
                description: "Hàng từ {$fromName} đã xuất kho tới {$toName}, vui lòng kiểm đếm và xác nhận nhập.",
                icon: 'transfer',
                url: route('admin.transfers.show', ['transfer' => $transferId], false),
                referenceCode: $transferCode,
                branchId: $toBranchId,
                dedupKey: "transfer_awaiting_receipt:{$transferId}",
                occurredAtIso: ($transfer->dispatched_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $actor?->id ? (int) $actor->id : null,
        );
    }

    /**
     * Thông báo khi vận đơn giao hàng thất bại cần xử lý hoàn hàng.
     */
    public function notifyDeliveryFailed(Shipment $shipment, ?User $actor = null): void
    {
        $shipmentId = (int) $shipment->id;
        $shipmentCode = (string) $shipment->shipment_code;
        $orderCode = (string) ($shipment->order?->order_code ?? '');
        $branchId = $shipment->branch_id ?: $shipment->order?->fulfillment_branch_id;

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCommerceRecipients($branchId ? (int) $branchId : null),
            notification: new AdminOperationalNotification(
                eventType: 'delivery_failed',
                title: "Giao thất bại vận đơn {$shipmentCode}",
                description: $orderCode !== ''
                    ? "Đơn {$orderCode} giao không thành công, cần theo dõi tiếp nhận hàng hoàn về kho."
                    : 'Vận đơn giao không thành công, cần theo dõi tiếp nhận hàng hoàn về kho.',
                icon: 'shipment',
                url: route('admin.shipments.show', ['shipment' => $shipmentId], false),
                referenceCode: $shipmentCode,
                branchId: $branchId ? (int) $branchId : null,
                dedupKey: "delivery_failed:{$shipmentId}",
                occurredAtIso: ($shipment->failed_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $actor?->id ? (int) $actor->id : null,
        );
    }

    /**
     * Thông báo khi tiền thu hộ COD đã xác nhận thu và đang chờ đối soát kế toán/kho.
     */
    public function notifyCodAwaitingReconciliation(Order $order, Payment $payment, ?User $actor = null): void
    {
        $paymentId = (int) $payment->id;
        $orderId = (int) $order->id;
        $orderCode = (string) $order->order_code;
        $amount = Formatters::formatVnd((int) ($payment->paid_amount_vnd ?: $payment->expected_amount_vnd ?: $order->grand_total_vnd));
        $branchId = $order->fulfillment_branch_id ?: $order->pickup_branch_id;

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveCommerceRecipients($branchId ? (int) $branchId : null),
            notification: new AdminOperationalNotification(
                eventType: 'cod_awaiting_reconciliation',
                title: "COD chờ đối soát — {$orderCode}",
                description: "Đã xác nhận thu hộ {$amount} cho đơn {$orderCode}, đang chờ hoàn tất đối soát.",
                icon: 'payment',
                url: route('admin.orders.show', ['order' => $orderId], false),
                referenceCode: $orderCode,
                branchId: $branchId ? (int) $branchId : null,
                dedupKey: "cod_awaiting_reconciliation:{$paymentId}",
                occurredAtIso: ($payment->confirmed_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $actor?->id ? (int) $actor->id : null,
        );
    }

    /**
     * Thông báo khi tồn kho sách in chuyển ngưỡng xuống sắp hết hàng hoặc hết hàng.
     * Chỉ phát thông báo đúng thời điểm vượt ngưỡng (từ mức cao xuống thấp), không spam khi đọc dữ liệu.
     */
    public function notifyStockThresholdTransition(
        BookEdition $edition,
        int $previousAvailable,
        int $currentAvailable,
        ?int $branchId = null,
    ): void {
        $threshold = CommercialReportingService::LOW_STOCK_THRESHOLD;
        $crossedToOut = $previousAvailable > 0 && $currentAvailable <= 0;
        $crossedToLow = $previousAvailable > $threshold && $currentAvailable > 0 && $currentAvailable <= $threshold;

        if (! $crossedToOut && ! $crossedToLow) {
            return;
        }

        $editionId = (int) $edition->id;
        $sku = (string) ($edition->sku ?: "ED-{$editionId}");
        $bookTitle = (string) ($edition->book?->title ?? $sku);
        $eventType = $crossedToOut ? 'stock_out' : 'stock_low';
        $title = $crossedToOut
            ? "Hết hàng: {$bookTitle}"
            : "Sắp hết hàng: {$bookTitle}";
        $description = $crossedToOut
            ? "Phiên bản {$sku} đã hết tồn kho khả dụng (còn 0 cuốn). Cần kiểm tra nhập bổ sung."
            : "Phiên bản {$sku} chỉ còn {$currentAvailable} cuốn khả dụng (ngưỡng cảnh báo <= {$threshold}).";

        // Khóa chống trùng theo ngày để tránh báo lặp nhiều lần trong cùng một chu kỳ giảm tồn
        $todayKey = now()->format('Y-m-d');
        $dedupKey = "{$eventType}:{$editionId}:{$todayKey}";

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $branchId !== null
                ? $this->resolveCommerceRecipients($branchId)
                : $this->resolveCentralWarehouseRecipients(),
            notification: new AdminOperationalNotification(
                eventType: $eventType,
                title: $title,
                description: $description,
                icon: 'stock',
                url: route('admin.inventory.index', ['search' => $sku], false),
                referenceCode: $sku,
                branchId: $branchId,
                dedupKey: $dedupKey,
                occurredAtIso: now()->toIso8601String(),
            ),
        );
    }

    /**
     * Thông báo cho Quản trị viên cấp cao khi có đề xuất phê duyệt kích hoạt nhân sự mới.
     */
    public function notifyStaffApprovalRequested(StaffActivationProposal $proposal, ?User $actor = null): void
    {
        $proposalId = (int) $proposal->id;
        $staffName = (string) ($proposal->user?->name ?? 'Nhân sự mới');

        $this->dispatchAfterCommit(
            recipientResolver: fn (): Collection => $this->resolveSuperAdminRecipients(),
            notification: new AdminOperationalNotification(
                eventType: 'staff_approval_requested',
                title: "Đề xuất kích hoạt nhân sự: {$staffName}",
                description: "Có hồ sơ đề xuất kích hoạt tài khoản nhân sự {$staffName} đang chờ phê duyệt.",
                icon: 'staff',
                url: route('admin.staff.approvals.index', [], false),
                referenceCode: "PROPOSAL-{$proposalId}",
                branchId: null,
                dedupKey: "staff_approval_requested:{$proposalId}",
                occurredAtIso: ($proposal->created_at ?? now())->toIso8601String(),
            ),
            excludeUserId: $actor?->id ? (int) $actor->id : null,
        );
    }

    /**
     * Trả về tóm tắt thông báo cho biểu tượng chuông trên header (tối đa 7 thông báo gần nhất).
     *
     * @return array{
     *     table_ready: bool,
     *     unread_count: int,
     *     items: list<array<string, mixed>>
     * }
     */
    public function getHeaderSummary(User $user, string $filter = 'all', int $limit = 7): array
    {
        if (! $this->isStorageReady()) {
            return [
                'table_ready' => false,
                'unread_count' => 0,
                'items' => [],
            ];
        }

        $unreadCount = $user->unreadNotifications()->count();

        $query = $filter === 'unread'
            ? $user->unreadNotifications()
            : $user->notifications();

        $items = $query
            ->orderByDesc('created_at')
            ->limit(max(1, min(20, $limit)))
            ->get()
            ->map(fn (DatabaseNotification $item): array => $this->formatNotification($item))
            ->values()
            ->all();

        return [
            'table_ready' => true,
            'unread_count' => $unreadCount,
            'items' => $items,
        ];
    }

    /**
     * Chuẩn hóa dữ liệu một bản ghi DatabaseNotification sang định dạng an toàn cho UI/JSON.
     *
     * @return array<string, mixed>
     */
    public function formatNotification(DatabaseNotification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $occurredAt = isset($data['occurred_at']) && is_string($data['occurred_at'])
            ? \Carbon\CarbonImmutable::parse($data['occurred_at'])
            : $notification->created_at;

        $tz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        $localTime = $occurredAt?->setTimezone($tz);

        return [
            'id' => (string) $notification->id,
            'event_type' => (string) ($data['event_type'] ?? 'system'),
            'title' => (string) ($data['title'] ?? 'Thông báo hệ thống'),
            'description' => (string) ($data['description'] ?? ''),
            'icon' => (string) ($data['icon'] ?? 'order'),
            'reference_code' => isset($data['reference_code']) ? (string) $data['reference_code'] : null,
            'url' => $this->sanitizeDestinationUrl((string) ($data['url'] ?? route('admin.notifications.index', [], false))),
            'is_read' => $notification->read_at !== null,
            'read_at_formatted' => $notification->read_at !== null
                ? $notification->read_at->setTimezone($tz)->format('d/m/Y H:i')
                : null,
            'time_formatted' => $localTime ? $localTime->format('d/m/Y H:i') : '',
            'time_relative' => $localTime ? $localTime->locale('vi')->diffForHumans() : '',
            'read_endpoint' => route('admin.notifications.read', ['notification' => $notification->id], false),
        ];
    }

    /**
     * Bảo đảm đường dẫn đích là URL nội bộ hợp lệ (chống open redirect).
     */
    public function sanitizeDestinationUrl(string $url): string
    {
        $trimmed = trim($url);
        if ($trimmed !== '' && str_starts_with($trimmed, '/') && ! str_starts_with($trimmed, '//')) {
            return $trimmed;
        }

        return route('admin.notifications.index', [], false);
    }

    /**
     * Đẩy việc gửi thông báo sau khi giao dịch CSDL hiện tại commit thành công,
     * đồng thời cách ly lỗi gửi thông báo để không làm hỏng nghiệp vụ đã commit.
     *
     * @param  callable(): Collection<int, User>  $recipientResolver
     */
    private function dispatchAfterCommit(
        callable $recipientResolver,
        AdminOperationalNotification $notification,
        ?int $excludeUserId = null,
    ): void {
        if (! $this->isStorageReady()) {
            return;
        }

        DB::afterCommit(function () use ($recipientResolver, $notification, $excludeUserId): void {
            try {
                if (! $this->isStorageReady()) {
                    return;
                }

                $recipients = $recipientResolver();
                if ($excludeUserId !== null) {
                    $recipients = $recipients->reject(
                        static fn (User $user): bool => (int) $user->id === $excludeUserId
                    );
                }

                $dedupKey = trim($notification->dedupKey);
                foreach ($recipients->unique('id') as $recipient) {
                    if ($dedupKey !== '' && $this->hasDuplicateNotification($recipient, $dedupKey)) {
                        continue;
                    }

                    $recipient->notifyNow($notification);
                }
            } catch (\Throwable $exception) {
                Log::warning('Không thể gửi thông báo vận hành quản trị sau commit.', [
                    'event_type' => $notification->eventType,
                    'dedup_key' => $notification->dedupKey,
                    'error' => $exception->getMessage(),
                ]);
            }
        });
    }

    /**
     * Kiểm tra người nhận đã có thông báo trùng khóa `dedup_key` hay chưa.
     */
    private function hasDuplicateNotification(User $recipient, string $dedupKey): bool
    {
        $needle = '"dedup_key":"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $dedupKey).'"';

        return DB::table('notifications')
            ->where('notifiable_type', $recipient->getMorphClass())
            ->where('notifiable_id', $recipient->getKey())
            ->where('data', 'like', '%'.$needle.'%')
            ->exists();
    }

    /**
     * Lấy danh sách Quản trị viên cấp cao hiệu lực (`super_admin`).
     *
     * @return Collection<int, User>
     */
    private function resolveSuperAdminRecipients(): Collection
    {
        if (! Schema::hasTable('user_roles') || ! Schema::hasTable('roles')) {
            return collect();
        }

        $userIds = DB::table('user_roles')
            ->join('roles', 'roles.id', '=', 'user_roles.role_id')
            ->where('roles.code', 'super_admin')
            ->where('roles.scope', RoleScope::Global->value)
            ->where('user_roles.role_scope', RoleScope::Global->value)
            ->pluck('user_roles.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        return $this->loadEffectiveStaffUsers($userIds)
            ->filter(fn (User $user): bool => $this->authorization->isEffectiveSuperAdmin($user))
            ->values();
    }

    /**
     * Lấy danh sách người nhận thuộc Kho trung tâm (Super Admin + nhân sự Kho trung tâm hiệu lực).
     *
     * @return Collection<int, User>
     */
    private function resolveCentralWarehouseRecipients(): Collection
    {
        $superAdmins = $this->resolveSuperAdminRecipients();

        if (! Schema::hasTable('branches') || ! Schema::hasTable('branch_assignments')) {
            return $superAdmins;
        }

        $centralBranchIds = Branch::query()
            ->where('type', BranchType::CentralWarehouse->value)
            ->where('status', BranchStatus::Active->value)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($centralBranchIds === []) {
            return $superAdmins;
        }

        $staffIds = DB::table('branch_assignments')
            ->whereIn('branch_id', $centralBranchIds)
            ->where('status', BranchAssignmentStatus::Active->value)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $centralStaff = $this->loadEffectiveStaffUsers($staffIds)
            ->filter(fn (User $user): bool => $this->authorization->canAccessCentralWarehouse($user));

        return $superAdmins->concat($centralStaff)->unique('id')->values();
    }

    /**
     * Lấy danh sách người nhận có quyền xử lý nghiệp vụ thương mại/kho tại một chi nhánh cụ thể
     * (Super Admin + nhân sự hiệu lực được phân công tại đúng chi nhánh đó).
     *
     * @return Collection<int, User>
     */
    private function resolveCommerceRecipients(?int $branchId): Collection
    {
        if ($branchId === null) {
            return $this->resolveCentralWarehouseRecipients();
        }

        $superAdmins = $this->resolveSuperAdminRecipients();

        if (! Schema::hasTable('branch_assignments')) {
            return $superAdmins;
        }

        $branchStaffIds = DB::table('branch_assignments')
            ->where('branch_id', $branchId)
            ->where('status', BranchAssignmentStatus::Active->value)
            ->pluck('user_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        $branchStaff = $this->loadEffectiveStaffUsers($branchStaffIds)
            ->filter(function (User $user) use ($branchId): bool {
                $accessible = $this->authorization->accessibleCommerceBranchIds($user);

                return $accessible === null || in_array($branchId, $accessible, true);
            });

        return $superAdmins->concat($branchStaff)->unique('id')->values();
    }

    /**
     * Tải các tài khoản nhân sự đang hoạt động và đã hoàn tất đổi mật khẩu tạm.
     *
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    private function loadEffectiveStaffUsers(array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $userIds)
            ->where('account_status', AccountStatus::Active->value)
            ->where('staff_access_status', StaffAccessStatus::Active->value)
            ->where('must_change_password', false)
            ->get();
    }
}
