<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Mô hình Tác giả gắn với một hoặc nhiều tác phẩm sách (quan hệ nhiều-nhiều).
 */
class Author extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'slug',
        'nationality',
        'bio',
    ];

    /**
     * Danh sách tác phẩm của tác giả này.
     */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'author_book', 'author_id', 'book_id')
            ->withPivot('sort_order');
    }
}
