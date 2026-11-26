<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\CatalogImport\BookAutoFillService;
use App\Services\CatalogImport\BookMediaImportService;
use App\Support\Environment\DeveloperToolsGate;
use App\Support\Formatters;
use Illuminate\Console\Command;

/**
 * Lệnh dòng lệnh duy nhất tự động thu thập và nhập sách thật hoàn chỉnh (`php artisan bookstore:books:auto-fill`).
 *
 * Luồng xử lý:
 * Developer CLI -> Kiểm tra `DeveloperToolsGate::isEnabled()` (từ chối tuyệt đối trong Production)
 * -> BookAutoFillService::execute() -> Tìm sách thật -> Xác thực/đề xuất giá VNĐ -> Kiểm định ảnh thật
 * -> Tạo PDF "Bản giới thiệu sách" -> Lưu nguyên tử ở trạng thái Bản nháp (tồn kho = 0)
 * -> In báo cáo chi tiết (kèm ID sách và URL quản trị `/quan-tri/sach/{id}`).
 */
class BooksAutoFillCommand extends Command
{
    protected $signature = 'bookstore:books:auto-fill
                            {--limit=1 : Số lượng sách thật MỚI tối đa cần nhập trong đợt này (1..150)}
                            {--category= : Lọc theo slug danh mục cha hoặc con (ví dụ: van-hoc, kinh-te, cong-nghe-thong-tin)}
                            {--lang=all : Ngôn ngữ sách thu thập: all (cả Việt & Anh), vi (chỉ tiếng Việt), en (chỉ tiếng Anh)}
                            {--profile=strict : Hồ sơ chất lượng ảnh: strict (tối thiểu 5 ảnh thật — mặc định) hoặc relaxed (tối thiểu 1 ảnh bìa)}
                            {--plan-only : Chỉ lập và xem trước danh sách ứng viên (Phase A), chưa ghi bản ghi sách vào CSDL}
                            {--budget= : Ngân sách thời gian tối đa tính bằng giây (15..300)}
                            {--without-ai : Tắt bước làm giàu mô tả bằng Gemini (chỉ dùng siêu dữ liệu gốc)}
                            {--allow-missing-cover : Tương thích ngược: chuyển sang hồ sơ linh hoạt không bắt buộc ảnh bìa}
                            {--resume : Tiếp tục từ manifest/checkpoint của đợt chạy trước}
                            {--dry-run : Chạy thử xem trước kết quả mà không ghi vào cơ sở dữ liệu hoặc tải tệp}';

    protected $description = 'Tự động lập danh sách, nghiên cứu sâu đa nguồn, kiểm định cổng 5 ảnh thật và nhập sách vào danh mục Bản nháp (tồn kho = 0).';

    public function handle(
        BookAutoFillService $autoFill,
        AuthorizationService $authorization,
    ): int {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh công cụ phát triển này bị vô hiệu hóa trong chế độ Production. Chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $limit = max(1, min(150, (int) $this->option('limit')));
        $dryRun = (bool) $this->option('dry-run');
        $planOnly = (bool) $this->option('plan-only');
        $enableGemini = ! (bool) $this->option('without-ai');
        $allowMissingCover = (bool) $this->option('allow-missing-cover');
        $resume = (bool) $this->option('resume');
        $category = trim((string) $this->option('category')) ?: null;
        $langOption = strtolower(trim((string) $this->option('lang'))) ?: 'all';
        $profileOption = strtolower(trim((string) $this->option('profile'))) ?: 'strict';

        if (! in_array($langOption, ['all', 'vi', 'en'], true)) {
            $this->error('Tùy chọn --lang chỉ nhận: all, vi hoặc en.');

            return self::FAILURE;
        }
        if (! in_array($profileOption, ['strict', 'relaxed'], true)) {
            $this->error('Tùy chọn --profile chỉ nhận: strict (tối thiểu 5 ảnh) hoặc relaxed (tối thiểu 1 ảnh).');

            return self::FAILURE;
        }

        if ($allowMissingCover) {
            $profileOption = 'relaxed';
        }
        $minimumImages = $allowMissingCover ? 0 : ($profileOption === 'strict' ? BookMediaImportService::TARGET_IMAGE_COUNT : 1);

        $actor = null;
        if (! $dryRun && ! $planOnly) {
            $actor = $this->resolveSuperAdminActor($authorization);
            if ($actor === null) {
                $this->error('Không tìm thấy tài khoản Super Admin đang hoạt động để ghi nhận tác nhân nhập sách.');

                return self::FAILURE;
            }
        }

        $customBudget = $this->option('budget');
        $budgetSeconds = is_numeric($customBudget)
            ? max(15, min(300, (int) $customBudget))
            : ($limit <= 5 ? 90 : ($limit <= 25 ? 150 : 240));

        $modeLabel = $planOnly ? 'LẬP DANH SÁCH ỨNG VIÊN (PHASE A)' : ($dryRun ? 'CHẠY THỬ (DRY-RUN)' : 'NHẬP BẢN NHÁP');
        $profileLabel = $profileOption === 'strict'
            ? 'Chặt chẽ — tối thiểu 5/5 ảnh thật khác biệt'
            : ($minimumImages === 0 ? 'Linh hoạt — không bắt buộc ảnh bìa' : 'Linh hoạt — tối thiểu 1 ảnh bìa thật');

        $this->line('======================================================================');
        $this->info("  TỰ ĐỘNG NHẬP SÁCH THẬT (PLAN-FIRST) — BOOK_STORE ({$modeLabel})");
        $this->line('======================================================================');
        $this->line("  - Mục tiêu sách MỚI: tối đa {$limit} cuốn");
        $this->line('  - Hồ sơ chất lượng ảnh: '.$profileLabel);
        $this->line('  - Lọc danh mục: '.($category ?? 'Tất cả 5 nhóm danh mục'));
        $this->line('  - Ngôn ngữ sách: '.($langOption === 'all' ? 'Đa ngôn ngữ (Tiếng Việt & Tiếng Anh)' : strtoupper($langOption)));
        $this->line('  - Làm giàu Gemini: '.($enableGemini ? 'Bật (tự fallback khi lỗi)' : 'Tắt (--without-ai)'));
        $this->line('  - Tiếp tục manifest/checkpoint (--resume): '.($resume ? 'Bật' : 'Tắt'));
        $this->line("  - Ngân sách thời gian: {$budgetSeconds} giây");
        $this->newLine();

        $report = $autoFill->executePlanFirst($actor, [
            'limit' => $limit,
            'category' => $category,
            'language' => $langOption,
            'profile' => $profileOption,
            'minimum_images' => $minimumImages,
            'enable_gemini' => $enableGemini,
            'resume' => $resume,
            'dry_run' => $dryRun,
            'plan_only' => $planOnly,
            'budget_seconds' => $budgetSeconds,
        ]);

        if ($planOnly) {
            $planned = (int) ($report['planned_candidates'] ?? 0);
            $this->info("Phase A hoàn tất: đã lập {$planned} ứng viên sách vào manifest nội bộ ({$report['manifest_path']}) — KHÔNG ghi vào CSDL.");
            $rows = [];
            foreach (array_slice((array) ($report['candidates'] ?? []), 0, 15) as $idx => $c) {
                $rows[] = [
                    (string) ($idx + 1),
                    (string) ($c['title'] ?? ''),
                    implode(', ', (array) ($c['authors'] ?? [])),
                    strtoupper((string) ($c['language'] ?? '')),
                    (string) ($c['isbn'] ?? '—'),
                    (string) ($c['source_provider'] ?? ''),
                ];
            }
            if ($rows !== []) {
                $this->table(['#', 'Tên sách ứng viên', 'Tác giả', 'Ngôn ngữ', 'ISBN', 'Nguồn phát hiện'], $rows);
            }

            return self::SUCCESS;
        }

        $imported = (int) $report['imported_count'];
        $target = (int) $report['target_limit'];
        $remaining = max(0, $target - $imported);
        $stopReason = (string) ($report['stop_reason'] ?? 'exhausted_candidates');
        $budgetUsed = (int) ($report['budget_seconds'] ?? $budgetSeconds);
        $sourcesUsed = (array) ($report['sources_used'] ?? []);

        if ($dryRun) {
            $this->info("Hoàn tất chạy thử (DRY-RUN: {$imported}/{$target} ứng viên đạt điều kiện) — KHÔNG có bản ghi nào được ghi vào cơ sở dữ liệu.");
        } elseif ($imported >= $target) {
            $this->info("Hoàn tất đạt mục tiêu ({$imported}/{$target} sách thật mới đạt chuẩn {$minimumImages}/5 ảnh, trạng thái Bản nháp, tồn kho = 0).");
        } elseif ($imported > 0 && $stopReason === 'time_budget_reached') {
            $this->warn("Hoàn tất một phần ({$imported}/{$target} sách mới, còn thiếu {$remaining} cuốn) do chạm giới hạn thời gian {$budgetUsed}s.");
            $this->line('Dùng lại cờ --resume để tiếp tục nghiên cứu các ứng viên còn lại mà không đếm trùng.');
        } elseif ($imported > 0) {
            $this->warn("Hoàn tất một phần ({$imported}/{$target} sách mới, còn thiếu {$remaining} cuốn) — đã sàng lọc hết danh sách ứng viên hiện tại.");
        } else {
            $this->warn("Chưa có sách nào đạt ngưỡng tối thiểu {$minimumImages}/5 ảnh thật khác biệt (0/{$target}).");
            $this->line('Chi tiết nghiên cứu từng ứng viên đã được lưu tại nhật ký phát triển: '.$report['manifest_path']);
        }

        $this->table(
            ['Chỉ số thực thi', 'Giá trị'],
            [
                ['Số sách mới '.($dryRun ? 'đạt điều kiện' : 'đã nhập'), "{$imported} / {$target}"],
                ['Ứng viên đã lập kế hoạch (Phase A)', (string) ($report['planned_candidates'] ?? 0)],
                ['Ngưỡng ảnh tối thiểu áp dụng', "{$minimumImages} / ".BookMediaImportService::TARGET_IMAGE_COUNT.' ảnh thật'],
                ['Nguồn dữ liệu đã khảo sát', $sourcesUsed !== [] ? implode(', ', $sourcesUsed) : '—'],
                ['Bỏ qua do chưa đủ số ảnh thật', (string) ($report['skipped_insufficient_images'] ?? 0)],
                ['Bỏ qua do trùng lặp đã có', (string) $report['skipped_duplicates']],
                ['Bỏ qua do siêu dữ liệu không hợp lệ', (string) $report['skipped_invalid']],
                ['Lỗi trong quá trình lưu', (string) $report['failed_count']],
                ['Manifest / Nhật ký nghiên cứu (Dev)', (string) ($report['manifest_path'] ?? '—')],
            ],
        );

        if ($report['books'] !== []) {
            $this->newLine();
            $rows = [];
            foreach (array_slice($report['books'], 0, 15) as $b) {
                $rows[] = [
                    $b['id'] !== null ? '#'.$b['id'] : '(Dry-Run)',
                    $b['title'],
                    implode(', ', (array) $b['authors']),
                    Formatters::formatVnd((int) $b['price_vnd']).' ('.$b['price_verification_status'].')',
                    (string) $b['images_saved'].'/'.BookMediaImportService::TARGET_IMAGE_COUNT.' ảnh',
                    $b['admin_url'] ?? '—',
                ];
            }
            $this->table(['ID', 'Tên sách', 'Tác giả', 'Giá bán VNĐ', 'Ảnh lưu', 'URL quản trị'], $rows);
        }

        // Giữ màn hình CLI gọn gàng: chỉ tóm tắt số lượng cảnh báo nguồn (chi tiết đầy đủ nằm trong manifest nội bộ)
        $warningCount = count((array) ($report['provider_warnings'] ?? []));
        if ($warningCount > 0) {
            $this->newLine();
            $this->line("Lưu ý: Có {$warningCount} cảnh báo nguồn/hạn mức trong quá trình nghiên cứu (xem chi tiết tại storage/app/private/{$report['manifest_path']}).");
        }

        return self::SUCCESS;
    }

    /**
     * Tìm tài khoản Super Admin hiệu lực dùng làm tác nhân nhập sách trên CLI.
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

