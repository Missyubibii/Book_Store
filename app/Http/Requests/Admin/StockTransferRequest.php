<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu tạo phiếu điều chuyển tồn kho nội bộ (1 chặng qua Kho trung tâm hoặc 2 chặng giữa 2 chi nhánh bán lẻ).
 *
 * Luồng xử lý:
 * POST /quan-tri/dieu-chuyen-kho (`admin.transfers.store`) hoặc POST /quan-tri/dieu-chuyen-kho/lien-chi-nhanh (`admin.transfers.store-branch-to-branch`)
 * -> StockTransferRequest -> Admin\WarehouseTransferController -> WarehouseInventoryService
 */
class StockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        $auth = app(AuthorizationService::class);

        return $auth->isEffectiveSuperAdmin($this->user())
            || ($auth->accessibleCommerceBranchIds($this->user()) !== []);
    }

    protected function prepareForValidation(): void
    {
        $notes = is_string($this->input('notes')) ? trim($this->input('notes')) : $this->input('notes');
        $rawItems = $this->input('items');

        if (is_array($rawItems)) {
            $filtered = [];
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $editionId = $item['book_edition_id'] ?? null;
                $quantity = $item['quantity'] ?? null;
                if (($editionId === null || $editionId === '') && ($quantity === null || $quantity === '')) {
                    continue;
                }
                $filtered[] = [
                    'book_edition_id' => $editionId,
                    'quantity' => $quantity,
                ];
            }
            $this->merge(['items' => $filtered]);
        }

        $this->merge([
            'notes' => $notes === '' ? null : $notes,
            'linked_order_id' => $this->input('linked_order_id') === '' ? null : $this->input('linked_order_id'),
        ]);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'source_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'destination_branch_id' => ['required', 'integer', 'exists:branches,id', 'different:source_branch_id'],
            'linked_order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.book_edition_id' => ['required', 'integer', 'distinct', 'exists:book_editions,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'source_branch_id.required' => 'Vui lòng chọn kho / chi nhánh xuất hàng.',
            'source_branch_id.exists' => 'Kho / chi nhánh xuất hàng không tồn tại.',
            'destination_branch_id.required' => 'Vui lòng chọn kho / chi nhánh nhận hàng.',
            'destination_branch_id.exists' => 'Kho / chi nhánh nhận hàng không tồn tại.',
            'destination_branch_id.different' => 'Kho nhận phải khác kho xuất.',
            'linked_order_id.exists' => 'Đơn hàng liên kết không tồn tại.',
            'notes.max' => 'Ghi chú điều chuyển không được vượt quá 1.000 ký tự.',
            'items.required' => 'Vui lòng chọn ít nhất một phiên bản sách in để điều chuyển.',
            'items.min' => 'Vui lòng chọn ít nhất một phiên bản sách in để điều chuyển.',
            'items.*.book_edition_id.required' => 'Vui lòng chọn phiên bản sách in cho từng dòng.',
            'items.*.book_edition_id.distinct' => 'Mỗi phiên bản sách in chỉ được xuất hiện một lần trong phiếu điều chuyển.',
            'items.*.book_edition_id.exists' => 'Phiên bản sách in không tồn tại.',
            'items.*.quantity.required' => 'Vui lòng nhập số lượng điều chuyển.',
            'items.*.quantity.integer' => 'Số lượng điều chuyển phải là số nguyên dương.',
            'items.*.quantity.min' => 'Số lượng điều chuyển tối thiểu là 1 cuốn.',
            'items.*.quantity.max' => 'Số lượng điều chuyển tối đa mỗi dòng là 100.000 cuốn.',
        ];
    }
}
