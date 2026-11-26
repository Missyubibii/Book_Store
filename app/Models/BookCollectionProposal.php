<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollectionProposalStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Đề xuất cập nhật danh sách sách cho một bộ sưu tập (`book_collection_proposals`).
 *
 * Quy tắc nghiệp vụ:
 * - Được tạo khi làm mới bộ sưu tập đang phát hành có chính sách `manual_review` hoặc khi chạy đề xuất AI.
 * - Mọi đề xuất luôn ở trạng thái `pending` và bắt buộc qua bước quản trị viên phê duyệt trước khi áp dụng.
 */
class BookCollectionProposal extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'book_collection_id',
        'status',
        'source',
        'proposed_title',
        'proposed_description',
        'proposed_theme',
        'proposed_book_ids',
        'proposed_items_meta',
        'ai_model',
        'rationale',
        'proposed_by',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CollectionProposalStatus::class,
            'proposed_book_ids' => 'array',
            'proposed_items_meta' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Bộ sưu tập nhận đề xuất.
     *
     * @return BelongsTo<BookCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(BookCollection::class, 'book_collection_id');
    }

    /**
     * Quản trị viên đã khởi tạo đề xuất.
     *
     * @return BelongsTo<User, $this>
     */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /**
     * Quản trị viên đã phê duyệt hoặc từ chối đề xuất.
     *
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Kiểm tra đề xuất có đang chờ phê duyệt hay không.
     */
    public function isPending(): bool
    {
        return $this->status === CollectionProposalStatus::Pending;
    }
}
