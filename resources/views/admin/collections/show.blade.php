{{--
    Chi tiết & Điều hành Bộ sưu tập sách (Book_Store — Liquid White)
    - Entry point: GET /quan-tri/bo-suu-tap/{collection} (`admin.collections.show`)
    - Bố cục ưu tiên nghiệp vụ:
      1. Đầu trang gọn (Breadcrumb, Tiêu đề, Trạng thái, Loại, Vị trí, Hành động chính)
      2. 4 thẻ tổng quan nhỏ gọn (Số sách, Đề xuất chờ duyệt, Trạng thái, Phê duyệt gần nhất)
      3. Không gian làm việc chính: Danh sách sách thành viên (ảnh bìa, tác giả, nguồn, ghim/loại trừ, cảnh báo bản nháp)
      4. Không gian đề xuất AI & Làm mới theo quy tắc (Tạo đề xuất -> Đối chiếu thay đổi -> Phê duyệt & Áp dụng)
      5. Thông tin chi tiết, chuyển trạng thái vòng đời & vùng thao tác nguy hiểm tách biệt
      6. Nhật ký hoạt động gần đây kèm liên kết tới Nhật ký hoạt động hệ thống
--}}
@extends('layouts.admin')

@section('title', $collection->title . ' — Bộ sưu tập sách — Book_Store')
@section('header_title', 'Chi tiết bộ sưu tập')

@php
    $visibleItems = $collection->items->where('is_excluded', false)->values();
    $excludedItems = $collection->items->where('is_excluded', true)->values();
    $pinnedCount = $visibleItems->where('is_pinned', true)->count();
    $currentVisibleIds = $visibleItems->pluck('book_id')->map(fn ($id) => (int) $id)->all();
    $ruleConfig = is_array($collection->rule_config) ? $collection->rule_config : [];
    $presetKey = (string) ($ruleConfig['preset'] ?? '');
@endphp

@section('content')
<div class="bs-ad-dashboard-canvas">
    {{-- ==================== A. COMPACT PAGE HEADER ==================== --}}
    <x-admin.page-header
        :title="$collection->title"
        :subtitle="$collection->description ?: 'Quản trị sách thành viên, rà soát đề xuất và cấu hình hiển thị.'"
    >
        <x-slot:breadcrumb>
            <nav class="bs-ad-breadcrumb" aria-label="Đường dẫn điều hướng">
                <a href="{{ route('admin.dashboard') }}">Tổng quan quản trị</a>
                <span aria-hidden="true">/</span>
                <a href="{{ route('admin.collections.index') }}">Bộ sưu tập sách</a>
                <span aria-hidden="true">/</span>
                <span aria-current="page">{{ $collection->title }}</span>
            </nav>
        </x-slot:breadcrumb>

        <x-slot:actions>
            <x-admin.status-badge :variant="$collection->status->badgeVariant()" :dot="true">
                {{ $collection->status->label() }}
            </x-admin.status-badge>
            <x-admin.status-badge variant="neutral">{{ $collection->type->label() }}</x-admin.status-badge>
            <x-admin.status-badge variant="neutral">{{ $collection->placement->label() }}</x-admin.status-badge>

            @if ($collection->isPublished())
                <x-admin.button variant="secondary" size="sm" :href="route('storefront.collections.show', $collection->slug)" target="_blank">
                    Xem trên cửa hàng
                </x-admin.button>
            @endif
            <x-admin.button variant="primary" size="sm" :href="route('admin.collections.edit', $collection)">
                Chỉnh sửa cấu hình
            </x-admin.button>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.collections.index')">
                Danh sách
            </x-admin.button>
        </x-slot:actions>
    </x-admin.page-header>

    {{-- ==================== B. COMPACT OVERVIEW METRICS ==================== --}}
    <div class="bs-ad-kpi-grid" aria-label="Tóm tắt bộ sưu tập">
        <x-admin.kpi-card
            label="Sách thành viên"
            :value="$visibleItems->count() . ' / ' . $collection->max_items"
            :subtext="$pinnedCount . ' sách ghim · ' . $excludedItems->count() . ' loại trừ'"
            variant="blue"
        />

        <x-admin.kpi-card
            label="Đề xuất chờ duyệt"
            :value="number_format($collection->pendingProposals->count(), 0, ',', '.')"
            :subtext="$collection->pendingProposals->isNotEmpty() ? 'Cần đối chiếu trước khi áp dụng' : 'Không có đề xuất tồn đọng'"
            variant="amber"
        />

        <x-admin.kpi-card
            label="Trạng thái phát hành"
            :value="$collection->status->label()"
            :subtext="'Vị trí: ' . $collection->placement->label() . ' · Ưu tiên #' . $collection->display_priority"
            variant="green"
        />

        <x-admin.kpi-card
            label="Phê duyệt gần nhất"
            :value="$collection->approved_at?->format('d/m/Y H:i') ?? 'Chưa phê duyệt'"
            :subtext="$collection->approver?->name ? ('Bởi ' . $collection->approver->name) : ('Làm mới: ' . ($collection->last_refreshed_at?->format('d/m/Y H:i') ?? 'Chưa thực hiện'))"
            variant="purple"
        />
    </div>

    {{-- ==================== C. PRIMARY WORKSPACE: BOOK MEMBERSHIP ==================== --}}
    <x-admin.preview-card
        title="Sách thành viên trong bộ sưu tập"
        :count="$visibleItems->count() . ' hiển thị'"
        subtitle="Sách được ghim luôn xuất hiện đầu tiên và được bảo toàn khi làm mới; sách bản nháp tự động ẩn trên cửa hàng."
        heading-id="collection-items-heading"
    >
        <form method="POST" action="{{ route('admin.collections.items.store', $collection) }}" class="bs-ad-col-toolbar" data-admin-form>
            @csrf
            <div class="bs-ad-col-toolbar-grow">
                <label for="add-book-select" class="bs-sr-only">Chọn tác phẩm đang phát hành để thêm</label>
                <select id="add-book-select" name="book_id" class="bs-ad-select" required>
                    <option value="">-- Chọn tác phẩm đang phát hành để thêm --</option>
                    @foreach ($availableBooks as $candidateBook)
                        <option value="{{ $candidateBook->id }}">
                            {{ $candidateBook->title }}
                            @if ($candidateBook->authors->isNotEmpty())
                                — {{ $candidateBook->authors->pluck('name')->implode(', ') }}
                            @endif
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="bs-ad-col-toolbar-note">
                <label for="add-book-rationale" class="bs-sr-only">Ghi chú tuyển chọn</label>
                <input
                    id="add-book-rationale"
                    type="text"
                    name="rationale"
                    class="bs-ad-input"
                    maxlength="500"
                    placeholder="Ghi chú tuyển chọn (tùy chọn)..."
                >
            </div>
            <x-admin.button type="submit" variant="primary" size="sm">Thêm vào bộ sưu tập</x-admin.button>
        </form>

        @if ($collection->items->isEmpty())
            <x-admin.empty-state
                title="Chưa có sách nào trong bộ sưu tập"
                description="Chọn thêm sách thủ công ở thanh phía trên, hoặc sử dụng khu vực Đề xuất tuyển chọn bên dưới."
            />
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th style="width: 4.25rem;">Thứ tự</th>
                        <th>Tác phẩm sách</th>
                        <th style="width: 7.5rem;">Nguồn</th>
                        <th>Hiển thị &amp; Ghim</th>
                        <th class="text-right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($collection->items as $item)
                        @php
                            $book = $item->book;
                            $isPubliclyEligible = $book !== null
                                && $book->status === \App\Enums\BookStatus::Published
                                && $book->activeEditions->isNotEmpty();
                            $authorNames = ($book && $book->relationLoaded('authors') && $book->authors->isNotEmpty())
                                ? $book->authors->pluck('name')->implode(', ')
                                : null;
                        @endphp
                        <tr>
                            <td><span class="bs-ad-col-order-pill">#{{ $item->sort_order }}</span></td>
                            <td>
                                @if ($book)
                                    <div class="bs-ad-col-book-cell">
                                        <div class="bs-ad-col-thumb" aria-hidden="true">
                                            @if ($book->coverUrl())
                                                <img src="{{ $book->coverUrl() }}" alt="" loading="lazy">
                                            @else
                                                <span>{{ mb_strtoupper(mb_substr($book->title, 0, 2)) }}</span>
                                            @endif
                                        </div>
                                        <div class="bs-ad-col-book-meta">
                                            <a href="{{ route('admin.books.show', $book) }}" class="bs-ad-table-link">
                                                {{ $book->title }}
                                            </a>
                                            @if ($authorNames)
                                                <div class="bs-ad-muted-meta">{{ $authorNames }}</div>
                                            @endif
                                            @if ($item->rationale)
                                                <div class="bs-ad-muted-meta">{{ $item->rationale }}</div>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <span class="bs-ad-muted-meta">Sách #{{ $item->book_id }}</span>
                                @endif
                            </td>
                            <td>
                                {{ match ($item->source) {
                                    'rule_engine' => 'Quy tắc',
                                    'gemini_ai' => 'Đề xuất AI',
                                    default => 'Thủ công',
                                } }}
                            </td>
                            <td>
                                <div class="bs-ad-col-badges">
                                    @if ($item->is_pinned)
                                        <x-admin.status-badge variant="brand">Đã ghim</x-admin.status-badge>
                                    @endif
                                    @if ($item->is_excluded)
                                        <x-admin.status-badge variant="danger">Đã loại trừ</x-admin.status-badge>
                                    @endif
                                    @if (! $item->is_excluded && ! $isPubliclyEligible)
                                        <x-admin.status-badge variant="warning">Không đủ điều kiện hiển thị công khai</x-admin.status-badge>
                                    @elseif (! $item->is_pinned && ! $item->is_excluded)
                                        <x-admin.status-badge variant="success">Hiển thị</x-admin.status-badge>
                                    @endif
                                </div>
                                @if (! $item->is_excluded && ! $isPubliclyEligible)
                                    <div class="bs-ad-muted-meta bs-ad-col-warning-note">
                                        Sách hiện đang ở trạng thái {{ $book?->status?->label() ?? 'Không khả dụng' }} hoặc chưa có phiên bản đang bán — tự động ẩn trên toàn bộ cửa hàng công khai nhưng vẫn giữ nguyên thứ tự và trạng thái ghim trong quản trị.
                                    </div>
                                @endif
                            </td>
                            <td class="text-right">
                                @if ($book)
                                    <div class="bs-ad-inline-actions bs-ad-col-row-actions">
                                        <form method="POST" action="{{ route('admin.collections.items.pin', [$collection, $book]) }}">
                                            @csrf
                                            <x-admin.button type="submit" variant="secondary" size="sm">
                                                {{ $item->is_pinned ? 'Bỏ ghim' : 'Ghim' }}
                                            </x-admin.button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.collections.items.exclude', [$collection, $book]) }}">
                                            @csrf
                                            <x-admin.button type="submit" variant="secondary" size="sm">
                                                {{ $item->is_excluded ? 'Khôi phục' : 'Loại trừ' }}
                                            </x-admin.button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.collections.items.destroy', [$collection, $book]) }}">
                                            @csrf
                                            @method('DELETE')
                                            <x-admin.button type="submit" variant="danger-soft" size="sm">Gỡ</x-admin.button>
                                        </form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>
        @endif

        @if ($excludedItems->isNotEmpty())
            <p class="bs-ad-help bs-ad-col-footnote">
                Đang có {{ $excludedItems->count() }} sách bị loại trừ; hệ thống sẽ không tự động thêm lại khi làm mới quy tắc hoặc phê duyệt đề xuất.
            </p>
        @endif
    </x-admin.preview-card>

    {{-- ==================== D. AI & RULE-BASED PROPOSAL WORKSPACE ==================== --}}
    <x-admin.preview-card
        title="Tuyển chọn thông minh & Làm mới danh sách"
        :count="$collection->pendingProposals->isNotEmpty() ? ($collection->pendingProposals->count() . ' đề xuất chờ duyệt') : null"
        subtitle="Tạo đề xuất mới không làm thay đổi danh sách đang phát hành cho đến khi bạn đối chiếu và nhấn Phê duyệt & Áp dụng."
        heading-id="collection-smart-actions-heading"
    >
        <ol class="bs-ad-col-journey" aria-label="Quy trình rà soát đề xuất">
            <li><span class="bs-ad-col-step-num">1</span><span>Tạo đề xuất AI / Làm mới quy tắc</span></li>
            <li><span class="bs-ad-col-step-num">2</span><span>Đối chiếu thêm mới, rút khỏi &amp; đổi vị trí</span></li>
            <li><span class="bs-ad-col-step-num">3</span><span>Phê duyệt &amp; Áp dụng vào bộ sưu tập</span></li>
        </ol>

        <div class="{{ $collection->type === \App\Enums\CollectionType::RuleBased ? 'bs-ad-grid-2col' : 'bs-ad-form-stack' }}">
            @if ($collection->type === \App\Enums\CollectionType::RuleBased)
                <form method="POST" action="{{ route('admin.collections.refresh', $collection) }}" class="bs-ad-col-action-box">
                    @csrf
                    <div class="bs-ad-col-action-head">
                        <h3 class="bs-ad-col-action-title">Làm mới theo quy tắc hiện tại</h3>
                        @if ($presetKey !== '')
                            <x-admin.status-badge variant="neutral">{{ $rulePresetLabels[$presetKey] ?? $presetKey }}</x-admin.status-badge>
                        @endif
                    </div>
                    <p class="bs-ad-help">
                        Tính toán lại sách đủ điều kiện từ danh mục và lưu thành đề xuất chờ duyệt (bảo toàn sách ghim và sách loại trừ).
                    </p>
                    <div class="bs-ad-col-action-foot">
                        <x-admin.button type="submit" variant="secondary" size="sm">Làm mới bộ sưu tập</x-admin.button>
                    </div>
                </form>
            @endif

            <form method="POST" action="{{ route('admin.collections.ai-propose', $collection) }}" class="bs-ad-col-action-box">
                @csrf
                <div class="bs-ad-col-action-head">
                    <h3 class="bs-ad-col-action-title">Đề xuất tuyển chọn bằng AI</h3>
                    <x-admin.status-badge variant="brand">Chỉ dùng ID sách thật</x-admin.status-badge>
                </div>
                <p class="bs-ad-help">
                    AI chỉ chọn từ sách đang phát hành trong CSDL và luôn tạo đề xuất chờ duyệt — không bao giờ tự xuất bản.
                </p>
                <div class="bs-ad-col-toolbar">
                    <div class="bs-ad-col-toolbar-grow">
                        <label for="ai-theme-hint" class="bs-sr-only">Gợi ý chủ đề cho AI</label>
                        <input
                            id="ai-theme-hint"
                            type="text"
                            name="theme_hint"
                            class="bs-ad-input"
                            maxlength="300"
                            placeholder="Gợi ý chủ đề (ví dụ: sách kỹ năng quản trị cho người mới)..."
                        >
                    </div>
                    <x-admin.button type="submit" variant="primary" size="sm">Tạo đề xuất AI chờ duyệt</x-admin.button>
                </div>
            </form>
        </div>

        @if ($collection->pendingProposals->isNotEmpty())
            <div class="bs-ad-col-proposals-wrap">
                <h3 class="bs-ad-col-subheading">Đề xuất đang chờ phê duyệt</h3>

                @foreach ($collection->pendingProposals as $proposal)
                    @php
                        $proposedIds = array_values(array_unique(array_map('intval', (array) $proposal->proposed_book_ids)));
                        $addedIds = array_values(array_diff($proposedIds, $currentVisibleIds));
                        $keptIds = array_values(array_intersect($proposedIds, $currentVisibleIds));
                        $removedIds = array_values(array_diff($currentVisibleIds, $proposedIds));
                        $currentPosMap = array_flip($currentVisibleIds);
                        $proposedPosMap = array_flip($proposedIds);
                        $reorderedCount = 0;
                        foreach ($keptIds as $keptBookId) {
                            if (($currentPosMap[$keptBookId] ?? null) !== ($proposedPosMap[$keptBookId] ?? null)) {
                                $reorderedCount++;
                            }
                        }
                    @endphp
                    <article class="bs-ad-col-proposal-card">
                        <div class="bs-ad-col-proposal-head">
                            <div>
                                <strong>
                                    Đề xuất #{{ $proposal->id }} —
                                    {{ $proposal->source === 'gemini_ai' ? 'Đề xuất AI' : 'Bộ máy quy tắc' }}
                                    @if ($proposal->ai_model)
                                        ({{ $proposal->ai_model }})
                                    @endif
                                </strong>
                                <div class="bs-ad-muted-meta">
                                    Tạo lúc {{ $proposal->created_at?->format('d/m/Y H:i') }}
                                    @if ($proposal->proposer)
                                        bởi {{ $proposal->proposer->name }}
                                    @endif
                                </div>
                            </div>
                            <x-admin.status-badge variant="warning">Chờ phê duyệt</x-admin.status-badge>
                        </div>

                        @if ($proposal->proposed_title || $proposal->proposed_theme)
                            <p class="bs-ad-col-proposal-meta">
                                @if ($proposal->proposed_title)
                                    <strong>Tiêu đề gợi ý:</strong> {{ $proposal->proposed_title }}
                                @endif
                                @if ($proposal->proposed_theme)
                                    @if ($proposal->proposed_title) &middot; @endif
                                    <strong>Chủ đề:</strong> {{ $proposal->proposed_theme }}
                                @endif
                            </p>
                        @endif

                        @if ($proposal->rationale)
                            <p class="bs-ad-help">{{ $proposal->rationale }}</p>
                        @endif

                        <div class="bs-ad-col-diff-bar" aria-label="Tóm tắt thay đổi đề xuất">
                            <span class="bs-ad-col-diff-chip is-add">+{{ count($addedIds) }} sách mới</span>
                            <span class="bs-ad-col-diff-chip is-keep">{{ count($keptIds) }} giữ nguyên</span>
                            <span class="bs-ad-col-diff-chip is-remove">-{{ count($removedIds) }} dự kiến rút</span>
                            <span class="bs-ad-col-diff-chip is-reorder">{{ $reorderedCount }} thay đổi vị trí</span>
                        </div>

                        <ul class="bs-ad-col-proposal-list">
                            @foreach ($proposedIds as $bookId)
                                @php
                                    $bookModel = $proposalBookMap->get($bookId);
                                    $isAdded = in_array($bookId, $addedIds, true);
                                    $metaItem = is_array($proposal->proposed_items_meta)
                                        ? ($proposal->proposed_items_meta[(string) $bookId] ?? null)
                                        : null;
                                @endphp
                                <li>
                                    <span class="bs-ad-col-proposal-book">{{ $bookModel?->title ?? ('Sách #' . $bookId) }}</span>
                                    @if ($isAdded)
                                        <x-admin.status-badge variant="success">Mới đề xuất</x-admin.status-badge>
                                    @else
                                        <x-admin.status-badge variant="neutral">Đang có</x-admin.status-badge>
                                    @endif
                                    @if (is_array($metaItem) && ! empty($metaItem['rationale']))
                                        <span class="bs-ad-muted-meta">— {{ $metaItem['rationale'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>

                        <div class="bs-ad-col-proposal-actions">
                            <form
                                method="POST"
                                action="{{ route('admin.collections.proposals.approve', [$collection, $proposal]) }}"
                                data-confirm-state
                                data-confirm-title="Phê duyệt và áp dụng đề xuất"
                                data-confirm-message="Xác nhận phê duyệt Đề xuất #{{ $proposal->id }} và áp dụng danh sách sách vào bộ sưu tập {{ $collection->title }}? Các sách đã ghim và loại trừ vẫn được bảo toàn."
                                data-confirm-action="Phê duyệt &amp; Áp dụng"
                                data-confirm-variant="primary"
                                class="bs-ad-col-toolbar"
                            >
                                @csrf
                                <div class="bs-ad-col-toolbar-grow">
                                    <label for="approve-notes-{{ $proposal->id }}" class="bs-sr-only">Ghi chú phê duyệt</label>
                                    <input
                                        id="approve-notes-{{ $proposal->id }}"
                                        type="text"
                                        name="review_notes"
                                        class="bs-ad-input"
                                        maxlength="500"
                                        placeholder="Ghi chú phê duyệt (tùy chọn)..."
                                    >
                                </div>
                                <x-admin.button type="submit" variant="primary" size="sm">Phê duyệt &amp; Áp dụng</x-admin.button>
                            </form>
                            <form
                                method="POST"
                                action="{{ route('admin.collections.proposals.reject', [$collection, $proposal]) }}"
                                data-confirm-state
                                data-confirm-title="Từ chối đề xuất bộ sưu tập"
                                data-confirm-message="Xác nhận từ chối Đề xuất #{{ $proposal->id }} cho bộ sưu tập {{ $collection->title }}? Danh sách sách hiện tại sẽ không thay đổi."
                                data-confirm-action="Xác nhận từ chối"
                                data-confirm-variant="danger"
                                class="bs-ad-col-toolbar"
                            >
                                @csrf
                                <div class="bs-ad-col-toolbar-grow">
                                    <label for="reject-notes-{{ $proposal->id }}" class="bs-sr-only">Lý do từ chối</label>
                                    <input
                                        id="reject-notes-{{ $proposal->id }}"
                                        type="text"
                                        name="review_notes"
                                        class="bs-ad-input"
                                        maxlength="500"
                                        placeholder="Lý do từ chối (tùy chọn)..."
                                    >
                                </div>
                                <x-admin.button type="submit" variant="danger-soft" size="sm">Từ chối</x-admin.button>
                            </form>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </x-admin.preview-card>

    {{-- ==================== E. CONFIGURATION, STATUS & DANGER ZONE ==================== --}}
    <x-admin.preview-card
        title="Thông tin chi tiết & Trạng thái phát hành"
        subtitle="Chỉ bộ sưu tập ở trạng thái Đang phát hành mới hiển thị công khai trên cửa hàng."
        heading-id="collection-meta-heading"
    >
        <x-slot:headerActions>
            <x-admin.button variant="secondary" size="sm" :href="route('admin.collections.edit', $collection)">
                Sửa cấu hình
            </x-admin.button>
        </x-slot:headerActions>

        <dl class="bs-ad-info-list">
            <x-admin.information-row label="Đường dẫn công khai" :value="'/bo-suu-tap/' . $collection->slug" />
            <x-admin.information-row label="Loại bộ sưu tập" :value="$collection->type->label()" />
            <x-admin.information-row label="Vị trí hiển thị" :value="$collection->placement->label()" />
            <x-admin.information-row label="Độ ưu tiên / Tối đa" :value="'#' . $collection->display_priority . ' · Tối đa ' . $collection->max_items . ' cuốn'" />
            <x-admin.information-row
                label="Chính sách làm mới"
                value="Luôn tạo đề xuất chờ duyệt trước khi áp dụng"
            />
            <x-admin.information-row
                label="Làm mới gần nhất"
                :value="$collection->last_refreshed_at?->format('d/m/Y H:i') ?? 'Chưa thực hiện'"
            />
            @if ($collection->type === \App\Enums\CollectionType::RuleBased && $presetKey !== '')
                <x-admin.information-row
                    label="Quy tắc đang áp dụng"
                    :value="$rulePresetLabels[$presetKey] ?? $presetKey"
                />
            @endif
            <x-admin.information-row
                label="Người phê duyệt"
                :value="$collection->approver?->name ? ($collection->approver->name . ' (' . $collection->approved_at?->format('d/m/Y H:i') . ')') : 'Chưa phát hành'"
            />
        </dl>

        <form
            method="POST"
            action="{{ route('admin.collections.status.update', $collection) }}"
            class="bs-ad-col-toolbar bs-ad-col-status-form"
            data-confirm-state
            data-confirm-title="Cập nhật trạng thái bộ sưu tập"
            data-confirm-message="Xác nhận thay đổi trạng thái vòng đời cho bộ sưu tập {{ $collection->title }}? Chỉ bộ sưu tập ở trạng thái Đang phát hành mới hiển thị công khai trên cửa hàng."
            data-confirm-action="Cập nhật trạng thái"
            data-confirm-variant="primary"
            data-admin-form
        >
            @csrf
            @method('PATCH')
            <div class="bs-ad-col-status-select">
                <label for="collection-status-select" class="bs-sr-only">Chọn trạng thái vòng đời mới</label>
                <select id="collection-status-select" name="status" class="bs-ad-select">
                    @foreach ($statusOptions as $statusOption)
                        @if ($collection->status->canTransitionTo($statusOption))
                            <option value="{{ $statusOption->value }}" @selected($collection->status === $statusOption)>
                                {{ $statusOption->label() }}
                            </option>
                        @endif
                    @endforeach
                </select>
            </div>
            <div class="bs-ad-col-toolbar-grow">
                <label for="collection-status-reason" class="bs-sr-only">Ghi chú lý do chuyển trạng thái</label>
                <input
                    id="collection-status-reason"
                    type="text"
                    name="reason"
                    class="bs-ad-input"
                    maxlength="500"
                    placeholder="Ghi chú lý do chuyển trạng thái (tùy chọn)..."
                >
            </div>
            <x-admin.button type="submit" variant="primary" size="sm">Cập nhật trạng thái</x-admin.button>
        </form>

        <div class="bs-ad-col-danger-zone">
            <div>
                <strong class="bs-ad-col-danger-title">Xóa bộ sưu tập</strong>
                <p class="bs-ad-help">Thao tác này chỉ xóa hồ sơ bộ sưu tập và danh sách liên kết, tuyệt đối không xóa tác phẩm sách gốc.</p>
            </div>
            <form
                method="POST"
                action="{{ route('admin.collections.destroy', $collection) }}"
                data-confirm-state
                data-confirm-title="Xóa bộ sưu tập sách"
                data-confirm-message="Bạn có chắc chắn muốn xóa bộ sưu tập {{ $collection->title }}? Các tác phẩm sách gốc sẽ không bị ảnh hưởng."
                data-confirm-action="Xác nhận xóa"
                data-confirm-variant="danger"
            >
                @csrf
                @method('DELETE')
                <x-admin.button type="submit" variant="danger-soft" size="sm">Xóa bộ sưu tập</x-admin.button>
            </form>
        </div>
    </x-admin.preview-card>

    {{-- ==================== F. RECENT AUDIT ACTIVITY ==================== --}}
    <x-admin.preview-card
        title="Nhật ký hoạt động gần đây"
        :count="$auditLogs->count() . ' sự kiện'"
        subtitle="Mọi thao tác tạo, sửa, chuyển trạng thái, thay đổi sách và rà soát đề xuất đều được ghi nhận bất biến."
        heading-id="collection-audit-heading"
        :footer-href="route('admin.audit-logs.index')"
        footer-label="Xem toàn bộ Nhật ký hoạt động hệ thống"
    >
        @if ($auditLogs->isEmpty())
            <p class="bs-ad-muted-meta">Chưa có bản ghi hoạt động nào cho bộ sưu tập này.</p>
        @else
            <x-admin.data-table>
                <thead>
                    <tr>
                        <th style="width: 10.5rem;">Thời điểm</th>
                        <th style="width: 13rem;">Hành động</th>
                        <th style="width: 11rem;">Người thực hiện</th>
                        <th>Mô tả</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($auditLogs->take(8) as $log)
                        <tr>
                            <td>{{ $log->occurred_at?->format('d/m/Y H:i:s') }}</td>
                            <td>{{ $log->action->label() }}</td>
                            <td>{{ $log->actor?->name ?? 'Hệ thống' }}</td>
                            <td>{{ $log->reason }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </x-admin.data-table>
        @endif
    </x-admin.preview-card>
</div>
@endsection
