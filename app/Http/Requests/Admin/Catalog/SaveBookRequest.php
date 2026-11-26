<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\BookStatus;
use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu tạo mới hoặc cập nhật tác phẩm sách.
 */
class SaveBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ability = $this->isMethod('POST') ? 'create' : 'update';

        return $this->user()?->can($ability, Book::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'publisher_id' => ['nullable', 'integer', 'exists:publishers,id'],
            'publication_year' => ['nullable', 'integer', 'min:1900', 'max:'.((int) date('Y') + 2)],
            'language_code' => ['nullable', 'string', 'max:10'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'description' => ['nullable', 'string', 'max:10000'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:3072'],
            'status' => ['nullable', Rule::in(BookStatus::values())],
            'is_featured' => ['nullable', 'boolean'],
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer', 'exists:book_categories,id'],
            'author_ids' => ['required', 'array', 'min:1'],
            'author_ids.*' => ['integer', 'exists:authors,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'exists:book_tags,id'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'tên tác phẩm',
            'subtitle' => 'phụ đề',
            'publisher_id' => 'nhà xuất bản',
            'publication_year' => 'năm xuất bản',
            'language_code' => 'mã ngôn ngữ',
            'summary' => 'tóm tắt ngắn',
            'description' => 'mô tả chi tiết',
            'cover' => 'ảnh bìa sách',
            'status' => 'trạng thái phát hành',
            'category_ids' => 'thể loại sách',
            'author_ids' => 'tác giả',
        ];
    }
}
