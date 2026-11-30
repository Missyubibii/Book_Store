<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu lập Phiếu nhập kho từ Đơn đặt mua hàng.
 */
class GoodsReceiptRequest extends FormRequest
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
            'idempotency_key' => ['nullable', 'string', 'max:64'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Vui lòng nhập số lượng thực nhận cho các sản phẩm.',
            'items.min' => 'Vui lòng nhập số lượng thực nhận cho ít nhất một sản phẩm.',
            'items.*.integer' => 'Số lượng thực nhận phải là số nguyên không âm.',
            'items.*.min' => 'Số lượng thực nhận không được âm.',
            'idempotency_key.max' => 'Khóa chống trùng lặp không được vượt quá 64 ký tự.',
            'notes.max' => 'Ghi chú phiếu nhập kho không được vượt quá 1000 ký tự.',
        ];
    }
}
