<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Catalog\CollectCatalogManifestRequest;
use App\Models\Book;
use App\Services\CatalogImport\CatalogManifestImportService;
use App\Services\CatalogImport\CatalogManifestService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Điều phối giao diện quản trị Thu thập, Xem trước Manifest và Phê duyệt Nhập danh mục sách.
 *
 * Luồng xử lý:
 * GET /quan-tri/danh-muc-sach/nhap-du-lieu -> Hiển thị danh sách manifest & ứng viên xem trước
 * POST /quan-tri/danh-muc-sach/nhap-du-lieu/thu-thap -> Chạy thu thập dry-run (không ghi CSDL)
 * POST /quan-tri/danh-muc-sach/nhap-du-lieu/{manifestId}/phe-duyet -> Nhập manifest đã xem xét thành sách Bản nháp.
 */
class CatalogImportController extends Controller
{
    public function __construct(
        private readonly CatalogManifestService $manifestService,
        private readonly CatalogManifestImportService $importService,
    ) {}

    /**
     * Hiển thị màn hình quản trị thu thập dữ liệu, danh sách manifest và bảng xem trước ứng viên.
     *
     * Entry point: GET /quan-tri/danh-muc-sach/nhap-du-lieu (`admin.catalog.import.index`)
     * Output: View `admin.catalog.import`
     */
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Book::class);

        $manifests = $this->manifestService->listManifests(10);
        $selectedId = trim((string) $request->query('manifest', ''));
        $activeManifest = null;

        if ($selectedId !== '') {
            try {
                $activeManifest = $this->manifestService->loadManifest($selectedId);
            } catch (RuntimeException) {
                $activeManifest = $manifests[0] ?? null;
            }
        } elseif ($manifests !== []) {
            $activeManifest = $manifests[0];
        }

        return view('admin.catalog.import', [
            'manifests' => $manifests,
            'activeManifest' => $activeManifest,
            'importReport' => session('catalog_import_report'),
        ]);
    }

    /**
     * Thực thi thu thập siêu dữ liệu xem trước (dry-run) và điều hướng sang màn hình xem trước manifest vừa tạo.
     *
     * Entry point: POST /quan-tri/danh-muc-sach/nhap-du-lieu/thu-thap (`admin.catalog.import.collect`)
     */
    public function collect(CollectCatalogManifestRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $customQuery = trim((string) ($validated['custom_query'] ?? ''));

        $options = [
            'limit' => (int) $validated['limit'],
            'enable_gemini' => (bool) ($validated['enable_gemini'] ?? false),
            'budget_seconds' => 30,
        ];

        if ($customQuery !== '') {
            $options['queries'] = [
                ['query' => $customQuery, 'language' => 'vi', 'topic' => 'Tìm kiếm tùy chỉnh'],
            ];
        }

        $manifest = $this->manifestService->collectToManifest($options);

        return redirect()
            ->route('admin.catalog.import.index', ['manifest' => $manifest['manifest_id']])
            ->with('success', "Đã tạo manifest xem trước {$manifest['manifest_id']} với {$manifest['summary']['collected']} ứng viên (chưa ghi vào CSDL).");
    }

    /**
     * Phê duyệt và nhập các ứng viên hợp lệ từ một tệp manifest đã xem xét vào danh mục ở trạng thái Bản nháp.
     *
     * Entry point: POST /quan-tri/danh-muc-sach/nhap-du-lieu/{manifestId}/phe-duyet (`admin.catalog.import.approve`)
     */
    public function approve(Request $request, string $manifestId): RedirectResponse
    {
        Gate::authorize('create', Book::class);

        try {
            $report = $this->importService->importFromManifest($request->user(), $manifestId);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('admin.catalog.import.index')
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('admin.catalog.import.index', ['manifest' => $manifestId])
            ->with('catalog_import_report', $report)
            ->with('success', "Đã nhập {$report['imported']} sách ở trạng thái Bản nháp (bỏ qua {$report['skipped']}, lỗi {$report['failed']}).");
    }
}
