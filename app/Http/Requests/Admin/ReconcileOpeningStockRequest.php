<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu phân bổ lô tồn kho đầu kỳ chưa gán vị trí (`opening_balance_unallocated`)
 * vào Kho trung tâm hoặc Chi nhánh bán lẻ thực tế.
 *
 * Luồng xử lý:
 * POST /quan-tri/kho-hang/phan-bo-dau-ky/{lot} (`admin.inventory.reconcile-opening`)
 * -> ReconcileOpeningStockRequest -> Admin\InventoryController::reconcileOpening
 * -> WarehouseInventoryService::reconcileUnallocatedLot
 */
class ReconcileOpeningStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        $auth = app(AuthorizationService::class);

        return $auth->isEffectiveSuperAdmin($this->user())
            || $auth->canAccessCentralWarehouse($this->user());
    }

    protected function prepareForValidation(): void
    {
        $reason = is_string($this->input('reason')) ? trim($this->input('reason')) : $this->input('reason');
        $idempotencyKey = is_string($this->input('idempotency_key'))
            ? trim($this->input('idempotency_key'))
            : $this->input('idempotency_key');

        $this->merge([
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey === '' ? null : $idempotencyKey,
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'target_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['required', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_branch_id.required' => 'Vui lòng chọn Kho trung tâm hoặc Chi nhánh nhận phân bổ.',
            'target_branch_id.exists' => 'Kho hoặc chi nhánh nhận phân bổ không tồn tại.',
            'quantity.required' => 'Vui lòng nhập số lượng cần phân bổ.',
            'quantity.integer' => 'Số lượng phân bổ phải là số nguyên dương.',
            'quantity.min' => 'Số lượng phân bổ tối thiểu là 1 cuốn.',
            'quantity.max' => 'Số lượng phân bổ không được vượt quá 1.000.000 cuốn.',
            'reason.required' => 'Vui lòng nhập lý do phân bổ tồn kho đầu kỳ.',
            'reason.max' => 'Lý do phân bổ không được vượt quá 255 ký tự.',
        ];
    }
}
