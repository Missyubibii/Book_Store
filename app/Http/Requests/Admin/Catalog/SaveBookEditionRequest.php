<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Catalog;

use App\Enums\BookFormat;
use App\Enums\EditionStatus;
use App\Models\Book;
use App\Models\BookEdition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực dữ liệu tạo mới hoặc cập nhật phiên bản sách (Sách in / eBook).
 */
class SaveBookEditionRequest extends FormRequest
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
        /** @var BookEdition|null $edition */
        $edition = $this->route('edition');
        $ignoreId = $edition?->id;

        return [
            'format' => ['required', Rule::in(BookFormat::values())],
            'edition_label' => ['required', 'string', 'max:120'],
            'sku' => [
                'nullable',
                'string',
                'max:64',
                'regex:/^[A-Za-z0-9\-_]+$/',
                Rule::unique('book_editions', 'sku')->ignore($ignoreId),
            ],
            'isbn' => [
                'nullable',
                'string',
                'max:32',
                'regex:/^[0-9Xx\-]+$/',
                Rule::unique('book_editions', 'isbn')->ignore($ignoreId),
            ],
            'price_vnd' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'compare_at_price_vnd' => ['nullable', 'integer', 'min:0', 'max:1000000000', 'gte:price_vnd'],
            'page_count' => ['nullable', 'integer', 'min:1', 'max:20000'],
            'weight_grams' => ['nullable', 'integer', 'min:1', 'max:50000'],
            'dimensions' => ['nullable', 'string', 'max:80'],
            'cover_type' => ['nullable', 'string', 'max:60'],
            'ebook_file_format' => ['nullable', 'string', Rule::in(['PDF', 'EPUB'])],
            'preview_file' => ['nullable', 'file', 'mimes:pdf', 'max:10240'],
            'full_content_file' => ['nullable', 'file', 'mimes:pdf,epub', 'max:51200'],
            'status' => ['required', Rule::in(EditionStatus::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'format' => 'định dạng sách',
            'edition_label' => 'tên phiên bản',
            'sku' => 'mã SKU',
            'isbn' => 'mã ISBN',
            'price_vnd' => 'giá bán (VNĐ)',
            'compare_at_price_vnd' => 'giá gốc so sánh (VNĐ)',
            'page_count' => 'số trang',
            'weight_grams' => 'khối lượng (gram)',
            'dimensions' => 'kích thước',
            'cover_type' => 'loại bìa',
            'ebook_file_format' => 'định dạng tệp eBook',
            'preview_file' => 'tệp đọc thử (PDF)',
            'full_content_file' => 'tệp nội dung đầy đủ eBook',
            'status' => 'trạng thái kinh doanh',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'sku.regex' => 'Mã SKU chỉ được chứa chữ cái, chữ số, dấu gạch ngang (-) và gạch dưới (_).',
            'isbn.regex' => 'Mã ISBN chỉ được chứa chữ số, dấu gạch ngang (-) hoặc ký tự X.',
            'compare_at_price_vnd.gte' => 'Giá gốc so sánh phải lớn hơn hoặc bằng giá bán thực tế.',
        ];
    }
}
