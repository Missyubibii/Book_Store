<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\AuditAction;
use App\Enums\BookStatus;
use App\Enums\CollectionPlacement;
use App\Enums\CollectionProposalStatus;
use App\Enums\CollectionStatus;
use App\Enums\CollectionType;
use App\Enums\EditionStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\AuditLog;
use App\Models\Author;
use App\Models\Book;
use App\Models\BookCollection;
use App\Models\BookCollectionItem;
use App\Models\BookCollectionProposal;
use App\Models\Publisher;
use App\Models\User;
use App\Support\UnicodeText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Dịch vụ nghiệp vụ thống nhất cho Bộ sưu tập sách (thủ công, theo quy tắc và đề xuất AI).
 *
 * Luồng xử lý:
 * BookCollectionController / Storefront Controllers -> BookCollectionService
 * -> BookCollection / BookCollectionItem / BookCollectionProposal / AuditLog -> SQLite
 *
 * Quy tắc bất biến:
 * - Mọi thao tác ghi dữ liệu thành công đều ghi ĐÚNG 1 bản ghi `AuditLog` (append-only, không chứa bí mật)
 *   bên trong cùng `DB::transaction`; khi rollback tuyệt đối không để lại bản ghi kiểm toán giả.
 * - KHÔNG làm mới tự động khi tạo/phát hành sách mới, khi khởi động ứng dụng hay khi tải trang.
 * - Mọi thao tác "Làm mới bộ sưu tập" theo quy tắc luôn tạo một `BookCollectionProposal` ở trạng thái chờ duyệt
 *   (`pending`) để quản trị viên đối chiếu thêm mới, gỡ bỏ, thay đổi thứ tự trước khi nhấn "Phê duyệt & Áp dụng";
 *   tuyệt đối không ghi đè âm thầm danh sách sách đã được phê duyệt.
 * - Khi làm mới và khi phê duyệt: luôn bảo toàn sách được ghim (`is_pinned = true`) và
 *   KHÔNG BAO GIỜ khôi phục sách đã bị loại trừ (`is_excluded = true`).
 * - Quy tắc `bestsellers` trả về rỗng trung thực (chưa có dữ liệu đơn hàng hoàn tất); quy tắc
 *   `personalized` trung thực chuyển về tuyển chọn theo chủ đề danh mục, không giả lập cá nhân hóa hành vi.
 */
class BookCollectionService
{
    /**
     * Danh sách loại quy tắc hợp lệ hỗ trợ trong cấu hình `rule_config.preset`.
     *
     * @return array<string, string>
     */
    public static function rulePresetLabels(): array
    {
        return [
            'new_arrivals' => 'Sách mới cập nhật',
            'recently_published' => 'Xuất bản gần đây',
            'featured_only' => 'Sách nổi bật biên tập',
            'topic' => 'Tuyển chọn theo thể loại / thẻ / ngôn ngữ',
            'bestsellers' => 'Sách bán chạy (chờ dữ liệu đơn hàng)',
            'personalized' => 'Gợi ý theo chủ đề danh mục (chưa cá nhân hóa hành vi)',
        ];
    }

    /**
     * Truy vấn danh sách bộ sưu tập trong khu vực quản trị có tìm kiếm, lọc và phân trang.
     *
     * @param  array{search?: string, type?: string, status?: string, placement?: string}  $filters
     */
    public function paginateAdminCollections(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = BookCollection::query()
            ->with(['creator', 'approver'])
            ->withCount(['visibleItems', 'pendingProposals'])
            ->orderBy('display_priority')
            ->latest('updated_at');

        $search = UnicodeText::normalizeString((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(static function (Builder $q) use ($term): void {
                $q->where('title', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhere('description', 'like', $term);
            });
        }

        $type = trim((string) ($filters['type'] ?? ''));
        if ($type !== '' && in_array($type, CollectionType::values(), true)) {
            $query->where('type', $type);
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, CollectionStatus::values(), true)) {
            $query->where('status', $status);
        }

        $placement = trim((string) ($filters['placement'] ?? ''));
        if ($placement !== '' && in_array($placement, CollectionPlacement::values(), true)) {
            $query->where('placement', $placement);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * Thống kê tổng quan bộ sưu tập cho các thẻ KPI quản trị.
     *
     * @return array{total: int, published: int, draft_or_review: int, pending_proposals: int}
     */
    public function summaryMetrics(): array
    {
        if (! Schema::hasTable('book_collections')) {
            return [
                'total' => 0,
                'published' => 0,
                'draft_or_review' => 0,
                'pending_proposals' => 0,
            ];
        }

        return [
            'total' => BookCollection::query()->count(),
            'published' => BookCollection::query()
                ->where('status', CollectionStatus::Published->value)
                ->count(),
            'draft_or_review' => BookCollection::query()
                ->whereIn('status', [CollectionStatus::Draft->value, CollectionStatus::PendingReview->value])
                ->count(),
            'pending_proposals' => Schema::hasTable('book_collection_proposals')
                ? BookCollectionProposal::query()
                    ->where('status', CollectionProposalStatus::Pending->value)
                    ->count()
                : 0,
        ];
    }

    /**
     * Tạo mới một bộ sưu tập sách kèm ghi nhận AuditLog trong cùng giao dịch.
     *
     * @param  array<string, mixed>  $data
     */
    public function createCollection(User $actor, array $data): BookCollection
    {
        return DB::transaction(function () use ($actor, $data): BookCollection {
            $title = UnicodeText::normalizeString((string) $data['title']);
            $slugInput = trim((string) ($data['slug'] ?? ''));
            $slug = $this->generateUniqueSlug($slugInput !== '' ? $slugInput : $title);
            $type = CollectionType::from((string) ($data['type'] ?? CollectionType::Manual->value));
            $requestedStatus = CollectionStatus::tryFrom((string) ($data['status'] ?? CollectionStatus::Draft->value))
                ?? CollectionStatus::Draft;

            if ($type === CollectionType::AiProposed && $requestedStatus === CollectionStatus::Published) {
                throw new DomainInvariantException(
                    'Bộ sưu tập đề xuất AI phải qua bước rà soát trước khi phát hành công khai.',
                    'collection.ai_requires_review_before_publish',
                );
            }

            $placement = CollectionPlacement::from((string) ($data['placement'] ?? CollectionPlacement::Homepage->value));
            $ruleConfig = $type === CollectionType::RuleBased
                ? $this->normalizeRuleConfig(is_array($data['rule_config'] ?? null) ? $data['rule_config'] : [])
                : null;
            $refreshPolicy = 'manual_review';

            /** @var BookCollection $collection */
            $collection = BookCollection::query()->create([
                'title' => $title,
                'slug' => $slug,
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                'type' => $type->value,
                'status' => $requestedStatus->value,
                'placement' => $placement->value,
                'display_priority' => max(1, (int) ($data['display_priority'] ?? 100)),
                'max_items' => max(1, min(50, (int) ($data['max_items'] ?? 8))),
                'rule_config' => $ruleConfig,
                'refresh_policy' => $refreshPolicy,
                'generation_status' => 'idle',
                'generation_source' => $type === CollectionType::Manual ? 'manual' : null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
                'approved_by' => $requestedStatus === CollectionStatus::Published ? $actor->id : null,
                'approved_at' => $requestedStatus === CollectionStatus::Published ? now() : null,
            ]);

            $this->recordAuditLog(
                action: AuditAction::CollectionCreated,
                collection: $collection,
                oldValues: null,
                newValues: $this->snapshotCollection($collection),
                reason: "Tạo bộ sưu tập sách \"{$collection->title}\".",
                actor: $actor,
            );

            return $collection;
        });
    }

    /**
     * Cập nhật thông tin cấu hình của bộ sưu tập kèm ghi nhận AuditLog trong cùng giao dịch.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateCollection(User $actor, BookCollection $collection, array $data): BookCollection
    {
        return DB::transaction(function () use ($actor, $collection, $data): BookCollection {
            $oldSnapshot = $this->snapshotCollection($collection);

            $title = UnicodeText::normalizeString((string) $data['title']);
            $slugInput = trim((string) ($data['slug'] ?? ''));
            $slug = $slugInput !== ''
                ? $this->generateUniqueSlug($slugInput, $collection->id)
                : $collection->slug;

            $type = CollectionType::from((string) ($data['type'] ?? $collection->type->value));
            $placement = CollectionPlacement::from((string) ($data['placement'] ?? $collection->placement->value));
            $ruleConfig = $type === CollectionType::RuleBased
                ? $this->normalizeRuleConfig(is_array($data['rule_config'] ?? null) ? $data['rule_config'] : [])
                : null;
            $refreshPolicy = 'manual_review';

            $collection->update([
                'title' => $title,
                'slug' => $slug,
                'description' => UnicodeText::normalize(isset($data['description']) ? (string) $data['description'] : null),
                'type' => $type->value,
                'placement' => $placement->value,
                'display_priority' => max(1, (int) ($data['display_priority'] ?? $collection->display_priority)),
                'max_items' => max(1, min(50, (int) ($data['max_items'] ?? $collection->max_items))),
                'rule_config' => $ruleConfig,
                'refresh_policy' => $refreshPolicy,
                'updated_by' => $actor->id,
            ]);

            $collection->refresh();

            $this->recordAuditLog(
                action: AuditAction::CollectionUpdated,
                collection: $collection,
                oldValues: $oldSnapshot,
                newValues: $this->snapshotCollection($collection),
                reason: "Cập nhật thông tin bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $collection;
        });
    }

    /**
     * Chuyển đổi trạng thái vòng đời bộ sưu tập (`draft -> pending_review -> published -> hidden/archived`).
     */
    public function transitionStatus(
        User $actor,
        BookCollection $collection,
        CollectionStatus $targetStatus,
        ?string $reason = null,
    ): BookCollection {
        return DB::transaction(function () use ($actor, $collection, $targetStatus, $reason): BookCollection {
            $currentStatus = $collection->status;

            if (! $currentStatus->canTransitionTo($targetStatus)) {
                throw new DomainInvariantException(
                    "Không thể chuyển trạng thái bộ sưu tập từ \"{$currentStatus->label()}\" sang \"{$targetStatus->label()}\".",
                    'collection.invalid_status_transition',
                );
            }

            if ($currentStatus === $targetStatus) {
                return $collection;
            }

            $updatePayload = [
                'status' => $targetStatus->value,
                'updated_by' => $actor->id,
            ];

            if ($targetStatus === CollectionStatus::Published) {
                $updatePayload['approved_by'] = $actor->id;
                $updatePayload['approved_at'] = now();
            }

            $collection->update($updatePayload);
            $collection->refresh();

            $cleanReason = UnicodeText::normalize($reason)
                ?? "Chuyển trạng thái bộ sưu tập \"{$collection->title}\" sang {$targetStatus->label()}.";

            $this->recordAuditLog(
                action: AuditAction::CollectionStatusChanged,
                collection: $collection,
                oldValues: ['status' => $currentStatus->value],
                newValues: [
                    'status' => $targetStatus->value,
                    'approved_by' => $collection->approved_by,
                ],
                reason: $cleanReason,
                actor: $actor,
            );

            return $collection;
        });
    }

    /**
     * Xóa an toàn bộ sưu tập (các sách thành viên và đề xuất liên quan bị xóa theo khóa ngoại cascade;
     * tuyệt đối không xóa tác phẩm sách gốc) và ghi nhận AuditLog trong cùng giao dịch.
     */
    public function deleteCollection(User $actor, BookCollection $collection, ?string $reason = null): void
    {
        DB::transaction(function () use ($actor, $collection, $reason): void {
            $oldSnapshot = $this->snapshotCollection($collection);
            $oldSnapshot['items_count'] = $collection->items()->count();
            $subjectId = (int) $collection->id;
            $title = $collection->title;

            $collection->delete();

            $this->recordAuditLogRaw(
                action: AuditAction::CollectionDeleted,
                subjectId: $subjectId,
                oldValues: $oldSnapshot,
                newValues: null,
                reason: UnicodeText::normalize($reason) ?? "Xóa bộ sưu tập sách \"{$title}\".",
                actor: $actor,
            );
        });
    }

    /**
     * Xem trước danh sách tác phẩm sách hợp lệ hiện đang hiển thị trong bộ sưu tập.
     *
     * @return EloquentCollection<int, Book>
     */
    public function previewBooks(BookCollection $collection, ?int $limit = null): EloquentCollection
    {
        $max = $limit ?? max(1, (int) $collection->max_items);

        $items = $collection->visibleItems()
            ->whereHas('book', static function (Builder $bq): void {
                $bq->where('status', BookStatus::Published->value)
                    ->whereHas('activeEditions');
            })
            ->with([
                'book' => static function ($bq): void {
                    $bq->with(['publisher', 'categories', 'authors', 'activeEditions']);
                },
            ])
            ->limit($max)
            ->get();

        return new EloquentCollection(
            $items->map(static fn (BookCollectionItem $item): ?Book => $item->book)
                ->filter()
                ->values()
                ->all()
        );
    }

    /**
     * Thêm một tác phẩm sách vào bộ sưu tập (hoặc khôi phục nếu đang bị loại trừ).
     */
    public function addBook(
        User $actor,
        BookCollection $collection,
        Book $book,
        ?string $rationale = null,
    ): BookCollectionItem {
        return DB::transaction(function () use ($actor, $collection, $book, $rationale): BookCollectionItem {
            $existing = BookCollectionItem::query()
                ->where('book_collection_id', $collection->id)
                ->where('book_id', $book->id)
                ->first();

            $cleanRationale = UnicodeText::normalize($rationale);

            if ($existing !== null) {
                $oldValues = [
                    'book_id' => $book->id,
                    'is_excluded' => $existing->is_excluded,
                    'is_pinned' => $existing->is_pinned,
                    'sort_order' => $existing->sort_order,
                ];

                $existing->update([
                    'is_excluded' => false,
                    'source' => 'manual',
                    'added_by' => $actor->id,
                    'rationale' => $cleanRationale ?? $existing->rationale,
                ]);
                $item = $existing->refresh();
            } else {
                $oldValues = null;
                $nextOrder = ((int) $collection->items()->max('sort_order')) + 1;

                /** @var BookCollectionItem $item */
                $item = BookCollectionItem::query()->create([
                    'book_collection_id' => $collection->id,
                    'book_id' => $book->id,
                    'sort_order' => $nextOrder,
                    'is_pinned' => false,
                    'is_excluded' => false,
                    'added_by' => $actor->id,
                    'source' => 'manual',
                    'rationale' => $cleanRationale,
                ]);
            }

            $collection->update(['updated_by' => $actor->id]);

            $this->recordAuditLog(
                action: AuditAction::CollectionItemsUpdated,
                collection: $collection,
                oldValues: $oldValues,
                newValues: [
                    'operation' => 'add_book',
                    'book_id' => $book->id,
                    'book_title' => $book->title,
                    'sort_order' => $item->sort_order,
                ],
                reason: "Thêm sách \"{$book->title}\" vào bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $item;
        });
    }

    /**
     * Gỡ một tác phẩm sách khỏi bộ sưu tập.
     */
    public function removeBook(User $actor, BookCollection $collection, Book $book): void
    {
        DB::transaction(function () use ($actor, $collection, $book): void {
            $item = BookCollectionItem::query()
                ->where('book_collection_id', $collection->id)
                ->where('book_id', $book->id)
                ->first();

            if ($item === null) {
                throw new DomainInvariantException(
                    'Sách này không nằm trong bộ sưu tập hiện tại.',
                    'collection.item_not_found',
                );
            }

            $oldValues = [
                'book_id' => $book->id,
                'book_title' => $book->title,
                'is_pinned' => $item->is_pinned,
                'is_excluded' => $item->is_excluded,
                'sort_order' => $item->sort_order,
            ];

            $item->delete();
            $collection->update(['updated_by' => $actor->id]);

            $this->recordAuditLog(
                action: AuditAction::CollectionItemsUpdated,
                collection: $collection,
                oldValues: $oldValues,
                newValues: ['operation' => 'remove_book', 'book_id' => $book->id],
                reason: "Gỡ sách \"{$book->title}\" khỏi bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );
        });
    }

    /**
     * Bật/tắt trạng thái ghim (`is_pinned`) của một sách thành viên.
     */
    public function togglePin(User $actor, BookCollection $collection, Book $book): BookCollectionItem
    {
        return DB::transaction(function () use ($actor, $collection, $book): BookCollectionItem {
            $item = BookCollectionItem::query()
                ->where('book_collection_id', $collection->id)
                ->where('book_id', $book->id)
                ->first();

            if ($item === null) {
                throw new DomainInvariantException(
                    'Sách này không nằm trong bộ sưu tập hiện tại.',
                    'collection.item_not_found',
                );
            }

            $oldPin = (bool) $item->is_pinned;
            $newPin = ! $oldPin;

            $item->update([
                'is_pinned' => $newPin,
                'is_excluded' => $newPin ? false : $item->is_excluded,
            ]);
            $collection->update(['updated_by' => $actor->id]);

            $this->recordAuditLog(
                action: AuditAction::CollectionItemsUpdated,
                collection: $collection,
                oldValues: ['book_id' => $book->id, 'is_pinned' => $oldPin],
                newValues: ['operation' => 'toggle_pin', 'book_id' => $book->id, 'is_pinned' => $newPin],
                reason: ($newPin ? 'Ghim' : 'Bỏ ghim')." sách \"{$book->title}\" trong bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $item->refresh();
        });
    }

    /**
     * Bật/tắt trạng thái loại trừ (`is_excluded`) của một sách thành viên.
     */
    public function toggleExclude(User $actor, BookCollection $collection, Book $book): BookCollectionItem
    {
        return DB::transaction(function () use ($actor, $collection, $book): BookCollectionItem {
            $item = BookCollectionItem::query()
                ->where('book_collection_id', $collection->id)
                ->where('book_id', $book->id)
                ->first();

            if ($item === null) {
                throw new DomainInvariantException(
                    'Sách này không nằm trong bộ sưu tập hiện tại.',
                    'collection.item_not_found',
                );
            }

            $oldExcluded = (bool) $item->is_excluded;
            $newExcluded = ! $oldExcluded;

            $item->update([
                'is_excluded' => $newExcluded,
                'is_pinned' => $newExcluded ? false : $item->is_pinned,
            ]);
            $collection->update(['updated_by' => $actor->id]);

            $this->recordAuditLog(
                action: AuditAction::CollectionItemsUpdated,
                collection: $collection,
                oldValues: ['book_id' => $book->id, 'is_excluded' => $oldExcluded],
                newValues: ['operation' => 'toggle_exclude', 'book_id' => $book->id, 'is_excluded' => $newExcluded],
                reason: ($newExcluded ? 'Loại trừ' : 'Khôi phục hiển thị')." sách \"{$book->title}\" trong bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $item->refresh();
        });
    }

    /**
     * Cập nhật thứ tự hiển thị (`sort_order`) của các sách trong bộ sưu tập.
     *
     * @param  list<int>  $orderedBookIds
     */
    public function reorderItems(User $actor, BookCollection $collection, array $orderedBookIds): void
    {
        DB::transaction(function () use ($actor, $collection, $orderedBookIds): void {
            $cleanIds = array_values(array_unique(array_map('intval', $orderedBookIds)));
            $oldOrder = $collection->items()->pluck('sort_order', 'book_id')->all();

            foreach ($cleanIds as $index => $bookId) {
                BookCollectionItem::query()
                    ->where('book_collection_id', $collection->id)
                    ->where('book_id', $bookId)
                    ->update(['sort_order' => $index + 1]);
            }

            $collection->update(['updated_by' => $actor->id]);

            $this->recordAuditLog(
                action: AuditAction::CollectionItemsUpdated,
                collection: $collection,
                oldValues: ['sort_order_by_book' => $oldOrder],
                newValues: ['operation' => 'reorder_items', 'ordered_book_ids' => $cleanIds],
                reason: "Sắp xếp lại thứ tự sách trong bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );
        });
    }

    /**
     * Chạy bộ máy quy tắc để làm mới danh sách sách của bộ sưu tập theo quy tắc (`rule_based`).
     *
     * Quy tắc bất biến:
     * - Luôn bảo toàn các sách đang được ghim (`is_pinned = true`).
     * - Không bao giờ khôi phục các sách đã bị loại trừ (`is_excluded = true`).
     * - Nếu bộ sưu tập đang phát hành (`published`) và có `refresh_policy = manual_review`,
     *   chỉ tạo `BookCollectionProposal` chờ duyệt thay vì ghi đè trực tiếp danh sách công khai.
     *
     * @return array{
     *     mode: 'applied'|'proposal'|'empty_notice',
     *     book_ids: list<int>,
     *     proposal: ?BookCollectionProposal,
     *     notice: ?string
     * }
     */
    public function refreshRuleBasedCollection(User $actor, BookCollection $collection): array
    {
        if ($collection->type !== CollectionType::RuleBased) {
            throw new DomainInvariantException(
                'Chỉ bộ sưu tập loại "Theo quy tắc tự động" mới hỗ trợ làm mới bằng bộ máy quy tắc.',
                'collection.refresh_requires_rule_based',
            );
        }

        $ruleConfig = is_array($collection->rule_config) ? $collection->rule_config : [];
        $preset = trim((string) ($ruleConfig['preset'] ?? $ruleConfig['rule_type'] ?? 'new_arrivals'));

        $existingItems = $collection->items()->get();
        $pinnedBookIds = $existingItems
            ->filter(static fn (BookCollectionItem $item): bool => $item->is_pinned && ! $item->is_excluded)
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $excludedBookIds = $existingItems
            ->filter(static fn (BookCollectionItem $item): bool => $item->is_excluded)
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        // Trung thực với giới hạn dữ liệu thực tế: chưa có dữ liệu đơn hàng hoàn tất để tính bán chạy.
        if ($preset === 'bestsellers') {
            $notice = 'Chưa có dữ liệu đơn hàng hoàn tất trong hệ thống, nên quy tắc "Sách bán chạy" trả về danh sách trống trung thực và không tạo số liệu bán hàng giả lập.';

            DB::transaction(function () use ($actor, $collection, $pinnedBookIds, $notice): void {
                $collection->update([
                    'generation_status' => 'generated',
                    'generation_source' => 'rule_engine',
                    'last_refreshed_at' => now(),
                    'updated_by' => $actor->id,
                ]);

                $this->recordAuditLog(
                    action: AuditAction::CollectionProposalGenerated,
                    collection: $collection,
                    oldValues: null,
                    newValues: [
                        'source' => 'rule_engine',
                        'preset' => 'bestsellers',
                        'proposal_created' => false,
                        'preserved_pinned_book_ids' => $pinnedBookIds,
                        'matched_book_ids' => [],
                    ],
                    reason: $notice,
                    actor: $actor,
                );
            });

            return [
                'mode' => 'empty_notice',
                'book_ids' => $pinnedBookIds,
                'proposal' => null,
                'notice' => $notice,
            ];
        }

        $notice = null;
        if ($preset === 'personalized') {
            $notice = 'Chưa có dữ liệu lịch sử hành vi cá nhân hóa; bộ sưu tập đang tuyển chọn trung thực theo chủ đề và danh mục sách hiện có.';
        }

        $matchedCandidateIds = $this->evaluateRuleCandidateIds(
            ruleConfig: $ruleConfig,
            preset: $preset,
            excludedBookIds: $excludedBookIds,
            limit: max(1, (int) $collection->max_items),
        );

        // Hợp nhất: luôn đặt sách được ghim lên đầu, sau đó bổ sung sách khớp quy tắc (không trùng và không bị loại trừ).
        $finalBookIds = $pinnedBookIds;
        $targetCount = max((int) $collection->max_items, count($pinnedBookIds));

        foreach ($matchedCandidateIds as $candidateId) {
            if (count($finalBookIds) >= $targetCount) {
                break;
            }
            if (! in_array($candidateId, $finalBookIds, true) && ! in_array($candidateId, $excludedBookIds, true)) {
                $finalBookIds[] = $candidateId;
            }
        }

        // Quy tắc bắt buộc: mọi thao tác làm mới theo quy tắc luôn tạo đề xuất chờ duyệt (`pending`),
        // tuyệt đối không tự động ghi đè danh sách sách hoặc thứ tự hiện tại của bộ sưu tập.
        $currentVisibleIds = $collection->visibleItems()
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();

        $proposal = DB::transaction(function () use ($actor, $collection, $finalBookIds, $currentVisibleIds, $preset, $notice): BookCollectionProposal {
            /** @var BookCollectionProposal $proposal */
            $proposal = BookCollectionProposal::query()->create([
                'book_collection_id' => $collection->id,
                'status' => CollectionProposalStatus::Pending->value,
                'source' => 'rule_engine',
                'proposed_title' => null,
                'proposed_description' => null,
                'proposed_theme' => self::rulePresetLabels()[$preset] ?? $preset,
                'proposed_book_ids' => $finalBookIds,
                'proposed_items_meta' => null,
                'ai_model' => null,
                'rationale' => $notice ?? 'Đề xuất làm mới danh sách từ dữ liệu danh mục hiện tại theo cấu hình quy tắc.',
                'proposed_by' => $actor->id,
            ]);

            $collection->update([
                'generation_status' => 'generated',
                'generation_source' => 'rule_engine',
                'last_refreshed_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $this->recordAuditLog(
                action: AuditAction::CollectionProposalGenerated,
                collection: $collection,
                oldValues: ['current_visible_book_ids' => $currentVisibleIds],
                newValues: [
                    'proposal_id' => $proposal->id,
                    'source' => 'rule_engine',
                    'proposed_book_ids' => $finalBookIds,
                    'applied' => false,
                ],
                reason: "Tạo đề xuất làm mới #{$proposal->id} chờ phê duyệt cho bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $proposal;
        });

        return [
            'mode' => 'proposal',
            'book_ids' => $finalBookIds,
            'proposal' => $proposal,
            'notice' => $notice,
        ];
    }

    /**
     * Phê duyệt một đề xuất cập nhật bộ sưu tập (`pending -> approved`) và áp dụng danh sách sách hợp lệ.
     */
    public function approveProposal(
        User $actor,
        BookCollectionProposal $proposal,
        ?string $reviewNotes = null,
    ): BookCollectionProposal {
        return DB::transaction(function () use ($actor, $proposal, $reviewNotes): BookCollectionProposal {
            if (! $proposal->isPending()) {
                throw new DomainInvariantException(
                    'Đề xuất này đã được xử lý trước đó và không thể phê duyệt lại.',
                    'collection.proposal_already_reviewed',
                );
            }

            /** @var BookCollection $collection */
            $collection = $proposal->collection()->firstOrFail();

            $existingItems = $collection->items()->get();
            $pinnedBookIds = $existingItems
                ->filter(static fn (BookCollectionItem $item): bool => $item->is_pinned && ! $item->is_excluded)
                ->pluck('book_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            $excludedBookIds = $existingItems
                ->filter(static fn (BookCollectionItem $item): bool => $item->is_excluded)
                ->pluck('book_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();

            $rawProposedIds = array_values(array_unique(array_map('intval', (array) $proposal->proposed_book_ids)));

            // Đối chiếu chặt với ID sách thực tế trong CSDL và loại bỏ sách đã bị loại trừ.
            $validDbIds = Book::query()
                ->whereIn('id', $rawProposedIds)
                ->pluck('id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            $validDbMap = array_flip($validDbIds);

            $finalBookIds = $pinnedBookIds;
            foreach ($rawProposedIds as $bookId) {
                if (
                    isset($validDbMap[$bookId])
                    && ! in_array($bookId, $excludedBookIds, true)
                    && ! in_array($bookId, $finalBookIds, true)
                ) {
                    $finalBookIds[] = $bookId;
                }
            }

            $itemsMeta = is_array($proposal->proposed_items_meta) ? $proposal->proposed_items_meta : [];
            $oldVisibleIds = $collection->visibleItems()->pluck('book_id')->map(static fn ($id): int => (int) $id)->all();

            $this->syncItemsPreservingPinsAndExclusions(
                collection: $collection,
                targetBookIds: $finalBookIds,
                pinnedBookIds: $pinnedBookIds,
                excludedBookIds: $excludedBookIds,
                source: $proposal->source ?: 'rule_engine',
                actor: $actor,
                itemsMeta: $itemsMeta,
            );

            $proposal->update([
                'status' => CollectionProposalStatus::Approved->value,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_notes' => UnicodeText::normalize($reviewNotes),
            ]);

            $collection->update([
                'last_refreshed_at' => now(),
                'updated_by' => $actor->id,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->recordAuditLog(
                action: AuditAction::CollectionProposalReviewed,
                collection: $collection,
                oldValues: [
                    'proposal_id' => $proposal->id,
                    'proposal_status' => CollectionProposalStatus::Pending->value,
                    'visible_book_ids' => $oldVisibleIds,
                ],
                newValues: [
                    'proposal_id' => $proposal->id,
                    'proposal_status' => CollectionProposalStatus::Approved->value,
                    'visible_book_ids' => $finalBookIds,
                ],
                reason: UnicodeText::normalize($reviewNotes)
                    ?? "Phê duyệt đề xuất #{$proposal->id} cho bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $proposal->refresh();
        });
    }

    /**
     * Từ chối một đề xuất cập nhật bộ sưu tập (`pending -> rejected`) mà không thay đổi danh sách hiện tại.
     */
    public function rejectProposal(
        User $actor,
        BookCollectionProposal $proposal,
        ?string $reviewNotes = null,
    ): BookCollectionProposal {
        return DB::transaction(function () use ($actor, $proposal, $reviewNotes): BookCollectionProposal {
            if (! $proposal->isPending()) {
                throw new DomainInvariantException(
                    'Đề xuất này đã được xử lý trước đó và không thể từ chối lại.',
                    'collection.proposal_already_reviewed',
                );
            }

            /** @var BookCollection $collection */
            $collection = $proposal->collection()->firstOrFail();

            $proposal->update([
                'status' => CollectionProposalStatus::Rejected->value,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_notes' => UnicodeText::normalize($reviewNotes),
            ]);

            $this->recordAuditLog(
                action: AuditAction::CollectionProposalReviewed,
                collection: $collection,
                oldValues: [
                    'proposal_id' => $proposal->id,
                    'proposal_status' => CollectionProposalStatus::Pending->value,
                ],
                newValues: [
                    'proposal_id' => $proposal->id,
                    'proposal_status' => CollectionProposalStatus::Rejected->value,
                ],
                reason: UnicodeText::normalize($reviewNotes)
                    ?? "Từ chối đề xuất #{$proposal->id} cho bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $proposal->refresh();
        });
    }

    /**
     * Lấy danh sách bộ sưu tập đang phát hành theo vị trí hiển thị công khai (có nạp sẵn sách, không N+1).
     *
     * @return EloquentCollection<int, BookCollection>
     */
    public function getPublishedCollectionsForPlacement(CollectionPlacement $placement, int $limit = 4): EloquentCollection
    {
        if (! $this->hasCollectionTables()) {
            return new EloquentCollection;
        }

        $collections = BookCollection::query()
            ->publishedPublic()
            ->forPlacement($placement)
            ->whereHas('visibleItems.book', static function (Builder $bq): void {
                $bq->where('status', BookStatus::Published->value)
                    ->whereHas('activeEditions');
            })
            ->with($this->publicVisibleItemsEagerLoad())
            ->orderBy('display_priority')
            ->latest('updated_at')
            ->limit(max(1, $limit))
            ->get();

        return $this->hydratePublicCollectionBooks($collections);
    }

    /**
     * Tìm bộ sưu tập đang phát hành công khai theo slug (trả về `null` nếu không tồn tại hoặc chưa phát hành).
     */
    public function findPublishedBySlug(string $slug): ?BookCollection
    {
        if (! $this->hasCollectionTables()) {
            return null;
        }

        return BookCollection::query()
            ->publishedPublic()
            ->where('slug', trim($slug))
            ->first();
    }

    /**
     * Lấy các bộ sưu tập đang phát hành có chứa một tác phẩm sách cụ thể (phục vụ trang chi tiết sách).
     *
     * @return EloquentCollection<int, BookCollection>
     */
    public function getPublishedCollectionsForBook(Book $book, int $limit = 3): EloquentCollection
    {
        if (! $this->hasCollectionTables()) {
            return new EloquentCollection;
        }

        $collections = BookCollection::query()
            ->publishedPublic()
            ->whereHas('visibleItems', static function (Builder $iq) use ($book): void {
                $iq->where('book_id', $book->id);
            })
            ->with($this->publicVisibleItemsEagerLoad())
            ->orderBy('display_priority')
            ->latest('updated_at')
            ->limit(max(1, $limit))
            ->get();

        return $this->hydratePublicCollectionBooks($collections);
    }

    /**
     * Lấy các bộ sưu tập đang phát hành có chứa sách của một tác giả cụ thể (phục vụ trang tác giả).
     *
     * @return EloquentCollection<int, BookCollection>
     */
    public function getPublishedCollectionsForAuthor(Author $author, int $limit = 3): EloquentCollection
    {
        if (! $this->hasCollectionTables()) {
            return new EloquentCollection;
        }

        $collections = BookCollection::query()
            ->publishedPublic()
            ->whereHas('visibleItems.book', static function (Builder $bq) use ($author): void {
                $bq->where('status', BookStatus::Published->value)
                    ->whereHas('activeEditions')
                    ->whereHas('authors', static function (Builder $aq) use ($author): void {
                        $aq->where('authors.id', $author->id);
                    });
            })
            ->with($this->publicVisibleItemsEagerLoad())
            ->orderBy('display_priority')
            ->latest('updated_at')
            ->limit(max(1, $limit))
            ->get();

        return $this->hydratePublicCollectionBooks($collections);
    }

    /**
     * Lấy các bộ sưu tập đang phát hành có chứa sách của một nhà xuất bản cụ thể (phục vụ trang NXB).
     *
     * @return EloquentCollection<int, BookCollection>
     */
    public function getPublishedCollectionsForPublisher(Publisher $publisher, int $limit = 3): EloquentCollection
    {
        if (! $this->hasCollectionTables()) {
            return new EloquentCollection;
        }

        $collections = BookCollection::query()
            ->publishedPublic()
            ->whereHas('visibleItems.book', static function (Builder $bq) use ($publisher): void {
                $bq->where('status', BookStatus::Published->value)
                    ->where('publisher_id', $publisher->id)
                    ->whereHas('activeEditions');
            })
            ->with($this->publicVisibleItemsEagerLoad())
            ->orderBy('display_priority')
            ->latest('updated_at')
            ->limit(max(1, $limit))
            ->get();

        return $this->hydratePublicCollectionBooks($collections);
    }

    /**
     * Lấy lịch sử kiểm toán gần nhất của một bộ sưu tập phục vụ thẻ xem trước trên trang chi tiết quản trị.
     *
     * @return EloquentCollection<int, AuditLog>
     */
    public function recentAuditLogs(BookCollection $collection, int $limit = 15): EloquentCollection
    {
        if (! Schema::hasTable('audit_logs')) {
            return new EloquentCollection;
        }

        return AuditLog::query()
            ->with('actor')
            ->where('subject_type', BookCollection::class)
            ->where('subject_id', $collection->id)
            ->latest('occurred_at')
            ->latest('id')
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Ghi nhận AuditLog dùng chung (cho phép BookCollectionAiService tái sử dụng cùng chuẩn kiểm toán).
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public function recordAuditLog(
        AuditAction $action,
        BookCollection $collection,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        ?User $actor = null,
    ): void {
        $this->recordAuditLogRaw(
            action: $action,
            subjectId: (int) $collection->id,
            oldValues: $oldValues,
            newValues: $newValues,
            reason: $reason,
            actor: $actor,
        );
    }

    /**
     * Thực thi truy vấn bộ quy tắc trên danh mục sách đã phát hành có phiên bản đang bán.
     *
     * @param  array<string, mixed>  $ruleConfig
     * @param  list<int>  $excludedBookIds
     * @return list<int>
     */
    private function evaluateRuleCandidateIds(
        array $ruleConfig,
        string $preset,
        array $excludedBookIds,
        int $limit,
    ): array {
        $query = Book::query()
            ->where('status', BookStatus::Published->value)
            ->whereHas('activeEditions', static function (Builder $eq): void {
                $eq->where('status', EditionStatus::Active->value);
            });

        if ($excludedBookIds !== []) {
            $query->whereNotIn('books.id', $excludedBookIds);
        }

        $language = trim((string) ($ruleConfig['language'] ?? ''));
        if ($language !== '' && in_array($language, ['vi', 'en'], true)) {
            $query->where('language_code', $language);
        }

        $categoryIds = array_values(array_filter(array_map('intval', (array) ($ruleConfig['category_ids'] ?? []))));
        if ($categoryIds !== []) {
            $query->whereHas('categories', static function (Builder $cq) use ($categoryIds): void {
                $cq->whereIn('book_categories.id', $categoryIds);
            });
        }

        $tagIds = array_values(array_filter(array_map('intval', (array) ($ruleConfig['tag_ids'] ?? []))));
        if ($tagIds !== [] && Schema::hasTable('book_tags') && Schema::hasTable('book_tag')) {
            $query->whereHas('tags', static function (Builder $tq) use ($tagIds): void {
                $tq->whereIn('book_tags.id', $tagIds);
            });
        }

        $featuredOnly = (bool) ($ruleConfig['featured_only'] ?? false) || $preset === 'featured_only';
        if ($featuredOnly) {
            $query->where('is_featured', true);
        }

        match ($preset) {
            'recently_published' => $query->orderByDesc('publication_year')->orderByDesc('created_at')->orderByDesc('id'),
            'featured_only' => $query->orderByDesc('is_featured')->orderByDesc('updated_at')->orderByDesc('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };

        return $query
            ->limit(max(1, $limit * 2))
            ->pluck('books.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Đồng bộ sách thành viên trong bộ sưu tập mà vẫn bảo toàn tuyệt đối sách ghim và sách bị loại trừ.
     *
     * @param  list<int>  $targetBookIds
     * @param  list<int>  $pinnedBookIds
     * @param  list<int>  $excludedBookIds
     * @param  array<string|int, mixed>  $itemsMeta
     */
    private function syncItemsPreservingPinsAndExclusions(
        BookCollection $collection,
        array $targetBookIds,
        array $pinnedBookIds,
        array $excludedBookIds,
        string $source,
        User $actor,
        array $itemsMeta,
    ): void {
        // Xóa các sách không được ghim và không bị loại trừ nếu không nằm trong danh sách đích mới.
        BookCollectionItem::query()
            ->where('book_collection_id', $collection->id)
            ->where('is_pinned', false)
            ->where('is_excluded', false)
            ->when($targetBookIds !== [], static function (Builder $q) use ($targetBookIds): void {
                $q->whereNotIn('book_id', $targetBookIds);
            })
            ->delete();

        $order = 1;
        foreach ($targetBookIds as $bookId) {
            if (in_array($bookId, $excludedBookIds, true)) {
                continue;
            }

            $isPinned = in_array($bookId, $pinnedBookIds, true);
            $metaEntry = $itemsMeta[(string) $bookId] ?? $itemsMeta[$bookId] ?? null;
            $rationale = is_array($metaEntry)
                ? UnicodeText::normalize(isset($metaEntry['rationale']) ? (string) $metaEntry['rationale'] : null)
                : (is_string($metaEntry) ? UnicodeText::normalize($metaEntry) : null);

            $existing = BookCollectionItem::query()
                ->where('book_collection_id', $collection->id)
                ->where('book_id', $bookId)
                ->first();

            if ($existing !== null) {
                if ($existing->is_excluded) {
                    continue;
                }

                $existing->update([
                    'sort_order' => $order++,
                    'is_pinned' => $isPinned || $existing->is_pinned,
                    'rationale' => $rationale ?? $existing->rationale,
                ]);
            } else {
                BookCollectionItem::query()->create([
                    'book_collection_id' => $collection->id,
                    'book_id' => $bookId,
                    'sort_order' => $order++,
                    'is_pinned' => $isPinned,
                    'is_excluded' => false,
                    'added_by' => $actor->id,
                    'source' => $source,
                    'rationale' => $rationale,
                ]);
            }
        }
    }

    /**
     * Cấu trúc eager-load chuẩn cho danh sách bộ sưu tập công khai (chống N+1).
     *
     * @return array<string, mixed>
     */
    private function publicVisibleItemsEagerLoad(): array
    {
        return [
            'visibleItems' => static function ($query): void {
                $query->whereHas('book', static function (Builder $bq): void {
                    $bq->where('status', BookStatus::Published->value)
                        ->whereHas('activeEditions');
                })->with([
                    'book' => static function ($bq): void {
                        $bq->with(['publisher', 'categories', 'authors', 'activeEditions']);
                    },
                ]);
            },
        ];
    }

    /**
     * Gắn sẵn quan hệ `books` (đã cắt đúng `max_items`) lên từng bộ sưu tập công khai để component Blade dùng không N+1.
     *
     * @param  EloquentCollection<int, BookCollection>  $collections
     * @return EloquentCollection<int, BookCollection>
     */
    private function hydratePublicCollectionBooks(EloquentCollection $collections): EloquentCollection
    {
        foreach ($collections as $collection) {
            $maxItems = max(1, (int) $collection->max_items);
            $books = $collection->visibleItems
                ->map(static fn (BookCollectionItem $item): ?Book => $item->book)
                ->filter()
                ->take($maxItems)
                ->values();

            $collection->setRelation('books', new EloquentCollection($books->all()));
        }

        return $collections->filter(static fn (BookCollection $c): bool => $c->books->isNotEmpty())->values();
    }

    /**
     * Chuẩn hóa cấu hình quy tắc `rule_config` trước khi lưu CSDL.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeRuleConfig(array $raw): array
    {
        $preset = trim((string) ($raw['preset'] ?? $raw['rule_type'] ?? 'new_arrivals'));
        if (! array_key_exists($preset, self::rulePresetLabels())) {
            $preset = 'new_arrivals';
        }

        $language = trim((string) ($raw['language'] ?? ''));
        if (! in_array($language, ['vi', 'en'], true)) {
            $language = null;
        }

        $categoryIds = array_values(array_unique(array_filter(array_map('intval', (array) ($raw['category_ids'] ?? [])))));
        $tagIds = array_values(array_unique(array_filter(array_map('intval', (array) ($raw['tag_ids'] ?? [])))));

        return [
            'preset' => $preset,
            'language' => $language,
            'category_ids' => $categoryIds,
            'tag_ids' => $tagIds,
            'featured_only' => (bool) ($raw['featured_only'] ?? false),
        ];
    }

    /**
     * Tạo slug duy nhất không trùng lặp trong bảng `book_collections`.
     */
    private function generateUniqueSlug(string $source, ?int $ignoreId = null): string
    {
        $base = Str::slug(UnicodeText::normalizeString($source));
        if ($base === '') {
            $base = 'bo-suu-tap';
        }

        $candidate = Str::limit($base, 200, '');
        $suffix = 2;

        while (
            BookCollection::query()
                ->where('slug', $candidate)
                ->when($ignoreId !== null, static fn (Builder $q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $candidate = Str::limit($base, 190, '').'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Trích xuất ảnh chụp dữ liệu an toàn (zero-secret) của bộ sưu tập cho `audit_logs`.
     *
     * @return array<string, mixed>
     */
    private function snapshotCollection(BookCollection $collection): array
    {
        return [
            'title' => $collection->title,
            'slug' => $collection->slug,
            'type' => $collection->type->value,
            'status' => $collection->status->value,
            'placement' => $collection->placement->value,
            'display_priority' => (int) $collection->display_priority,
            'max_items' => (int) $collection->max_items,
            'refresh_policy' => $collection->refresh_policy,
            'rule_config' => $collection->rule_config,
        ];
    }

    /**
     * Kiểm tra sự tồn tại của các bảng bộ sưu tập trước khi truy vấn công khai.
     */
    private function hasCollectionTables(): bool
    {
        return Schema::hasTable('book_collections') && Schema::hasTable('book_collection_items');
    }

    /**
     * Ghi nhận bản ghi `audit_logs` chỉ thêm (append-only, không chứa bí mật).
     *
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordAuditLogRaw(
        AuditAction $action,
        ?int $subjectId,
        ?array $oldValues,
        ?array $newValues,
        string $reason,
        ?User $actor = null,
    ): void {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        $req = app()->bound('request') ? request() : null;

        AuditLog::query()->create([
            'actor_id' => $actor?->id ?? auth()->id(),
            'target_user_id' => null,
            'branch_id' => null,
            'action' => $action,
            'subject_type' => BookCollection::class,
            'subject_id' => $subjectId,
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'reason' => $reason,
            'ip_address' => $req?->ip(),
            'user_agent' => $req ? substr((string) $req->userAgent(), 0, 500) : null,
            'occurred_at' => now(),
        ]);
    }
}
