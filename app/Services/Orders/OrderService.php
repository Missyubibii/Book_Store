<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\BranchStatus;
use App\Enums\BranchType;
use App\Enums\EditionStatus;
use App\Enums\FulfillmentMethod;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StockTransferStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\Branch;
use App\Models\InventoryLot;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\Inventory\OrderInventoryService;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Invoices\InvoiceService;
use App\Services\Payments\OrderPaymentService;
use App\Services\Storefront\ShoppingCartService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ trung tâm cho vòng đời Đơn hàng (đặt hàng, hủy đơn, chuyển trạng thái quản trị,
 * xác nhận thu tiền COD và thống kê thương mại).
 *
 * Luồng xử lý:
 * Storefront\CheckoutController / Storefront\CustomerOrderController / Admin\OrderController
 * -> OrderService -> OrderInventoryService & OrderPaymentService -> SQLite Transaction + AuditLog
 *
 * Quy tắc bất biến:
 * - Mọi tính toán tài chính đều dùng số nguyên VNĐ (`int`), tái kiểm định giá và tồn kho trực tiếp từ CSDL.
 * - Chống đặt trùng đơn hàng bằng `idempotency_key` gắn theo tài khoản khách hàng.
 * - Hoàn tất đơn hàng (`completed`) bắt buộc trạng thái thanh toán đã xác nhận (`payment_status = paid`).
 * - Mọi thao tác quản trị ghi nhận `OrderStatusHistory` và `AuditLog` trong CÙNG giao dịch CSDL,
 *   tuyệt đối không lưu địa chỉ giao hàng chi tiết hay thông tin bí mật trong `audit_logs`.
 * - Thông báo email luôn gửi sau khi commit giao dịch và bọc `try/catch` để không làm hỏng đơn hàng.
 */
class OrderService
{
    public function __construct(
        private readonly OrderInventoryService $inventory,
        private readonly OrderPaymentService $payments,
        private readonly ?InvoiceService $invoices = null,
        private readonly ?WarehouseInventoryService $warehouse = null,
    ) {}

    private function warehouse(): WarehouseInventoryService
    {
        return $this->warehouse ?? app(WarehouseInventoryService::class);
    }

    /**
     * Đặt đơn hàng mới từ các dòng giỏ hàng đã chọn và thông tin nhận hàng của khách hàng.
     *
     * Entry point: Storefront\CheckoutController::store()
     * Next step: OrderInventoryService::deductForOrder() -> OrderPaymentService::createInitialCodPayment()
     *
     * @param  array<int, array<string, mixed>>  $validatedCartLines
     * @param  array<string, mixed>  $checkoutData
     *
     * @throws DomainInvariantException
     */
    public function placeOrder(User $customer, array $validatedCartLines, array $checkoutData): Order
    {
        $idempotencyKey = $this->normalizeNullableString($checkoutData['idempotency_key'] ?? null, 64);

        if ($idempotencyKey !== null) {
            $existing = $this->findExistingOrderByIdempotency($customer->id, $idempotencyKey);
            if ($existing !== null) {
                return $existing;
            }
        }

        if ($validatedCartLines === []) {
            throw new DomainInvariantException(
                'Không có sản phẩm hợp lệ nào được chọn để đặt hàng.',
                'order.empty_cart',
                422,
            );
        }

        $isNewlyCreated = false;

        try {
            /** @var Order $order */
            $order = DB::transaction(function () use ($customer, $validatedCartLines, $checkoutData, $idempotencyKey, &$isNewlyCreated): Order {
                if ($idempotencyKey !== null) {
                    $existingInTx = $this->findExistingOrderByIdempotency($customer->id, $idempotencyKey);
                    if ($existingInTx !== null) {
                        return $existingInTx;
                    }
                }

                $fulfillmentMethod = FulfillmentMethod::tryFrom((string) ($checkoutData['fulfillment_method'] ?? FulfillmentMethod::StandardDelivery->value))
                    ?? FulfillmentMethod::StandardDelivery;

                $paymentMethod = PaymentMethod::tryFrom((string) ($checkoutData['payment_method'] ?? PaymentMethod::Cod->value));
                if ($paymentMethod !== PaymentMethod::Cod) {
                    throw new DomainInvariantException(
                        'Hiện tại hệ thống chỉ hỗ trợ phương thức thanh toán khi nhận hàng (COD).',
                        'order.unsupported_payment_method',
                        422,
                    );
                }

                $pickupBranch = null;
                if ($fulfillmentMethod === FulfillmentMethod::BranchPickup) {
                    $pickupBranchId = (int) ($checkoutData['pickup_branch_id'] ?? 0);
                    $pickupBranch = Branch::query()
                        ->where('id', $pickupBranchId)
                        ->where('type', BranchType::RetailBranch->value)
                        ->where('status', BranchStatus::Active->value)
                        ->first();

                    if ($pickupBranch === null) {
                        throw new DomainInvariantException(
                            'Chi nhánh nhận hàng đã chọn không tồn tại hoặc hiện không hoạt động.',
                            'order.invalid_pickup_branch',
                            422,
                        );
                    }
                }

                $shippingAddress = $fulfillmentMethod === FulfillmentMethod::StandardDelivery
                    ? $this->normalizeNullableString($checkoutData['shipping_address'] ?? null, 500)
                    : null;

                if ($fulfillmentMethod === FulfillmentMethod::StandardDelivery && $shippingAddress === null) {
                    throw new DomainInvariantException(
                        'Vui lòng nhập đầy đủ địa chỉ giao hàng.',
                        'order.missing_shipping_address',
                        422,
                    );
                }

                $requestedLines = [];
                foreach ($validatedCartLines as $line) {
                    $editionId = (int) ($line['edition_id'] ?? $line['book_edition_id'] ?? 0);
                    $quantity = (int) ($line['quantity'] ?? 0);

                    if ($editionId <= 0 || $quantity < 1) {
                        throw new DomainInvariantException(
                            'Thông tin sản phẩm hoặc số lượng đặt mua không hợp lệ.',
                            'order.invalid_line_item',
                            422,
                        );
                    }

                    if (isset($requestedLines[$editionId])) {
                        $requestedLines[$editionId] += $quantity;
                    } else {
                        $requestedLines[$editionId] = $quantity;
                    }
                }

                $editions = BookEdition::query()
                    ->with('book')
                    ->whereIn('id', array_keys($requestedLines))
                    ->get()
                    ->keyBy('id');

                $preparedItems = [];
                $printedEditionQuantities = [];
                $subtotalVnd = 0;
                $hasPrinted = false;

                foreach ($requestedLines as $editionId => $quantity) {
                    /** @var BookEdition|null $edition */
                    $edition = $editions->get($editionId);

                    if (
                        $edition === null
                        || $edition->status !== EditionStatus::Active
                        || $edition->book === null
                        || $edition->book->status !== BookStatus::Published
                    ) {
                        throw new DomainInvariantException(
                            'Một hoặc nhiều phiên bản sách trong giỏ hàng đã ngừng bán hoặc chưa phát hành. Vui lòng kiểm tra lại giỏ hàng.',
                            'order.edition_unavailable',
                            422,
                        );
                    }

                    if ($edition->format === BookFormat::Ebook || $edition->isEbook()) {
                        throw new DomainInvariantException(
                            'Tính năng mua và giao sách điện tử (eBook) đang tạm hoãn triển khai. Hiện tại Book_Store chỉ hỗ trợ đặt mua sách in vật lý.',
                            'order.ebook_temporarily_disabled',
                            422,
                        );
                    }

                    $hasPrinted = true;
                    $printedEditionQuantities[$edition->id] = $quantity;
                    if ((int) $edition->stock_quantity < $quantity) {
                        throw new DomainInvariantException(
                            "Phiên bản \"{$edition->book->title} ({$edition->edition_label})\" chỉ còn {$edition->stock_quantity} cuốn khả dụng trong kho.",
                            'order.insufficient_stock',
                            422,
                        );
                    }

                    $unitPriceVnd = max(0, (int) $edition->price_vnd);
                    $lineTotalVnd = $unitPriceVnd * $quantity;
                    $subtotalVnd += $lineTotalVnd;

                    $preparedItems[] = [
                        'book_id' => $edition->book->id,
                        'book_edition_id' => $edition->id,
                        'book_title_snapshot' => $edition->book->title,
                        'edition_label_snapshot' => $edition->edition_label,
                        'format_snapshot' => $edition->format->value,
                        'sku_snapshot' => $edition->sku,
                        'isbn_snapshot' => $edition->isbn,
                        'cover_path_snapshot' => $edition->book->cover_path,
                        'unit_price_vnd' => $unitPriceVnd,
                        'quantity' => $quantity,
                        'discount_vnd' => 0,
                        'line_total_vnd' => $lineTotalVnd,
                    ];
                }

                // Phân bổ chi nhánh xuất hàng / kiểm tra gom hàng khi hệ thống lô tồn kho FIFO đã hoạt động.
                $fulfillmentBranchId = null;
                $consolidationStatus = null;
                $allocationReasonCode = null;
                $allocationReason = null;
                $hasInventoryLotsTable = Schema::hasTable('inventory_lots')
                    && class_exists(WarehouseInventoryService::class)
                    && class_exists(InventoryLot::class);

                if ($fulfillmentMethod === FulfillmentMethod::BranchPickup && $pickupBranch !== null) {
                    $fulfillmentBranchId = $pickupBranch->id;
                    $allocationReasonCode = 'branch_pickup_selected';
                    $allocationReason = sprintf(
                        'Khách hàng chọn nhận trực tiếp tại chi nhánh %s (%s).',
                        $pickupBranch->name,
                        $pickupBranch->code,
                    );

                    if ($hasInventoryLotsTable && $printedEditionQuantities !== []) {
                        /** @var WarehouseInventoryService $warehouse */
                        $warehouse = app(WarehouseInventoryService::class);

                        foreach ($printedEditionQuantities as $printedEditionId => $neededQty) {
                            $editionHasLots = InventoryLot::query()
                                ->where('book_edition_id', $printedEditionId)
                                ->exists();

                            if ($editionHasLots) {
                                $branchAvail = $warehouse->getEditionAvailability($printedEditionId, $pickupBranch->id);
                                if ($branchAvail < $neededQty) {
                                    $failedEdition = $editions->get($printedEditionId);
                                    $label = $failedEdition?->book?->title
                                        ? "{$failedEdition->book->title} ({$failedEdition->edition_label})"
                                        : "phiên bản #{$printedEditionId}";
                                    throw new DomainInvariantException(
                                        "Chi nhánh \"{$pickupBranch->name}\" chỉ còn {$branchAvail} cuốn khả dụng cho \"{$label}\" (yêu cầu {$neededQty} cuốn).",
                                        'order.branch_insufficient_stock',
                                        422,
                                    );
                                }
                            }
                        }
                    }
                } elseif ($fulfillmentMethod === FulfillmentMethod::StandardDelivery && $hasInventoryLotsTable && $printedEditionQuantities !== []) {
                    $anyLotsExist = InventoryLot::query()
                        ->whereIn('book_edition_id', array_keys($printedEditionQuantities))
                        ->exists();

                    if ($anyLotsExist) {
                        /** @var WarehouseInventoryService $warehouse */
                        $warehouse = app(WarehouseInventoryService::class);
                        $allocation = $warehouse->resolveBestFulfillmentBranch($printedEditionQuantities);
                        $allocationReasonCode = $allocation['reason_code'];
                        $allocationReason = $allocation['reason_label'];

                        if ($allocation['branch_id'] !== null) {
                            $fulfillmentBranchId = $allocation['branch_id'];
                        } else {
                            $consolidationStatus = 'pending_consolidation';
                        }
                    }
                }

                $shippingFeeVnd = ShoppingCartService::calculateShippingFeeVnd(
                    $subtotalVnd,
                    $hasPrinted,
                    $fulfillmentMethod->value,
                );
                $discountVnd = 0;
                $grandTotalVnd = max(0, $subtotalVnd - $discountVnd + $shippingFeeVnd);

                $order = new Order();
                $order->order_code = $this->generateUniqueOrderCode();
                $order->user_id = $customer->id;
                $order->status = OrderStatus::PendingConfirmation;
                $order->fulfillment_method = $fulfillmentMethod;
                $order->payment_method = PaymentMethod::Cod;
                $order->payment_status = PaymentStatus::Unpaid;
                $order->currency = 'VND';
                $order->subtotal_vnd = $subtotalVnd;
                $order->discount_vnd = $discountVnd;
                $order->shipping_fee_vnd = $shippingFeeVnd;
                $order->grand_total_vnd = $grandTotalVnd;
                $order->recipient_name = trim((string) ($checkoutData['recipient_name'] ?? $customer->name));
                $order->recipient_phone = trim((string) ($checkoutData['recipient_phone'] ?? ''));
                $order->recipient_email = $this->normalizeNullableString($checkoutData['recipient_email'] ?? $customer->email, 255);
                $order->shipping_address = $shippingAddress;
                $order->pickup_branch_id = $pickupBranch?->id;
                $order->pickup_branch_name_snapshot = $pickupBranch?->name;
                if (Schema::hasColumn('orders', 'fulfillment_branch_id')) {
                    $order->fulfillment_branch_id = $fulfillmentBranchId;
                }
                if (Schema::hasColumn('orders', 'consolidation_status')) {
                    $order->consolidation_status = $consolidationStatus;
                }
                $order->delivery_note = $this->normalizeNullableString($checkoutData['delivery_note'] ?? null, 500);
                $order->idempotency_key = $idempotencyKey;
                $order->placed_at = now();
                $order->save();

                foreach ($preparedItems as $itemData) {
                    $order->items()->create($itemData);
                }

                $order->load('items');

                $placedNote = $consolidationStatus === 'pending_consolidation'
                    ? 'Khách hàng đặt đơn hàng mới (COD) — '.($allocationReason ?? 'đơn cần gom hàng từ nhiều kho trước khi giao.')
                    : ($allocationReason !== null
                        ? 'Khách hàng đặt đơn hàng mới (COD). '.$allocationReason
                        : 'Khách hàng đặt đơn hàng mới (thanh toán khi nhận hàng COD).');

                $this->recordStatusHistory(
                    order: $order,
                    fromStatus: null,
                    toStatus: OrderStatus::PendingConfirmation,
                    actor: $customer,
                    actorType: 'customer',
                    note: Str::limit($placedNote, 500, ''),
                );

                if ($consolidationStatus === 'pending_consolidation') {
                    // Giữ chỗ tồn kho lô FIFO tại các kho nguồn mà chưa trừ remaining_quantity cho đến khi hoàn tất gom hàng.
                    $this->warehouse()->reserveLotsForOrder($order, $customer);
                } else {
                    $this->inventory->deductForOrder($order, $customer, $fulfillmentBranchId);
                    $this->syncOrderFifoCogsFromAllocations($order);
                }
                $this->payments->createInitialCodPayment($order);

                $this->recordAuditLog(
                    actionValue: 'order_created',
                    actor: $customer,
                    order: $order,
                    oldValues: null,
                    newValues: array_filter([
                        'order_code' => $order->order_code,
                        'status' => $order->status->value,
                        'fulfillment_method' => $order->fulfillment_method->value,
                        'fulfillment_branch_id' => $fulfillmentBranchId,
                        'consolidation_status' => $consolidationStatus,
                        'allocation_reason_code' => $allocationReasonCode,
                        'allocation_reason' => $allocationReason,
                        'payment_method' => $order->payment_method->value,
                        'payment_status' => $order->payment_status->value,
                        'item_count' => $order->items->count(),
                        'subtotal_vnd' => $order->subtotal_vnd,
                        'shipping_fee_vnd' => $order->shipping_fee_vnd,
                        'grand_total_vnd' => $order->grand_total_vnd,
                    ], static fn ($value): bool => $value !== null),
                    reason: $allocationReason ?? 'Đặt đơn hàng mới từ cửa hàng trực tuyến.',
                );

                $isNewlyCreated = true;

                return $order;
            });
        } catch (QueryException $exception) {
            if ($idempotencyKey !== null) {
                $existingAfterRace = $this->findExistingOrderByIdempotency($customer->id, $idempotencyKey);
                if ($existingAfterRace !== null) {
                    return $existingAfterRace;
                }
            }

            throw $exception;
        }

        $freshOrder = $order->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user']) ?? $order;

        if ($isNewlyCreated) {
            $this->sendOrderPlacedNotification($customer, $freshOrder);
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyNewCustomerOrder($freshOrder);
        }

        return $freshOrder;
    }

    /**
     * Khách hàng tự hủy đơn hàng khi đơn đang ở trạng thái `pending_confirmation`.
     *
     * Entry point: Storefront\CustomerOrderController::cancel()
     * Next step: OrderInventoryService::restoreForOrder() -> OrderPaymentService::cancelPayment()
     *
     * @throws DomainInvariantException
     */
    public function cancelByCustomer(User $customer, Order $order, ?string $reason = null): Order
    {
        $cleanReason = $this->normalizeNullableString($reason, 500) ?? 'Khách hàng chủ động hủy đơn hàng.';

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use ($customer, $order, $cleanReason): Order {
            $lockedOrder = Order::query()
                ->with(['items', 'payments'])
                ->findOrFail($order->id);

            if ($lockedOrder->user_id !== $customer->id) {
                throw new DomainInvariantException(
                    'Bạn không có quyền thao tác trên đơn hàng này.',
                    'order.unauthorized_customer',
                    403,
                );
            }

            if ($lockedOrder->status !== OrderStatus::PendingConfirmation) {
                throw new DomainInvariantException(
                    'Chỉ có thể hủy đơn hàng khi đơn đang ở trạng thái Chờ xác nhận.',
                    'order.cancel_not_allowed',
                    422,
                );
            }

            $fromStatus = $lockedOrder->status;

            $lockedOrder->status = OrderStatus::Cancelled;
            $lockedOrder->cancelled_at = now();
            $lockedOrder->cancel_reason = $cleanReason;
            $lockedOrder->save();

            if ((string) ($lockedOrder->consolidation_status ?? '') === 'pending_consolidation' && $lockedOrder->stock_deducted_at === null) {
                $this->warehouse()->releaseOrderReservations($lockedOrder);
            } else {
                $this->inventory->restoreForOrder($lockedOrder, $customer, $cleanReason);
            }
            $this->payments->cancelPayment($lockedOrder, $customer, $cleanReason);
            $this->cancelActiveInvoicesForOrder($lockedOrder, $customer, $cleanReason);
            $this->syncActiveShipmentsForOrderStatus($lockedOrder, OrderStatus::Cancelled, $cleanReason);

            $this->recordStatusHistory(
                order: $lockedOrder,
                fromStatus: $fromStatus,
                toStatus: OrderStatus::Cancelled,
                actor: $customer,
                actorType: 'customer',
                note: $cleanReason,
            );

            $this->recordAuditLog(
                actionValue: 'order_cancelled',
                actor: $customer,
                order: $lockedOrder,
                oldValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => $fromStatus->value,
                ],
                newValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => OrderStatus::Cancelled->value,
                    'payment_status' => $lockedOrder->payment_status->value,
                    'cancelled_by' => 'customer',
                ],
                reason: $cleanReason,
            );

            return $lockedOrder;
        });

        $freshOrder = $updatedOrder->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user']) ?? $updatedOrder;
        $this->sendOrderStatusUpdatedNotification($freshOrder, $cleanReason);
        app(\App\Services\Notifications\AdminNotificationService::class)->notifyOrderCancelled($freshOrder, $customer, true);

        return $freshOrder;
    }

    /**
     * Quản trị viên xác nhận đơn hàng (`pending_confirmation` -> `confirmed`) và tự động phát hành hóa đơn thương mại nội bộ (lũy đẳng).
     *
     * @throws DomainInvariantException
     */
    public function confirmOrder(User $actor, Order $order, ?string $note = null): Order
    {
        $confirmed = $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::Confirmed,
            note: $note,
            defaultNote: 'Quản trị viên đã xác nhận đơn hàng.',
            auditActionValue: 'order_confirmed',
        );

        if (Schema::hasTable('invoices')) {
            $invoiceService = $this->invoices ?? app(InvoiceService::class);
            $invoiceService->issueForOrder($confirmed, $actor);
        }

        return $confirmed;
    }

    /**
     * Đánh dấu đơn hàng đã hoàn tất gom hàng về một chi nhánh/kho xuất hàng cụ thể,
     * kiểm tra toàn bộ phiếu điều chuyển liên kết đã hoàn tất nhận kho, giải phóng giữ chỗ
     * và xuất trừ tồn kho FIFO đúng 1 lần tại chi nhánh đích.
     *
     * @throws DomainInvariantException
     */
    public function markConsolidated(User $actor, Order $order, int $fulfillmentBranchId, ?string $note = null): Order
    {
        $cleanNote = $this->normalizeNullableString($note, 500);

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use ($actor, $order, $fulfillmentBranchId, $cleanNote): Order {
            $lockedOrder = Order::query()
                ->with(['items', 'payments'])
                ->findOrFail($order->id);

            if ((string) ($lockedOrder->consolidation_status ?? '') !== 'pending_consolidation') {
                throw new DomainInvariantException(
                    'Đơn hàng hiện không ở trạng thái chờ gom hàng (`pending_consolidation`).',
                    'order.not_pending_consolidation',
                    422,
                );
            }

            if (in_array($lockedOrder->status, [
                OrderStatus::Cancelled,
                OrderStatus::Completed,
                OrderStatus::Delivered,
                OrderStatus::DeliveryFailed,
            ], true)) {
                throw new DomainInvariantException(
                    "Không thể hoàn tất gom hàng cho đơn hàng đang ở trạng thái \"{$lockedOrder->status->label()}\".",
                    'order.invalid_consolidation_status',
                    422,
                );
            }

            $branch = Branch::query()
                ->where('id', $fulfillmentBranchId)
                ->where('status', BranchStatus::Active->value)
                ->first();

            if ($branch === null) {
                throw new DomainInvariantException(
                    'Chi nhánh / kho xuất hàng được chọn không tồn tại hoặc đang ngừng hoạt động.',
                    'order.invalid_fulfillment_branch',
                    422,
                );
            }

            if (Schema::hasTable('stock_transfers')) {
                $unfinishedTransfers = StockTransfer::query()
                    ->where('linked_order_id', $lockedOrder->id)
                    ->where('status', '!=', StockTransferStatus::Cancelled->value)
                    ->where('status', '!=', StockTransferStatus::Received->value)
                    ->pluck('transfer_code')
                    ->all();

                if ($unfinishedTransfers !== []) {
                    throw new DomainInvariantException(
                        'Còn phiếu điều chuyển gom hàng chưa hoàn tất nhận kho ('.implode(', ', $unfinishedTransfers).'). Vui lòng hoàn tất nhận kho trước khi xác nhận gom hàng.',
                        'order.consolidation_transfers_incomplete',
                        422,
                    );
                }
            }

            $oldBranchId = $lockedOrder->fulfillment_branch_id;
            $oldConsolidation = $lockedOrder->consolidation_status;

            // Giải phóng các bản ghi giữ chỗ gom hàng và trừ tồn kho FIFO thực tế tại chi nhánh xuất hàng đích.
            $warehouse = $this->warehouse();
            $warehouse->releaseOrderReservations($lockedOrder);

            if ($lockedOrder->stock_deducted_at === null) {
                $fifoResult = $warehouse->consumeConsolidatedOrderAtBranch($lockedOrder, (int) $branch->id, $actor);
                $lockedOrder->stock_deducted_at = now();

                if (Schema::hasColumn('orders', 'cogs_vnd')) {
                    $lockedOrder->cogs_vnd = $fifoResult['cogs_vnd'] ?? null;
                }
                if (Schema::hasColumn('orders', 'has_unknown_cost')) {
                    $lockedOrder->has_unknown_cost = (bool) ($fifoResult['has_unknown_cost'] ?? false);
                }
            }

            $lockedOrder->fulfillment_branch_id = $branch->id;
            $lockedOrder->consolidation_status = 'consolidated';
            $lockedOrder->save();

            $historyNote = $cleanNote !== null
                ? "Đã hoàn tất gom hàng về chi nhánh/kho xuất hàng \"{$branch->name}\": {$cleanNote}"
                : "Đã hoàn tất gom hàng về chi nhánh/kho xuất hàng \"{$branch->name}\".";

            $this->recordStatusHistory(
                order: $lockedOrder,
                fromStatus: $lockedOrder->status,
                toStatus: $lockedOrder->status,
                actor: $actor,
                actorType: 'admin',
                note: $historyNote,
            );

            $this->recordAuditLog(
                actionValue: 'order_status_changed',
                actor: $actor,
                order: $lockedOrder,
                oldValues: [
                    'order_code' => $lockedOrder->order_code,
                    'fulfillment_branch_id' => $oldBranchId,
                    'consolidation_status' => $oldConsolidation,
                ],
                newValues: [
                    'order_code' => $lockedOrder->order_code,
                    'fulfillment_branch_id' => $branch->id,
                    'consolidation_status' => 'consolidated',
                    'cogs_vnd' => $lockedOrder->cogs_vnd,
                    'has_unknown_cost' => (bool) ($lockedOrder->has_unknown_cost ?? false),
                ],
                reason: $cleanNote ?? "Hoàn tất gom hàng cho đơn {$lockedOrder->order_code} tại {$branch->name}.",
            );

            return $lockedOrder;
        });

        return $updatedOrder->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'fulfillmentBranch', 'user']) ?? $updatedOrder;
    }

    /**
     * Chuyển đơn hàng sang trạng thái Đang chuẩn bị hàng (`confirmed` -> `processing`).
     *
     * @throws DomainInvariantException
     */
    public function markProcessing(User $actor, Order $order, ?string $note = null): Order
    {
        return $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::Processing,
            note: $note,
            defaultNote: 'Đơn hàng đang được chuẩn bị và đóng gói.',
            auditActionValue: 'order_status_changed',
        );
    }

    /**
     * Chuyển đơn hàng sang trạng thái Đang giao hàng (`processing` -> `shipping`).
     *
     * @throws DomainInvariantException
     */
    public function markShipping(User $actor, Order $order, ?string $note = null): Order
    {
        return $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::Shipping,
            note: $note,
            defaultNote: 'Đơn hàng đã được bàn giao cho đơn vị vận chuyển.',
            auditActionValue: 'order_status_changed',
        );
    }

    /**
     * Chuyển đơn hàng sang trạng thái Đã giao hàng (`shipping` -> `delivered`).
     *
     * @throws DomainInvariantException
     */
    public function markDelivered(User $actor, Order $order, ?string $note = null): Order
    {
        return $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::Delivered,
            note: $note,
            defaultNote: 'Đơn hàng đã giao đến người nhận.',
            auditActionValue: 'order_status_changed',
        );
    }

    /**
     * Ghi nhận giao hàng thất bại (`shipping` -> `delivery_failed`).
     *
     * @throws DomainInvariantException
     */
    public function markDeliveryFailed(User $actor, Order $order, ?string $reason = null): Order
    {
        return $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::DeliveryFailed,
            note: $reason,
            defaultNote: 'Giao hàng thất bại, chờ xử lý hủy hoặc hoàn kho.',
            auditActionValue: 'order_status_changed',
        );
    }

    /**
     * Hoàn tất đơn hàng (`delivered` -> `completed`).
     * Bắt buộc thanh toán đã được xác nhận (`payment_status === PaymentStatus::Paid`).
     *
     * @throws DomainInvariantException
     */
    public function completeOrder(User $actor, Order $order, ?string $note = null): Order
    {
        return $this->transitionByAdmin(
            actor: $actor,
            order: $order,
            targetStatus: OrderStatus::Completed,
            note: $note,
            defaultNote: 'Đơn hàng đã hoàn tất toàn bộ quy trình giao nhận và thanh toán.',
            auditActionValue: 'order_status_changed',
        );
    }

    /**
     * Quản trị viên hủy đơn hàng, hoàn trả tồn kho sách in và hủy bản ghi thanh toán chưa thu tiền.
     *
     * @throws DomainInvariantException
     */
    public function cancelByAdmin(User $actor, Order $order, ?string $reason = null): Order
    {
        $cleanReason = $this->normalizeNullableString($reason, 500) ?? 'Quản trị viên hủy đơn hàng.';

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use ($actor, $order, $cleanReason): Order {
            $lockedOrder = Order::query()
                ->with(['items', 'payments'])
                ->findOrFail($order->id);

            $fromStatus = $lockedOrder->status;

            if (! $fromStatus->canTransitionTo(OrderStatus::Cancelled)) {
                throw new DomainInvariantException(
                    "Không thể hủy đơn hàng đang ở trạng thái \"{$fromStatus->label()}\".",
                    'order.invalid_transition',
                    422,
                );
            }

            $lockedOrder->status = OrderStatus::Cancelled;
            $lockedOrder->cancelled_at = now();
            $lockedOrder->cancel_reason = $cleanReason;
            $lockedOrder->save();

            $hasRecordedReturns = Schema::hasTable('order_returns') && $lockedOrder->returns()->exists();

            if ((string) ($lockedOrder->consolidation_status ?? '') === 'pending_consolidation' && $lockedOrder->stock_deducted_at === null) {
                $this->warehouse()->releaseOrderReservations($lockedOrder);
            } elseif ($fromStatus !== OrderStatus::DeliveryFailed && ! $hasRecordedReturns) {
                // Đơn giao hàng thất bại hoặc đã có phiếu tiếp nhận hàng hoàn chỉ được hoàn kho qua FulfillmentService::receiveReturn().
                $this->inventory->restoreForOrder($lockedOrder, $actor, $cleanReason);
            }

            $this->payments->cancelPayment($lockedOrder, $actor, $cleanReason);
            $this->cancelActiveInvoicesForOrder($lockedOrder, $actor, $cleanReason);
            $this->syncActiveShipmentsForOrderStatus($lockedOrder, OrderStatus::Cancelled, $cleanReason);

            $this->recordStatusHistory(
                order: $lockedOrder,
                fromStatus: $fromStatus,
                toStatus: OrderStatus::Cancelled,
                actor: $actor,
                actorType: 'admin',
                note: $cleanReason,
            );

            $this->recordAuditLog(
                actionValue: 'order_cancelled',
                actor: $actor,
                order: $lockedOrder,
                oldValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => $fromStatus->value,
                ],
                newValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => OrderStatus::Cancelled->value,
                    'payment_status' => $lockedOrder->payment_status->value,
                    'cancelled_by' => 'admin',
                ],
                reason: $cleanReason,
            );

            return $lockedOrder;
        });

        $freshOrder = $updatedOrder->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user']) ?? $updatedOrder;
        $this->sendOrderStatusUpdatedNotification($freshOrder, $cleanReason);
        app(\App\Services\Notifications\AdminNotificationService::class)->notifyOrderCancelled($freshOrder, $actor, false);

        return $freshOrder;
    }

    /**
     * Xác nhận thu tiền mặt COD cho đơn hàng (bất biến lặp / idempotent, không trừ tồn kho lần hai).
     *
     * Entry point: Admin\OrderController::confirmCod()
     * Next step: OrderPaymentService::confirmCodCollection()
     *
     * @return array{order: Order, payment: Payment, already_paid: bool}
     *
     * @throws DomainInvariantException
     */
    public function confirmCodPayment(
        User $actor,
        Order $order,
        ?int $collectedAmountVnd = null,
        ?string $collectionReference = null,
        ?string $note = null,
    ): array {
        $cleanRef = $this->normalizeNullableString($collectionReference, 120);
        $cleanNote = $this->normalizeNullableString($note, 500);

        /** @var array{order: Order, payment: Payment, already_paid: bool} $result */
        $result = DB::transaction(function () use ($actor, $order, $collectedAmountVnd, $cleanRef, $cleanNote): array {
            $lockedOrder = Order::query()
                ->with(['payments', 'latestPayment'])
                ->findOrFail($order->id);

            $previousPaymentStatus = $lockedOrder->payment_status->value;

            $paymentResult = $this->payments->confirmCodCollection(
                order: $lockedOrder,
                actor: $actor,
                collectedAmountVnd: $collectedAmountVnd,
                collectionReference: $cleanRef,
                notes: $cleanNote,
            );

            $lockedOrder->refresh();

            if (! $paymentResult['already_paid']) {
                /** @var Payment $payment */
                $payment = $paymentResult['payment'];

                $this->recordAuditLog(
                    actionValue: 'payment_confirmed',
                    actor: $actor,
                    order: $lockedOrder,
                    oldValues: [
                        'order_code' => $lockedOrder->order_code,
                        'payment_code' => $payment->payment_code,
                        'payment_status' => $previousPaymentStatus,
                    ],
                    newValues: [
                        'order_code' => $lockedOrder->order_code,
                        'payment_code' => $payment->payment_code,
                        'payment_status' => $lockedOrder->payment_status->value,
                        'paid_amount_vnd' => (int) $payment->paid_amount_vnd,
                        'collection_reference' => $payment->collection_reference,
                    ],
                    reason: $cleanNote ?? 'Xác nhận đã thu tiền mặt COD.',
                );
            }

            return [
                'order' => $lockedOrder,
                'payment' => $paymentResult['payment'],
                'already_paid' => (bool) $paymentResult['already_paid'],
            ];
        });

        $freshOrder = $result['order']->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user']) ?? $result['order'];

        if (! $result['already_paid']) {
            $this->sendOrderStatusUpdatedNotification($freshOrder, 'Thanh toán COD đã được xác nhận.');
        }

        return [
            'order' => $freshOrder,
            'payment' => $result['payment'],
            'already_paid' => $result['already_paid'],
        ];
    }

    /**
     * Phân trang danh sách đơn hàng cho khu vực quản trị kèm bộ lọc tìm kiếm, trạng thái, thanh toán, ngày đặt và phạm vi chi nhánh.
     *
     * @param  array{search?: string, status?: string, payment_status?: string, date_from?: string, date_to?: string}  $filters
     * @param  list<int>|null  $accessibleBranchIds
     */
    public function paginateAdminOrders(array $filters = [], int $perPage = 15, ?array $accessibleBranchIds = null): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $paymentStatus = trim((string) ($filters['payment_status'] ?? ''));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));

        return Order::query()
            ->with(['user:id,name,email', 'latestPayment', 'pickupBranch:id,name'])
            ->withCount('items')
            ->when($accessibleBranchIds !== null, static function (Builder $query) use ($accessibleBranchIds): void {
                if ($accessibleBranchIds === []) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->where(static function (Builder $branchQuery) use ($accessibleBranchIds): void {
                    $branchQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                });
            })
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';
                $query->where(function (Builder $nested) use ($like): void {
                    $nested->where('order_code', 'like', $like)
                        ->orWhere('recipient_name', 'like', $like)
                        ->orWhere('recipient_phone', 'like', $like)
                        ->orWhereHas('user', static function (Builder $userQuery) use ($like): void {
                            $userQuery->where('email', 'like', $like)
                                ->orWhere('name', 'like', $like);
                        });
                });
            })
            ->when($status !== '' && OrderStatus::tryFrom($status) !== null, static function (Builder $query) use ($status): void {
                $query->where('status', $status);
            })
            ->when($paymentStatus !== '' && PaymentStatus::tryFrom($paymentStatus) !== null, static function (Builder $query) use ($paymentStatus): void {
                $query->where('payment_status', $paymentStatus);
            })
            ->when($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) === 1, static function (Builder $query) use ($dateFrom): void {
                $query->whereDate('created_at', '>=', $dateFrom);
            })
            ->when($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) === 1, static function (Builder $query) use ($dateTo): void {
                $query->whereDate('created_at', '<=', $dateTo);
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Lấy danh sách bản ghi nhật ký kiểm toán gần nhất gắn với một đơn hàng.
     *
     * @return Collection<int, AuditLog>
     */
    public function getOrderAuditLogs(Order $order, int $limit = 15): Collection
    {
        if (! Schema::hasTable('audit_logs')) {
            return new Collection();
        }

        return AuditLog::query()
            ->with('actor:id,name,email')
            ->where('subject_type', Order::class)
            ->where('subject_id', $order->id)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Tổng hợp chỉ số thương mại thực tế từ bảng `orders` cho Bảng điều khiển quản trị và danh sách đơn hàng.
     *
     * @param  list<int>|null  $accessibleBranchIds
     * @return array{
     *     total_orders: int,
     *     pending_orders: int,
     *     confirmed_orders: int,
     *     processing_orders: int,
     *     shipping_orders: int,
     *     delivered_orders: int,
     *     completed_orders: int,
     *     cancelled_orders: int,
     *     delivery_failed_orders: int,
     *     gross_order_value_vnd: int,
     *     unpaid_cod_value_vnd: int,
     *     collected_revenue_vnd: int,
     *     cancelled_value_vnd: int
     * }
     */
    public function getCommercialSummary(?array $accessibleBranchIds = null): array
    {
        if (! Schema::hasTable('orders') || ($accessibleBranchIds !== null && $accessibleBranchIds === [])) {
            return [
                'total_orders' => 0,
                'pending_orders' => 0,
                'confirmed_orders' => 0,
                'processing_orders' => 0,
                'shipping_orders' => 0,
                'delivered_orders' => 0,
                'completed_orders' => 0,
                'cancelled_orders' => 0,
                'delivery_failed_orders' => 0,
                'gross_order_value_vnd' => 0,
                'unpaid_cod_value_vnd' => 0,
                'collected_revenue_vnd' => 0,
                'cancelled_value_vnd' => 0,
            ];
        }

        $scopedQuery = static function () use ($accessibleBranchIds): Builder {
            $query = Order::query();

            if ($accessibleBranchIds !== null) {
                $query->where(static function (Builder $branchQuery) use ($accessibleBranchIds): void {
                    $branchQuery->whereIn('fulfillment_branch_id', $accessibleBranchIds)
                        ->orWhereIn('pickup_branch_id', $accessibleBranchIds);
                });
            }

            return $query;
        };

        $statusCounts = $scopedQuery()
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        $totalOrders = (int) $scopedQuery()->count();
        $grossOrderValueVnd = (int) $scopedQuery()
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->where('payment_status', '!=', PaymentStatus::Refunded->value)
            ->sum('grand_total_vnd');
        $unpaidCodValueVnd = (int) $scopedQuery()
            ->where('payment_status', PaymentStatus::Unpaid->value)
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->sum('grand_total_vnd');
        $collectedRevenueVnd = (int) $scopedQuery()
            ->where('payment_status', PaymentStatus::Paid->value)
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::DeliveryFailed->value])
            ->sum('grand_total_vnd');
        $cancelledValueVnd = (int) $scopedQuery()
            ->where('status', OrderStatus::Cancelled->value)
            ->sum('grand_total_vnd');

        return [
            'total_orders' => $totalOrders,
            'pending_orders' => (int) ($statusCounts[OrderStatus::PendingConfirmation->value] ?? 0),
            'confirmed_orders' => (int) ($statusCounts[OrderStatus::Confirmed->value] ?? 0),
            'processing_orders' => (int) ($statusCounts[OrderStatus::Processing->value] ?? 0),
            'shipping_orders' => (int) ($statusCounts[OrderStatus::Shipping->value] ?? 0),
            'delivered_orders' => (int) ($statusCounts[OrderStatus::Delivered->value] ?? 0),
            'completed_orders' => (int) ($statusCounts[OrderStatus::Completed->value] ?? 0),
            'cancelled_orders' => (int) ($statusCounts[OrderStatus::Cancelled->value] ?? 0),
            'delivery_failed_orders' => (int) ($statusCounts[OrderStatus::DeliveryFailed->value] ?? 0),
            'gross_order_value_vnd' => $grossOrderValueVnd,
            'unpaid_cod_value_vnd' => $unpaidCodValueVnd,
            'collected_revenue_vnd' => $collectedRevenueVnd,
            'cancelled_value_vnd' => $cancelledValueVnd,
        ];
    }

    /**
     * Thực thi chuyển trạng thái đơn hàng từ quản trị viên kèm kiểm định luật chuyển đổi,
     * ghi lịch sử trạng thái và ghi nhật ký kiểm toán trong cùng một giao dịch CSDL.
     *
     * @throws DomainInvariantException
     */
    private function transitionByAdmin(
        User $actor,
        Order $order,
        OrderStatus $targetStatus,
        ?string $note,
        string $defaultNote,
        string $auditActionValue,
    ): Order {
        $cleanNote = $this->normalizeNullableString($note, 500) ?? $defaultNote;

        /** @var Order $updatedOrder */
        $updatedOrder = DB::transaction(function () use ($actor, $order, $targetStatus, $cleanNote, $auditActionValue): Order {
            $lockedOrder = Order::query()
                ->with(['items', 'payments'])
                ->findOrFail($order->id);

            $fromStatus = $lockedOrder->status;

            if (! $fromStatus->canTransitionTo($targetStatus)) {
                throw new DomainInvariantException(
                    "Không thể chuyển đơn hàng từ trạng thái \"{$fromStatus->label()}\" sang \"{$targetStatus->label()}\".",
                    'order.invalid_transition',
                    422,
                );
            }

            if ($targetStatus === OrderStatus::Shipping && (string) ($lockedOrder->consolidation_status ?? '') === 'pending_consolidation') {
                throw new DomainInvariantException(
                    'Đơn hàng đang chờ gom hàng từ nhiều kho (`pending_consolidation`). Vui lòng hoàn tất gom hàng trước khi chuyển sang Đang giao hàng.',
                    'order.pending_consolidation',
                    422,
                );
            }

            if ($targetStatus === OrderStatus::Completed && $lockedOrder->payment_status !== PaymentStatus::Paid) {
                throw new DomainInvariantException(
                    'Không thể hoàn tất đơn hàng khi chưa xác nhận đã thu tiền thanh toán (COD).',
                    'order.payment_required_before_completion',
                    422,
                );
            }

            $lockedOrder->status = $targetStatus;

            match ($targetStatus) {
                OrderStatus::Confirmed => $lockedOrder->confirmed_at = now(),
                OrderStatus::Shipping => $lockedOrder->shipped_at = now(),
                OrderStatus::Delivered => $lockedOrder->delivered_at = now(),
                OrderStatus::Completed => $lockedOrder->completed_at = now(),
                OrderStatus::DeliveryFailed => $lockedOrder->cancel_reason = $cleanNote,
                default => null,
            };

            $lockedOrder->save();

            if (in_array($targetStatus, [OrderStatus::Delivered, OrderStatus::DeliveryFailed], true)) {
                $this->syncActiveShipmentsForOrderStatus($lockedOrder, $targetStatus, $cleanNote);
            }

            $this->recordStatusHistory(
                order: $lockedOrder,
                fromStatus: $fromStatus,
                toStatus: $targetStatus,
                actor: $actor,
                actorType: 'admin',
                note: $cleanNote,
            );

            $this->recordAuditLog(
                actionValue: $auditActionValue,
                actor: $actor,
                order: $lockedOrder,
                oldValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => $fromStatus->value,
                ],
                newValues: [
                    'order_code' => $lockedOrder->order_code,
                    'status' => $targetStatus->value,
                    'payment_status' => $lockedOrder->payment_status->value,
                ],
                reason: $cleanNote,
            );

            return $lockedOrder;
        });

        $freshOrder = $updatedOrder->fresh(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user']) ?? $updatedOrder;
        $this->sendOrderStatusUpdatedNotification($freshOrder, $cleanNote);

        return $freshOrder;
    }

    /**
     * Tìm đơn hàng đã tồn tại theo khóa chống trùng lặp (`idempotency_key`) của khách hàng.
     */
    private function findExistingOrderByIdempotency(int $userId, string $idempotencyKey): ?Order
    {
        return Order::query()
            ->with(['items', 'payments', 'latestPayment', 'statusHistories.actor', 'pickupBranch', 'user'])
            ->where('user_id', $userId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    /**
     * Sinh mã đơn hàng duy nhất theo định dạng `ORD-YYYYMMDD-XXXXXX`.
     */
    private function generateUniqueOrderCode(): string
    {
        $dateSegment = now()->setTimezone('Asia/Ho_Chi_Minh')->format('Ymd');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suffix = strtoupper(Str::random(6));
            $code = "ORD-{$dateSegment}-{$suffix}";

            if (! Order::query()->where('order_code', $code)->exists()) {
                return $code;
            }
        }

        return 'ORD-'.$dateSegment.'-'.strtoupper(Str::random(8));
    }

    /**
     * Ghi nhận một mốc chuyển đổi trạng thái vào bảng `order_status_histories`.
     */
    private function recordStatusHistory(
        Order $order,
        ?OrderStatus $fromStatus,
        OrderStatus $toStatus,
        ?User $actor,
        string $actorType,
        ?string $note = null,
    ): OrderStatusHistory {
        return $order->statusHistories()->create([
            'from_status' => $fromStatus?->value,
            'to_status' => $toStatus->value,
            'actor_id' => $actor?->id,
            'actor_type' => $actorType,
            'note' => $note,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Ghi nhận nhật ký kiểm toán chuẩn hóa (`audit_logs`) trong cùng giao dịch CSDL.
     * Tuyệt đối không ghi địa chỉ giao hàng chi tiết, mật khẩu hay dữ liệu bí mật.
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAuditLog(
        string $actionValue,
        ?User $actor,
        Order $order,
        ?array $oldValues,
        ?array $newValues,
        ?string $reason = null,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $action = AuditAction::tryFrom($actionValue);
        if ($action === null) {
            return;
        }

        AuditLog::query()->create([
            'actor_id' => $actor?->id,
            'target_user_id' => $order->user_id,
            'branch_id' => $order->fulfillment_branch_id ?? $order->pickup_branch_id,
            'action' => $action,
            'subject_type' => Order::class,
            'subject_id' => $order->id,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ? Str::limit((string) request()->userAgent(), 255, '') : null,
            'occurred_at' => now(),
        ]);
    }

    /**
     * Hủy toàn bộ hóa đơn thương mại nội bộ đang ở trạng thái `issued` khi đơn hàng bị hủy.
     */
    private function cancelActiveInvoicesForOrder(Order $order, User $actor, string $reason): void
    {
        if (! Schema::hasTable('invoices')) {
            return;
        }

        $issuedInvoices = Invoice::query()
            ->where('order_id', $order->id)
            ->where('status', InvoiceStatus::Issued->value)
            ->get();

        if ($issuedInvoices->isEmpty()) {
            return;
        }

        $invoiceService = $this->invoices ?? app(InvoiceService::class);
        foreach ($issuedInvoices as $invoice) {
            $invoiceService->cancelInvoice($invoice, $actor, $reason);
        }
    }

    /**
     * Đồng bộ các vận đơn đang mở (`preparing`/`dispatched`/`in_transit`) khi trạng thái đơn hàng thay đổi trực tiếp.
     */
    private function syncActiveShipmentsForOrderStatus(Order $order, OrderStatus $targetStatus, ?string $reason = null): void
    {
        if (! Schema::hasTable('shipments')) {
            return;
        }

        $openShipments = Shipment::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [
                ShipmentStatus::Preparing->value,
                ShipmentStatus::Dispatched->value,
                ShipmentStatus::InTransit->value,
            ])
            ->get();

        if ($openShipments->isEmpty()) {
            return;
        }

        $now = now();

        foreach ($openShipments as $shipment) {
            if ($targetStatus === OrderStatus::Delivered) {
                $shipment->status = ShipmentStatus::Delivered;
                $shipment->delivered_at = $shipment->delivered_at ?? $now;
                $shipment->save();
            } elseif (in_array($targetStatus, [OrderStatus::DeliveryFailed, OrderStatus::Cancelled], true)) {
                $shipment->status = ShipmentStatus::DeliveryFailed;
                $shipment->failed_at = $shipment->failed_at ?? $now;
                $shipment->failure_reason = $reason ?? ($targetStatus === OrderStatus::Cancelled
                    ? 'Đơn hàng đã bị hủy.'
                    : 'Giao hàng thất bại.');
                $shipment->save();
            }
        }
    }

    /**
     * Gửi email xác nhận đặt hàng sau khi giao dịch CSDL đã commit (lỗi gửi mail không làm hỏng đơn hàng).
     */
    private function sendOrderPlacedNotification(User $customer, Order $order): void
    {
        $notificationClass = 'App\\Notifications\\OrderPlacedNotification';
        if (! class_exists($notificationClass)) {
            return;
        }

        try {
            $customer->notify(new $notificationClass($order));
        } catch (\Throwable $exception) {
            Log::warning('Không thể gửi email xác nhận đặt hàng.', [
                'order_code' => $order->order_code,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Gửi email cập nhật trạng thái đơn hàng sau khi giao dịch CSDL đã commit.
     */
    private function sendOrderStatusUpdatedNotification(Order $order, ?string $note = null): void
    {
        $notificationClass = 'App\\Notifications\\OrderStatusUpdatedNotification';
        if (! class_exists($notificationClass)) {
            return;
        }

        $customer = $order->relationLoaded('user') ? $order->user : $order->user()->first();
        if ($customer === null) {
            return;
        }

        try {
            $customer->notify(new $notificationClass($order, $note));
        } catch (\Throwable $exception) {
            Log::warning('Không thể gửi email cập nhật trạng thái đơn hàng.', [
                'order_code' => $order->order_code,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function normalizeNullableString(mixed $value, int $maxLength): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return null;
        }

        return Str::limit($trimmed, $maxLength, '');
    }

    /**
     * Đồng bộ giá vốn FIFO (`cogs_vnd`) và cờ `has_unknown_cost` lên đơn hàng từ `order_item_lot_allocations`.
     */
    private function syncOrderFifoCogsFromAllocations(Order $order): void
    {
        if (
            ! Schema::hasTable('order_item_lot_allocations')
            || ! Schema::hasColumn('orders', 'cogs_vnd')
            || ! Schema::hasColumn('orders', 'has_unknown_cost')
        ) {
            return;
        }

        $allocations = DB::table('order_item_lot_allocations')
            ->where('order_id', $order->id)
            ->get(['unit_cost_vnd', 'total_cost_vnd', 'quantity']);

        if ($allocations->isEmpty()) {
            return;
        }

        $hasUnknownCost = false;
        $totalCogsVnd = 0;

        foreach ($allocations as $allocation) {
            if ($allocation->unit_cost_vnd === null) {
                $hasUnknownCost = true;
                continue;
            }

            $totalCogsVnd += $allocation->total_cost_vnd !== null
                ? (int) $allocation->total_cost_vnd
                : ((int) $allocation->unit_cost_vnd * (int) $allocation->quantity);
        }

        $order->cogs_vnd = $hasUnknownCost ? null : $totalCogsVnd;
        $order->has_unknown_cost = $hasUnknownCost;
        $order->save();
    }
}
