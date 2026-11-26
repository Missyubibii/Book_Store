<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Xác thực tham số thu thập dữ liệu sách xem trước (dry-run manifest) từ giao diện quản trị.
 */
class CollectCatalogManifestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Book::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'limit' => ['required', 'integer', 'min:1', 'max:50'],
            'enable_gemini' => ['nullable', 'boolean'],
            'custom_query' => ['nullable', 'string', 'max:150'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'limit' => 'số lượng sách mục tiêu',
            'enable_gemini' => 'làm giàu dữ liệu bằng Gemini',
            'custom_query' => 'từ khóa tìm kiếm tùy chỉnh',
        ];
    }
}
