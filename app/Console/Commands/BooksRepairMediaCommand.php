<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CatalogImport\BookMediaRepairService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;

/**
 * Lệnh tìm kiếm, xác thực và bổ sung hình ảnh còn thiếu cho các bản ghi sách đã tồn tại (`php artisan bookstore:books:repair-media`).
 *
 * Quy tắc an toàn:
 * - Mặc định chạy chế độ xem trước chỉ đọc (DRY-RUN); CHỈ tải và ghi CSDL khi truyền cờ `--apply` (và không kèm `--dry-run`).
 * - Chỉ được phép chạy trong môi trường phát triển nội bộ khi `DeveloperToolsGate::isEnabled()` là `true`.
 * - Không bao giờ sửa tiêu đề, tác giả, NXB, giá bán, SKU, tồn kho hay trạng thái phát hành của sách.
 */
class BooksRepairMediaCommand extends Command
{
    protected $signature = 'bookstore:books:repair-media
                            {--book= : ID tác phẩm sách cụ thể cần kiểm tra/sửa ảnh (ví dụ: --book=1)}
                            {--missing : Chỉ quét các sách chưa có ảnh bìa hoặc chưa có bản ghi ảnh}
                            {--limit=10 : Số sách tối đa xử lý mỗi đợt (1..150)}
                            {--resume : Tiếp tục từ ID sách cuối cùng của đợt chạy trước}
                            {--dry-run : Chạy thử xem trước chỉ đọc (mặc định bật)}
                            {--apply : Thực sự tải, lưu tệp ảnh vào thư mục di động và cập nhật CSDL}';

    protected $description = 'Tìm, kiểm định và bổ sung ảnh bìa / thư viện ảnh còn thiếu cho sách hiện có (mặc định DRY-RUN).';

    public function handle(BookMediaRepairService $repairService): int
    {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh công cụ phát triển này bị vô hiệu hóa trong chế độ Production. Chỉ chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');
        $dryRun = ! $apply;
        $bookOption = $this->option('book');
        $bookId = $bookOption !== null && trim((string) $bookOption) !== '' ? (int) $bookOption : null;
        $missingOnly = (bool) $this->option('missing') || $bookId === null;
        $limit = max(1, min(150, (int) $this->option('limit')));
        $resume = (bool) $this->option('resume');

        $this->line('======================================================================');
        $this->info('  SỬA CHỮA & BỔ SUNG HÌNH ẢNH SÁCH — BOOK_STORE ('.($dryRun ? 'DRY-RUN' : 'ÁP DỤNG THỰC TẾ').')');
        $this->line('======================================================================');
        $this->line('  - Phạm vi: '.($bookId !== null ? "Sách #{$bookId}" : "Sách thiếu ảnh (tối đa {$limit} cuốn)"));
        $this->line('  - Chế độ tiếp tục (--resume): '.($resume ? 'Bật' : 'Tắt'));
        $this->newLine();

        $report = $repairService->repairBooks([
            'book_id' => $bookId,
            'missing_only' => $missingOnly,
            'limit' => $limit,
            'resume' => $resume,
            'dry_run' => $dryRun,
        ]);

        if ($report['processed_count'] === 0) {
            $this->info('Không tìm thấy bản ghi sách nào khớp tiêu chí cần sửa ảnh.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($report['results'] as $r) {
            $rows[] = [
                '#'.$r['book_id'],
                $r['title'],
                $r['status'],
                (string) $r['existing_images'],
                (string) $r['candidates_found'],
                (string) $r['images_added'],
                $r['media_directory'],
            ];
        }

        $this->table(
            ['ID', 'Tên sách', 'Trạng thái', 'Ảnh cũ', 'Ứng viên khớp', 'Ảnh đã thêm', 'Thư mục di động'],
            $rows,
        );

        if ($report['warnings'] !== []) {
            $this->newLine();
            $this->warn('Ghi chú / Cảnh báo nguồn ảnh:');
            foreach (array_slice($report['warnings'], 0, 10) as $w) {
                $this->line('  - '.$w);
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->warn('Chế độ DRY-RUN: KHÔNG có tệp tin hay bản ghi CSDL nào bị thay đổi.');
            $this->line('Để tải và gắn ảnh thực sự sau khi rà soát, chạy kèm cờ: --apply');
        } else {
            $this->newLine();
            $this->info("Hoàn tất bổ sung ảnh cho {$report['repaired_count']}/{$report['processed_count']} sách.");
        }

        return self::SUCCESS;
    }
}
