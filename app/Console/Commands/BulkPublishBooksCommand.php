<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AccountStatus;
use App\Enums\StaffAccessStatus;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Catalog\BulkBookPublicationService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;

/**
 * Lệnh Artisan tương tác Kiểm duyệt & Phát hành Sách Hàng loạt sau nhập liệu.
 *
 * Luồng xử lý:
 * `php artisan bookstore:books:bulk-publish` (hoặc mục 10 trong `php artisan bookstore:dev`)
 * -> Kiểm tra `DeveloperToolsGate::isEnabled()`
 * -> Xác định tài khoản Quản trị viên cấp cao thực thi (ghi vào `AuditLog.actor_id`)
 * -> Chọn phạm vi: Đợt nhập gần nhất / Đợt nhập cụ thể / Danh sách ID sách tường minh (KHÔNG tự chọn toàn bộ bản nháp)
 * -> Hiển thị bảng kiểm duyệt 12 cột (tách bạch đủ điều kiện hiển thị và sẵn sàng mua hàng)
 * -> Chọn thao tác & Xác nhận tường minh 1 lần -> Gọi `BulkBookPublicationService::publishSelectedBooks()`
 * -> Hiển thị tiến độ tiếng Việt thời gian thực và bảng tổng kết.
 */
class BulkPublishBooksCommand extends Command
{
    protected $signature = 'bookstore:books:bulk-publish
        {--batch= : Mã đợt nhập / checkpoint cụ thể}
        {--books= : Danh sách Book ID phân tách bởi dấu phẩy (ví dụ: 1,2,3)}
        {--admin-email= : Email tài khoản Super Admin hiệu lực thực thi kiểm duyệt}
        {--yes : Tự động xác nhận phát hành sách đủ điều kiện (dùng cho kiểm thử)}';

    protected $description = 'Kiểm duyệt và phát hành hàng loạt các sách đủ điều kiện theo đợt nhập hoặc danh sách chọn tường minh (chỉ chạy ở Local Dev).';

    public function handle(
        BulkBookPublicationService $publisher,
        AuthorizationService $authorization,
    ): int {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh kiểm duyệt & phát hành hàng loạt chỉ khả dụng ở môi trường Local khi bật BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $this->line('======================================================================');
        $this->info('  BOOK_STORE — KIỂM DUYỆT & PHÁT HÀNH SÁCH HÀNG LOẠT');
        $this->line('======================================================================');

        $actor = $this->resolveEffectiveAdmin($authorization);
        if ($actor === null) {
            $this->error('Không tìm thấy tài khoản Quản trị viên cấp cao hiệu lực để thực hiện phát hành và ghi Nhật ký hoạt động.');

            return self::FAILURE;
        }

        $this->line("Người kiểm duyệt (AuditLog actor): {$actor->name} <{$actor->email}>");

        [$selectedBookIds, $batchId] = $this->selectTargetScope($publisher);
        if ($selectedBookIds === []) {
            $this->warn('Chưa có sách nào được chọn để kiểm duyệt.');

            return self::SUCCESS;
        }

        $books = $publisher->loadBooksForReview($selectedBookIds);
        if ($books->isEmpty()) {
            $this->warn('Không tìm thấy bản ghi sách nào khớp với phạm vi đã chọn trong CSDL.');

            return self::SUCCESS;
        }

        $evaluations = [];
        $eligibleIds = [];
        foreach ($books as $book) {
            $eval = $publisher->evaluateBookEligibility($book, $batchId);
            $evaluations[] = $eval;
            if ($eval['display_eligible'] && $eval['current_status'] !== 'published') {
                $eligibleIds[] = $eval['book_id'];
            }
        }

        $this->renderReviewTable($evaluations);

        $autoYes = (bool) $this->option('yes');
        $finalIdsToPublish = [];

        if ($autoYes) {
            $finalIdsToPublish = array_map(static fn (array $e): int => $e['book_id'], $evaluations);
        } else {
            $mode = (string) $this->choice(
                'Chọn hành động sau khi rà soát bảng kiểm duyệt',
                [
                    '1. Phát hành tất cả sách đủ điều kiện trong phạm vi đã chọn ('.count($eligibleIds).' cuốn)',
                    '2. Chỉ phát hành các sách đủ điều kiện được chọn riêng (nhập danh sách ID)',
                    '3. Giữ tất cả ở trạng thái Bản nháp',
                    '0. Hủy và quay lại',
                ],
                '1. Phát hành tất cả sách đủ điều kiện trong phạm vi đã chọn ('.count($eligibleIds).' cuốn)',
            );

            if (str_starts_with($mode, '0.') || str_starts_with($mode, '3.')) {
                $this->info('Đã giữ nguyên trạng thái hiện tại. Không có sách nào bị thay đổi.');

                return self::SUCCESS;
            }

            if (str_starts_with($mode, '1.')) {
                $finalIdsToPublish = array_map(static fn (array $e): int => $e['book_id'], $evaluations);
            } else {
                $rawIds = (string) $this->ask('Nhập các Book ID muốn phát hành (phân tách bởi dấu phẩy)', implode(',', $eligibleIds));
                $finalIdsToPublish = array_values(array_unique(array_filter(
                    array_map('intval', explode(',', $rawIds)),
                    static fn (int $id): bool => $id > 0 && in_array($id, $selectedBookIds, true),
                )));
            }

            if ($finalIdsToPublish === []) {
                $this->warn('Không có ID sách hợp lệ nào được chọn để phát hành.');

                return self::SUCCESS;
            }

            if (! $this->confirm('Xác nhận phát hành các sách đủ điều kiện trong danh sách đã chọn và ghi Nhật ký hoạt động hệ thống?', false)) {
                $this->warn('Đã hủy thao tác phát hành hàng loạt.');

                return self::SUCCESS;
            }
        }

        $this->newLine();
        $summary = $publisher->publishSelectedBooks(
            actor: $actor,
            bookIds: $finalIdsToPublish,
            batchId: $batchId,
            onProgress: function (string $line): void {
                $this->line($line);
            },
        );

        $this->renderSummary($summary);

        return self::SUCCESS;
    }

    /**
     * Xác định Quản trị viên cấp cao hiệu lực thực thi kiểm duyệt.
     */
    private function resolveEffectiveAdmin(AuthorizationService $authorization): ?User
    {
        $emailOpt = trim((string) $this->option('admin-email'));
        if ($emailOpt !== '') {
            $candidate = User::query()->where('email', $emailOpt)->first();

            return ($candidate !== null && $authorization->isEffectiveSuperAdmin($candidate)) ? $candidate : null;
        }

        $admins = User::query()
            ->where('account_status', AccountStatus::Active->value)
            ->where('staff_access_status', StaffAccessStatus::Active->value)
            ->orderBy('id')
            ->get()
            ->filter(static fn (User $u): bool => $authorization->isEffectiveSuperAdmin($u))
            ->values();

        if ($admins->isEmpty()) {
            return null;
        }

        if ($admins->count() === 1 || (bool) $this->option('yes')) {
            return $admins->first();
        }

        $choices = $admins->mapWithKeys(static fn (User $u): array => [
            (string) $u->id => "#{$u->id} — {$u->name} <{$u->email}>",
        ])->all();

        $picked = (string) $this->choice('Chọn tài khoản Quản trị viên thực hiện kiểm duyệt', array_values($choices));
        foreach ($admins as $admin) {
            if (str_starts_with($picked, "#{$admin->id} ")) {
                return $admin;
            }
        }

        return $admins->first();
    }

    /**
     * Chọn phạm vi sách cần kiểm duyệt theo đợt nhập gần nhất, đợt cụ thể hoặc danh sách ID tường minh.
     *
     * @return array{0: list<int>, 1: ?string}
     */
    private function selectTargetScope(BulkBookPublicationService $publisher): array
    {
        $booksOpt = trim((string) $this->option('books'));
        if ($booksOpt !== '') {
            $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $booksOpt)), static fn (int $id): bool => $id > 0)));

            return [$ids, null];
        }

        $batches = $publisher->listAvailableBatches();
        $batchOpt = trim((string) $this->option('batch'));
        if ($batchOpt !== '') {
            foreach ($batches as $b) {
                if ($b['batch_id'] === $batchOpt) {
                    return [$b['book_ids'], $b['batch_id']];
                }
            }
            $this->warn("Không tìm thấy đợt nhập có mã \"{$batchOpt}\".");

            return [[], null];
        }

        $options = [];
        if ($batches !== []) {
            $latest = $batches[0];
            $options[] = "1. Đợt nhập hoàn tất gần nhất ({$latest['batch_id']} — ".count($latest['book_ids']).' sách)';
            $options[] = '2. Chọn một đợt nhập / checkpoint cụ thể';
        }
        $options[] = '3. Nhập danh sách Book ID cụ thể (không tự chọn toàn bộ bản nháp)';
        $options[] = '0. Quay lại';

        $choice = (string) $this->choice('Chọn phạm vi sách cần kiểm duyệt', $options, $options[0]);

        if (str_starts_with($choice, '0.')) {
            return [[], null];
        }

        if (str_starts_with($choice, '1.') && $batches !== []) {
            return [$batches[0]['book_ids'], $batches[0]['batch_id']];
        }

        if (str_starts_with($choice, '2.') && $batches !== []) {
            $batchChoices = array_map(
                static fn (array $b): string => "{$b['batch_id']} (".count($b['book_ids']).' sách — '.($b['updated_at'] ?? 'N/A').')',
                $batches,
            );
            $picked = (string) $this->choice('Chọn đợt nhập cần kiểm duyệt', $batchChoices);
            foreach ($batches as $b) {
                if (str_starts_with($picked, $b['batch_id'].' ')) {
                    return [$b['book_ids'], $b['batch_id']];
                }
            }
        }

        $rawIds = (string) $this->ask('Nhập các Book ID cần kiểm duyệt (phân tách bởi dấu phẩy, ví dụ: 1,2,3)');
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $rawIds)), static fn (int $id): bool => $id > 0)));

        return [$ids, null];
    }

    /**
     * Hiển thị bảng kiểm duyệt 12 cột tiếng Việt.
     *
     * @param  list<array<string, mixed>>  $evaluations
     */
    private function renderReviewTable(array $evaluations): void
    {
        $rows = array_map(static fn (array $e): array => [
            '#'.$e['book_id'],
            mb_strimwidth((string) $e['title'], 0, 32, '…'),
            (string) $e['import_batch'],
            (string) $e['metadata_completeness'],
            $e['has_primary_cover'] ? 'Có' : 'Thiếu',
            (string) $e['additional_images_count'],
            (string) $e['current_status_label'],
            $e['has_active_edition'] ? 'Có' : 'Chưa có',
            $e['has_approved_price'] ? 'Hợp lệ' : 'Chưa có',
            (string) $e['inventory_summary'],
            $e['display_eligible'] ? 'Đủ điều kiện' : 'Bị chặn',
            $e['blocked_reasons'] !== [] ? implode('; ', (array) $e['blocked_reasons']) : '—',
        ], $evaluations);

        $this->newLine();
        $this->table(
            ['ID', 'Tiêu đề', 'Đợt nhập', 'Metadata', 'Bìa chính', 'Ảnh phụ', 'Trạng thái', 'Phiên bản bán', 'Giá bán', 'Tồn kho / Mua', 'Phát hành', 'Lý do chặn'],
            $rows,
        );
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function renderSummary(array $summary): void
    {
        $this->newLine();
        $this->line('======================================================================');
        $this->info('  TỔNG KẾT PHÁT HÀNH HÀNG LOẠT');
        $this->line('======================================================================');
        $this->table(
            ['Chỉ số', 'Số lượng'],
            [
                ['Tổng sách được chọn', (string) $summary['total_selected']],
                ['Phát hành thành công', (string) $summary['published_count']],
                ['Đã phát hành trước đó (bỏ qua)', (string) $summary['already_published_count']],
                ['Bị chặn do thiếu điều kiện', (string) $summary['blocked_count']],
                ['Thất bại do lỗi hệ thống', (string) $summary['failed_count']],
                ['Còn lại ở trạng thái Bản nháp', (string) $summary['remaining_drafts_count']],
            ],
        );
    }
}
