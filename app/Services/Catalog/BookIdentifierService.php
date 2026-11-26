<?php

declare(strict_types=1);

namespace App\Services\Catalog;

use App\Enums\BookFormat;
use App\Models\Book;
use App\Models\BookEdition;
use App\Support\UnicodeText;
use Illuminate\Support\Str;

/**
 * Dịch vụ dùng chung sinh định danh thân thiện con người (Slug tác phẩm và mã SKU phiên bản).
 *
 * Quy tắc nghiệp vụ:
 * - Luôn chuẩn hóa Unicode NFC trước khi chuyển sang slug ASCII (vd: `Tiểu thuyết Việt Nam` -> `tieu-thuyet-viet-nam`).
 * - Sinh mã SKU dễ đọc theo định dạng phiên bản:
 *   - Sách in bìa mềm: `{slug}-mem`
 *   - Sách in bìa cứng: `{slug}-cung`
 *   - eBook: `{slug}-ebook`
 * - Khi trùng SKU, tự động thêm hậu tố ổn định `-2`, `-3`, ... (không bao giờ trùng lặp).
 * - Không tự động ghi đè SKU hiện có khi quản trị viên chỉnh sửa tên sách.
 * - ISBN là định danh thư mục độc lập, không bao giờ dùng thay SKU.
 */
class BookIdentifierService
{
    /**
     * Sinh slug ASCII duy nhất từ tiêu đề sách (đã chuẩn hóa Unicode NFC).
     */
    public function generateUniqueSlug(string $title, ?int $ignoreBookId = null): string
    {
        $normalized = UnicodeText::normalizeString($title);
        $base = Str::limit(Str::slug($normalized, '-', 'vi'), 180, '');
        $base = trim($base, '-');

        if ($base === '') {
            $base = 'tac-pham';
        }

        $candidate = $base;
        $counter = 2;

        while (Book::query()
            ->where('slug', $candidate)
            ->when($ignoreBookId !== null, static fn ($q) => $q->where('id', '!=', $ignoreBookId))
            ->exists()) {
            $candidate = $base.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Sinh mã SKU dễ đọc duy nhất cho phiên bản sách dựa trên slug tác phẩm và định dạng bìa/eBook.
     */
    public function generateUniqueEditionSku(
        Book $book,
        BookFormat $format,
        ?string $coverType = null,
        ?string $editionLabel = null,
        ?int $ignoreEditionId = null,
    ): string {
        $baseSlug = trim((string) $book->slug);
        if ($baseSlug === '') {
            $baseSlug = Str::slug(UnicodeText::normalizeString($book->title), '-', 'vi') ?: 'sach-'.$book->id;
        }

        $suffix = $this->resolveFormatSuffix($format, $coverType, $editionLabel);
        $maxBaseLength = max(12, 64 - strlen($suffix) - 5);
        $trimmedBase = trim(substr($baseSlug, 0, $maxBaseLength), '-');
        $baseSku = $trimmedBase.'-'.$suffix;

        $candidate = $baseSku;
        $counter = 2;

        while ($this->skuExists($candidate, $ignoreEditionId)) {
            $candidate = $baseSku.'-'.$counter;
            $counter++;
        }

        return $candidate;
    }

    /**
     * Xác định hậu tố SKU chuẩn theo định dạng và loại bìa (`mem`, `cung`, `ebook`).
     */
    public function resolveFormatSuffix(BookFormat $format, ?string $coverType = null, ?string $editionLabel = null): string
    {
        if ($format === BookFormat::Ebook) {
            return 'ebook';
        }

        $combined = Str::lower(UnicodeText::normalizeString(trim(($coverType ?? '').' '.($editionLabel ?? ''))));
        if (
            str_contains($combined, 'bìa cứng')
            || str_contains($combined, 'bia cung')
            || str_contains($combined, 'hardcover')
            || str_contains($combined, 'cứng')
        ) {
            return 'cung';
        }

        return 'mem';
    }

    /**
     * Kiểm tra mã SKU đã tồn tại (không phân biệt hoa/thường) trên bảng `book_editions`.
     */
    public function skuExists(string $sku, ?int $ignoreEditionId = null): bool
    {
        $normalized = Str::lower(trim($sku));

        return BookEdition::query()
            ->whereRaw('LOWER(sku) = ?', [$normalized])
            ->when($ignoreEditionId !== null, static fn ($q) => $q->where('id', '!=', $ignoreEditionId))
            ->exists();
    }
}
