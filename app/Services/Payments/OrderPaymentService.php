<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Enums\AuditAction;
use App\Enums\FulfillmentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Support\Formatters;
use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ quản lý vòng đời thanh toán cho đơn hàng (Module 5 — thanh toán COD).
 *
 * Luồng nghiệp vụ:
 * - Đặt hàng: `OrderService::placeOrder` -> `OrderPaymentService::createInitialCodPayment` -> tạo bản ghi `payments` (`unpaid`).
 * - Xác nhận thu tiền COD: `OrderService::confirmCodPayment` -> `OrderPaymentService::confirmCodCollection` -> chuyển `paid`
 *   (lũy đẳng, không chạm tồn kho, kiểm tra khớp số tiền VNĐ).
 * - Hủy đơn: `OrderService::cancelByCustomer` / `cancelByAdmin` -> `OrderPaymentService::cancelPayment` -> chuyển `unpaid` -> `cancelled`.
 */
class OrderPaymentService
{
    /**
     * Tạo bản ghi thanh toán COD ban đầu (`unpaid`) khi đơn hàng vừa được khởi tạo.
     */
    public function createInitialCodPayment(Order $order): Payment
    {
        return Payment::query()->create([
            'order_id' => (int) $order->id,
            'payment_code' => $this->generateUniquePaymentCode(),
            'method' => PaymentMethod::Cod,
            'status' => PaymentStatus::Unpaid,
            'expected_amount_vnd' => (int) $order->grand_total_vnd,
            'paid_amount_vnd' => 0,
            'currency' => 'VND',
        ]);
    }

    /**
     * Xác nhận đã thu tiền mặt COD cho đơn hàng.
     *
     * Quy tắc bất biến:
     * - Bất biến lũy đẳng: nếu giao dịch đã ở trạng thái `paid`, trả về `already_paid = true`
     *   mà không tạo tác dụng phụ hay ghi trùng nhật ký.
     * - Từ chối đơn hàng đã ở trạng thái `cancelled` hoặc `delivery_failed`.
     * - Số tiền thu (`collectedAmountVnd`) nếu được cung cấp phải khớp tuyệt đối với `expected_amount_vnd`.
     * - Tuyệt đối không tác động vào tồn kho (`book_editions.stock_quantity`).
     *
     * @return array{payment: Payment, already_paid: bool}
     *
     * @throws DomainInvariantException
     */
    public function confirmCodCollection(
        Order $order,
        User $actor,
        ?int $collectedAmountVnd = null,
        ?string $collectionReference = null,
        ?string $notes = null,
    ): array {
        return DB::transaction(function () use ($order, $actor, $collectedAmountVnd, $collectionReference, $notes): array {
            $freshOrder = Order::query()->find($order->id);
            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng cần xác nhận thanh toán COD.',
                    'order_not_found',
                    404,
                );
            }

            $orderStatus = $freshOrder->status instanceof OrderStatus
                ? $freshOrder->status
                : OrderStatus::tryFrom((string) $freshOrder->status);

            $fulfillmentMethod = $freshOrder->fulfillment_method instanceof FulfillmentMethod
                ? $freshOrder->fulfillment_method
                : FulfillmentMethod::tryFrom((string) $freshOrder->fulfillment_method);

            if (in_array($orderStatus, [OrderStatus::Cancelled, OrderStatus::DeliveryFailed], true)) {
                throw new DomainInvariantException(
                    'Không thể xác nhận thu tiền COD cho đơn hàng đã hủy hoặc giao hàng thất bại.',
                    'payment_order_ineligible',
                    422,
                );
            }

            $payment = Payment::query()
                ->where('order_id', $freshOrder->id)
                ->where('method', PaymentMethod::Cod->value)
                ->latest('id')
                ->first();

            if ($payment === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy giao dịch thanh toán COD của đơn hàng này.',
                    'payment_not_found',
                    422,
                );
            }

            if ($payment->status === PaymentStatus::Paid) {
                $order->refresh();

                return [
                    'payment' => $payment,
                    'already_paid' => true,
                ];
            }

            $allowedOrderStatuses = $fulfillmentMethod === FulfillmentMethod::BranchPickup
                ? [OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Delivered]
                : [OrderStatus::Shipping, OrderStatus::Delivered];

            if (! in_array($orderStatus, $allowedOrderStatuses, true)) {
                throw new DomainInvariantException(
                    'Chỉ có thể xác nhận thu tiền COD khi đơn hàng ở trạng thái Đang giao hàng hoặc Đã giao hàng (hoặc Đã xác nhận / Đang chuẩn bị / Đã giao hàng đối với đơn nhận tại chi nhánh).',
                    'payment_order_ineligible',
                    422,
                );
            }

            if ($payment->status !== PaymentStatus::Unpaid) {
                throw new DomainInvariantException(
                    'Giao dịch thanh toán hiện không ở trạng thái chờ thanh toán để xác nhận thu tiền COD.',
                    'payment_status_invalid',
                    422,
                );
            }

            $expectedAmount = (int) $payment->expected_amount_vnd;
            $amountToRecord = $collectedAmountVnd ?? $expectedAmount;

            if ($amountToRecord !== $expectedAmount) {
                throw new DomainInvariantException(
                    sprintf(
                        'Số tiền thu COD (%s) không khớp với số tiền cần thanh toán của đơn hàng (%s).',
                        Formatters::formatVnd($amountToRecord),
                        Formatters::formatVnd($expectedAmount),
                    ),
                    'payment_amount_mismatch',
                    422,
                );
            }

            $payment->status = PaymentStatus::Paid;
            $payment->paid_amount_vnd = $amountToRecord;
            $payment->confirmed_by = (int) $actor->id;
            $payment->confirmed_at = now();

            $trimmedReference = $collectionReference !== null ? trim($collectionReference) : '';
            if ($trimmedReference !== '') {
                $payment->collection_reference = $trimmedReference;
            }

            $trimmedNotes = $notes !== null ? trim($notes) : '';
            if ($trimmedNotes !== '') {
                $payment->notes = $trimmedNotes;
            }

            $payment->save();

            $freshOrder->payment_status = PaymentStatus::Paid;
            $freshOrder->save();

            $order->refresh();

            $refreshedPayment = $payment->refresh();
            app(\App\Services\Notifications\AdminNotificationService::class)->notifyCodAwaitingReconciliation($freshOrder, $refreshedPayment, $actor);

            return [
                'payment' => $refreshedPayment,
                'already_paid' => false,
            ];
        });
    }

    /**
     * Chuyển giao dịch thanh toán đang `unpaid` sang `cancelled` khi đơn hàng bị hủy
     * và đồng bộ `orders.payment_status = cancelled`.
     */
    public function cancelPayment(Order $order, ?User $actor = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($order, $reason): void {
            $freshOrder = Order::query()->find($order->id);
            if ($freshOrder === null) {
                return;
            }

            $payment = Payment::query()
                ->where('order_id', $freshOrder->id)
                ->latest('id')
                ->first();

            $trimmedReason = $reason !== null ? trim($reason) : '';

            if ($payment !== null) {
                if ($payment->status !== PaymentStatus::Unpaid) {
                    return;
                }

                $payment->status = PaymentStatus::Cancelled;
                if ($trimmedReason !== '') {
                    $payment->notes = $trimmedReason;
                }
                $payment->save();

                $freshOrder->payment_status = PaymentStatus::Cancelled;
                $freshOrder->save();

                $order->refresh();

                return;
            }

            $currentOrderPaymentStatus = $freshOrder->payment_status instanceof BackedEnum
                ? (string) $freshOrder->payment_status->value
                : (string) $freshOrder->payment_status;

            if ($currentOrderPaymentStatus === PaymentStatus::Unpaid->value) {
                $freshOrder->payment_status = PaymentStatus::Cancelled;
                $freshOrder->save();

                $order->refresh();
            }
        });
    }

    /**
     * Đối soát giao dịch thanh toán COD đã thu tiền (`paid` -> `reconciliation_status = reconciled`).
     *
     * Quy tắc bất biến:
     * - Chỉ cho phép đối soát khi giao dịch thanh toán đã được xác nhận `paid`.
     * - Bất biến lũy đẳng: nếu đã ở trạng thái `reconciled`, trả về bản ghi hiện tại mà không ghi trùng `AuditLog`.
     * - Ghi nhật ký kiểm toán (`cod_reconciled`) trong cùng giao dịch CSDL.
     *
     * @throws DomainInvariantException
     */
    public function reconcileCodPayment(Order $order, User $actor, ?string $note = null): Payment
    {
        $cleanNote = $note !== null ? trim($note) : '';
        $cleanNote = $cleanNote !== '' ? Str::limit($cleanNote, 500, '') : null;

        return DB::transaction(function () use ($order, $actor, $cleanNote): Payment {
            $freshOrder = Order::query()->find($order->id);
            if ($freshOrder === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy đơn hàng cần đối soát COD.',
                    'payment.order_not_found',
                    404,
                );
            }

            $payment = Payment::query()
                ->where('order_id', $freshOrder->id)
                ->where('method', PaymentMethod::Cod->value)
                ->latest('id')
                ->first();

            if ($payment === null) {
                throw new DomainInvariantException(
                    'Không tìm thấy giao dịch thanh toán COD của đơn hàng này.',
                    'payment.not_found',
                    422,
                );
            }

            if ($payment->status !== PaymentStatus::Paid) {
                throw new DomainInvariantException(
                    'Chỉ có thể đối soát COD khi giao dịch đã được xác nhận đã thanh toán (paid).',
                    'payment.reconcile_requires_paid',
                    422,
                );
            }

            if ((string) ($payment->reconciliation_status ?? '') === 'reconciled') {
                return $payment;
            }

            $oldReconciliationStatus = $payment->reconciliation_status ?? 'pending';
            $now = now();

            $payment->reconciliation_status = 'reconciled';
            $payment->reconciled_by = (int) $actor->id;
            $payment->reconciled_at = $now;

            if ($cleanNote !== null) {
                $existingNotes = trim((string) ($payment->notes ?? ''));
                $payment->notes = $existingNotes !== ''
                    ? Str::limit($existingNotes.' | Đối soát: '.$cleanNote, 500, '')
                    : 'Đối soát: '.$cleanNote;
            }

            $payment->save();

            if (Schema::hasTable('audit_logs')) {
                $action = AuditAction::tryFrom('cod_reconciled') ?? AuditAction::PaymentStatusChanged;

                AuditLog::query()->create([
                    'actor_id' => $actor->id,
                    'target_user_id' => $freshOrder->user_id,
                    'branch_id' => $freshOrder->fulfillment_branch_id ?? $freshOrder->pickup_branch_id,
                    'action' => $action,
                    'subject_type' => Order::class,
                    'subject_id' => $freshOrder->id,
                    'old_values' => [
                        'order_code' => $freshOrder->order_code,
                        'payment_code' => $payment->payment_code,
                        'reconciliation_status' => $oldReconciliationStatus,
                    ],
                    'new_values' => [
                        'order_code' => $freshOrder->order_code,
                        'payment_code' => $payment->payment_code,
                        'reconciliation_status' => 'reconciled',
                        'paid_amount_vnd' => (int) $payment->paid_amount_vnd,
                        'reconciled_by' => $actor->id,
                    ],
                    'reason' => $cleanNote ?? 'Đối soát hoàn tất giao dịch thu hộ COD.',
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent() ? Str::limit((string) request()->userAgent(), 255, '') : null,
                    'occurred_at' => $now,
                ]);
            }

            return $payment->refresh();
        });
    }

    /**
     * Sinh mã giao dịch thanh toán duy nhất theo định dạng `PAY-YYYYMMDD-XXXXXX`.
     */
    private function generateUniquePaymentCode(): string
    {
        $datePrefix = now('Asia/Ho_Chi_Minh')->format('Ymd');

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suffix = Str::upper(Str::random(6));
            $code = sprintf('PAY-%s-%s', $datePrefix, $suffix);

            if (! Payment::query()->where('payment_code', $code)->exists()) {
                return $code;
            }
        }

        return sprintf('PAY-%s-%s', $datePrefix, Str::upper(substr(str_replace('-', '', (string) Str::uuid()), 0, 6)));
    }
}
