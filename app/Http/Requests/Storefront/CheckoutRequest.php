<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use App\Enums\BranchStatus;
use App\Enums\BranchType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu biểu mẫu đặt hàng (Checkout) của khách hàng trên hiệu sách công khai.
 *
 * Luồng xử lý:
 * POST /thanh-toan (`storefront.checkout.store`) -> CheckoutRequest -> Storefront\CheckoutController::store
 */
class CheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $phone = is_string($this->input('recipient_phone'))
            ? preg_replace('/[\s.\-]+/', '', trim($this->input('recipient_phone')))
            : $this->input('recipient_phone');

        $this->merge([
            'recipient_name' => is_string($this->input('recipient_name')) ? trim($this->input('recipient_name')) : $this->input('recipient_name'),
            'recipient_phone' => $phone,
            'shipping_address' => is_string($this->input('shipping_address')) ? trim($this->input('shipping_address')) : $this->input('shipping_address'),
            'delivery_note' => is_string($this->input('delivery_note')) ? trim($this->input('delivery_note')) : $this->input('delivery_note'),
            'idempotency_key' => is_string($this->input('idempotency_key')) ? trim($this->input('idempotency_key')) : $this->input('idempotency_key'),
            'payment_method' => is_string($this->input('payment_method')) ? trim($this->input('payment_method')) : 'cod',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'recipient_name' => ['required', 'string', 'max:120'],
            'recipient_phone' => ['required', 'string', 'regex:/^(0|\+84)[0-9]{8,10}$/'],
            'fulfillment_method' => ['required', 'string', Rule::in(['standard_delivery', 'branch_pickup'])],
            'pickup_branch_id' => [
                'nullable',
                'required_if:fulfillment_method,branch_pickup',
                'integer',
                Rule::exists('branches', 'id')
                    ->where('type', BranchType::RetailBranch->value)
                    ->where('status', BranchStatus::Active->value),
            ],
            'shipping_address' => ['nullable', 'required_if:fulfillment_method,standard_delivery', 'string', 'max:500'],
            'delivery_note' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['required', 'string', 'in:cod'],
            'selected_edition_ids' => ['nullable', 'array'],
            'selected_edition_ids.*' => ['integer', 'min:1'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'recipient_name.required' => 'Vui lòng nhập họ và tên người nhận.',
            'recipient_name.max' => 'Họ và tên người nhận không được vượt quá 120 ký tự.',
            'recipient_phone.required' => 'Vui lòng nhập số điện thoại liên hệ nhận hàng.',
            'recipient_phone.regex' => 'Số điện thoại không đúng định dạng Việt Nam (ví dụ: 0912345678 hoặc +84912345678).',
            'fulfillment_method.required' => 'Vui lòng chọn hình thức nhận hàng.',
            'fulfillment_method.in' => 'Hình thức nhận hàng không hợp lệ.',
            'pickup_branch_id.required_if' => 'Vui lòng chọn chi nhánh Book_Store để nhận sách trực tiếp.',
            'pickup_branch_id.exists' => 'Chi nhánh nhận sách đã chọn không tồn tại hoặc hiện không hoạt động.',
            'shipping_address.required_if' => 'Vui lòng nhập địa chỉ giao hàng chi tiết.',
            'shipping_address.max' => 'Địa chỉ giao hàng không được vượt quá 500 ký tự.',
            'delivery_note.max' => 'Ghi chú giao hàng không được vượt quá 500 ký tự.',
            'payment_method.required' => 'Vui lòng chọn phương thức thanh toán.',
            'payment_method.in' => 'Hiện tại hệ thống chỉ hỗ trợ thanh toán khi nhận hàng (COD).',
            'selected_edition_ids.array' => 'Danh sách phiên bản sách chọn mua không hợp lệ.',
            'selected_edition_ids.*.integer' => 'Mã phiên bản sách chọn mua phải là số nguyên hợp lệ.',
            'idempotency_key.required' => 'Thiếu mã chống gửi trùng đơn hàng. Vui lòng tải lại trang và thử lại.',
            'idempotency_key.max' => 'Mã chống gửi trùng đơn hàng không hợp lệ.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'recipient_name' => 'họ và tên người nhận',
            'recipient_phone' => 'số điện thoại người nhận',
            'fulfillment_method' => 'hình thức nhận hàng',
            'pickup_branch_id' => 'chi nhánh nhận hàng',
            'shipping_address' => 'địa chỉ giao hàng',
            'delivery_note' => 'ghi chú giao hàng',
            'payment_method' => 'phương thức thanh toán',
            'selected_edition_ids' => 'sản phẩm chọn mua',
            'idempotency_key' => 'mã xác thực chống trùng đơn',
        ];
    }
}
