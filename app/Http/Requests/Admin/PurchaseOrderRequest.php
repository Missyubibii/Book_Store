<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu lập Đơn đặt mua hàng về Kho trung tâm.
 */
class PurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Supplier::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'warehouse_branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'expected_delivery_date' => ['nullable', 'date'],
            'submit_immediately' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'items.*.ordered_quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_cost_vnd' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'supplier_id.required' => 'Vui lòng chọn nhà cung cấp.',
            'supplier_id.exists' => 'Nhà cung cấp được chọn không tồn tại.',
            'warehouse_branch_id.exists' => 'Kho tiếp nhận không tồn tại.',
            'expected_delivery_date.date' => 'Ngày giao hàng dự kiến không hợp lệ.',
            'items.required' => 'Vui lòng thêm ít nhất một dòng sản phẩm sách in.',
            'items.min' => 'Đơn đặt mua phải có ít nhất một dòng sản phẩm.',
            'items.*.book_edition_id.required' => 'Vui lòng chọn phiên bản sách cho từng dòng.',
            'items.*.book_edition_id.exists' => 'Phiên bản sách không tồn tại.',
            'items.*.ordered_quantity.required' => 'Vui lòng nhập số lượng đặt mua.',
            'items.*.ordered_quantity.integer' => 'Số lượng đặt mua phải là số nguyên.',
            'items.*.ordered_quantity.min' => 'Số lượng đặt mua phải lớn hơn 0.',
            'items.*.unit_cost_vnd.required' => 'Vui lòng nhập đơn giá nhập (VNĐ).',
            'items.*.unit_cost_vnd.integer' => 'Đơn giá nhập phải là số nguyên VNĐ.',
            'items.*.unit_cost_vnd.min' => 'Đơn giá nhập không được âm.',
        ];
    }
}
