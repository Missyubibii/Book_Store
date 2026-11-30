<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cập nhật báo giá và số lượng khai báo của Nhà cung cấp.
 */
class SupplierOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'supplier_sku' => ['nullable', 'string', 'max:100'],
            'quoted_unit_cost_vnd' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'declared_available_qty' => ['required', 'integer', 'min:0', 'max:1000000'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'book_edition_id.required' => 'Vui lòng chọn phiên bản sách.',
            'book_edition_id.exists' => 'Phiên bản sách được chọn không tồn tại.',
            'quoted_unit_cost_vnd.required' => 'Vui lòng nhập đơn giá nhập báo giá (VNĐ).',
            'quoted_unit_cost_vnd.integer' => 'Đơn giá nhập phải là số nguyên VNĐ.',
            'quoted_unit_cost_vnd.min' => 'Đơn giá nhập không được âm.',
            'declared_available_qty.required' => 'Vui lòng nhập số lượng sẵn có khai báo của nhà cung cấp.',
            'declared_available_qty.integer' => 'Số lượng khai báo phải là số nguyên.',
            'declared_available_qty.min' => 'Số lượng khai báo không được âm.',
            'lead_time_days.integer' => 'Thời gian giao hàng dự kiến phải là số nguyên ngày.',
            'lead_time_days.min' => 'Thời gian giao hàng dự kiến không được âm.',
            'notes.max' => 'Ghi chú không được vượt quá 500 ký tự.',
        ];
    }
}
