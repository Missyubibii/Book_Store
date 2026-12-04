<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu cho thao tác Nhập kho bổ sung (ngoài luồng mua hàng nhà cung cấp) cho một phiên bản sách in.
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
        $referenceCode = is_string($this->input('reference_code')) ? trim($this->input('reference_code')) : $this->input('reference_code');
        $sourceType = is_string($this->input('source_type')) ? trim($this->input('source_type')) : 'opening_balance';
        $costMode = is_string($this->input('cost_mode')) ? trim($this->input('cost_mode')) : 'unknown';
        $idempotencyKey = is_string($this->input('idempotency_key'))
            ? trim($this->input('idempotency_key'))
            : $this->input('idempotency_key');

        $rawBranchId = $this->input('branch_id');
        if ($rawBranchId === '' || $rawBranchId === 'all' || $rawBranchId === 'unallocated') {
            $rawBranchId = null;
        }

        $rawUnitCost = $this->input('unit_cost_vnd');
        if ($costMode !== 'known' || $rawUnitCost === '' || $rawUnitCost === null) {
            $rawUnitCost = null;
        }

        $this->merge([
            'branch_id' => $rawBranchId,
            'source_type' => $sourceType === '' ? 'opening_balance' : $sourceType,
            'cost_mode' => $costMode === '' ? 'unknown' : $costMode,
            'unit_cost_vnd' => $rawUnitCost,
            'reference_code' => $referenceCode === '' ? null : $referenceCode,
            'reason' => $reason,
            'notes' => $notes === '' ? null : $notes,
            'idempotency_key' => $idempotencyKey === '' ? null : $idempotencyKey,
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $requiresBranch = Schema::hasTable('inventory_lots') && Schema::hasTable('branches');

        return [
            'branch_id' => $requiresBranch
                ? ['required', 'integer', 'exists:branches,id']
                : ['nullable', 'integer'],
            'source_type' => ['required', 'string', Rule::in(['opening_balance', 'gift'])],
            'cost_mode' => ['required', 'string', Rule::in(['known', 'unknown'])],
            'unit_cost_vnd' => ['nullable', 'required_if:cost_mode,known', 'integer', 'min:0', 'max:100000000'],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reference_code' => ['nullable', 'string', 'max:80'],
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
            'branch_id.required' => 'Vui lòng chọn kho tiếp nhận cụ thể (không thể nhập kho ở chế độ Tất cả địa điểm).',
            'branch_id.integer' => 'Kho tiếp nhận không hợp lệ.',
            'branch_id.exists' => 'Kho tiếp nhận được chọn không tồn tại trong hệ thống.',
            'source_type.required' => 'Vui lòng chọn nguồn nhập kho bổ sung.',
            'source_type.in' => 'Nguồn nhập kho bổ sung không hợp lệ. Mua hàng NCC vui lòng lập Đơn đặt mua hàng.',
            'cost_mode.required' => 'Vui lòng chọn chế độ giá vốn nhập kho.',
            'cost_mode.in' => 'Chế độ giá vốn không hợp lệ.',
            'unit_cost_vnd.required_if' => 'Vui lòng nhập đơn giá vốn (VNĐ) khi chọn Đã xác định giá vốn.',
            'unit_cost_vnd.integer' => 'Đơn giá vốn phải là số nguyên VNĐ hợp lệ.',
            'unit_cost_vnd.min' => 'Đơn giá vốn không được nhỏ hơn 0 VNĐ.',
            'quantity.required' => 'Vui lòng nhập số lượng cần nhập kho.',
            'quantity.integer' => 'Số lượng nhập kho phải là số nguyên hợp lệ.',
            'quantity.min' => 'Số lượng nhập kho phải lớn hơn hoặc bằng 1 cuốn.',
            'quantity.max' => 'Số lượng nhập kho mỗi lần không được vượt quá 100.000 cuốn.',
            'reference_code.max' => 'Mã chứng từ tham chiếu không được vượt quá 80 ký tự.',
            'reason.required' => 'Vui lòng nhập lý do nhập kho bổ sung.',
            'reason.max' => 'Lý do nhập kho không được vượt quá 255 ký tự.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
