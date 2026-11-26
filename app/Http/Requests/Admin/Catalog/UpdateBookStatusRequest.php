<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\BookStatus;
use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực yêu cầu chuyển trạng thái phát hành của tác phẩm sách.
 */
class UpdateBookStatusRequest extends FormRequest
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
        return [
            'status' => ['required', Rule::in(BookStatus::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'status' => 'trạng thái phát hành',
        ];
    }
}
