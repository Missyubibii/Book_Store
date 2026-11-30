<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\User;
use App\Services\CatalogImport\PythonManifestImportService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;
use Throwable;

/**
 * Ranh giới CLI nội bộ cho Python Importer gửi manifest JSON đã kiểm định về Laravel để ghi CSDL.
 *
 * Luồng xử lý:
 * `tools/book_importer/book_importer/laravel_bridge.py` -> `bookstore:books:commit-manifest {manifest}`
 * -> `PythonManifestImportService::commitManifest()` -> Ghi `draft`, 5 ảnh di động, `AuditLog` -> Xuất JSON ra stdout.
 */
class CommitBookManifestCommand extends Command
{
    protected $signature = 'bookstore:books:commit-manifest
        {manifest : Đường dẫn tệp JSON manifest do Python xuất}
        {--no-backup : Bỏ qua sao lưu SQLite (chỉ dùng cho kiểm thử tự động)}';

    protected $description = 'Xác thực và ghi manifest nhập sách từ công cụ Python vào CSDL Book_Store ở trạng thái Bản nháp (chỉ Local Dev).';

    public function handle(PythonManifestImportService $service): int
    {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh này chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $manifestPath = (string) $this->argument('manifest');
        $createBackup = ! (bool) $this->option('no-backup');

        $actor = User::query()
            ->where('account_status', AccountStatus::Active->value)
            ->where('staff_access_status', StaffAccessStatus::Active->value)
            ->orderBy('id')
            ->first();

        try {
            $result = $service->commitManifest($manifestPath, $actor, $createBackup);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');

        return self::SUCCESS;
    }
}
