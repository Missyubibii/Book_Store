<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Mô hình hình ảnh sản phẩm sách (`book_images`) phục vụ thư viện ảnh đa góc (bìa trước, bìa sau, trang mẫu).
 *
 * Quy tắc toàn vẹn:
 * - Đường dẫn lưu tương đối trên đĩa `public` (`books/covers/...` hoặc `books/gallery/...`).
 * - Chống nhân bản ảnh giả lập bằng ràng buộc duy nhất `(book_id, content_hash)` (SHA-256 nội dung tệp thật).
 */
class BookImage extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'book_id',
        'book_edition_id',
        'image_path',
        'role',
        'alt_text',
        'mime_type',
        'width',
        'height',
        'size_bytes',
        'content_hash',
        'source_provider',
        'source_url',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'size_bytes' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Tác phẩm sở hữu hình ảnh này.
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * Phiên bản sách gắn với hình ảnh (nếu có).
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class, 'book_edition_id');
    }

    /**
     * URL hiển thị công khai di động của hình ảnh (phục vụ qua route Laravel độc lập với `APP_URL`).
     */
    public function url(): string
    {
        if ($this->exists && $this->id !== null && $this->book_id !== null) {
            return route('storefront.books.image', ['book' => $this->book_id, 'image' => $this->id], false);
        }

        return '/storage/'.ltrim(str_replace('\\', '/', $this->image_path), '/');
    }
}
