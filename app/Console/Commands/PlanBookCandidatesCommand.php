<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CatalogImport\PythonManifestImportService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;

/**
 * Ranh giới CLI nội bộ cho Python Importer yêu cầu danh sách ứng viên từ `GeminiModelRouter`.
 *
 * Luồng xử lý:
 * `tools/book_importer/book_importer/laravel_bridge.py` -> `bookstore:books:plan-candidates`
 * -> `PythonManifestImportService::planCandidates()` -> Xuất JSON ra stdout.
 */
class PlanBookCandidatesCommand extends Command
{
    protected $signature = 'bookstore:books:plan-candidates
        {--count=15 : Số lượng ứng viên cần đề xuất}
        {--language=all : Ngôn ngữ (all|vi|en)}
        {--subject= : Chủ đề hoặc thể loại tùy chọn}';

    protected $description = 'Đề xuất danh sách ứng viên sách qua GeminiModelRouter dưới dạng JSON cho công cụ Python (chỉ Local Dev).';

    public function handle(PythonManifestImportService $service): int
    {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh này chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $count = max(1, min(120, (int) $this->option('count')));
        $language = (string) $this->option('language');
        $subject = $this->option('subject') !== null ? (string) $this->option('subject') : null;

        $payload = $service->planCandidates($count, $language, $subject);

        $this->line(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
