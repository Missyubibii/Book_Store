<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Services\CatalogImport\CatalogManifestService;
use App\Services\CatalogImport\CatalogTaxonomyGeneratorService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;

/**
 * Điều phối màn hình tổng hợp Công cụ Phát triển (`/quan-tri/cong-cu-phat-trien`).
 *
 * Luồng xử lý:
 * Request -> Middleware (`auth`, `account.active`, `staff.active`, `super_admin.effective`, `dev.tools`)
 * -> DeveloperToolsController::index() -> View `admin.devtools.index`
 *
 * Quy tắc bảo mật:
 * - Chỉ khả dụng khi `DeveloperToolsGate::isEnabled()` là `true` (`APP_ENV=local` VÀ `BOOKSTORE_DEV_TOOLS_ENABLED=true`).
 * - Tuyệt đối không hiển thị khóa API Gemini hay dữ liệu mật khẩu.
 */
class DeveloperToolsController extends Controller
{
    public function __construct(
        private readonly CatalogTaxonomyGeneratorService $taxonomyGenerator,
        private readonly CatalogManifestService $manifestService,
    ) {}

    /**
     * Hiển thị trung tâm Công cụ phát triển với các thẻ Data-First Preview Cards.
     *
     * Entry point: GET /quan-tri/cong-cu-phat-trien (`admin.devtools.index`)
     * Output: View `admin.devtools.index`
     */
    public function index(): View
    {
        Gate::authorize('viewAny', Book::class);

        $taxonomyProposals = $this->taxonomyGenerator->listTaxonomyManifests(5);
        $bookManifests = $this->manifestService->listManifests(5);
        $coverage = $this->taxonomyGenerator->coverageSummary();

        $hasApiKey = trim((string) config('ai.gemini.api_key', '')) !== '';

        return view('admin.devtools.index', [
            'taxonomyProposals' => $taxonomyProposals,
            'bookManifests' => $bookManifests,
            'coverage' => $coverage,
            'aiDiagnostics' => [
                'has_api_key' => $hasApiKey,
                'selection_mode' => (string) config('ai.gemini.selection_mode', 'auto'),
                'cost_priority' => (string) config('ai.gemini.cost_priority', 'balanced'),
                'preferred_model' => (string) (config('ai.gemini.preferred_model') ?: 'Tự động theo tác vụ'),
                'fallback_models' => (array) config('ai.gemini.fallback_models', []),
            ],
        ]);
    }
}
