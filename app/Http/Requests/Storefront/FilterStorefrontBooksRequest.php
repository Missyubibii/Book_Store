<?php

declare(strict_types=1);

namespace App\Http\Requests\Storefront;

use App\Enums\BookFormat;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Xác thực bộ lọc tìm kiếm, phân loại, ngôn ngữ, khoảng giá và sắp xếp trên danh mục sách công khai (`GET /sach`).
 */
class FilterStorefrontBooksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:150'],
            'tu-khoa' => ['nullable', 'string', 'max:150'],
            'the_loai' => ['nullable', 'string', 'max:120'],
            'dinh_dang' => ['nullable', 'string', Rule::in(BookFormat::values())],
            'ngon_ngu' => ['nullable', 'string', Rule::in(['vi', 'en', 'other'])],
            'gia_tu' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'gia_den' => ['nullable', 'integer', 'min:0', 'max:100000000', 'gte:gia_tu'],
            'sap_xep' => ['nullable', 'string', Rule::in(['moi_nhat', 'gia_thap', 'gia_cao', 'ten_az', 'nam_xb'])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'search' => 'từ khóa tìm kiếm',
            'tu-khoa' => 'từ khóa tìm kiếm',
            'the_loai' => 'thể loại sách',
            'dinh_dang' => 'định dạng sách',
            'ngon_ngu' => 'ngôn ngữ',
            'gia_tu' => 'giá tối thiểu',
            'gia_den' => 'giá tối đa',
            'sap_xep' => 'tiêu chí sắp xếp',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'gia_tu.integer' => 'Giá tối thiểu phải là số nguyên VNĐ hợp lệ.',
            'gia_tu.min' => 'Giá tối thiểu không được nhỏ hơn 0 ₫.',
            'gia_den.integer' => 'Giá tối đa phải là số nguyên VNĐ hợp lệ.',
            'gia_den.min' => 'Giá tối đa không được nhỏ hơn 0 ₫.',
            'gia_den.gte' => 'Giá tối đa phải lớn hơn hoặc bằng giá tối thiểu.',
        ];
    }
}
