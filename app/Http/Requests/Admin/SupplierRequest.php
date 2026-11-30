<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\SupplierStatus;
use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu tạo mới và cập nhật hồ sơ Nhà cung cấp.
 */
class SupplierRequest extends FormRequest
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
        /** @var Supplier|null $supplier */
        $supplier = $this->route('supplier');

        return [
            'code' => [
                'nullable',
                'string',
                'max:32',
                Rule::unique('suppliers', 'code')->ignore($supplier?->id),
            ],
            'name' => ['required', 'string', 'max:180'],
            'status' => ['nullable', 'string', Rule::in(SupplierStatus::values())],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'tax_code' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.unique' => 'Mã nhà cung cấp này đã tồn tại trong hệ thống.',
            'code.max' => 'Mã nhà cung cấp không được vượt quá 32 ký tự.',
            'name.required' => 'Vui lòng nhập tên nhà cung cấp.',
            'name.max' => 'Tên nhà cung cấp không được vượt quá 180 ký tự.',
            'status.in' => 'Trạng thái nhà cung cấp không hợp lệ.',
            'contact_email.email' => 'Địa chỉ email liên hệ không đúng định dạng.',
            'contact_phone.max' => 'Số điện thoại liên hệ không được vượt quá 30 ký tự.',
            'tax_code.max' => 'Mã số thuế không được vượt quá 40 ký tự.',
            'address.max' => 'Địa chỉ không được vượt quá 500 ký tự.',
        ];
    }
}
