<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cho thao tác nhập kho hàng loạt nhiều phiên bản sách in trong một giao dịch nguyên tử.
 *
 * Luồng xử lý:
 * POST /quan-tri/kho-hang/nhap-hang-loat (`admin.inventory.bulk-receive`)
 * -> BulkInventoryReceiptRequest -> Admin\InventoryController::bulkReceive -> OrderInventoryService::bulkReceiveStock
 */
class BulkInventoryReceiptRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1'],
            'items.*.book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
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
            'items.required' => 'Vui lòng chọn ít nhất một phiên bản sách in để nhập kho hàng loạt.',
            'items.array' => 'Danh sách phiên bản nhập kho không hợp lệ.',
            'items.min' => 'Vui lòng chọn ít nhất một phiên bản sách in để nhập kho hàng loạt.',
            'items.*.book_edition_id.required' => 'Vui lòng chọn phiên bản sách in cho từng dòng nhập kho.',
            'items.*.book_edition_id.integer' => 'Mã phiên bản sách in không hợp lệ.',
            'items.*.book_edition_id.exists' => 'Phiên bản sách in được chọn không tồn tại trong hệ thống.',
            'items.*.quantity.required' => 'Vui lòng nhập số lượng nhập kho cho từng phiên bản.',
            'items.*.quantity.integer' => 'Số lượng nhập kho phải là số nguyên hợp lệ.',
            'items.*.quantity.min' => 'Số lượng nhập kho của mỗi phiên bản phải lớn hơn hoặc bằng 1 cuốn.',
            'items.*.quantity.max' => 'Số lượng nhập kho của mỗi phiên bản không được vượt quá 100.000 cuốn.',
            'reason.required' => 'Vui lòng nhập lý do chung cho đợt nhập kho hàng loạt.',
            'reason.string' => 'Lý do nhập kho phải là chuỗi văn bản hợp lệ.',
            'reason.max' => 'Lý do nhập kho không được vượt quá 255 ký tự.',
            'notes.string' => 'Ghi chú bổ sung phải là chuỗi văn bản hợp lệ.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.string' => 'Mã chống gửi trùng không hợp lệ.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
