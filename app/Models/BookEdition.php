<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BookFormat;
use App\Enums\EditionStatus;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Mô hình Phiên bản bán hàng của một tác phẩm sách (Sách in hoặc eBook).
 *
 * Quy tắc bất biến:
 * - Giá bán (`price_vnd`, `compare_at_price_vnd`) luôn là số nguyên VNĐ.
 * - `preview_file_path` thuộc nội dung đọc thử công khai (đĩa `public`), tách biệt hoàn toàn với
 *   `full_content_path` (nội dung đầy đủ eBook, chỉ lưu đĩa riêng tư `local` và tuyệt đối không trả URL công khai).
 */
class BookEdition extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'book_id',
        'format',
        'edition_label',
        'sku',
        'isbn',
        'isbn_10',
        'price_vnd',
        'compare_at_price_vnd',
        'reference_price_vnd',
        'price_source',
        'price_verification_status',
        'price_observed_at',
        'page_count',
        'weight_grams',
        'dimensions',
        'cover_type',
        'ebook_file_format',
        'preview_file_path',
        'full_content_path',
        'status',
        'stock_quantity',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'full_content_path',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => BookFormat::class,
            'status' => EditionStatus::class,
            'price_vnd' => 'integer',
            'compare_at_price_vnd' => 'integer',
            'reference_price_vnd' => 'integer',
            'price_observed_at' => 'datetime',
            'page_count' => 'integer',
            'weight_grams' => 'integer',
            'stock_quantity' => 'integer',
        ];
    }

    /**
     * Tác phẩm sở hữu phiên bản này.
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * Kiểm tra phiên bản có phải định dạng eBook hay không.
     */
    public function isEbook(): bool
    {
        return $this->format === BookFormat::Ebook;
    }

    /**
     * Kiểm tra phiên bản có phải định dạng sách in hay không.
     */
    public function isPrinted(): bool
    {
        return $this->format === BookFormat::Printed;
    }

    /**
     * Định dạng giá bán theo chuẩn tiền tệ VNĐ (`150.000 ₫`).
     */
    public function formattedPrice(): string
    {
        return Formatters::formatVnd($this->price_vnd);
    }

    /**
     * Định dạng giá bìa / giá gốc so sánh (nếu có và lớn hơn giá bán).
     */
    public function formattedCompareAtPrice(): ?string
    {
        if ($this->compare_at_price_vnd === null || $this->compare_at_price_vnd <= $this->price_vnd) {
            return null;
        }

        return Formatters::formatVnd($this->compare_at_price_vnd);
    }

    /**
     * URL công khai di động cho tệp đọc thử (preview), phục vụ qua Laravel controller độc lập với `APP_URL`.
     * Tách biệt hoàn toàn khỏi tệp đầy đủ eBook (`full_content_path` trên đĩa riêng tư `local`).
     */
    public function previewUrl(): ?string
    {
        if ($this->preview_file_path === null || $this->preview_file_path === '') {
            return null;
        }

        $book = $this->relationLoaded('book') ? $this->book : $this->book()->first(['id', 'slug']);
        if ($book !== null && $book->slug !== '') {
            return route('storefront.books.preview', ['book' => $book->slug, 'edition' => $this->id], false);
        }

        return '/storage/'.ltrim(str_replace('\\', '/', $this->preview_file_path), '/');
    }
}
