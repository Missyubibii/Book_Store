<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu thao tác sách thành viên trong bộ sưu tập (thêm sách hoặc sắp xếp lại thứ tự).
 */
class ManageCollectionItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', Book::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->routeIs('admin.collections.items.reorder')) {
            return [
                'ordered_book_ids' => ['required', 'array', 'min:1'],
                'ordered_book_ids.*' => ['integer', 'exists:books,id'],
            ];
        }

        return [
            'book_id' => ['required', 'integer', 'exists:books,id'],
            'rationale' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'book_id' => 'tác phẩm sách',
            'rationale' => 'ghi chú tuyển chọn',
            'ordered_book_ids' => 'danh sách thứ tự sách',
        ];
    }
}
