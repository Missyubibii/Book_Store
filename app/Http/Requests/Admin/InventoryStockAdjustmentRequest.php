<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu cho thao tác Điều chỉnh kiểm kê theo kho cụ thể cho một phiên bản sách in.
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
        $referenceCode = is_string($this->input('reference_code')) ? trim($this->input('reference_code')) : $this->input('reference_code');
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
            'target_quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'cost_mode' => ['nullable', 'string', Rule::in(['known', 'unknown'])],
            'unit_cost_vnd' => ['nullable', 'required_if:cost_mode,known', 'integer', 'min:0', 'max:100000000'],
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
            'branch_id.required' => 'Vui lòng chọn kho kiểm kê cụ thể (không thể điều chỉnh ở chế độ Tất cả địa điểm).',
            'branch_id.integer' => 'Kho kiểm kê không hợp lệ.',
            'branch_id.exists' => 'Kho kiểm kê được chọn không tồn tại trong hệ thống.',
            'target_quantity.required' => 'Vui lòng nhập số lượng kiểm kê thực tế.',
            'target_quantity.integer' => 'Số lượng kiểm kê thực tế phải là số nguyên hợp lệ.',
            'target_quantity.min' => 'Số lượng kiểm kê thực tế không được nhỏ hơn 0.',
            'target_quantity.max' => 'Số lượng kiểm kê thực tế không được vượt quá 1.000.000 cuốn.',
            'unit_cost_vnd.required_if' => 'Vui lòng nhập đơn giá vốn (VNĐ) khi chọn Đã xác định giá vốn cho phần kiểm kê thừa.',
            'unit_cost_vnd.integer' => 'Đơn giá vốn phải là số nguyên VNĐ hợp lệ.',
            'unit_cost_vnd.min' => 'Đơn giá vốn không được nhỏ hơn 0 VNĐ.',
            'reference_code.max' => 'Mã biên bản kiểm kê không được vượt quá 80 ký tự.',
            'reason.required' => 'Vui lòng nhập lý do chênh lệch kiểm kê.',
            'reason.max' => 'Lý do điều chỉnh không được vượt quá 255 ký tự.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
