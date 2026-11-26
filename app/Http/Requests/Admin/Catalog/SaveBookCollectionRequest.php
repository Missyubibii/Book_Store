<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\CollectionPlacement;
use App\Enums\CollectionStatus;
use App\Enums\CollectionType;
use App\Models\Book;
use App\Services\Catalog\BookCollectionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu tạo mới hoặc cập nhật Bộ sưu tập sách trong khu vực quản trị.
 */
class SaveBookCollectionRequest extends FormRequest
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
        $collection = $this->route('collection');
        $ignoreId = is_object($collection) && isset($collection->id) ? (int) $collection->id : null;

        return [
            'title' => ['required', 'string', 'max:200'],
            'slug' => [
                'nullable',
                'string',
                'max:220',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('book_collections', 'slug')->ignore($ignoreId),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', 'string', Rule::in(CollectionType::values())],
            'status' => ['nullable', 'string', Rule::in(CollectionStatus::values())],
            'placement' => ['required', 'string', Rule::in(CollectionPlacement::values())],
            'display_priority' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'max_items' => ['nullable', 'integer', 'min:1', 'max:50'],
            'refresh_policy' => ['nullable', 'string', Rule::in(['manual_review'])],
            'rule_config' => ['nullable', 'array'],
            'rule_config.preset' => ['nullable', 'string', Rule::in(array_keys(BookCollectionService::rulePresetLabels()))],
            'rule_config.language' => ['nullable', 'string', Rule::in(['vi', 'en'])],
            'rule_config.category_ids' => ['nullable', 'array'],
            'rule_config.category_ids.*' => ['integer', 'exists:book_categories,id'],
            'rule_config.tag_ids' => ['nullable', 'array'],
            'rule_config.tag_ids.*' => ['integer', 'exists:book_tags,id'],
            'rule_config.featured_only' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'tên bộ sưu tập',
            'slug' => 'đường dẫn tĩnh (slug)',
            'description' => 'mô tả bộ sưu tập',
            'type' => 'loại bộ sưu tập',
            'status' => 'trạng thái hiển thị',
            'placement' => 'vị trí hiển thị',
            'display_priority' => 'độ ưu tiên hiển thị',
            'max_items' => 'số sách hiển thị tối đa',
            'refresh_policy' => 'chính sách làm mới',
            'rule_config.preset' => 'quy tắc tuyển chọn',
            'rule_config.language' => 'ngôn ngữ lọc',
            'rule_config.category_ids' => 'thể loại lọc',
            'rule_config.tag_ids' => 'thẻ lọc',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.regex' => 'Đường dẫn tĩnh chỉ được chứa chữ thường không dấu, chữ số và dấu gạch ngang.',
            'slug.unique' => 'Đường dẫn tĩnh này đã được sử dụng cho một bộ sưu tập khác.',
        ];
    }
}
