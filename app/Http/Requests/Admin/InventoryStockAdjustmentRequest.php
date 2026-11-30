<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cho thao tác điều chỉnh số lượng tồn kho mục tiêu sau kiểm kê.
 *
 * Luồng xử lý:
 * POST /quan-tri/kho-hang/{edition}/dieu-chinh (`admin.inventory.adjust`)
 * -> InventoryStockAdjustmentRequest -> Admin\InventoryController::adjust -> OrderInventoryService::adjustStock
 */
class InventoryStockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $auth = app(AuthorizationService::class);

        return $auth->isEffectiveSuperAdmin($this->user())
            || ($auth->accessibleCommerceBranchIds($this->user()) !== []);
    }

    protected function prepareForValidation(): void
    {
        $reason = is_string($this->input('reason')) ? trim($this->input('reason')) : $this->input('reason');
        $notes = is_string($this->input('notes')) ? trim($this->input('notes')) : $this->input('notes');
        $idempotencyKey = is_string($this->input('idempotency_key'))
            ? trim($this->input('idempotency_key'))
            : $this->input('idempotency_key');

        $this->merge([
            'reason' => $reason,
            'notes' => $notes === '' ? null : $notes,
            'idempotency_key' => $idempotencyKey === '' ? null : $idempotencyKey,
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'target_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_quantity.required' => 'Vui lòng nhập số lượng tồn kho mục tiêu.',
            'target_quantity.integer' => 'Số lượng tồn kho mục tiêu phải là số nguyên hợp lệ.',
            'target_quantity.min' => 'Số lượng tồn kho mục tiêu không được nhỏ hơn 0.',
            'target_quantity.max' => 'Số lượng tồn kho mục tiêu không được vượt quá 1.000.000 cuốn.',
            'reason.required' => 'Vui lòng nhập lý do điều chỉnh tồn kho.',
            'reason.string' => 'Lý do điều chỉnh tồn kho phải là chuỗi văn bản hợp lệ.',
            'reason.max' => 'Lý do điều chỉnh tồn kho không được vượt quá 255 ký tự.',
            'notes.string' => 'Ghi chú bổ sung phải là chuỗi văn bản hợp lệ.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.string' => 'Mã chống gửi trùng không hợp lệ.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
