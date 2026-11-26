<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Author;
use App\Models\Book;
use App\Models\BookCategory;
use App\Models\BookEdition;
use App\Models\BookTag;
use App\Models\Publisher;
use App\Support\UnicodeText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lệnh chuẩn hóa có mục tiêu, bất biến (idempotent) cho văn bản tiếng Việt bị lỗi tổ hợp Unicode (MARC-8/NFD)
 * trên dữ liệu danh mục hiện có (`books`, `publishers`, `authors`, `book_categories`, `book_tags`, `book_editions`).
 *
 * Quy tắc an toàn bắt buộc:
 * - Mặc định chạy chế độ xem trước chỉ đọc (DRY-RUN); CHỈ ghi thay đổi khi truyền cờ `--apply`.
 * - Trước khi ghi trên SQLite, tự động tạo bản sao lưu toàn vẹn (`VACUUM INTO`) tại `storage/app/private/backups/`
 *   và kiểm tra `PRAGMA integrity_check`.
 * - Bảo toàn nguyên vẹn: ID, slug hiện tại, SKU hiện tại, ISBN, giá bán, tồn kho, quan hệ pivot, đường dẫn media và trạng thái phát hành.
 */
class CatalogNormalizeUnicodeCommand extends Command
{
    protected $signature = 'bookstore:catalog:normalize-unicode
                            {--apply : Áp dụng chuẩn hóa thực sự vào cơ sở dữ liệu (mặc định chỉ chạy thử xem trước)}';

    protected $description = 'Quét và chuẩn hóa các chuỗi tiếng Việt lỗi dấu tổ hợp (MARC-8/NFD) sang Unicode NFC mà không đổi ID/SKU/slug.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $changes = [];

        // 1. Quét tác phẩm sách (books)
        foreach (Book::query()->orderBy('id')->get() as $book) {
            foreach (['title', 'subtitle', 'summary', 'description'] as $col) {
                $raw = $book->{$col};
                if (is_string($raw) && $raw !== '' && ! UnicodeText::isCanonicalNfc($raw)) {
                    $changes[] = [
                        'table' => 'books',
                        'id' => $book->id,
                        'column' => $col,
                        'before' => $raw,
                        'after' => UnicodeText::normalizeString($raw),
                    ];
                }
            }
        }

        // 2. Quét nhà xuất bản (publishers)
        foreach (Publisher::query()->orderBy('id')->get() as $pub) {
            foreach (['name', 'address', 'description'] as $col) {
                $raw = $pub->{$col};
                if (is_string($raw) && $raw !== '' && ! UnicodeText::isCanonicalNfc($raw)) {
                    $changes[] = [
                        'table' => 'publishers',
                        'id' => $pub->id,
                        'column' => $col,
                        'before' => $raw,
                        'after' => UnicodeText::normalizeString($raw),
                    ];
                }
            }
        }

        // 3. Quét tác giả (authors)
        foreach (Author::query()->orderBy('id')->get() as $author) {
            foreach (['name', 'nationality', 'bio'] as $col) {
                $raw = $author->{$col};
                if (is_string($raw) && $raw !== '' && ! UnicodeText::isCanonicalNfc($raw)) {
                    $changes[] = [
                        'table' => 'authors',
                        'id' => $author->id,
                        'column' => $col,
                        'before' => $raw,
                        'after' => UnicodeText::normalizeString($raw),
                    ];
                }
            }
        }

        // 4. Quét thể loại & thẻ mô tả
        foreach (BookCategory::query()->orderBy('id')->get() as $cat) {
            if (! UnicodeText::isCanonicalNfc($cat->name)) {
                $changes[] = [
                    'table' => 'book_categories',
                    'id' => $cat->id,
                    'column' => 'name',
                    'before' => $cat->name,
                    'after' => UnicodeText::normalizeString($cat->name),
                ];
            }
        }

        if (Schema::hasTable('book_tags')) {
            foreach (BookTag::query()->orderBy('id')->get() as $tag) {
                if (! UnicodeText::isCanonicalNfc($tag->name)) {
                    $changes[] = [
                        'table' => 'book_tags',
                        'id' => $tag->id,
                        'column' => 'name',
                        'before' => $tag->name,
                        'after' => UnicodeText::normalizeString($tag->name),
                    ];
                }
            }
        }

        // 5. Quét nhãn phiên bản (KHÔNG chạm SKU/ISBN)
        foreach (BookEdition::query()->orderBy('id')->get() as $edition) {
            foreach (['edition_label', 'cover_type'] as $col) {
                $raw = $edition->{$col};
                if (is_string($raw) && $raw !== '' && ! UnicodeText::isCanonicalNfc($raw)) {
                    $changes[] = [
                        'table' => 'book_editions',
                        'id' => $edition->id,
                        'column' => $col,
                        'before' => $raw,
                        'after' => UnicodeText::normalizeString($raw),
                    ];
                }
            }
        }

        if ($changes === []) {
            $this->info('Toàn bộ dữ liệu danh mục đã đạt chuẩn Unicode NFC. Không có bản ghi nào cần sửa.');

            return self::SUCCESS;
        }

        $this->table(
            ['Bảng', 'ID', 'Cột', 'Trước khi sửa', 'Sau khi chuẩn hóa NFC'],
            array_map(static fn (array $c): array => [
                $c['table'],
                (string) $c['id'],
                $c['column'],
                $c['before'],
                $c['after'],
            ], $changes),
        );

        if (! $apply) {
            $this->warn('Chế độ DRY-RUN (chỉ xem trước): KHÔNG có bản ghi nào bị thay đổi.');
            $this->line('Để áp dụng thực sự (kèm sao lưu SQLite tự động), chạy lại với cờ: --apply');

            return self::SUCCESS;
        }

        // Tạo bản sao lưu SQLite xác thực trước khi ghi
        if (DB::connection()->getDriverName() === 'sqlite') {
            $dbPath = (string) config('database.connections.sqlite.database');
            if ($dbPath !== ':memory:' && file_exists($dbPath)) {
                $backupDir = storage_path('app/private/backups');
                if (! is_dir($backupDir)) {
                    mkdir($backupDir, 0755, true);
                }
                $backupFile = $backupDir.DIRECTORY_SEPARATOR.'pre_unicode_fix_'.now()->format('Ymd_His').'.sqlite';
                $escapedBackup = str_replace("'", "''", $backupFile);
                DB::statement("VACUUM INTO '{$escapedBackup}'");

                $checkPdo = new \PDO('sqlite:'.$backupFile);
                $integrity = $checkPdo->query('PRAGMA integrity_check')->fetchColumn();
                if ($integrity !== 'ok') {
                    $this->error("Bản sao lưu SQLite không đạt kiểm tra toàn vẹn ({$integrity}). Đã dừng lại an toàn.");

                    return self::FAILURE;
                }
                $this->info("Đã tạo bản sao lưu SQLite hợp lệ tại: {$backupFile}");
            }
        }

        DB::transaction(static function () use ($changes): void {
            foreach ($changes as $change) {
                DB::table($change['table'])
                    ->where('id', $change['id'])
                    ->update([$change['column'] => $change['after']]);
            }
        });

        $this->info('Đã chuẩn hóa thành công '.count($changes).' trường văn bản sang Unicode NFC (bảo toàn nguyên vẹn ID, slug, SKU, giá và tồn kho).');

        return self::SUCCESS;
    }
}
