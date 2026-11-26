<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\BookTag;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu tạo mới thẻ mô tả dùng chung (`book_tags`) từ biểu mẫu quản trị hoặc thêm nhanh.
 */
class SaveBookTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', BookTag::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer', 'exists:book_categories,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'tên thẻ mô tả',
            'description' => 'mô tả thẻ',
            'category_ids' => 'thể loại liên kết',
            'category_ids.*' => 'thể loại liên kết',
        ];
    }
}
