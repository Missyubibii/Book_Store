<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực yêu cầu thêm một phiên bản sách (`BookEdition`) vào giỏ hàng (`POST /gio-hang/them`).
 */
class AddCartItemRequest extends FormRequest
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
            'book_edition_id' => ['required', 'integer', 'exists:book_editions,id'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'book_edition_id' => 'phiên bản sách',
            'quantity' => 'số lượng',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'book_edition_id.required' => 'Vui lòng chọn phiên bản sách cần thêm vào giỏ hàng.',
            'book_edition_id.exists' => 'Phiên bản sách được chọn không tồn tại.',
            'quantity.integer' => 'Số lượng sách phải là số nguyên dương.',
            'quantity.min' => 'Số lượng đặt tối thiểu là 1 cuốn.',
            'quantity.max' => 'Số lượng đặt tối đa cho mỗi phiên bản trong một lần là 99 cuốn.',
        ];
    }
}
