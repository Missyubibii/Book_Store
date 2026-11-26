<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\Publisher;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu tạo mới hoặc cập nhật nhà xuất bản.
 */
class SavePublisherRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ability = $this->isMethod('POST') ? 'create' : 'update';

        return $this->user()?->can($ability, Publisher::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'website' => ['nullable', 'url', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'tên nhà xuất bản',
            'website' => 'trang web',
            'address' => 'địa chỉ',
            'description' => 'mô tả nhà xuất bản',
        ];
    }
}
