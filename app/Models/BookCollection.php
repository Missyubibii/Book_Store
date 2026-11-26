<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\CollectionPlacement;
use App\Enums\CollectionProposalStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Mô hình Bộ sưu tập sách (Book Collection) dùng chung cho khu vực quản trị và cửa hàng công khai.
 *
 * Quy tắc nghiệp vụ:
 * - Hỗ trợ 3 hình thức tuyển chọn: thủ công (`manual`), theo quy tắc (`rule_based`) và đề xuất AI (`ai_proposed`).
 * - Chỉ các bộ sưu tập ở trạng thái `published` mới xuất hiện trên trang chủ, danh mục, chi tiết sách hoặc trang tác giả/NXB.
 * - Các sách bị đánh dấu `is_excluded = true` bị loại trừ khỏi hiển thị công khai và không bị khôi phục tự động khi làm mới quy tắc.
 */
class BookCollection extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'title',
        'slug',
        'description',
        'type',
        'status',
        'placement',
        'display_priority',
        'max_items',
        'rule_config',
        'refresh_policy',
        'generation_status',
        'generation_source',
        'last_refreshed_at',
        'created_by',
        'updated_by',
        'approved_by',
        'approved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CollectionType::class,
            'status' => CollectionStatus::class,
            'placement' => CollectionPlacement::class,
            'display_priority' => 'integer',
            'max_items' => 'integer',
            'rule_config' => 'array',
            'last_refreshed_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * Phạm vi lọc các bộ sưu tập đang phát hành công khai.
     */
    public function scopePublishedPublic(Builder $query): Builder
    {
        return $query->where('status', CollectionStatus::Published->value);
    }

    /**
     * Phạm vi lọc các bộ sưu tập phù hợp với một vị trí hiển thị (bao gồm `all`).
     */
    public function scopeForPlacement(Builder $query, CollectionPlacement $placement): Builder
    {
        if ($placement === CollectionPlacement::All) {
            return $query;
        }

        return $query->whereIn('placement', [$placement->value, CollectionPlacement::All->value]);
    }

    /**
     * Toàn bộ sách thành viên trong bộ sưu tập (bao gồm cả sách bị loại trừ phục vụ rà soát quản trị).
     *
     * @return HasMany<BookCollectionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(BookCollectionItem::class)
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Các sách thành viên hợp lệ đang hiển thị (không bị loại trừ), ưu tiên sách được ghim.
     *
     * @return HasMany<BookCollectionItem, $this>
     */
    public function visibleItems(): HasMany
    {
        return $this->hasMany(BookCollectionItem::class)
            ->where('is_excluded', false)
            ->orderByDesc('is_pinned')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Danh sách tác phẩm sách thuộc bộ sưu tập thông qua bảng trung gian `book_collection_items`.
     *
     * @return BelongsToMany<Book, $this>
     */
    public function books(): BelongsToMany
    {
        return $this->belongsToMany(Book::class, 'book_collection_items', 'book_collection_id', 'book_id')
            ->withPivot(['id', 'sort_order', 'is_pinned', 'is_excluded', 'added_by', 'source', 'rationale'])
            ->withTimestamps()
            ->orderByDesc('book_collection_items.is_pinned')
            ->orderBy('book_collection_items.sort_order')
            ->orderBy('book_collection_items.id');
    }

    /**
     * Lịch sử các đề xuất cập nhật bộ sưu tập từ bộ quy tắc hoặc AI.
     *
     * @return HasMany<BookCollectionProposal, $this>
     */
    public function proposals(): HasMany
    {
        return $this->hasMany(BookCollectionProposal::class)->latest('id');
    }

    /**
     * Các đề xuất đang chờ quản trị viên phê duyệt.
     *
     * @return HasMany<BookCollectionProposal, $this>
     */
    public function pendingProposals(): HasMany
    {
        return $this->hasMany(BookCollectionProposal::class)
            ->where('status', CollectionProposalStatus::Pending->value)
            ->latest('id');
    }

    /**
     * Người tạo bộ sưu tập.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Người cập nhật bộ sưu tập gần nhất.
     *
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Người phê duyệt phát hành bộ sưu tập.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Kiểm tra bộ sưu tập có đang ở trạng thái phát hành công khai hay không.
     */
    public function isPublished(): bool
    {
        return $this->status === CollectionStatus::Published;
    }

    /**
     * Nhãn thân thiện cho độc giả trên giao diện cửa hàng (không lộ thuật ngữ kỹ thuật nội bộ).
     */
    public function consumerBadgeLabel(): string
    {
        return match ($this->type) {
            CollectionType::Manual => 'Tuyển chọn bởi Book_Store',
            CollectionType::RuleBased => 'Cập nhật theo chủ đề',
            CollectionType::AiProposed => 'Gợi ý tuyển chọn biên tập',
        };
    }
}
