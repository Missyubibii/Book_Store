<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực yêu cầu cập nhật số lượng của một dòng phiên bản sách trong giỏ hàng (`PATCH /gio-hang/cap-nhat/{edition}`).
 */
class UpdateCartItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'quantity' => 'số lượng',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantity.required' => 'Vui lòng nhập số lượng cần cập nhật.',
            'quantity.integer' => 'Số lượng sách phải là số nguyên dương.',
            'quantity.min' => 'Số lượng tối thiểu là 1 cuốn.',
            'quantity.max' => 'Số lượng tối đa cho mỗi phiên bản là 99 cuốn.',
        ];
    }
}
