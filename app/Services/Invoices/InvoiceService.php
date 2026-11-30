<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Enums\AuditAction;
use App\Enums\InvoiceStatus;
use App\Enums\OrderStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ quản lý Hóa đơn thương mại nội bộ (`invoices`).
 *
 * Luồng xử lý:
 * Admin\InvoiceController / OrderService::confirmOrder() -> InvoiceService -> DB Transaction + AuditLog
 *
 * Quy tắc bất biến:
 * - Phát hành hóa đơn có tính lũy đẳng: mỗi đơn hàng chỉ giữ tối đa một hóa đơn đang ở trạng thái `issued`;
 *   gọi lại `issueForOrder()` sẽ trả về đúng hóa đơn hiện hành mà không tạo bản sao.
 * - Hóa đơn luôn gắn cờ `is_internal_commercial_receipt = true` để phân biệt rõ với hóa đơn thuế điện tử.
 * - Hủy hóa đơn chỉ chuyển trạng thái sang `cancelled`, tuyệt đối không xóa bản ghi lịch sử.
 */
class InvoiceService
{
    /**
     * Phát hành (hoặc trả về bản hiện có nếu đã phát hành) hóa đơn thương mại nội bộ cho đơn hàng.
     *
     * @throws DomainInvariantException
     */
    public function issueForOrder(Order $order, ?User $actor = null): Invoice
    {
        if (! Schema::hasTable('invoices')) {
            throw new DomainInvariantException(
                'Hệ thống chưa khởi tạo bảng dữ liệu hóa đơn.',
                'invoice.table_missing',
                500,
            );
        }

        return DB::transaction(function () use ($order, $actor): Invoice {
            $freshOrder = Order::query()
                ->with(['items', 'pickupBranch'])
                ->find($order->id);

            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng để phát hành hóa đơn.',
                    'invoice.order_not_found',
                    404,
                );
            }

            $existing = Invoice::query()
                ->where('order_id', $freshOrder->id)
                ->where('status', InvoiceStatus::Issued->value)
                ->latest('id')
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            if ($freshOrder->status === OrderStatus::Cancelled) {
                throw new DomainInvariantException(
                    'Không thể phát hành hóa đơn cho đơn hàng đã bị hủy.',
                    'invoice.order_cancelled',
                    422,
                );
            }

            if ($freshOrder->status === OrderStatus::DeliveryFailed) {
                throw new DomainInvariantException(
                    'Không thể phát hành hóa đơn cho đơn hàng giao hàng thất bại.',
                    'invoice.order_delivery_failed',
                    422,
                );
            }

            $itemsSnapshot = [];
            foreach ($freshOrder->items as $item) {
                $itemsSnapshot[] = [
                    'order_item_id' => (int) $item->id,
                    'book_id' => $item->book_id ? (int) $item->book_id : null,
                    'book_edition_id' => $item->book_edition_id ? (int) $item->book_edition_id : null,
                    'book_title' => (string) $item->book_title_snapshot,
                    'edition_label' => (string) $item->edition_label_snapshot,
                    'sku' => (string) ($item->sku_snapshot ?? ''),
                    'isbn' => $item->isbn_snapshot,
                    'unit_price_vnd' => (int) $item->unit_price_vnd,
                    'quantity' => (int) $item->quantity,
                    'discount_vnd' => (int) $item->discount_vnd,
                    'line_total_vnd' => (int) $item->line_total_vnd,
                ];
            }

            $billingAddress = $freshOrder->shipping_address;
            if ($billingAddress === null || trim($billingAddress) === '') {
                $branchName = $freshOrder->pickup_branch_name_snapshot ?? $freshOrder->pickupBranch?->name;
                $billingAddress = $branchName !== null && trim($branchName) !== ''
                    ? 'Nhận tại chi nhánh: '.trim($branchName)
                    : null;
            }

            $now = now();

            $invoice = Invoice::query()->create([
                'invoice_number' => $this->generateUniqueInvoiceNumber(),
                'order_id' => (int) $freshOrder->id,
                'status' => InvoiceStatus::Issued,
                'is_internal_commercial_receipt' => true,
                'currency' => $freshOrder->currency ?: 'VND',
                'subtotal_vnd' => (int) $freshOrder->subtotal_vnd,
                'discount_vnd' => (int) $freshOrder->discount_vnd,
                'shipping_fee_vnd' => (int) $freshOrder->shipping_fee_vnd,
                'grand_total_vnd' => (int) $freshOrder->grand_total_vnd,
                'customer_name_snapshot' => (string) $freshOrder->recipient_name,
                'customer_phone_snapshot' => (string) $freshOrder->recipient_phone,
                'customer_email_snapshot' => $freshOrder->recipient_email,
                'billing_address_snapshot' => $billingAddress,
                'items_snapshot' => $itemsSnapshot,
                'issued_by' => $actor?->id,
                'issued_at' => $now,
                'notes' => 'Hóa đơn thương mại nội bộ — không phải hóa đơn thuế điện tử.',
            ]);

            $this->recordAuditLog(
                actionValue: 'invoice_issued',
                actor: $actor,
                order: $freshOrder,
                oldValues: null,
                newValues: [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'order_code' => $freshOrder->order_code,
                    'status' => InvoiceStatus::Issued->value,
                    'grand_total_vnd' => (int) $invoice->grand_total_vnd,
                    'is_internal_commercial_receipt' => true,
                ],
                reason: "Phát hành hóa đơn thương mại nội bộ {$invoice->invoice_number} cho đơn hàng {$freshOrder->order_code}.",
                occurredAt: $now,
            );

            return $invoice->refresh();
        });
    }

    /**
     * Hủy một hóa đơn thương mại nội bộ đã phát hành (giữ nguyên bản ghi lịch sử, không xóa).
     *
     * @throws DomainInvariantException
     */
    public function cancelInvoice(Invoice $invoice, User $actor, string $reason): Invoice
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw new DomainInvariantException(
                'Vui lòng nhập lý do hủy hóa đơn.',
                'invoice.cancel_reason_required',
                422,
            );
        }
        $cleanReason = Str::limit($cleanReason, 500, '');

        return DB::transaction(function () use ($invoice, $actor, $cleanReason): Invoice {
            $freshInvoice = Invoice::query()
                ->with('order')
                ->find($invoice->id);

            if ($freshInvoice === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy hóa đơn cần hủy.',
                    'invoice.not_found',
                    404,
                );
            }

            if ($freshInvoice->status === InvoiceStatus::Cancelled) {
                return $freshInvoice;
            }

            $oldStatus = $freshInvoice->status->value;
            $now = now();

            $freshInvoice->status = InvoiceStatus::Cancelled;
            $freshInvoice->cancelled_by = (int) $actor->id;
            $freshInvoice->cancelled_at = $now;
            $freshInvoice->cancel_reason = $cleanReason;
            $freshInvoice->save();

            if ($freshInvoice->order !== null) {
                $this->recordAuditLog(
                    actionValue: 'invoice_cancelled',
                    actor: $actor,
                    order: $freshInvoice->order,
                    oldValues: [
                        'invoice_id' => $freshInvoice->id,
                        'invoice_number' => $freshInvoice->invoice_number,
                        'status' => $oldStatus,
                    ],
                    newValues: [
                        'invoice_id' => $freshInvoice->id,
                        'invoice_number' => $freshInvoice->invoice_number,
                        'status' => InvoiceStatus::Cancelled->value,
                    ],
                    reason: $cleanReason,
                    occurredAt: $now,
                );
            }

            return $freshInvoice->refresh();
        });
    }

    /**
     * Sinh số hóa đơn duy nhất theo định dạng `INV-YYYYMMDD-XXXX`.
     */
    private function generateUniqueInvoiceNumber(): string
    {
        $datePrefix = now('Asia/Ho_Chi_Minh')->format('Ymd');

        for ($attempt = 0; $attempt < 15; $attempt++) {
            $suffix = strtoupper(Str::random(4));
            $number = sprintf('INV-%s-%s', $datePrefix, $suffix);

            if (! Invoice::query()->where('invoice_number', $number)->exists()) {
                return $number;
            }
        }

        return sprintf('INV-%s-%s', $datePrefix, strtoupper(Str::random(6)));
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
