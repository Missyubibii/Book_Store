<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BookStatus;
use App\Enums\CollectionPlacement;
use App\Enums\CollectionStatus;
use App\Enums\CollectionType;
use App\Exceptions\DomainInvariantException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\ManageCollectionItemsRequest;
use App\Http\Requests\Admin\Catalog\SaveBookCollectionRequest;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookCollection;
use App\Models\BookCollectionProposal;
use App\Models\BookTag;
use App\Services\Catalog\BookCollectionAiService;
use App\Services\Catalog\BookCollectionService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Điều phối HTTP mỏng cho quản trị Bộ sưu tập sách thông minh.
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`)
 * -> BookCollectionController -> Gate (CatalogPolicy) / FormRequest
 * -> BookCollectionService / BookCollectionAiService -> Blade View / Redirect + Flash tiếng Việt.
 */
class BookCollectionController extends Controller
{
    public function __construct(
        private readonly BookCollectionService $collections,
        private readonly BookCollectionAiService $aiCollections,
    ) {}

    /**
     * Danh sách bộ sưu tập quản trị kèm thẻ KPI và bộ lọc.
     *
     * Entry point: GET /quan-tri/bo-suu-tap (`admin.collections.index`)
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Book::class);

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'type' => trim((string) $request->query('type', '')),
            'status' => trim((string) $request->query('status', '')),
            'placement' => trim((string) $request->query('placement', '')),
        ];

        return view('admin.collections.index', [
            'collections' => $this->collections->paginateAdminCollections($filters),
            'summary' => $this->collections->summaryMetrics(),
            'filters' => $filters,
            'typeOptions' => CollectionType::cases(),
            'statusOptions' => CollectionStatus::cases(),
            'placementOptions' => CollectionPlacement::cases(),
        ]);
    }

    /**
     * Biểu mẫu tạo mới bộ sưu tập.
     *
     * Entry point: GET /quan-tri/bo-suu-tap/tao-moi (`admin.collections.create`)
     */
    public function create(): View
    {
        Gate::authorize('create', Book::class);

        return view('admin.collections.create', $this->formOptions());
    }

    /**
     * Lưu mới bộ sưu tập sách và chuyển sang trang chi tiết.
     *
     * Entry point: POST /quan-tri/bo-suu-tap (`admin.collections.store`)
     */
    public function store(SaveBookCollectionRequest $request): RedirectResponse
    {
        Gate::authorize('create', Book::class);

        try {
            $collection = $this->collections->createCollection(
                actor: $request->user(),
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã tạo bộ sưu tập \"{$collection->title}\".");
    }

    /**
     * Chi tiết bộ sưu tập: quản lý sách thành viên, ghim/loại trừ, làm mới quy tắc, đề xuất AI và lịch sử kiểm toán.
     *
     * Entry point: GET /quan-tri/bo-suu-tap/{collection} (`admin.collections.show`)
     */
    public function show(BookCollection $collection): View
    {
        Gate::authorize('view', Book::class);

        $collection->load([
            'creator',
            'updater',
            'approver',
            'items.book.authors',
            'items.book.activeEditions',
            'pendingProposals.proposer',
            'proposals' => static fn ($q) => $q->with(['proposer', 'reviewer'])->limit(10),
        ]);

        $existingBookIds = $collection->items
            ->where('is_excluded', false)
            ->pluck('book_id')
            ->all();

        $availableBooks = Book::query()
            ->where('status', BookStatus::Published->value)
            ->whereHas('activeEditions')
            ->when($existingBookIds !== [], static fn ($q) => $q->whereNotIn('id', $existingBookIds))
            ->with('authors:id,name')
            ->orderBy('title')
            ->limit(100)
            ->get(['id', 'title', 'language_code', 'publication_year']);

        // Nạp bản đồ sách phục vụ đối chiếu chênh lệch (diff) trên các đề xuất đang chờ duyệt.
        $proposalBookIds = $collection->pendingProposals
            ->flatMap(static fn (BookCollectionProposal $proposal): array => array_map('intval', (array) $proposal->proposed_book_ids))
            ->unique()
            ->values()
            ->all();

        $proposalBookMap = $proposalBookIds !== []
            ? Book::query()->whereIn('id', $proposalBookIds)->get(['id', 'title', 'slug'])->keyBy('id')
            : collect();

        return view('admin.collections.show', [
            'collection' => $collection,
            'statusOptions' => CollectionStatus::cases(),
            'rulePresetLabels' => BookCollectionService::rulePresetLabels(),
            'availableBooks' => $availableBooks,
            'proposalBookMap' => $proposalBookMap,
            'auditLogs' => $this->collections->recentAuditLogs($collection, 15),
        ]);
    }

    /**
     * Biểu mẫu chỉnh sửa cấu hình bộ sưu tập.
     *
     * Entry point: GET /quan-tri/bo-suu-tap/{collection}/chinh-sua (`admin.collections.edit`)
     */
    public function edit(BookCollection $collection): View
    {
        Gate::authorize('update', Book::class);

        return view('admin.collections.edit', array_merge($this->formOptions(), [
            'collection' => $collection,
        ]));
    }

    /**
     * Cập nhật cấu hình bộ sưu tập.
     *
     * Entry point: PUT /quan-tri/bo-suu-tap/{collection} (`admin.collections.update`)
     */
    public function update(SaveBookCollectionRequest $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $updated = $this->collections->updateCollection(
                actor: $request->user(),
                collection: $collection,
                data: $request->validated(),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->withInput()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $updated)
            ->with('success', "Đã cập nhật cấu hình bộ sưu tập \"{$updated->title}\".");
    }

    /**
     * Xóa bộ sưu tập (không ảnh hưởng đến tác phẩm sách gốc).
     *
     * Entry point: DELETE /quan-tri/bo-suu-tap/{collection} (`admin.collections.destroy`)
     */
    public function destroy(Request $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('delete', Book::class);

        $title = $collection->title;

        try {
            $this->collections->deleteCollection($request->user(), $collection);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.index')
            ->with('success', "Đã xóa bộ sưu tập \"{$title}\".");
    }

    /**
     * Chuyển đổi trạng thái vòng đời bộ sưu tập.
     *
     * Entry point: PATCH /quan-tri/bo-suu-tap/{collection}/trang-thai (`admin.collections.status.update`)
     */
    public function updateStatus(Request $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(CollectionStatus::values())],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [], [
            'status' => 'trạng thái mới',
            'reason' => 'lý do chuyển trạng thái',
        ]);

        try {
            $targetStatus = CollectionStatus::from((string) $validated['status']);
            $updated = $this->collections->transitionStatus(
                actor: $request->user(),
                collection: $collection,
                targetStatus: $targetStatus,
                reason: isset($validated['reason']) ? (string) $validated['reason'] : null,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $updated)
            ->with('success', "Đã chuyển trạng thái bộ sưu tập sang \"{$updated->status->label()}\".");
    }

    /**
     * Thêm tác phẩm sách vào bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/sach (`admin.collections.items.store`)
     */
    public function addItem(ManageCollectionItemsRequest $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validated();
        $book = Book::query()->findOrFail((int) $validated['book_id']);

        try {
            $this->collections->addBook(
                actor: $request->user(),
                collection: $collection,
                book: $book,
                rationale: isset($validated['rationale']) ? (string) $validated['rationale'] : null,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã thêm sách \"{$book->title}\" vào bộ sưu tập.");
    }

    /**
     * Gỡ tác phẩm sách khỏi bộ sưu tập.
     *
     * Entry point: DELETE /quan-tri/bo-suu-tap/{collection}/sach/{book} (`admin.collections.items.destroy`)
     */
    public function removeItem(Request $request, BookCollection $collection, Book $book): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $this->collections->removeBook($request->user(), $collection, $book);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã gỡ sách \"{$book->title}\" khỏi bộ sưu tập.");
    }

    /**
     * Bật/tắt ghim một sách thành viên trong bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/sach/{book}/ghim (`admin.collections.items.pin`)
     */
    public function togglePin(Request $request, BookCollection $collection, Book $book): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $item = $this->collections->togglePin($request->user(), $collection, $book);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        $message = $item->is_pinned
            ? "Đã ghim sách \"{$book->title}\" lên đầu bộ sưu tập."
            : "Đã bỏ ghim sách \"{$book->title}\".";

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', $message);
    }

    /**
     * Bật/tắt loại trừ một sách thành viên trong bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/sach/{book}/loai-tru (`admin.collections.items.exclude`)
     */
    public function toggleExclude(Request $request, BookCollection $collection, Book $book): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $item = $this->collections->toggleExclude($request->user(), $collection, $book);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        $message = $item->is_excluded
            ? "Đã loại trừ sách \"{$book->title}\" khỏi bộ sưu tập."
            : "Đã khôi phục hiển thị sách \"{$book->title}\" trong bộ sưu tập.";

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', $message);
    }

    /**
     * Cập nhật thứ tự sắp xếp các sách trong bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/sap-xep (`admin.collections.items.reorder`)
     */
    public function reorderItems(ManageCollectionItemsRequest $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $this->collections->reorderItems(
                actor: $request->user(),
                collection: $collection,
                orderedBookIds: array_map('intval', (array) $request->validated('ordered_book_ids')),
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', 'Đã cập nhật thứ tự hiển thị sách trong bộ sưu tập.');
    }

    /**
     * Làm mới danh sách sách theo quy tắc cho bộ sưu tập loại `rule_based`.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/lam-moi (`admin.collections.refresh`)
     */
    public function refresh(Request $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        try {
            $result = $this->collections->refreshRuleBasedCollection($request->user(), $collection);
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        $proposalId = $result['proposal']?->id;
        $message = match ($result['mode']) {
            'proposal' => "Đã tạo đề xuất làm mới #{$proposalId} sẵn sàng rà soát. Danh sách hiện tại chưa thay đổi cho đến khi bạn nhấn \"Phê duyệt & Áp dụng\"."
                .($result['notice'] ? ' '.$result['notice'] : ''),
            'empty_notice' => (string) ($result['notice'] ?? 'Không tìm thấy sách phù hợp với quy tắc.'),
            default => 'Đã hoàn tất kiểm tra làm mới bộ sưu tập.'
                .($result['notice'] ? ' '.$result['notice'] : ''),
        };

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', $message);
    }

    /**
     * Yêu cầu AI đề xuất danh sách sách chờ phê duyệt (không tự động phát hành).
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/de-xuat-ai (`admin.collections.ai-propose`)
     */
    public function aiPropose(Request $request, BookCollection $collection): RedirectResponse
    {
        Gate::authorize('update', Book::class);

        $validated = $request->validate([
            'theme_hint' => ['nullable', 'string', 'max:300'],
        ], [], [
            'theme_hint' => 'gợi ý chủ đề',
        ]);

        try {
            $proposal = $this->aiCollections->generateProposal(
                actor: $request->user(),
                collection: $collection,
                themeHint: isset($validated['theme_hint']) ? (string) $validated['theme_hint'] : null,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã tạo đề xuất AI #{$proposal->id} ở trạng thái chờ phê duyệt. Vui lòng rà soát trước khi áp dụng.");
    }

    /**
     * Phê duyệt một đề xuất cập nhật bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/de-xuat/{proposal}/phe-duyet (`admin.collections.proposals.approve`)
     */
    public function approveProposal(
        Request $request,
        BookCollection $collection,
        BookCollectionProposal $proposal,
    ): RedirectResponse {
        Gate::authorize('update', Book::class);

        if ((int) $proposal->book_collection_id !== (int) $collection->id) {
            abort(404);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'review_notes' => 'ghi chú phê duyệt',
        ]);

        try {
            $this->collections->approveProposal(
                actor: $request->user(),
                proposal: $proposal,
                reviewNotes: isset($validated['review_notes']) ? (string) $validated['review_notes'] : null,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã phê duyệt và áp dụng đề xuất #{$proposal->id}.");
    }

    /**
     * Từ chối một đề xuất cập nhật bộ sưu tập.
     *
     * Entry point: POST /quan-tri/bo-suu-tap/{collection}/de-xuat/{proposal}/tu-choi (`admin.collections.proposals.reject`)
     */
    public function rejectProposal(
        Request $request,
        BookCollection $collection,
        BookCollectionProposal $proposal,
    ): RedirectResponse {
        Gate::authorize('update', Book::class);

        if ((int) $proposal->book_collection_id !== (int) $collection->id) {
            abort(404);
        }

        $validated = $request->validate([
            'review_notes' => ['nullable', 'string', 'max:500'],
        ], [], [
            'review_notes' => 'lý do từ chối',
        ]);

        try {
            $this->collections->rejectProposal(
                actor: $request->user(),
                proposal: $proposal,
                reviewNotes: isset($validated['review_notes']) ? (string) $validated['review_notes'] : null,
            );
        } catch (DomainInvariantException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.collections.show', $collection)
            ->with('success', "Đã từ chối đề xuất #{$proposal->id}.");
    }

    /**
     * Tập dữ liệu chọn dùng chung cho biểu mẫu tạo và chỉnh sửa bộ sưu tập.
     *
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'typeOptions' => CollectionType::cases(),
            'statusOptions' => CollectionStatus::cases(),
            'placementOptions' => CollectionPlacement::cases(),
            'rulePresetLabels' => BookCollectionService::rulePresetLabels(),
            'categoryOptions' => BookCategory::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'tagOptions' => Schema::hasTable('book_tags')
                ? BookTag::query()->orderBy('name')->get(['id', 'name'])
                : collect(),
        ];
    }
}
