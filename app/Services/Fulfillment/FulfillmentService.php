<?php

declare(strict_types=1);

namespace App\Services\Fulfillment;

use App\Enums\AuditAction;
use App\Enums\BookFormat;
use App\Enums\FulfillmentMethod;
use App\Enums\InventoryLotOrigin;
use App\Enums\InventoryMovementType;
use App\Enums\InvoiceStatus;
use App\Enums\OrderReturnStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ShipmentStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\BookEdition;
use App\Models\InventoryLot;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Inventory\WarehouseInventoryService;
use App\Services\Invoices\InvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ điều phối Vận đơn giao hàng vật lý (`shipments`) và Tiếp nhận hoàn kho (`order_returns`).
 *
 * Luồng xử lý:
 * Admin\ShipmentController -> FulfillmentService -> DB Transaction + WarehouseInventoryService + AuditLog
 *
 * Quy tắc bất biến:
 * - Chặn tạo vận đơn hoặc bàn giao vận chuyển nếu đơn hàng đang ở trạng thái chờ gom hàng (`pending_consolidation`).
 * - Giao hàng thất bại (`delivery_failed`) TUYỆT ĐỐI KHÔNG tự hoàn tồn kho vật lý khi kiện hàng vẫn ở ngoài kho.
 * - Khi tiếp nhận hàng hoàn (`receiveReturn()`), CHỈ cộng lại số lượng bán được (`sellable_quantity`) về lô FIFO gốc;
 *   số lượng hư hỏng (`damaged_quantity`) được ghi nhận tách biệt và KHÔNG cộng vào tồn kho bán được.
 */
class FulfillmentService
{
    /**
     * Tạo vận đơn mới ở trạng thái `preparing` cho đơn hàng vật lý.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws DomainInvariantException
     */
    public function createShipment(Order $order, User $actor, array $data = []): Shipment
    {
        return DB::transaction(function () use ($order, $actor, $data): Shipment {
            $freshOrder = Order::query()
                ->with(['pickupBranch', 'fulfillmentBranch'])
                ->find($order->id);

            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng để tạo vận đơn.',
                    'fulfillment.order_not_found',
                    404,
                );
            }

            if ($freshOrder->fulfillment_method === FulfillmentMethod::BranchPickup) {
                throw new DomainInvariantException(
                    'Đơn nhận tại chi nhánh không sử dụng vận đơn giao hàng.',
                    'fulfillment.branch_pickup_not_shippable',
                    422,
                );
            }

            if ((string) ($freshOrder->consolidation_status ?? '') === 'pending_consolidation') {
                throw new DomainInvariantException(
                    'Đơn hàng đang chờ gom hàng từ các kho/chi nhánh khác (`pending_consolidation`). Không thể tạo vận đơn trước khi gom đủ hàng.',
                    'fulfillment.pending_consolidation',
                    422,
                );
            }

            if (! in_array($freshOrder->status, [OrderStatus::Confirmed, OrderStatus::Processing], true)) {
                throw new DomainInvariantException(
                    "Chỉ có thể tạo vận đơn cho đơn hàng ở trạng thái Đã xác nhận hoặc Đang chuẩn bị hàng (hiện tại: \"{$freshOrder->status->label()}\").",
                    'fulfillment.order_ineligible',
                    422,
                );
            }

            $hasActiveShipment = Shipment::query()
                ->where('order_id', $freshOrder->id)
                ->whereIn('status', [
                    ShipmentStatus::Preparing->value,
                    ShipmentStatus::Dispatched->value,
                    ShipmentStatus::InTransit->value,
                    ShipmentStatus::ReturnInTransit->value,
                ])
                ->exists();

            if ($hasActiveShipment) {
                throw new DomainInvariantException(
                    'Đơn hàng này đã có một vận đơn đang hoạt động. Không thể tạo thêm vận đơn trùng lặp.',
                    'fulfillment.active_shipment_exists',
                    422,
                );
            }

            $branchId = isset($data['branch_id']) && (int) $data['branch_id'] > 0
                ? (int) $data['branch_id']
                : ($freshOrder->fulfillment_branch_id ?? $freshOrder->pickup_branch_id);

            $defaultCodAmount = ($freshOrder->payment_method === PaymentMethod::Cod && $freshOrder->payment_status !== PaymentStatus::Paid)
                ? (int) $freshOrder->grand_total_vnd
                : 0;

            $codAmountVnd = array_key_exists('cod_amount_vnd', $data) && $data['cod_amount_vnd'] !== null
                ? max(0, (int) $data['cod_amount_vnd'])
                : $defaultCodAmount;

            $now = now();

            $shipment = Shipment::query()->create([
                'shipment_code' => $this->generateUniqueCode('SHP', Shipment::class, 'shipment_code'),
                'order_id' => (int) $freshOrder->id,
                'branch_id' => $branchId,
                'status' => ShipmentStatus::Preparing,
                'carrier_name' => $this->normalizeNullableString($data['carrier_name'] ?? null, 120),
                'tracking_number' => $this->normalizeNullableString($data['tracking_number'] ?? null, 120),
                'recipient_name_snapshot' => (string) $freshOrder->recipient_name,
                'recipient_phone_snapshot' => (string) $freshOrder->recipient_phone,
                'shipping_address_snapshot' => $freshOrder->shipping_address
                    ?? ($freshOrder->pickup_branch_name_snapshot ? 'Nhận tại chi nhánh: '.$freshOrder->pickup_branch_name_snapshot : null),
                'cod_amount_vnd' => $codAmountVnd,
                'created_by' => (int) $actor->id,
                'notes' => $this->normalizeNullableString($data['notes'] ?? null, 500),
            ]);

            $this->recordAuditLog(
                actionValue: 'order_status_changed',
                actor: $actor,
                order: $freshOrder,
                oldValues: null,
                newValues: [
                    'shipment_id' => $shipment->id,
                    'shipment_code' => $shipment->shipment_code,
                    'shipment_status' => ShipmentStatus::Preparing->value,
                    'cod_amount_vnd' => $codAmountVnd,
                ],
                reason: "Khởi tạo vận đơn {$shipment->shipment_code} cho đơn hàng {$freshOrder->order_code}.",
                occurredAt: $now,
            );

            return $shipment->refresh();
        });
    }

    /**
     * Xác nhận bàn giao vận đơn cho đơn vị vận chuyển (`preparing` -> `dispatched`) và đồng bộ đơn hàng sang `shipping`.
     *
     * @throws DomainInvariantException
     */
    public function dispatchShipment(
        Shipment $shipment,
        User $actor,
        ?string $carrierName = null,
        ?string $trackingNumber = null,
    ): Shipment {
        return DB::transaction(function () use ($shipment, $actor, $carrierName, $trackingNumber): Shipment {
            $freshShipment = Shipment::query()
                ->with('order')
                ->find($shipment->id);

            if ($freshShipment === null || $freshShipment->order === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy vận đơn cần bàn giao vận chuyển.',
                    'fulfillment.shipment_not_found',
                    404,
                );
            }

            if ($freshShipment->status !== ShipmentStatus::Preparing) {
                throw new DomainInvariantException(
                    "Chỉ có thể bàn giao vận chuyển khi vận đơn đang ở trạng thái \"{$freshShipment->status->label()}\".",
                    'fulfillment.invalid_shipment_transition',
                    422,
                );
            }

            $order = $freshShipment->order;

            if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Completed, OrderStatus::Delivered, OrderStatus::DeliveryFailed, OrderStatus::PendingConfirmation], true)) {
                throw new DomainInvariantException(
                    "Không thể bàn giao vận đơn khi đơn hàng đang ở trạng thái \"{$order->status->label()}\".",
                    'fulfillment.order_ineligible',
                    422,
                );
            }

            if ((string) ($order->consolidation_status ?? '') === 'pending_consolidation') {
                throw new DomainInvariantException(
                    'Đơn hàng đang chờ gom hàng (`pending_consolidation`), không thể xuất giao vận đơn.',
                    'fulfillment.pending_consolidation',
                    422,
                );
            }

            $now = now();
            $oldShipmentStatus = $freshShipment->status->value;

            $cleanCarrier = $this->normalizeNullableString($carrierName, 120);
            $cleanTracking = $this->normalizeNullableString($trackingNumber, 120);

            $freshShipment->status = ShipmentStatus::Dispatched;
            if ($cleanCarrier !== null) {
                $freshShipment->carrier_name = $cleanCarrier;
            }
            if ($cleanTracking !== null) {
                $freshShipment->tracking_number = $cleanTracking;
            }
            $freshShipment->dispatched_by = (int) $actor->id;
            $freshShipment->dispatched_at = $now;
            $freshShipment->save();

            $oldOrderStatus = $order->status;
            if (in_array($order->status, [OrderStatus::PendingConfirmation, OrderStatus::Confirmed, OrderStatus::Processing], true)) {
                $order->status = OrderStatus::Shipping;
                $order->shipped_at = $order->shipped_at ?? $now;
                $order->save();

                $order->statusHistories()->create([
                    'from_status' => $oldOrderStatus->value,
                    'to_status' => OrderStatus::Shipping->value,
                    'actor_id' => $actor->id,
                    'actor_type' => 'admin',
                    'note' => trim(sprintf(
                        'Đã bàn giao vận đơn %s%s.',
                        $freshShipment->shipment_code,
                        $freshShipment->tracking_number ? ' (Mã vận đơn: '.$freshShipment->tracking_number.')' : '',
                    )),
                    'occurred_at' => $now,
                ]);
            }

            $this->recordAuditLog(
                actionValue: 'shipment_dispatched',
                actor: $actor,
                order: $order,
                oldValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => $oldShipmentStatus,
                    'order_status' => $oldOrderStatus->value,
                ],
                newValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => ShipmentStatus::Dispatched->value,
                    'order_status' => $order->status->value,
                    'carrier_name' => $freshShipment->carrier_name,
                    'tracking_number' => $freshShipment->tracking_number,
                ],
                reason: "Bàn giao vận đơn {$freshShipment->shipment_code} cho đơn vị vận chuyển.",
                occurredAt: $now,
            );

            return $freshShipment->refresh();
        });
    }

    /**
     * Xác nhận giao hàng thành công (`dispatched`/`in_transit` -> `delivered`) và đồng bộ đơn hàng sang `delivered`.
     *
     * @throws DomainInvariantException
     */
    public function confirmDelivery(Shipment $shipment, User $actor): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor): Shipment {
            $freshShipment = Shipment::query()
                ->with('order')
                ->find($shipment->id);

            if ($freshShipment === null || $freshShipment->order === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy vận đơn cần xác nhận giao thành công.',
                    'fulfillment.shipment_not_found',
                    404,
                );
            }

            if (! in_array($freshShipment->status, [ShipmentStatus::Dispatched, ShipmentStatus::InTransit], true)) {
                throw new DomainInvariantException(
                    "Không thể xác nhận giao thành công cho vận đơn đang ở trạng thái \"{$freshShipment->status->label()}\".",
                    'fulfillment.invalid_shipment_transition',
                    422,
                );
            }

            $now = now();
            $oldShipmentStatus = $freshShipment->status->value;
            $order = $freshShipment->order;
            $oldOrderStatus = $order->status;

            if ($order->status !== OrderStatus::Shipping) {
                throw new DomainInvariantException(
                    "Không thể xác nhận giao thành công khi đơn hàng đang ở trạng thái \"{$order->status->label()}\".",
                    'fulfillment.order_ineligible',
                    422,
                );
            }

            $freshShipment->status = ShipmentStatus::Delivered;
            $freshShipment->delivered_at = $now;
            $freshShipment->save();

            if ($order->status === OrderStatus::Shipping) {
                $order->status = OrderStatus::Delivered;
                $order->delivered_at = $now;
                $order->save();

                $order->statusHistories()->create([
                    'from_status' => $oldOrderStatus->value,
                    'to_status' => OrderStatus::Delivered->value,
                    'actor_id' => $actor->id,
                    'actor_type' => 'admin',
                    'note' => "Vận đơn {$freshShipment->shipment_code} đã giao hàng thành công đến người nhận.",
                    'occurred_at' => $now,
                ]);
            }

            $this->recordAuditLog(
                actionValue: 'shipment_delivered',
                actor: $actor,
                order: $order,
                oldValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => $oldShipmentStatus,
                    'order_status' => $oldOrderStatus->value,
                ],
                newValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => ShipmentStatus::Delivered->value,
                    'order_status' => $order->status->value,
                ],
                reason: "Xác nhận giao thành công vận đơn {$freshShipment->shipment_code}.",
                occurredAt: $now,
            );

            return $freshShipment->refresh();
        });
    }

    /**
     * Ghi nhận vận đơn giao hàng thất bại (`delivery_failed`) và đồng bộ đơn hàng sang `delivery_failed`.
     *
     * QUY TẮC BẤT BIẾN:
     * Tuyệt đối KHÔNG hoàn trả tồn kho vật lý tại bước này vì kiện hàng vẫn đang ở ngoài kho / trên đường hoàn trả.
     *
     * @throws DomainInvariantException
     */
    public function markDeliveryFailed(Shipment $shipment, User $actor, string $reason): Shipment
    {
        $cleanReason = $this->normalizeNullableString($reason, 500) ?? 'Giao hàng thất bại, chờ hoàn trả kiện hàng về kho.';

        return DB::transaction(function () use ($shipment, $actor, $cleanReason): Shipment {
            $freshShipment = Shipment::query()
                ->with('order')
                ->find($shipment->id);

            if ($freshShipment === null || $freshShipment->order === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy vận đơn cần ghi nhận giao thất bại.',
                    'fulfillment.shipment_not_found',
                    404,
                );
            }

            if (! in_array($freshShipment->status, [ShipmentStatus::Dispatched, ShipmentStatus::InTransit], true)) {
                throw new DomainInvariantException(
                    "Không thể ghi nhận giao thất bại cho vận đơn đang ở trạng thái \"{$freshShipment->status->label()}\".",
                    'fulfillment.invalid_shipment_transition',
                    422,
                );
            }

            $now = now();
            $oldShipmentStatus = $freshShipment->status->value;
            $order = $freshShipment->order;
            $oldOrderStatus = $order->status;

            if ($order->status !== OrderStatus::Shipping) {
                throw new DomainInvariantException(
                    "Không thể ghi nhận giao thất bại khi đơn hàng đang ở trạng thái \"{$order->status->label()}\".",
                    'fulfillment.order_ineligible',
                    422,
                );
            }

            $freshShipment->status = ShipmentStatus::DeliveryFailed;
            $freshShipment->failed_at = $now;
            $freshShipment->failure_reason = $cleanReason;
            $freshShipment->save();

            if ($order->status === OrderStatus::Shipping) {
                $order->status = OrderStatus::DeliveryFailed;
                $order->cancel_reason = $cleanReason;
                $order->save();

                $order->statusHistories()->create([
                    'from_status' => $oldOrderStatus->value,
                    'to_status' => OrderStatus::DeliveryFailed->value,
                    'actor_id' => $actor->id,
                    'actor_type' => 'admin',
                    'note' => $cleanReason,
                    'occurred_at' => $now,
                ]);
            }

            $this->recordAuditLog(
                actionValue: 'order_status_changed',
                actor: $actor,
                order: $order,
                oldValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => $oldShipmentStatus,
                    'order_status' => $oldOrderStatus->value,
                ],
                newValues: [
                    'shipment_code' => $freshShipment->shipment_code,
                    'shipment_status' => ShipmentStatus::DeliveryFailed->value,
                    'order_status' => $order->status->value,
                    'stock_restored' => false,
                ],
                reason: $cleanReason,
                occurredAt: $now,
            );

            $failedShipment = $freshShipment->refresh()->loadMissing('order:id,order_code,fulfillment_branch_id');
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyDeliveryFailed($failedShipment, $actor);

            return $failedShipment;
        });
    }

    /**
     * Tiếp nhận hàng hoàn về kho, tách rõ số lượng bán lại được (`sellableQty`) và hư hỏng (`damagedQty`).
     *
     * Quy tắc bất biến:
     * - Chỉ hoàn trả `sellableQty` về các lô FIFO gốc thông qua `WarehouseInventoryService::restoreOrderLotAllocations()`.
     * - `damagedQty` được ghi nhận trên `OrderReturn` nhưng TUYỆT ĐỐI KHÔNG cộng lại vào tồn kho bán được.
     * - Tổng số lượng hoàn (bán lại được + hư hỏng) không được vượt quá tổng số lượng sách in đã mua của đơn hàng.
     *
     * @throws DomainInvariantException
     */
    public function receiveReturn(
        Order $order,
        User $actor,
        int $sellableQty,
        int $damagedQty,
        string $reason,
        ?int $receivingBranchId = null,
        ?int $shipmentId = null,
    ): OrderReturn {
        if ($sellableQty < 0 || $damagedQty < 0) {
            throw new DomainInvariantException(
                'Số lượng hàng hoàn bán lại được và số lượng hư hỏng không được nhỏ hơn 0.',
                'fulfillment.invalid_return_quantity',
                422,
            );
        }

        $totalIncomingReturnQty = $sellableQty + $damagedQty;
        if ($totalIncomingReturnQty <= 0) {
            throw new DomainInvariantException(
                'Tổng số lượng hàng hoàn tiếp nhận phải lớn hơn 0.',
                'fulfillment.empty_return_quantity',
                422,
            );
        }

        $cleanReason = $this->normalizeNullableString($reason, 500) ?? 'Tiếp nhận hàng hoàn về kho.';

        return DB::transaction(function () use (
            $order,
            $actor,
            $sellableQty,
            $damagedQty,
            $totalIncomingReturnQty,
            $cleanReason,
            $receivingBranchId,
            $shipmentId,
        ): OrderReturn {
            $freshOrder = Order::query()
                ->with(['items', 'returns'])
                ->find($order->id);

            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng để tiếp nhận hoàn kho.',
                    'fulfillment.order_not_found',
                    404,
                );
            }

            if (! in_array($freshOrder->status, [OrderStatus::DeliveryFailed, OrderStatus::Delivered, OrderStatus::Completed], true)) {
                throw new DomainInvariantException(
                    "Chỉ có thể tiếp nhận hoàn kho cho đơn hàng ở trạng thái Giao hàng thất bại, Đã giao hàng hoặc Hoàn tất (hiện tại: \"{$freshOrder->status->label()}\").",
                    'fulfillment.order_ineligible_for_return',
                    422,
                );
            }

            if ($freshOrder->stock_restored_at !== null) {
                throw new DomainInvariantException(
                    'Đơn hàng này đã được hoàn tồn kho trước đó. Không thể tiếp nhận hoàn kho trùng lặp.',
                    'fulfillment.stock_already_restored',
                    422,
                );
            }

            $printedItems = $freshOrder->items->filter(static function ($item): bool {
                $formatValue = $item->format_snapshot instanceof BookFormat
                    ? $item->format_snapshot->value
                    : (string) $item->format_snapshot;

                return $formatValue === BookFormat::Printed->value && $item->book_edition_id !== null;
            });

            $totalOrderedPrintedQty = (int) $printedItems->sum('quantity');
            $alreadyReturnedQty = (int) $freshOrder->returns->sum(
                static fn (OrderReturn $ret): int => (int) $ret->sellable_quantity + (int) $ret->damaged_quantity
            );

            if ($totalOrderedPrintedQty > 0 && ($alreadyReturnedQty + $totalIncomingReturnQty) > $totalOrderedPrintedQty) {
                $remainingAllowed = max(0, $totalOrderedPrintedQty - $alreadyReturnedQty);
                throw new DomainInvariantException(
                    "Tổng số lượng hoàn ({$totalIncomingReturnQty}) vượt quá số lượng sách in còn có thể hoàn trả ({$remainingAllowed} cuốn).",
                    'fulfillment.return_quantity_exceeded',
                    422,
                );
            }

            $shipment = null;
            if ($shipmentId !== null) {
                $shipment = Shipment::query()
                    ->where('id', $shipmentId)
                    ->where('order_id', $freshOrder->id)
                    ->first();

                if ($shipment === null) {
                    throw new DomainInvariantException(
                        'Vận đơn hoàn trả không thuộc đơn hàng này.',
                        'fulfillment.shipment_mismatch',
                        422,
                    );
                }
            } elseif (Schema::hasTable('shipments')) {
                $shipment = Shipment::query()
                    ->where('order_id', $freshOrder->id)
                    ->whereIn('status', [
                        ShipmentStatus::DeliveryFailed->value,
                        ShipmentStatus::ReturnInTransit->value,
                        ShipmentStatus::Delivered->value,
                        ShipmentStatus::Dispatched->value,
                        ShipmentStatus::InTransit->value,
                    ])
                    ->latest('id')
                    ->first();
            }

            $resolvedReceivingBranchId = $receivingBranchId
                ?? $freshOrder->fulfillment_branch_id
                ?? $freshOrder->pickup_branch_id;

            $now = now();

            $orderReturn = OrderReturn::query()->create([
                'return_code' => $this->generateUniqueCode('RET', OrderReturn::class, 'return_code'),
                'order_id' => (int) $freshOrder->id,
                'shipment_id' => $shipment?->id,
                'receiving_branch_id' => $resolvedReceivingBranchId,
                'status' => OrderReturnStatus::Received,
                'sellable_quantity' => $sellableQty,
                'damaged_quantity' => $damagedQty,
                'reason' => $cleanReason,
                'received_by' => (int) $actor->id,
                'received_at' => $now,
                'notes' => $damagedQty > 0
                    ? "Đã ghi nhận riêng {$damagedQty} cuốn hư hỏng (không cộng lại vào tồn kho bán được)."
                    : null,
            ]);

            $restoredQty = 0;

            if ($sellableQty > 0) {
                $itemMaxQuantities = $this->allocateRestoreCapsByOrderItem($printedItems, $sellableQty);

                if (
                    Schema::hasTable('order_item_lot_allocations')
                    && class_exists(WarehouseInventoryService::class)
                    && $freshOrder->lotAllocations()->exists()
                ) {
                    /** @var WarehouseInventoryService $warehouse */
                    $warehouse = app(WarehouseInventoryService::class);
                    $restoredQty = $warehouse->restoreOrderLotAllocations(
                        order: $freshOrder,
                        receivingBranchId: $resolvedReceivingBranchId,
                        itemMaxQuantities: $itemMaxQuantities,
                        actor: $actor,
                        reason: "Hoàn kho hàng bán lại được theo phiếu {$orderReturn->return_code}: {$cleanReason}",
                    );
                } else {
                    $hasInventoryLotsTable = Schema::hasTable('inventory_lots')
                        && class_exists(WarehouseInventoryService::class)
                        && class_exists(InventoryLot::class);

                    /** @var WarehouseInventoryService|null $warehouse */
                    $warehouse = $hasInventoryLotsTable ? app(WarehouseInventoryService::class) : null;

                    // Dự phòng cho đơn hàng cũ chưa có bản ghi phân bổ lô FIFO: chỉ cộng đúng `sellableQty`.
                    // Nếu phiên bản đã có lô `inventory_lots`, tạo lô `ReturnRestock` (`unit_cost_vnd = null`)
                    // và đồng bộ lại bản chiếu thay vì cộng trực tiếp `book_editions.stock_quantity`.
                    foreach ($printedItems as $item) {
                        $cap = (int) ($itemMaxQuantities[(int) $item->id] ?? 0);
                        if ($cap <= 0 || $item->book_edition_id === null) {
                            continue;
                        }

                        $editionId = (int) $item->book_edition_id;

                        if ($warehouse !== null && InventoryLot::query()->where('book_edition_id', $editionId)->exists()) {
                            $lot = $warehouse->createLot([
                                'book_edition_id' => $editionId,
                                'branch_id' => $resolvedReceivingBranchId,
                                'origin_type' => InventoryLotOrigin::ReturnRestock,
                                'unit_cost_vnd' => null,
                                'original_quantity' => $cap,
                                'remaining_quantity' => $cap,
                                'acquired_at' => $now,
                                'notes' => "Hoàn kho hàng bán lại được theo phiếu {$orderReturn->return_code}: {$cleanReason}",
                            ]);
                            $stockAfter = $warehouse->syncEditionProjection($editionId);
                            $warehouse->createInventoryMovementRecord(
                                editionId: $editionId,
                                movementType: InventoryMovementType::OrderCancellationRestore,
                                quantityDelta: $cap,
                                stockBefore: $stockAfter - $cap,
                                stockAfter: $stockAfter,
                                reason: "Hoàn kho hàng bán lại được theo phiếu {$orderReturn->return_code}: {$cleanReason}",
                                actorId: $actor->id,
                                orderId: (int) $freshOrder->id,
                                branchId: $resolvedReceivingBranchId,
                                inventoryLotId: (int) $lot->id,
                                referenceType: 'order_return',
                                referenceId: (int) $orderReturn->id,
                                occurredAt: $now,
                            );
                            $restoredQty += $cap;
                        } else {
                            $affected = BookEdition::query()
                                ->where('id', $editionId)
                                ->increment('stock_quantity', $cap);

                            if ($affected > 0) {
                                $stockAfter = (int) BookEdition::query()->where('id', $editionId)->value('stock_quantity');
                                InventoryMovement::query()->create([
                                    'book_edition_id' => $editionId,
                                    'order_id' => (int) $freshOrder->id,
                                    'actor_id' => $actor->id,
                                    'movement_type' => InventoryMovementType::OrderCancellationRestore,
                                    'quantity_delta' => $cap,
                                    'stock_before' => $stockAfter - $cap,
                                    'stock_after' => $stockAfter,
                                    'reason' => "Hoàn kho hàng bán lại được theo phiếu {$orderReturn->return_code}: {$cleanReason}",
                                    'occurred_at' => $now,
                                ]);
                                $restoredQty += $cap;
                            }
                        }
                    }
                }
            }

            if ($shipment !== null && $shipment->status !== ShipmentStatus::Returned) {
                $shipment->status = ShipmentStatus::Returned;
                $shipment->returned_at = $now;
                $shipment->save();
            }

            // Khi hoàn trả toàn bộ số lượng sách in của đơn hàng: hủy hóa đơn đang phát hành và cập nhật trạng thái thanh toán.
            $cumulativeReturnedQty = $alreadyReturnedQty + $totalIncomingReturnQty;
            if ($totalOrderedPrintedQty > 0 && $cumulativeReturnedQty >= $totalOrderedPrintedQty) {
                $fullReturnReason = "Hủy/hoàn trả do tiếp nhận hoàn toàn bộ đơn hàng theo phiếu {$orderReturn->return_code}: {$cleanReason}";

                if (Schema::hasTable('invoices')) {
                    $issuedInvoices = Invoice::query()
                        ->where('order_id', $freshOrder->id)
                        ->where('status', InvoiceStatus::Issued->value)
                        ->get();

                    if ($issuedInvoices->isNotEmpty()) {
                        /** @var InvoiceService $invoiceService */
                        $invoiceService = app(InvoiceService::class);
                        foreach ($issuedInvoices as $invoice) {
                            $invoiceService->cancelInvoice($invoice, $actor, $fullReturnReason);
                        }
                    }
                }

                if (Schema::hasTable('payments')) {
                    $latestPayment = Payment::query()
                        ->where('order_id', $freshOrder->id)
                        ->latest('id')
                        ->first();

                    if ($latestPayment !== null) {
                        if ($latestPayment->status === PaymentStatus::Unpaid) {
                            $latestPayment->status = PaymentStatus::Cancelled;
                            $latestPayment->notes = Str::limit($fullReturnReason, 500, '');
                            $latestPayment->save();

                            $freshOrder->payment_status = PaymentStatus::Cancelled;
                            $freshOrder->save();
                        } elseif ($latestPayment->status === PaymentStatus::Paid) {
                            $latestPayment->status = PaymentStatus::Refunded;
                            $latestPayment->notes = Str::limit($fullReturnReason, 500, '');
                            $latestPayment->save();

                            $freshOrder->payment_status = PaymentStatus::Refunded;
                            $freshOrder->save();
                        }
                    } elseif ($freshOrder->payment_status === PaymentStatus::Unpaid) {
                        $freshOrder->payment_status = PaymentStatus::Cancelled;
                        $freshOrder->save();
                    } elseif ($freshOrder->payment_status === PaymentStatus::Paid) {
                        $freshOrder->payment_status = PaymentStatus::Refunded;
                        $freshOrder->save();
                    }
                }
            }

            $this->recordAuditLog(
                actionValue: 'return_received',
                actor: $actor,
                order: $freshOrder,
                oldValues: null,
                newValues: [
                    'return_id' => $orderReturn->id,
                    'return_code' => $orderReturn->return_code,
                    'shipment_id' => $shipment?->id,
                    'receiving_branch_id' => $resolvedReceivingBranchId,
                    'sellable_quantity' => $sellableQty,
                    'damaged_quantity' => $damagedQty,
                    'restored_sellable_quantity' => $restoredQty,
                ],
                reason: $cleanReason,
                occurredAt: $now,
            );

            return $orderReturn->refresh();
        });
    }

    /**
     * Phân bổ hạn mức số lượng hoàn bán lại được theo từng dòng sản phẩm sách in của đơn hàng.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\OrderItem>  $printedItems
     * @return array<int, int>
     */
    private function allocateRestoreCapsByOrderItem($printedItems, int $sellableQty): array
    {
        $remaining = $sellableQty;
        $caps = [];

        foreach ($printedItems as $item) {
            if ($remaining <= 0) {
                break;
            }

            $itemQty = (int) $item->quantity;
            if ($itemQty <= 0) {
                continue;
            }

            $take = min($remaining, $itemQty);
            $caps[(int) $item->id] = $take;
            $remaining -= $take;
        }

        return $caps;
    }

    /**
     * Sinh mã chứng từ duy nhất dạng `PREFIX-YYYYMMDD-XXXX`.
     *
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
     */
    private function generateUniqueCode(string $prefix, string $modelClass, string $column): string
    {
        $datePrefix = now('Asia/Ho_Chi_Minh')->format('Ymd');

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $code = sprintf('%s-%s-%s', $prefix, $datePrefix, strtoupper(Str::random(4)));
            if (! $modelClass::query()->where($column, $code)->exists()) {
                return $code;
            }
        }

        return sprintf('%s-%s-%s', $prefix, $datePrefix, strtoupper(Str::random(6)));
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
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAuditLog(
        string $actionValue,
        ?User $actor,
        Order $order,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        \DateTimeInterface $occurredAt,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $action = AuditAction::tryFrom($actionValue) ?? AuditAction::OrderStatusChanged;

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
            'occurred_at' => $occurredAt,
        ]);
    }
}
