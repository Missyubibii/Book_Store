<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookImage;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Support\UnicodeText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Lệnh kiểm tra tính di động (Portability) và toàn vẹn dữ liệu danh mục sách (chỉ đọc, an toàn ở mọi môi trường).
 *
 * Luồng xử lý:
 * `php artisan bookstore:catalog:verify-portability`
 * -> Kiểm tra kết nối CSDL SQLite & cấu trúc bảng
 * -> Kiểm tra toàn bộ đường dẫn media (`cover_path`, `book_images.image_path`, `preview_file_path`) là đường dẫn tương đối & tệp tồn tại
 * -> Phát hiện tệp mồ côi trong `storage/app/public/books`
 * -> Kiểm tra chuẩn hóa Unicode NFC trên tên sách, tác giả, NXB, thể loại, thẻ
 * -> Xác minh tệp eBook riêng tư không nằm trong `public/storage`.
 */
class CatalogVerifyPortabilityCommand extends Command
{
    protected $signature = 'bookstore:catalog:verify-portability';

    protected $description = 'Kiểm tra chỉ đọc tính di động của CSDL SQLite, thư mục ảnh/PDF sách và chuẩn Unicode NFC tiếng Việt.';

    public function handle(): int
    {
        $issues = [];
        $referencedPublicPaths = [];

        $this->line('======================================================================');
        $this->info('  KIỂM TRA TÍNH DI ĐỘNG & TOÀN VẸN DANH MỤC SÁCH — BOOK_STORE');
        $this->line('======================================================================');

        // 1. Kết nối CSDL
        try {
            DB::connection()->getPdo();
            $this->line('  [OK] Kết nối CSDL hoạt động bình thường ('.config('database.default').').');
        } catch (\Throwable $e) {
            $this->error('  [LỖI] Không thể kết nối CSDL: '.$e->getMessage());

            return self::FAILURE;
        }

        // 2. Kiểm tra đường dẫn ảnh bìa, thư viện ảnh và PDF đọc thử
        $books = Book::query()->with(['editions'])->get();
        $missingFiles = 0;
        $nonPortablePaths = 0;
        $unicodeIssues = 0;

        foreach ($books as $book) {
            if (! UnicodeText::isCanonicalNfc($book->title)) {
                $unicodeIssues++;
                $issues[] = "Sách #{$book->id} chưa chuẩn Unicode NFC: \"{$book->title}\" -> nên là \"".UnicodeText::normalizeString($book->title).'"';
            }

            if ($book->cover_path) {
                $this->checkPublicPath("Sách #{$book->id} (cover_path)", $book->cover_path, $referencedPublicPaths, $issues, $missingFiles, $nonPortablePaths);
            }

            foreach ($book->editions as $edition) {
                if ($edition->preview_file_path) {
                    $this->checkPublicPath("Phiên bản #{$edition->id} (preview_file_path)", $edition->preview_file_path, $referencedPublicPaths, $issues, $missingFiles, $nonPortablePaths);
                }
            }
        }

        if (Schema::hasTable('book_images')) {
            foreach (BookImage::query()->get() as $image) {
                $this->checkPublicPath("Ảnh #{$image->id} (book_images)", $image->image_path, $referencedPublicPaths, $issues, $missingFiles, $nonPortablePaths);
            }
        }

        // 3. Kiểm tra Unicode NFC cho Tác giả, NXB, Thể loại, Thẻ
        foreach (Author::query()->get() as $author) {
            if (! UnicodeText::isCanonicalNfc($author->name)) {
                $unicodeIssues++;
                $issues[] = "Tác giả #{$author->id} chưa chuẩn NFC: \"{$author->name}\"";
            }
        }
        foreach (Publisher::query()->get() as $publisher) {
            if (! UnicodeText::isCanonicalNfc($publisher->name)) {
                $unicodeIssues++;
                $issues[] = "NXB #{$publisher->id} chưa chuẩn NFC: \"{$publisher->name}\"";
            }
        }
        foreach (BookCategory::query()->get() as $cat) {
            if (! UnicodeText::isCanonicalNfc($cat->name)) {
                $unicodeIssues++;
                $issues[] = "Thể loại #{$cat->id} chưa chuẩn NFC: \"{$cat->name}\"";
            }
        }
        if (Schema::hasTable('book_tags')) {
            foreach (BookTag::query()->get() as $tag) {
                if (! UnicodeText::isCanonicalNfc($tag->name)) {
                    $unicodeIssues++;
                    $issues[] = "Thẻ #{$tag->id} chưa chuẩn NFC: \"{$tag->name}\"";
                }
            }
        }

        // 4. Phát hiện tệp mồ côi trong storage/app/public/books
        $orphanedFiles = [];
        $disk = Storage::disk('public');
        if ($disk->exists('books')) {
            foreach ($disk->allFiles('books') as $file) {
                $norm = ltrim(str_replace('\\', '/', $file), '/');
                if (! isset($referencedPublicPaths[$norm])) {
                    $orphanedFiles[] = $norm;
                }
            }
        }

        // 5. Kiểm tra tệp eBook riêng tư KHÔNG nằm trong đĩa public
        $privateEbookLeaks = 0;
        if ($disk->exists('ebooks')) {
            $privateEbookLeaks = count($disk->allFiles('ebooks'));
            if ($privateEbookLeaks > 0) {
                $issues[] = "Phát hiện {$privateEbookLeaks} tệp nằm trong thư mục public/ebooks (vi phạm cô lập eBook riêng tư).";
            }
        }

        $this->table(
            ['Hạng mục kiểm định', 'Kết quả'],
            [
                ['Tổng số tác phẩm kiểm tra', (string) $books->count()],
                ['Đường dẫn tệp công khai được tham chiếu', (string) count($referencedPublicPaths)],
                ['Đường dẫn tuyệt đối / không di động', (string) $nonPortablePaths],
                ['Tệp được tham chiếu nhưng bị thiếu', (string) $missingFiles],
                ['Tệp mồ côi trong public/books', (string) count($orphanedFiles)],
                ['Chuỗi tiếng Việt chưa chuẩn NFC', (string) $unicodeIssues],
                ['Rò rỉ tệp eBook vào đĩa public', (string) $privateEbookLeaks],
            ],
        );

        if ($orphanedFiles !== []) {
            $this->warn('Danh sách tệp mồ côi phát hiện (không có bản ghi CSDL tham chiếu):');
            foreach (array_slice($orphanedFiles, 0, 10) as $orphan) {
                $this->line('  - '.$orphan);
            }
        }

        if ($issues !== []) {
            $this->newLine();
            $this->warn('Các vấn đề cần lưu ý:');
            foreach (array_slice($issues, 0, 15) as $issue) {
                $this->line('  - '.$issue);
            }

            return self::FAILURE;
        }

        $this->info('Tất cả kiểm tra tính di động, tệp media và Unicode tiếng Việt đều đạt chuẩn.');

        return self::SUCCESS;
    }

    /**
     * Kiểm tra một đường dẫn lưu trên đĩa `public` có tính di động và tồn tại vật lý hay không.
     *
     * @param  array<string, bool>  $referencedPublicPaths
     * @param  list<string>  $issues
     */
    private function checkPublicPath(
        string $label,
        string $path,
        array &$referencedPublicPaths,
        array &$issues,
        int &$missingFiles,
        int &$nonPortablePaths,
    ): void {
        $trimmed = trim($path);
        if (
            str_contains($trimmed, ':')
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\')
            || str_contains($trimmed, '..')
        ) {
            $nonPortablePaths++;
            $issues[] = "{$label} chứa đường dẫn không di động: {$trimmed}";

            return;
        }

        $normalized = ltrim(str_replace('\\', '/', $trimmed), '/');
        $referencedPublicPaths[$normalized] = true;

        if (! Storage::disk('public')->exists($normalized)) {
            $missingFiles++;
            $issues[] = "{$label} trỏ tới tệp không tồn tại: {$normalized}";
        }
    }
}
