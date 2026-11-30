<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cho thao tác nhập kho thủ công một phiên bản sách in.
 *
 * Luồng xử lý:
 * POST /quan-tri/kho-hang/{edition}/nhap-kho (`admin.inventory.receive`)
 * -> InventoryStockReceiptRequest -> Admin\InventoryController::receive -> OrderInventoryService::receiveStock
 */
class InventoryStockReceiptRequest extends FormRequest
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
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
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
            'quantity.required' => 'Vui lòng nhập số lượng cần nhập kho.',
            'quantity.integer' => 'Số lượng nhập kho phải là số nguyên hợp lệ.',
            'quantity.min' => 'Số lượng nhập kho phải lớn hơn hoặc bằng 1 cuốn.',
            'quantity.max' => 'Số lượng nhập kho mỗi lần không được vượt quá 100.000 cuốn.',
            'reason.required' => 'Vui lòng nhập lý do nhập kho.',
            'reason.string' => 'Lý do nhập kho phải là chuỗi văn bản hợp lệ.',
            'reason.max' => 'Lý do nhập kho không được vượt quá 255 ký tự.',
            'notes.string' => 'Ghi chú bổ sung phải là chuỗi văn bản hợp lệ.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.string' => 'Mã chống gửi trùng không hợp lệ.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
