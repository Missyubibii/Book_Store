<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Mô hình Tác phẩm sách (Book Work) trong danh mục sản phẩm Book_Store.
 *
 * Quy tắc nghiệp vụ:
 * - Một tác phẩm có thể sở hữu nhiều phiên bản bán hàng (sách in và eBook) thông qua `editions()`.
 * - Thể loại và tác giả sử dụng quan hệ nhiều-nhiều.
 */
class Book extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'slug',
        'subtitle',
        'original_title',
        'translators',
        'publisher_id',
        'publication_year',
        'publication_date',
        'language_code',
        'country_code',
        'age_group',
        'target_audience',
        'summary',
        'description',
        'cover_path',
        'status',
        'is_featured',
        'source_provider',
        'source_identifier',
        'import_metadata',
        'created_by',
        'updated_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'publication_year' => 'integer',
            'status' => BookStatus::class,
            'is_featured' => 'boolean',
            'import_metadata' => 'array',
        ];
    }

    /**
     * Nhà xuất bản của tác phẩm.
     */
    public function publisher(): BelongsTo
    {
        return $this->belongsTo(Publisher::class);
    }

    /**
     * Danh sách thể loại gắn với tác phẩm (quan hệ nhiều-nhiều).
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(BookCategory::class, 'book_category', 'book_id', 'book_category_id')
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * Danh sách thẻ mô tả dùng chung gắn với tác phẩm (quan hệ nhiều-nhiều).
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(BookTag::class, 'book_tag', 'book_id', 'book_tag_id')
            ->orderBy('name');
    }

    /**
     * Danh sách tác giả gắn với tác phẩm theo thứ tự hiển thị.
     */
    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(Author::class, 'author_book', 'book_id', 'author_id')
            ->withPivot('sort_order')
            ->orderBy('author_book.sort_order')
            ->orderBy('authors.name');
    }

    /**
     * Tất cả phiên bản bán hàng (sách in và eBook) của tác phẩm.
     */
    public function editions(): HasMany
    {
        return $this->hasMany(BookEdition::class)->orderBy('format')->orderBy('price_vnd');
    }

    /**
     * Thư viện hình ảnh xác thực của tác phẩm (bìa trước, bìa sau, ảnh trang mẫu).
     */
    public function images(): HasMany
    {
        return $this->hasMany(BookImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Các phiên bản đang mở bán (`status = active`) phục vụ hiển thị cho khách hàng.
     */
    public function activeEditions(): HasMany
    {
        return $this->hasMany(BookEdition::class)
            ->where('status', EditionStatus::Active->value)
            ->orderBy('format')
            ->orderBy('price_vnd');
    }

    /**
     * Người tạo hồ sơ tác phẩm.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Người cập nhật hồ sơ tác phẩm gần nhất.
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Phạm vi lọc các tác phẩm đã phát hành công khai.
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', BookStatus::Published->value);
    }

    /**
     * URL hiển thị công khai di động của ảnh bìa tác phẩm (độc lập với `APP_URL` và symlink Windows).
     */
    public function coverUrl(): ?string
    {
        if ($this->cover_path === null || $this->cover_path === '') {
            return null;
        }

        if ($this->exists && $this->id !== null) {
            return route('storefront.books.cover', ['book' => $this->id], false);
        }

        return '/storage/'.ltrim(str_replace('\\', '/', $this->cover_path), '/');
    }

    /**
     * Giá thấp nhất (VNĐ nguyên) trong các phiên bản đang mở bán, phục vụ hiển thị nhanh trên thẻ sách.
     */
    public function lowestActivePriceVnd(): ?int
    {
        $editions = $this->relationLoaded('activeEditions')
            ? $this->activeEditions
            : ($this->relationLoaded('editions')
                ? $this->editions->where('status', EditionStatus::Active)
                : $this->activeEditions()->get());

        $min = $editions->min('price_vnd');

        return $min !== null ? (int) $min : null;
    }
}
