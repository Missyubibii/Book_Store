<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BookFormat;
use App\Support\Formatters;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dòng sản phẩm bất biến trong đơn hàng (`order_items`).
 *
 * Lưu ảnh chụp tiêu đề sách, tên phiên bản, định dạng, SKU, ISBN, ảnh bìa và đơn giá VNĐ nguyên
 * tại thời điểm đặt hàng để lịch sử đơn hàng không bị biến dạng khi danh mục sách thay đổi.
 */
class OrderItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'order_id',
        'book_id',
        'book_edition_id',
        'book_title_snapshot',
        'edition_label_snapshot',
        'format_snapshot',
        'sku_snapshot',
        'isbn_snapshot',
        'cover_path_snapshot',
        'unit_price_vnd',
        'quantity',
        'discount_vnd',
        'line_total_vnd',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price_vnd' => 'integer',
            'quantity' => 'integer',
            'discount_vnd' => 'integer',
            'line_total_vnd' => 'integer',
        ];
    }

    /**
     * Đơn hàng sở hữu dòng sản phẩm này.
     *
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * Tác phẩm gốc (có thể null nếu tác phẩm bị xóa khỏi danh mục về sau).
     *
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * Phiên bản bán hàng gốc (có thể null nếu phiên bản bị xóa khỏi danh mục về sau).
     *
     * @return BelongsTo<BookEdition, $this>
     */
    public function edition(): BelongsTo
    {
        return $this->belongsTo(BookEdition::class, 'book_edition_id');
    }

    public function isPrinted(): bool
    {
        return $this->format_snapshot === BookFormat::Printed->value;
    }

    public function isEbook(): bool
    {
        return $this->format_snapshot === BookFormat::Ebook->value;
    }

    public function formatLabel(): string
    {
        $enum = BookFormat::tryFrom((string) $this->format_snapshot);

        return $enum !== null ? $enum->label() : (string) $this->format_snapshot;
    }

    public function formattedUnitPrice(): string
    {
        return Formatters::formatVnd((int) $this->unit_price_vnd);
    }

    public function formattedLineTotal(): string
    {
        return Formatters::formatVnd((int) $this->line_total_vnd);
    }

    /**
     * URL ảnh bìa an toàn từ tác phẩm hiện có hoặc ảnh chụp đường dẫn.
     */
    public function coverUrl(): ?string
    {
        if ($this->relationLoaded('book') && $this->book !== null) {
            return $this->book->coverUrl();
        }

        if ($this->book_id !== null && $this->cover_path_snapshot !== null && $this->cover_path_snapshot !== '') {
            return route('storefront.books.cover', ['book' => $this->book_id], false);
        }

        return null;
    }
}
