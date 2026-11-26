<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Bản ghi thành viên sách thuộc một bộ sưu tập (`book_collection_items`).
 *
 * Quy tắc nghiệp vụ:
 * - `is_pinned = true`: sách được ghim đầu danh sách và luôn được bảo toàn khi làm mới theo quy tắc.
 * - `is_excluded = true`: sách bị loại trừ khỏi bộ sưu tập và không bao giờ bị khôi phục tự động khi làm mới.
 */
class BookCollectionItem extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'book_collection_id',
        'book_id',
        'sort_order',
        'is_pinned',
        'is_excluded',
        'added_by',
        'source',
        'rationale',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'is_pinned' => 'boolean',
            'is_excluded' => 'boolean',
        ];
    }

    /**
     * Bộ sưu tập chủ quản.
     *
     * @return BelongsTo<BookCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(BookCollection::class, 'book_collection_id');
    }

    /**
     * Tác phẩm sách thành viên.
     *
     * @return BelongsTo<Book, $this>
     */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /**
     * Tài khoản quản trị đã thêm sách vào bộ sưu tập.
     *
     * @return BelongsTo<User, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
