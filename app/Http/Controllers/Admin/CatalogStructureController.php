<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookCategory;
use App\Services\CatalogImport\CatalogTaxonomyGeneratorService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Điều phối giao diện quản trị Cấu trúc Danh mục Sách (Cây Cha -> Con -> Thẻ) và Bảng độ phủ dữ liệu.
 *
 * Luồng xử lý:
 * GET /quan-tri/danh-muc-sach/cau-truc -> Hiển thị bảng độ phủ thực tế & rà soát tệp đề xuất cấu trúc danh mục
 * POST /quan-tri/danh-muc-sach/cau-truc/tao-de-xuat -> Tạo tệp đề xuất dry-run (không ghi CSDL)
 * POST /quan-tri/danh-muc-sach/cau-truc/{manifestId}/phe-duyet -> Nhập có kiểm soát khi bảng `book_tags` đã sẵn sàng.
 */
class CatalogStructureController extends Controller
{
    public function __construct(
        private readonly CatalogTaxonomyGeneratorService $generator,
    ) {}

    /**
     * Hiển thị màn hình Thống kê danh mục (Production-safe business analytics):
     * độ phủ sách theo Danh mục cha, Danh mục con và Thẻ mô tả mà không lộ manifest hay công cụ phát triển.
     *
     * Entry point: GET /quan-tri/danh-muc-sach/thong-ke (`admin.catalog.statistics.index`)
     * Output: View `admin.catalog.statistics`
     */
    public function statistics(): View
    {
        Gate::authorize('viewAny', BookCategory::class);

        return view('admin.catalog.statistics', [
            'coverage' => $this->generator->coverageSummary(),
        ]);
    }

    /**
     * Hiển thị giao diện rà soát cấu trúc danh mục sách và bảng độ phủ số lượng sách theo danh mục/thẻ.
     *
     * Entry point: GET /quan-tri/danh-muc-sach/cau-truc (`admin.catalog.structure.index`)
     * Output: View `admin.catalog.structure`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', BookCategory::class);

        $proposals = $this->generator->listTaxonomyManifests(10);
        $selectedId = trim((string) $request->query('manifest', ''));
        $activeProposal = null;

        if ($selectedId !== '') {
            try {
                $activeProposal = $this->generator->loadTaxonomyManifest($selectedId);
            } catch (RuntimeException) {
                $activeProposal = $proposals[0] ?? null;
            }
        } elseif ($proposals !== []) {
            $activeProposal = $proposals[0];
        }

        return view('admin.catalog.structure', [
            'coverage' => $this->generator->coverageSummary(),
            'proposals' => $proposals,
            'activeProposal' => $activeProposal,
        ]);
    }

    /**
     * Tạo tệp đề xuất cấu trúc danh mục mới ở chế độ dry-run (không sửa CSDL).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/cau-truc/tao-de-xuat (`admin.catalog.structure.generate`)
     */
    public function generate(Request $request): RedirectResponse
    {
        Gate::authorize('create', BookCategory::class);

        $enableGemini = $request->boolean('enable_gemini', false);
        $manifest = $this->generator->generateProposal(['enable_gemini' => $enableGemini]);

        return redirect()
            ->route('admin.catalog.structure.index', ['manifest' => $manifest['manifest_id']])
            ->with('success', "Đã tạo đề xuất cấu trúc {$manifest['manifest_id']} ({$manifest['summary']['parent_categories']} cha, {$manifest['summary']['child_categories']} con, {$manifest['summary']['distinct_tags']} thẻ dùng chung).");
    }

    /**
     * Phê duyệt và nhập có kiểm soát một tệp đề xuất cấu trúc danh mục vào CSDL (giao dịch nguyên tử, idempotent).
     *
     * Entry point: POST /quan-tri/danh-muc-sach/cau-truc/{manifestId}/phe-duyet (`admin.catalog.structure.approve`)
     */
    public function approve(string $manifestId): RedirectResponse
    {
        Gate::authorize('create', BookCategory::class);

        try {
            $report = $this->generator->importTaxonomyManifest($manifestId);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('admin.catalog.structure.index', ['manifest' => $manifestId])
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.structure.index', ['manifest' => $manifestId])
            ->with('success', "Đã nhập cấu trúc danh mục: +{$report['parents_created']} cha, +{$report['children_created']} con, +{$report['tags_created']} thẻ, {$report['associations_synced']} liên kết.");
    }
}
