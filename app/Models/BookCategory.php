<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Thể loại sách hỗ trợ phân cấp cha-con và liên kết nhiều-nhiều với tác phẩm.
 */
class BookCategory extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'parent_id',
        'description',
        'is_active',
        'sort_order',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Thể loại cha trực tiếp (nếu có).
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * Danh sách thể loại con trực tiếp sắp xếp theo thứ tự hiển thị.
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Danh sách tác phẩm thuộc thể loại này (quan hệ nhiều-nhiều).
     */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_category', 'book_category_id', 'book_id');
    }

    /**
     * Danh sách thẻ mô tả / thể loại phụ dùng chung được ánh xạ cho danh mục này.
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(BookTag::class, 'book_category_tag', 'book_category_id', 'book_tag_id')
            ->orderBy('name');
    }

    /**
     * Phạm vi truy vấn các thể loại đang kích hoạt hiển thị.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
