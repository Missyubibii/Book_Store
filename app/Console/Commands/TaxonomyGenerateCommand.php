<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CatalogImport\CatalogTaxonomyGeneratorService;
use App\Support\Environment\DeveloperToolsGate;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Lệnh CLI khởi tạo và rà soát đề xuất Cấu trúc Danh mục Sách (Cha -> Con -> Thẻ dùng chung) trước khi thu thập sách.
 *
 * Luồng xử lý:
 * - Mặc định (`--dry-run`): Tạo đề xuất 5 danh mục cha × 5 danh mục con = 25 danh mục con & >= 125 liên kết danh mục-thẻ,
 *   lưu tệp JSON xem trước tại `storage/app/private/catalog_taxonomy/` (KHÔNG ghi trực tiếp vào CSDL).
 * - Phê duyệt (`--approved --manifest=...`): Nhập có kiểm soát, nguyên tử và idempotent sau khi migration `book_tags` đã được chạy.
 */
class TaxonomyGenerateCommand extends Command
{
    protected $signature = 'bookstore:ai:taxonomy-generate
                            {--dry-run : Tạo tệp đề xuất cấu trúc danh mục xem trước không ghi CSDL (mặc định)}
                            {--approved : Nhập tệp đề xuất cấu trúc danh mục đã xem xét vào CSDL}
                            {--manifest= : Mã hoặc đường dẫn tệp đề xuất cấu trúc danh mục (bắt buộc cho --approved)}
                            {--without-ai : Bỏ qua bước rà soát bằng Gemini, dùng hoàn toàn khuôn mẫu chuẩn tất định}';

    protected $description = 'Tạo đề xuất cấu trúc danh mục sách (5 cha, 25 con, thẻ dùng chung) hoặc nhập cấu trúc đã phê duyệt.';

    public function handle(CatalogTaxonomyGeneratorService $generator): int
    {
        if (! DeveloperToolsGate::isEnabled()) {
            $this->error('Lệnh công cụ phát triển này bị vô hiệu hóa trong chế độ Production. Chỉ được phép chạy khi APP_ENV=local và BOOKSTORE_DEV_TOOLS_ENABLED=true.');

            return self::FAILURE;
        }

        $isApproved = (bool) $this->option('approved');
        $isDryRun = (bool) $this->option('dry-run') || ! $isApproved;

        if ($isApproved && (bool) $this->option('dry-run')) {
            $this->error('Không thể truyền đồng thời --dry-run và --approved.');

            return self::FAILURE;
        }

        if ($isDryRun) {
            $enableGemini = ! (bool) $this->option('without-ai');
            $manifest = $generator->generateProposal(['enable_gemini' => $enableGemini]);
            $summary = (array) $manifest['summary'];

            $this->info('Đã tạo tệp đề xuất cấu trúc danh mục sách (DRY-RUN, chưa ghi vào CSDL).');
            $this->table(
                ['Chỉ số cấu trúc danh mục', 'Giá trị'],
                [
                    ['Mã đề xuất (Manifest ID)', (string) $manifest['manifest_id']],
                    ['Đường dẫn tệp', (string) ($manifest['manifest_path'] ?? '')],
                    ['Danh mục cha', (string) $summary['parent_categories']],
                    ['Danh mục con', (string) $summary['child_categories']],
                    ['Thẻ mô tả dùng chung (distinct)', (string) $summary['distinct_tags']],
                    ['Liên kết Danh mục con <-> Thẻ', (string) $summary['category_tag_associations']],
                    ['Mục tiêu dài hạn mỗi danh mục con', (string) $summary['target_books_per_child'].' sách'],
                    ['Cảnh báo trùng lặp với CSDL', (string) $summary['duplicate_warnings']],
                    ['Rà soát Gemini', (string) ($manifest['ai_review']['status'] ?? 'skipped')],
                ],
            );

            return self::SUCCESS;
        }

        $manifestOption = trim((string) $this->option('manifest'));
        if ($manifestOption === '') {
            $this->error('Chế độ --approved yêu cầu chỉ định --manifest=<mã_hoặc_đường_dẫn>.');

            return self::FAILURE;
        }

        try {
            $report = $generator->importTaxonomyManifest($manifestOption);
        } catch (RuntimeException $exception) {
            $this->error('Không thể nhập cấu trúc danh mục: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Đã nhập cấu trúc danh mục {$report['manifest_id']} thành công.");
        $this->table(
            ['Hạng mục nhập', 'Số lượng'],
            [
                ['Danh mục cha tạo mới', (string) $report['parents_created']],
                ['Danh mục con tạo mới', (string) $report['children_created']],
                ['Thẻ mô tả tạo mới', (string) $report['tags_created']],
                ['Liên kết Danh mục <-> Thẻ đồng bộ', (string) $report['associations_synced']],
            ],
        );

        return self::SUCCESS;
    }
}
