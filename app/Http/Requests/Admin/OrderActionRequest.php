<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cho các hành động vận hành đơn hàng và xác nhận thu tiền COD trong khu vực quản trị.
 *
 * Luồng xử lý:
 * POST /quan-tri/don-hang/{order}/... -> OrderActionRequest -> Admin\OrderController -> OrderService
 */
class OrderActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if ($user === null) {
            return false;
        }

        $order = $this->route('order');

        return $order instanceof Order
            ? $user->can('manage', $order)
            : $user->can('manage', Order::class);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'note' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
            'collection_reference' => ['nullable', 'string', 'max:120'],
            'collected_amount_vnd' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'note.string' => 'Ghi chú xử lý phải là chuỗi văn bản hợp lệ.',
            'note.max' => 'Ghi chú xử lý không được vượt quá 500 ký tự.',
            'reason.string' => 'Lý do xử lý phải là chuỗi văn bản hợp lệ.',
            'reason.max' => 'Lý do xử lý không được vượt quá 500 ký tự.',
            'collection_reference.string' => 'Mã biên nhận thu hộ COD phải là chuỗi văn bản hợp lệ.',
            'collection_reference.max' => 'Mã biên nhận thu hộ COD không được vượt quá 120 ký tự.',
            'collected_amount_vnd.integer' => 'Số tiền đã thu phải là số nguyên VNĐ hợp lệ.',
            'collected_amount_vnd.min' => 'Số tiền đã thu không được nhỏ hơn 0 ₫.',
        ];
    }
}
