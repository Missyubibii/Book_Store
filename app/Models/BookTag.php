<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Mô hình Thẻ mô tả / Thể loại phụ dùng chung (`book_tags`) tách biệt khỏi cây Danh mục cha-con.
 *
 * Quy tắc nghiệp vụ:
 * - Một thẻ mô tả (ví dụ: Tình cảm, Tâm lý, Phiêu lưu, Lịch sử...) được tái sử dụng cho nhiều danh mục và nhiều tác phẩm.
 * - Quan hệ nhiều-nhiều với `Book` (`book_tag`) và với `BookCategory` (`book_category_tag`).
 */
class BookTag extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'is_active',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    /**
     * Danh sách tác phẩm được gắn thẻ mô tả này.
     */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_tag', 'book_tag_id', 'book_id');
    }

    /**
     * Danh sách danh mục (thường là danh mục con) được ánh xạ với thẻ mô tả này.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(BookCategory::class, 'book_category_tag', 'book_tag_id', 'book_category_id');
    }

    /**
     * Phạm vi lọc các thẻ đang kích hoạt.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
