<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu cho thao tác Nhập kho bổ sung hàng loạt nhiều phiên bản sách in vào một kho cụ thể.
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
        $sourceType = is_string($this->input('source_type')) ? trim($this->input('source_type')) : 'opening_balance';
        $referenceCode = is_string($this->input('reference_code')) ? trim($this->input('reference_code')) : $this->input('reference_code');
        $idempotencyKey = is_string($this->input('idempotency_key'))
            ? trim($this->input('idempotency_key'))
            : $this->input('idempotency_key');

        $rawBranchId = $this->input('branch_id');
        if ($rawBranchId === '' || $rawBranchId === 'all' || $rawBranchId === 'unallocated') {
            $rawBranchId = null;
        }

        $items = $this->input('items');
        if (is_array($items)) {
            $items = array_map(static function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }
                $costMode = isset($item['cost_mode']) && is_string($item['cost_mode']) && trim($item['cost_mode']) !== ''
                    ? trim($item['cost_mode'])
                    : 'unknown';
                $rawCost = $item['unit_cost_vnd'] ?? null;
                if ($costMode !== 'known' || $rawCost === '' || $rawCost === null) {
                    $rawCost = null;
                }

                return array_merge($item, [
                    'cost_mode' => $costMode,
                    'unit_cost_vnd' => $rawCost,
                ]);
            }, $items);
        }

        $this->merge([
            'branch_id' => $rawBranchId,
            'source_type' => $sourceType === '' ? 'opening_balance' : $sourceType,
            'reference_code' => $referenceCode === '' ? null : $referenceCode,
            'items' => $items,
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
            'reference_code' => ['nullable', 'string', 'max:80'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.cost_mode' => ['required', 'string', Rule::in(['known', 'unknown'])],
            'items.*.unit_cost_vnd' => ['nullable', 'required_if:items.*.cost_mode,known', 'integer', 'min:0', 'max:100000000'],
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
            'branch_id.required' => 'Vui lòng chọn kho tiếp nhận cụ thể cho đợt nhập kho bổ sung hàng loạt.',
            'branch_id.integer' => 'Kho tiếp nhận không hợp lệ.',
            'branch_id.exists' => 'Kho tiếp nhận được chọn không tồn tại trong hệ thống.',
            'source_type.required' => 'Vui lòng chọn nguồn nhập kho bổ sung.',
            'source_type.in' => 'Nguồn nhập kho bổ sung không hợp lệ.',
            'reference_code.max' => 'Mã chứng từ tham chiếu không được vượt quá 80 ký tự.',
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
            'items.*.unit_cost_vnd.required_if' => 'Vui lòng nhập đơn giá vốn (VNĐ) cho các dòng đã chọn Đã xác định giá vốn.',
            'items.*.unit_cost_vnd.integer' => 'Đơn giá vốn phải là số nguyên VNĐ hợp lệ.',
            'items.*.unit_cost_vnd.min' => 'Đơn giá vốn không được nhỏ hơn 0 VNĐ.',
            'reason.required' => 'Vui lòng nhập lý do chung cho đợt nhập kho hàng loạt.',
            'reason.max' => 'Lý do nhập kho không được vượt quá 255 ký tự.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
