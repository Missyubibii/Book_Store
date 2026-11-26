<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\CatalogImport\CatalogManifestImportService;
use App\Services\CatalogImport\CatalogManifestService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Lệnh CLI thu thập siêu dữ liệu sách thật (Google Books & Open Library) và nhập manifest đã phê duyệt.
 *
 * Luồng xử lý:
 * - Mặc định (`--dry-run`): Thu thập -> Chuẩn hóa -> Khử trùng lặp -> (Tùy chọn) Làm giàu Gemini -> Lưu tệp JSON xem trước.
 *   KHÔNG ghi vào cơ sở dữ liệu trong bước thu thập.
 * - Phê duyệt (`--approved --manifest=...`): Chỉ nhập từ tệp manifest đã rà soát vào CSDL ở trạng thái Bản nháp (`draft`),
 *   hỗ trợ chạy lại idempotent và KHÔNG tự tạo giá bán giả.
 */
class CatalogImportCommand extends Command
{
    protected $signature = 'bookstore:ai:catalog-import
                            {--limit=50 : Số lượng ứng viên sách tối đa cần thu thập}
                            {--dry-run : Chạy thử thu thập và tạo tệp manifest xem trước (mặc định an toàn)}
                            {--approved : Nhập bản ghi từ một tệp manifest đã xem xét và phê duyệt}
                            {--manifest= : Mã hoặc đường dẫn tệp manifest cụ thể (bắt buộc cho --approved hoặc --resume)}
                            {--taxonomy-manifest= : Mã tệp đề xuất cấu trúc danh mục để thu thập sách theo từng danh mục con}
                            {--without-ai : Tắt bước làm giàu dữ liệu bằng Gemini (chỉ thu thập siêu dữ liệu)}
                            {--resume : Tiếp tục thu thập từ checkpoint của tệp manifest bị gián đoạn}
                            {--budget=45 : Ngân sách thời gian chạy tối đa tính bằng giây}';

    protected $description = 'Thu thập siêu dữ liệu sách thật (Google Books/Open Library) tạo manifest xem trước hoặc nhập manifest đã phê duyệt.';

    public function handle(
        CatalogManifestService $manifestService,
        CatalogManifestImportService $importService,
        AuthorizationService $authorization,
    ): int {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh công cụ phát triển này bị vô hiệu hóa trong chế độ Production. Chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $isApprovedMode = (bool) $this->option('approved');
        $isDryRun = (bool) $this->option('dry-run') || ! $isApprovedMode;

        if ($isApprovedMode && (bool) $this->option('dry-run')) {
            $this->error('Không thể truyền đồng thời cả --dry-run và --approved. Vui lòng chọn một chế độ.');

            return self::FAILURE;
        }

        if ($isDryRun) {
            return $this->runDryRunCollection($manifestService);
        }

        return $this->runApprovedImport($manifestService, $importService, $authorization);
    }

    /**
     * Thực thi bước thu thập siêu dữ liệu tạo manifest xem trước (không sửa CSDL).
     */
    private function runDryRunCollection(CatalogManifestService $manifestService): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        $enableGemini = ! (bool) $this->option('without-ai');
        $budget = max(5, min(180, (int) $this->option('budget')));
        $resumeId = (bool) $this->option('resume') ? trim((string) $this->option('manifest')) : null;

        if ((bool) $this->option('resume') && ($resumeId === null || $resumeId === '')) {
            $this->error('Chế độ --resume yêu cầu chỉ định --manifest=<mã_manifest>.');

            return self::FAILURE;
        }

        $this->line('======================================================================');
        $this->info('  THU THẬP SIÊU DỮ LIỆU DANH MỤC SÁCH (DRY-RUN) — BOOK_STORE');
        $this->line('======================================================================');
        $this->line("  - Mục tiêu thu thập: tối đa {$limit} ứng viên hợp lệ");
        $this->line('  - Làm giàu bằng Gemini: '.($enableGemini ? 'Bật (tùy chọn, không chặn thu thập khi lỗi)' : 'Tắt (--without-ai)'));
        $this->line("  - Ngân sách thời gian: {$budget} giây");
        $this->newLine();

        try {
            $manifest = $manifestService->collectToManifest([
                'limit' => $limit,
                'enable_gemini' => $enableGemini,
                'budget_seconds' => $budget,
                'resume_manifest_id' => $resumeId,
                'taxonomy_manifest_id' => trim((string) $this->option('taxonomy-manifest')) ?: null,
            ]);
        } catch (RuntimeException $exception) {
            $this->error('Thu thập thất bại: '.$exception->getMessage());

            return self::FAILURE;
        }

        $summary = (array) ($manifest['summary'] ?? []);
        $checkpoint = (array) ($manifest['checkpoint'] ?? []);

        $this->info('Đã hoàn tất tạo tệp manifest xem trước (chưa ghi vào cơ sở dữ liệu).');
        $this->table(
            ['Chỉ số thu thập', 'Số lượng'],
            [
                ['Mã manifest', (string) $manifest['manifest_id']],
                ['Đường dẫn tệp', (string) ($manifest['manifest_path'] ?? '')],
                ['Trạng thái checkpoint', (string) ($checkpoint['status'] ?? 'completed').' ('.($checkpoint['next_query_index'] ?? 0).'/'.($checkpoint['total_queries'] ?? 0).')'],
                ['Tổng ứng viên thu thập được', (string) ($summary['collected'] ?? 0)],
                ['Ứng viên hợp lệ (không trùng)', (string) ($summary['valid'] ?? 0)],
                ['Bản ghi trùng lặp', (string) ($summary['duplicates'] ?? 0)],
                ['Bản ghi cần rà soát thủ công', (string) ($summary['requires_manual_review'] ?? 0)],
                ['Đã làm giàu bởi Gemini', (string) ($summary['gemini_enriched'] ?? 0)],
                ['Chờ / Lỗi / Bỏ qua Gemini', ($summary['gemini_pending'] ?? 0).' / '.($summary['gemini_failed'] ?? 0).' / '.($summary['gemini_skipped'] ?? 0)],
            ],
        );

        $warnings = (array) ($manifest['provider_warnings'] ?? []);
        if ($warnings !== []) {
            $this->warn('Cảnh báo từ nguồn dữ liệu:');
            foreach ($warnings as $warning) {
                $this->line('  - '.$warning);
            }
        }

        if (! empty($manifest['ai_enrichment']['warning'])) {
            $this->warn('Ghi chú Gemini: '.$manifest['ai_enrichment']['warning']);
        }

        $this->newLine();
        $this->line('Để nhập tệp manifest này sau khi đã rà soát, chạy lệnh:');
        $this->line("  php artisan bookstore:ai:catalog-import --approved --manifest={$manifest['manifest_id']}");

        return self::SUCCESS;
    }

    /**
     * Nhập dữ liệu từ tệp manifest đã xem xét vào CSDL ở trạng thái Bản nháp (`draft`).
     */
    private function runApprovedImport(
        CatalogManifestService $manifestService,
        CatalogManifestImportService $importService,
        AuthorizationService $authorization,
    ): int {
        $manifestOption = trim((string) $this->option('manifest'));
        if ($manifestOption === '') {
            $this->error('Chế độ --approved yêu cầu chỉ định rõ tệp manifest đã rà soát qua --manifest=<mã_hoặc_đường_dẫn>.');

            return self::FAILURE;
        }

        $actor = $this->resolveSuperAdminActor($authorization);
        if ($actor === null) {
            $this->error('Không tìm thấy tài khoản Super Admin đang hoạt động để ghi nhận quyền nhập dữ liệu.');

            return self::FAILURE;
        }

        try {
            $manifestService->loadManifest($manifestOption);
            $report = $importService->importFromManifest($actor, $manifestOption);
        } catch (RuntimeException $exception) {
            $this->error('Không thể nhập manifest: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Đã hoàn tất nhập manifest {$report['manifest_id']} vào danh mục ở trạng thái Bản nháp (draft).");
        $this->table(
            ['Kết quả nhập liệu', 'Số lượng'],
            [
                ['Đã nhập mới (Bản nháp)', (string) $report['imported']],
                ['Đã bỏ qua (Trùng lặp / thiếu tác giả)', (string) $report['skipped']],
                ['Thất bại', (string) $report['failed']],
            ],
        );

        return self::SUCCESS;
    }

    /**
     * Tìm tài khoản Super Admin hiệu lực dùng làm tác nhân thực thi lệnh CLI nhập danh mục.
     */
    private function resolveSuperAdminActor(AuthorizationService $authorization): ?User
    {
        $candidates = User::query()
            ->where('account_status', AccountStatus::Active->value)
            ->where('staff_access_status', StaffAccessStatus::Active->value)
            ->get();

        foreach ($candidates as $user) {
            if ($authorization->isEffectiveSuperAdmin($user)) {
                return $user;
            }
        }

        return null;
    }
}
