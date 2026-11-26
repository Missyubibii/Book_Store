<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\Author;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực dữ liệu tạo mới hoặc cập nhật tác giả.
 */
class SaveAuthorRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ability = $this->isMethod('POST') ? 'create' : 'update';

        return $this->user()?->can($ability, Author::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'bio' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'tên tác giả',
            'nationality' => 'quốc tịch',
            'bio' => 'tiểu sử tác giả',
        ];
    }
}
