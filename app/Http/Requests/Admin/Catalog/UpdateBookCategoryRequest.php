<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\BookCategory;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu cập nhật thể loại sách.
 */
class UpdateBookCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', BookCategory::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'parent_id' => ['nullable', 'integer', 'exists:book_categories,id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'tên thể loại',
            'parent_id' => 'thể loại cha',
            'description' => 'mô tả thể loại',
            'sort_order' => 'thứ tự hiển thị',
            'is_active' => 'trạng thái hiển thị',
        ];
    }
}
