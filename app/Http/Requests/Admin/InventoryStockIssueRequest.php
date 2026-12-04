<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu cho thao tác Xuất kho khác (phi thương mại) cho một phiên bản sách in.
 *
 * Luồng xử lý:
 * POST /quan-tri/kho-hang/{edition}/xuat-kho (`admin.inventory.issue`)
 * -> InventoryStockIssueRequest -> Admin\InventoryController::issue -> OrderInventoryService::issueStock
 */
class InventoryStockIssueRequest extends FormRequest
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
        $purpose = is_string($this->input('purpose')) ? trim($this->input('purpose')) : 'damaged';
        $recipient = is_string($this->input('recipient')) ? trim($this->input('recipient')) : $this->input('recipient');
        $referenceCode = is_string($this->input('reference_code')) ? trim($this->input('reference_code')) : $this->input('reference_code');
        $idempotencyKey = is_string($this->input('idempotency_key'))
            ? trim($this->input('idempotency_key'))
            : $this->input('idempotency_key');

        $rawBranchId = $this->input('branch_id');
        if ($rawBranchId === '' || $rawBranchId === 'all' || $rawBranchId === 'unallocated') {
            $rawBranchId = null;
        }

        $this->merge([
            'branch_id' => $rawBranchId,
            'purpose' => $purpose === '' ? 'damaged' : $purpose,
            'recipient' => $recipient === '' ? null : $recipient,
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
            'purpose' => ['required', 'string', Rule::in(['damaged', 'gift', 'internal_use'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'recipient' => ['nullable', 'required_if:purpose,gift', 'required_if:purpose,internal_use', 'string', 'max:150'],
            'reference_code' => ['nullable', 'required_if:purpose,damaged', 'string', 'max:80'],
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
            'branch_id.required' => 'Vui lòng chọn kho xuất cụ thể (không thể xuất kho ở chế độ Tất cả địa điểm).',
            'branch_id.integer' => 'Kho xuất không hợp lệ.',
            'branch_id.exists' => 'Kho xuất được chọn không tồn tại trong hệ thống.',
            'purpose.required' => 'Vui lòng chọn mục đích xuất kho phi thương mại.',
            'purpose.in' => 'Mục đích xuất kho không hợp lệ. Xuất bán hoặc điều chuyển vui lòng sử dụng luồng Đơn hàng / Điều chuyển kho.',
            'quantity.required' => 'Vui lòng nhập số lượng cần xuất kho.',
            'quantity.integer' => 'Số lượng xuất kho phải là số nguyên hợp lệ.',
            'quantity.min' => 'Số lượng xuất kho phải lớn hơn hoặc bằng 1 cuốn.',
            'quantity.max' => 'Số lượng xuất kho mỗi lần không được vượt quá 100.000 cuốn.',
            'recipient.required_if' => 'Vui lòng nhập người, bộ phận hoặc đơn vị tiếp nhận cho mục đích biếu tặng / sử dụng nội bộ.',
            'recipient.max' => 'Thông tin đơn vị tiếp nhận không được vượt quá 150 ký tự.',
            'reference_code.required_if' => 'Vui lòng nhập mã biên bản / chứng từ xác nhận khi xuất xử lý sách hỏng.',
            'reference_code.max' => 'Mã biên bản / chứng từ không được vượt quá 80 ký tự.',
            'reason.required' => 'Vui lòng nhập lý do xuất kho.',
            'reason.max' => 'Lý do xuất kho không được vượt quá 255 ký tự.',
            'notes.max' => 'Ghi chú bổ sung không được vượt quá 500 ký tự.',
            'idempotency_key.max' => 'Mã chống gửi trùng không được vượt quá 64 ký tự.',
        ];
    }
}
