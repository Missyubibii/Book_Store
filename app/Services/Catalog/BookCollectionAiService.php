<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\AiTaskType;
use App\Enums\AuditAction;
use App\Enums\BookStatus;
use App\Enums\CollectionProposalStatus;
use App\Exceptions\DomainInvariantException;
use App\Models\Book;
use App\Models\BookCollection;
use App\Models\BookCollectionItem;
use App\Models\BookCollectionProposal;
use App\Models\User;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use App\Support\UnicodeText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dịch vụ tạo đề xuất tuyển chọn Bộ sưu tập sách bằng Gemini AI (tái sử dụng `GeminiModelRouter`).
 *
 * Luồng xử lý:
 * BookCollectionController::aiPropose -> BookCollectionAiService::generateProposal()
 * -> Nạp danh sách sách thực tế đang phát hành từ CSDL -> GeminiModelRouter::generate(CatalogEnrichment)
 * -> Đối chiếu chặt `book_id` với CSDL (tuyệt đối không bịa sách) -> Lưu `BookCollectionProposal` (pending)
 * -> Ghi 1 bản ghi `AuditLog` (`CollectionProposalGenerated`) trong `DB::transaction`.
 *
 * Quy tắc bất biến:
 * - Tuyệt đối KHÔNG tự động phát hành (`published`) hay ghi đè trực tiếp sách trong bộ sưu tập.
 * - Khi Gemini không khả dụng hoặc hết hạn mức, ném `DomainInvariantException` với thông báo tiếng Việt
 *   sạch (không lộ khóa API hay stack trace); bộ sưu tập thủ công và theo quy tắc vẫn hoạt động bình thường.
 */
class BookCollectionAiService
{
    public function __construct(
        private readonly GeminiModelRouter $geminiRouter,
        private readonly BookCollectionService $collectionService,
    ) {}

    /**
     * Tạo một đề xuất tuyển chọn sách bằng AI ở trạng thái `pending` chờ quản trị viên phê duyệt.
     */
    public function generateProposal(
        User $actor,
        BookCollection $collection,
        ?string $themeHint = null,
    ): BookCollectionProposal {
        $excludedBookIds = $collection->items()
            ->where('is_excluded', true)
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $candidates = Book::query()
            ->where('status', BookStatus::Published->value)
            ->whereHas('activeEditions')
            ->when($excludedBookIds !== [], static function (Builder $q) use ($excludedBookIds): void {
                $q->whereNotIn('books.id', $excludedBookIds);
            })
            ->with(['authors:id,name', 'categories:id,name'])
            ->latest('updated_at')
            ->limit(40)
            ->get(['id', 'title', 'language_code', 'publication_year', 'is_featured']);

        if ($candidates->isEmpty()) {
            throw new DomainInvariantException(
                'Hiện chưa có đủ tác phẩm sách đang phát hành để tạo đề xuất AI cho bộ sưu tập này.',
                'collection.ai_no_published_candidates',
            );
        }

        $allowedBookIds = [];
        $catalogLines = [];
        foreach ($candidates as $book) {
            $allowedBookIds[(int) $book->id] = true;
            $authorNames = $book->authors->pluck('name')->implode(', ');
            $categoryNames = $book->categories->pluck('name')->implode(', ');
            $catalogLines[] = sprintf(
                '- ID=%d | Tên="%s" | Tác giả="%s" | Thể loại="%s" | Ngôn ngữ=%s | Năm=%s',
                (int) $book->id,
                $book->title,
                $authorNames !== '' ? $authorNames : 'Chưa rõ',
                $categoryNames !== '' ? $categoryNames : 'Chưa phân loại',
                (string) ($book->language_code ?? 'vi'),
                $book->publication_year !== null ? (string) $book->publication_year : 'N/A',
            );
        }

        $maxItems = max(1, min(20, (int) $collection->max_items));
        $cleanHint = UnicodeText::normalize($themeHint);
        $prompt = $this->buildPrompt($collection, $catalogLines, $maxItems, $cleanHint);
        $schema = $this->proposalJsonSchema();

        try {
            $result = $this->geminiRouter->generate(
                task: AiTaskType::CatalogEnrichment,
                prompt: $prompt,
                jsonSchema: $schema,
                options: [
                    'temperature' => 0.3,
                    'max_output_tokens' => 1024,
                ],
            );
        } catch (AiProviderException|Throwable $exception) {
            Log::warning('book_collection_ai_proposal_failed', [
                'collection_id' => $collection->id,
                'error_class' => $exception::class,
            ]);

            $collection->update([
                'generation_status' => 'failed',
                'generation_source' => 'gemini_ai',
                'updated_by' => $actor->id,
            ]);

            throw new DomainInvariantException(
                'Dịch vụ gợi ý AI hiện tạm thời không khả dụng hoặc chưa cấu hình khóa truy cập hợp lệ. Bạn vẫn có thể quản lý bộ sưu tập thủ công hoặc theo quy tắc bình thường.',
                'collection.ai_provider_unavailable',
                503,
            );
        }

        $payload = is_array($result->json) ? $result->json : [];
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];

        $validatedBookIds = [];
        $itemsMeta = [];

        foreach ($rawItems as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $bookId = (int) ($entry['book_id'] ?? 0);
            if ($bookId <= 0 || ! isset($allowedBookIds[$bookId]) || in_array($bookId, $validatedBookIds, true)) {
                continue;
            }

            $validatedBookIds[] = $bookId;
            $itemRationale = UnicodeText::normalize(isset($entry['rationale']) ? (string) $entry['rationale'] : null);
            $itemsMeta[(string) $bookId] = [
                'rationale' => $itemRationale,
                'rank' => count($validatedBookIds),
            ];

            if (count($validatedBookIds) >= $maxItems) {
                break;
            }
        }

        // Hỗ trợ trường hợp phản hồi trả về `book_ids` phẳng thay vì `items`.
        if ($validatedBookIds === [] && is_array($payload['book_ids'] ?? null)) {
            foreach ($payload['book_ids'] as $rawId) {
                $bookId = (int) $rawId;
                if ($bookId > 0 && isset($allowedBookIds[$bookId]) && ! in_array($bookId, $validatedBookIds, true)) {
                    $validatedBookIds[] = $bookId;
                    if (count($validatedBookIds) >= $maxItems) {
                        break;
                    }
                }
            }
        }

        if ($validatedBookIds === []) {
            $collection->update([
                'generation_status' => 'failed',
                'generation_source' => 'gemini_ai',
                'updated_by' => $actor->id,
            ]);

            throw new DomainInvariantException(
                'Phản hồi từ AI không chứa mã sách hợp lệ nào thuộc danh mục hiện có của Book_Store.',
                'collection.ai_no_valid_books_returned',
            );
        }

        // Bảo toàn sách đã ghim lên đầu danh sách đề xuất nếu có.
        $pinnedBookIds = $collection->items()
            ->where('is_pinned', true)
            ->where('is_excluded', false)
            ->pluck('book_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $finalBookIds = $pinnedBookIds;
        foreach ($validatedBookIds as $bookId) {
            if (! in_array($bookId, $finalBookIds, true)) {
                $finalBookIds[] = $bookId;
            }
        }

        return DB::transaction(function () use (
            $actor,
            $collection,
            $payload,
            $finalBookIds,
            $itemsMeta,
            $result,
            $cleanHint,
        ): BookCollectionProposal {
            /** @var BookCollectionProposal $proposal */
            $proposal = BookCollectionProposal::query()->create([
                'book_collection_id' => $collection->id,
                'status' => CollectionProposalStatus::Pending->value,
                'source' => 'gemini_ai',
                'proposed_title' => UnicodeText::normalize(isset($payload['proposed_title']) ? (string) $payload['proposed_title'] : null),
                'proposed_description' => UnicodeText::normalize(isset($payload['proposed_description']) ? (string) $payload['proposed_description'] : null),
                'proposed_theme' => UnicodeText::normalize(isset($payload['proposed_theme']) ? (string) $payload['proposed_theme'] : $cleanHint),
                'proposed_book_ids' => $finalBookIds,
                'proposed_items_meta' => $itemsMeta !== [] ? $itemsMeta : null,
                'ai_model' => $result->actualModel,
                'rationale' => UnicodeText::normalize(isset($payload['rationale']) ? (string) $payload['rationale'] : null)
                    ?? 'Đề xuất tuyển chọn sách từ AI dựa trên danh mục hiện có.',
                'proposed_by' => $actor->id,
            ]);

            $collection->update([
                'generation_status' => 'generated',
                'generation_source' => 'gemini_ai',
                'updated_by' => $actor->id,
            ]);

            $this->collectionService->recordAuditLog(
                action: AuditAction::CollectionProposalGenerated,
                collection: $collection,
                oldValues: null,
                newValues: [
                    'proposal_id' => $proposal->id,
                    'source' => 'gemini_ai',
                    'ai_model' => $result->actualModel,
                    'proposed_book_ids' => $finalBookIds,
                ],
                reason: "Tạo đề xuất tuyển chọn AI #{$proposal->id} cho bộ sưu tập \"{$collection->title}\".",
                actor: $actor,
            );

            return $proposal;
        });
    }

    /**
     * Xây dựng prompt tiếng Việt chặt chẽ, chỉ cho phép AI chọn từ danh sách ID thực tế có trong CSDL.
     *
     * @param  list<string>  $catalogLines
     */
    private function buildPrompt(
        BookCollection $collection,
        array $catalogLines,
        int $maxItems,
        ?string $themeHint,
    ): string {
        $lines = [
            'Bạn là biên tập viên danh mục sách của nhà sách Book_Store tại Việt Nam.',
            'Hãy đề xuất tối đa '.$maxItems.' cuốn sách phù hợp nhất cho bộ sưu tập sau:',
            '- Tên bộ sưu tập: '.$collection->title,
            '- Mô tả hiện tại: '.($collection->description ?: 'Chưa có mô tả'),
        ];

        if ($themeHint !== null && $themeHint !== '') {
            $lines[] = '- Gợi ý chủ đề từ quản trị viên: '.$themeHint;
        }

        $lines[] = '';
        $lines[] = 'QUY TẮC BẮT BUỘC:';
        $lines[] = '1. CHỈ ĐƯỢC chọn `book_id` tồn tại trong danh sách sách thực tế bên dưới. TUYỆT ĐỐI KHÔNG tự bịa ID hoặc tên sách mới.';
        $lines[] = '2. Viết toàn bộ tiêu đề đề xuất, mô tả và lý do chọn bằng tiếng Việt tự nhiên, ngắn gọn.';
        $lines[] = '3. Trả về đúng định dạng JSON theo lược đồ đã khai báo.';
        $lines[] = '';
        $lines[] = 'DANH SÁCH SÁCH THỰC TẾ TRONG KHO DANH MỤC BOOK_STORE:';

        return implode("\n", array_merge($lines, $catalogLines));
    }

    /**
     * Lược đồ JSON có cấu trúc cho đầu ra đề xuất bộ sưu tập từ Gemini.
     *
     * @return array<string, mixed>
     */
    private function proposalJsonSchema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'proposed_title' => ['type' => 'STRING'],
                'proposed_description' => ['type' => 'STRING'],
                'proposed_theme' => ['type' => 'STRING'],
                'rationale' => ['type' => 'STRING'],
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'book_id' => ['type' => 'INTEGER'],
                            'rationale' => ['type' => 'STRING'],
                        ],
                        'required' => ['book_id'],
                    ],
                ],
            ],
            'required' => ['rationale', 'items'],
        ];
    }
}
