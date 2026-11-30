<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\BookFormat;
use App\Enums\BookStatus;
use App\Enums\EditionStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\Book;
use App\Models\User;
use App\Services\CatalogImport\PythonManifestImportService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Dịch vụ điều phối mỏng cho Kiểm duyệt & Phát hành Sách Hàng loạt sau nhập liệu.
 *
 * Luồng xử lý:
 * BulkPublishBooksCommand / BookController::bulkPublish()
 * -> BulkBookPublicationService::evaluateBookEligibility() / publishSelectedBooks()
 * -> Kiểm tra phân quyền `CatalogPolicy` (`update`, Book::class)
 * -> Tái xác thực từng cuốn ngay trước khi phát hành -> Gọi `BookCatalogService::updateBookStatus()`
 * -> Ghi `AuditLog` tập trung kèm `import_batch_id` (lũy đẳng, không ghi trùng khi sách đã phát hành).
 *
 * Quy tắc an toàn:
 * - Không bao giờ tự động chọn tất cả sách bản nháp trong CSDL; chỉ xử lý theo đợt nhập hoặc danh sách ID tường minh.
 * - Tách bạch rõ điều kiện hiển thị công khai (`display_eligible`) với khả năng mua hàng thực tế (`purchase_eligible`).
 * - Không bịa đặt giá bán, phiên bản, ISBN, hình ảnh hay số lượng tồn kho.
 */
class BulkBookPublicationService
{
    public function __construct(
        private readonly BookCatalogService $bookCatalog,
    ) {}

    /**
     * Liệt kê các đợt nhập sách / checkpoint có sẵn chứa ít nhất một Book ID thực tế trong CSDL.
     *
     * @return list<array{batch_id: string, source: string, updated_at: ?string, book_ids: list<int>}>
     */
    public function listAvailableBatches(): array
    {
        $batches = [];

        // 1. Checkpoint của công cụ nhập sách hàng loạt Python & AI
        if (Storage::disk('local')->exists(PythonManifestImportService::CHECKPOINT_PATH)) {
            $raw = json_decode((string) Storage::disk('local')->get(PythonManifestImportService::CHECKPOINT_PATH), true);
            if (is_array($raw) && ! empty($raw['batch_id'])) {
                $ids = collect((array) ($raw['completed_imports'] ?? []))
                    ->pluck('book_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(static fn (int $id): bool => $id > 0)
                    ->unique()
                    ->values()
                    ->all();

                if ($ids !== []) {
                    $batches[(string) $raw['batch_id']] = [
                        'batch_id' => (string) $raw['batch_id'],
                        'source' => 'checkpoint_python_importer',
                        'updated_at' => isset($raw['updated_at']) ? (string) $raw['updated_at'] : null,
                        'book_ids' => $ids,
                    ];
                }
            }
        }

        // 2. Quét `books.import_metadata->import_batch_id` trong CSDL
        if (Schema::hasTable('books') && Schema::hasColumn('books', 'import_metadata')) {
            $booksWithMeta = Book::query()
                ->whereNotNull('import_metadata')
                ->latest('id')
                ->get(['id', 'import_metadata', 'created_at']);

            foreach ($booksWithMeta as $b) {
                $meta = is_array($b->import_metadata) ? $b->import_metadata : [];
                $batchId = trim((string) ($meta['import_batch_id'] ?? ''));
                if ($batchId === '') {
                    continue;
                }
                if (! isset($batches[$batchId])) {
                    $batches[$batchId] = [
                        'batch_id' => $batchId,
                        'source' => 'database_metadata',
                        'updated_at' => $b->created_at?->toIso8601String(),
                        'book_ids' => [],
                    ];
                }
                if (! in_array((int) $b->id, $batches[$batchId]['book_ids'], true)) {
                    $batches[$batchId]['book_ids'][] = (int) $b->id;
                }
            }
        }

        $list = array_values($batches);
        usort($list, static fn (array $a, array $b): int => strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? '')));

        return $list;
    }

    /**
     * Nạp danh sách đối tượng `Book` cùng đầy đủ quan hệ kiểm định cho tập ID tường minh.
     *
     * @param  list<int>  $bookIds
     * @return EloquentCollection<int, Book>
     */
    public function loadBooksForReview(array $bookIds): EloquentCollection
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $bookIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return new EloquentCollection;
        }

        $relations = ['authors', 'publisher', 'editions'];
        if (Schema::hasTable('book_images')) {
            $relations[] = 'images';
        }

        return Book::query()
            ->whereIn('id', $cleanIds)
            ->with($relations)
            ->orderBy('id')
            ->get();
    }

    /**
     * Đánh giá chi tiết 12 tiêu chí kiểm duyệt & điều kiện phát hành cho một cuốn sách.
     *
     * Tách bạch:
     * - `display_eligible`: đủ điều kiện hiển thị công khai trên Storefront (tiêu đề, ảnh bìa chính,
     *   ít nhất 1 phiên bản đang bán `active` kèm giá bán VNĐ > 0).
     * - `purchase_eligible`: đủ điều kiện mua hàng thực tế (có bản eBook `active` HOẶC bản in `active` có `stock_quantity > 0`).
     *
     * @return array{
     *     book_id: int,
     *     title: string,
     *     import_batch: string,
     *     metadata_completeness: string,
     *     has_primary_cover: bool,
     *     additional_images_count: int,
     *     current_status: string,
     *     current_status_label: string,
     *     has_active_edition: bool,
     *     has_approved_price: bool,
     *     inventory_summary: string,
     *     display_eligible: bool,
     *     purchase_eligible: bool,
     *     blocked_reasons: list<string>
     * }
     */
    public function evaluateBookEligibility(Book $book, ?string $batchId = null): array
    {
        $missingMeta = [];
        if (trim((string) $book->title) === '') {
            $missingMeta[] = 'tiêu đề';
        }
        if ($book->authors->isEmpty()) {
            $missingMeta[] = 'tác giả';
        }
        if ($book->publisher === null) {
            $missingMeta[] = 'NXB';
        }
        if (trim((string) ($book->description ?? '')) === '') {
            $missingMeta[] = 'mô tả';
        }

        $metaSummary = $missingMeta === [] ? 'Đầy đủ' : ('Thiếu: '.implode(', ', $missingMeta));
        $hasPrimaryCover = $book->cover_path !== null && trim((string) $book->cover_path) !== '';
        $totalImages = $book->relationLoaded('images') ? $book->images->count() : 0;
        $additionalImages = $hasPrimaryCover ? max(0, $totalImages - 1) : $totalImages;

        $activeEditions = $book->editions->filter(
            static fn ($e): bool => ($e->status instanceof EditionStatus ? $e->status : EditionStatus::tryFrom((string) $e->status)) === EditionStatus::Active,
        );
        $hasActiveEdition = $activeEditions->isNotEmpty();
        $pricedActiveEditions = $activeEditions->filter(static fn ($e): bool => (int) $e->price_vnd > 0);
        $hasApprovedPrice = $pricedActiveEditions->isNotEmpty();

        $printedStockTotal = $activeEditions
            ->filter(static fn ($e): bool => ($e->format instanceof BookFormat ? $e->format : BookFormat::tryFrom((string) $e->format)) === BookFormat::Printed)
            ->sum(static fn ($e): int => max(0, (int) $e->stock_quantity));
        $hasActiveEbook = $activeEditions->contains(
            static fn ($e): bool => ($e->format instanceof BookFormat ? $e->format : BookFormat::tryFrom((string) $e->format)) === BookFormat::Ebook,
        );

        $purchaseEligible = $hasApprovedPrice && ($hasActiveEbook || $printedStockTotal > 0);
        $inventorySummary = match (true) {
            ! $hasActiveEdition => 'Chưa có phiên bản bán',
            $hasActiveEbook && $printedStockTotal > 0 => "Sách in ({$printedStockTotal}) + eBook",
            $hasActiveEbook => 'Bản quyền eBook (sẵn sàng mua)',
            $printedStockTotal > 0 => "Còn {$printedStockTotal} cuốn (sẵn sàng mua)",
            default => '0 cuốn (chỉ hiển thị, chưa thể mua)',
        };

        $blockedReasons = [];
        if (trim((string) $book->title) === '') {
            $blockedReasons[] = 'Thiếu tiêu đề tác phẩm';
        }
        if (! $hasPrimaryCover) {
            $blockedReasons[] = 'Thiếu ảnh bìa chính';
        }
        if (! $hasActiveEdition) {
            $blockedReasons[] = 'Chưa có phiên bản Đang bán (active)';
        } elseif (! $hasApprovedPrice) {
            $blockedReasons[] = 'Chưa có giá bán VNĐ hợp lệ (> 0)';
        }

        $statusEnum = $book->status instanceof BookStatus
            ? $book->status
            : (BookStatus::tryFrom((string) $book->status) ?? BookStatus::Draft);

        $resolvedBatch = $batchId
            ?? (is_array($book->import_metadata) ? (string) ($book->import_metadata['import_batch_id'] ?? '') : '');

        return [
            'book_id' => (int) $book->id,
            'title' => (string) $book->title,
            'import_batch' => $resolvedBatch !== '' ? $resolvedBatch : 'Chọn thủ công',
            'metadata_completeness' => $metaSummary,
            'has_primary_cover' => $hasPrimaryCover,
            'additional_images_count' => $additionalImages,
            'current_status' => $statusEnum->value,
            'current_status_label' => $statusEnum->label(),
            'has_active_edition' => $hasActiveEdition,
            'has_approved_price' => $hasApprovedPrice,
            'inventory_summary' => $inventorySummary,
            'display_eligible' => $blockedReasons === [],
            'purchase_eligible' => $purchaseEligible,
            'blocked_reasons' => $blockedReasons,
        ];
    }

    /**
     * Phát hành hàng loạt các sách được chọn tường minh thông qua `BookCatalogService::updateBookStatus()`.
     *
     * @param  list<int>  $bookIds
     * @param  Closure(string): void|null  $onProgress
     * @return array{
     *     total_selected: int,
     *     published_count: int,
     *     already_published_count: int,
     *     blocked_count: int,
     *     failed_count: int,
     *     remaining_drafts_count: int,
     *     published_ids: list<int>,
     *     already_published_ids: list<int>,
     *     blocked_details: list<array{book_id: int, title: string, reasons: list<string>}>,
     *     failed_details: list<array{book_id: int, title: string, error: string}>
     * }
     *
     * @throws AuthorizationException
     */
    public function publishSelectedBooks(
        User $actor,
        array $bookIds,
        ?string $batchId = null,
        ?Closure $onProgress = null,
    ): array {
        if (! Gate::forUser($actor)->allows('update', Book::class)) {
            throw new AuthorizationException('Bạn không có quyền phát hành sách trong danh mục quản trị.');
        }

        $books = $this->loadBooksForReview($bookIds);
        $total = $books->count();

        $publishedIds = [];
        $alreadyPublishedIds = [];
        $blockedDetails = [];
        $failedDetails = [];
        $remainingDrafts = 0;

        foreach ($books->values() as $idx => $book) {
            $pos = str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT);
            $tot = str_pad((string) $total, 2, '0', STR_PAD_LEFT);
            $this->emit($onProgress, "[PHÁT HÀNH {$pos}/{$tot}] Đang kiểm tra sách #{$book->id} — {$book->title}...");

            // Tái nạp bản ghi mới nhất ngay trước khi phát hành
            $freshBook = $book->fresh(['authors', 'publisher', 'editions', ...(Schema::hasTable('book_images') ? ['images'] : [])]);
            if ($freshBook === null) {
                $failedDetails[] = ['book_id' => (int) $book->id, 'title' => (string) $book->title, 'error' => 'Bản ghi sách không còn tồn tại.'];
                continue;
            }

            if ($freshBook->status === BookStatus::Published) {
                $alreadyPublishedIds[] = (int) $freshBook->id;
                $this->emit($onProgress, '[BỎ QUA] Sách đã phát hành trước đó (không tạo nhật ký trùng).');
                continue;
            }

            $eval = $this->evaluateBookEligibility($freshBook, $batchId);
            if (! $eval['display_eligible']) {
                $blockedDetails[] = [
                    'book_id' => (int) $freshBook->id,
                    'title' => (string) $freshBook->title,
                    'reasons' => $eval['blocked_reasons'],
                ];
                if ($freshBook->status === BookStatus::Draft) {
                    $remainingDrafts++;
                }
                $this->emit($onProgress, '[CHẶN] Thiếu điều kiện bắt buộc: '.implode('; ', $eval['blocked_reasons']).'.');
                continue;
            }

            $this->emit($onProgress, '[HỢP LỆ] Đủ điều kiện hiển thị công khai.');

            $auditContext = [
                'bulk_publication' => true,
                'import_batch_id' => $batchId ?: ($eval['import_batch'] !== 'Chọn thủ công' ? $eval['import_batch'] : null),
                'purchase_eligible' => $eval['purchase_eligible'],
            ];
            $reason = $batchId !== null && $batchId !== ''
                ? "Phát hành hàng loạt sách \"{$freshBook->title}\" thuộc đợt nhập {$batchId}."
                : "Phát hành hàng loạt sách \"{$freshBook->title}\" từ giao diện kiểm duyệt.";

            try {
                $this->bookCatalog->updateBookStatus(
                    actor: $actor,
                    book: $freshBook,
                    newStatus: BookStatus::Published,
                    reason: $reason,
                    auditContext: $auditContext,
                );
                $publishedIds[] = (int) $freshBook->id;
                $this->emit($onProgress, '[THÀNH CÔNG] Đã phát hành.');
            } catch (DomainInvariantException $e) {
                $blockedDetails[] = [
                    'book_id' => (int) $freshBook->id,
                    'title' => (string) $freshBook->title,
                    'reasons' => [$e->getMessage()],
                ];
                if ($freshBook->fresh()?->status === BookStatus::Draft) {
                    $remainingDrafts++;
                }
                $this->emit($onProgress, "[CHẶN] {$e->getMessage()}");
            } catch (Throwable $e) {
                $failedDetails[] = [
                    'book_id' => (int) $freshBook->id,
                    'title' => (string) $freshBook->title,
                    'error' => $e->getMessage(),
                ];
                if ($freshBook->fresh()?->status === BookStatus::Draft) {
                    $remainingDrafts++;
                }
                $this->emit($onProgress, "[LỖI] Không thể phát hành: {$e->getMessage()}");
            }
        }

        return [
            'total_selected' => $total,
            'published_count' => count($publishedIds),
            'already_published_count' => count($alreadyPublishedIds),
            'blocked_count' => count($blockedDetails),
            'failed_count' => count($failedDetails),
            'remaining_drafts_count' => $remainingDrafts,
            'published_ids' => $publishedIds,
            'already_published_ids' => $alreadyPublishedIds,
            'blocked_details' => $blockedDetails,
            'failed_details' => $failedDetails,
        ];
    }

    private function emit(?Closure $onProgress, string $message): void
    {
        if ($onProgress !== null) {
            $onProgress($message);
        }
    }
}
