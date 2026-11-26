<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Bộ tạo tệp PDF "Bản giới thiệu sách" nguyên bản bằng PHP thuần (không cần cài thêm thư viện ngoài).
 *
 * Quy tắc bản quyền & lưu trữ:
 * - Gắn nhãn rõ ràng "BAN GIOI THIEU SACH - BOOK_STORE" và ghi chú minh bạch đây là tài liệu giới thiệu
 *   tổng quan do Book_Store biên soạn, KHÔNG phải trích đoạn hay bản sao có bản quyền.
 * - Lưu công khai tại đĩa `public` (`books/previews/...`), tách biệt hoàn toàn với tệp eBook riêng tư (`local`).
 */
class BookIntroPdfGenerator
{
    /**
     * Tạo và lưu tệp PDF "Bản giới thiệu sách" hợp lệ (chuẩn PDF 1.4) trên đĩa `public`.
     *
     * @param  array{
     *     slug: string,
     *     title: string,
     *     authors: list<string>,
     *     publisher?: ?string,
     *     publication_year?: ?int,
     *     isbn?: ?string,
     *     categories?: list<string>,
     *     tags?: list<string>,
     *     summary?: ?string
     * }  $bookData
     * @return string Đường dẫn tương đối trên đĩa `public` (ví dụ `books/previews/intro-slug.pdf`)
     */
    public function generateAndStore(array $bookData, ?string $bookMediaDir = null): string
    {
        if ($bookMediaDir !== null && trim($bookMediaDir) !== '') {
            $cleanDir = trim(str_replace('\\', '/', $bookMediaDir), '/');
            $path = "{$cleanDir}/previews/gioi-thieu-sach.pdf";
        } else {
            $slug = Str::limit(Str::slug((string) ($bookData['slug'] ?? $bookData['title'])) ?: 'book', 60, '');
            $path = "books/previews/intro-{$slug}.pdf";
        }

        $lines = $this->buildDocumentLines($bookData);
        $pdfBytes = $this->renderSimplePdf($lines);

        Storage::disk('public')->put($path, $pdfBytes);

        return $path;
    }

    /**
     * Xây dựng danh sách dòng nội dung an toàn ASCII/Latin cho tài liệu giới thiệu sách.
     *
     * @param  array<string, mixed>  $bookData
     * @return list<string>
     */
    private function buildDocumentLines(array $bookData): array
    {
        $isEnglish = strtolower((string) ($bookData['language_code'] ?? 'vi')) === 'en';
        $title = $this->toPdfSafeText((string) (($bookData['title'] ?? null) ?: ($isEnglish ? 'Book_Store Title' : 'Tac pham Book_Store')));
        $authors = $this->toPdfSafeText(implode(', ', (array) ($bookData['authors'] ?? [$isEnglish ? 'Unknown' : 'Dang cap nhat'])));
        $publisher = $this->toPdfSafeText((string) (($bookData['publisher'] ?? null) ?: ($isEnglish ? 'Updating' : 'Dang cap nhat')));
        $year = isset($bookData['publication_year']) && $bookData['publication_year'] !== null
            ? (string) $bookData['publication_year']
            : ($isEnglish ? 'N/A' : 'Dang cap nhat');
        $isbn = (string) (($bookData['isbn'] ?? null) ?: ($isEnglish ? 'Not available' : 'Chua cap nhat'));
        $categories = $this->toPdfSafeText(implode(', ', (array) ($bookData['categories'] ?? [])) ?: ($isEnglish ? 'General' : 'Dang cap nhat'));
        $tags = $this->toPdfSafeText(implode(', ', (array) ($bookData['tags'] ?? [])) ?: ($isEnglish ? 'None' : 'Dang cap nhat'));
        $summary = $this->toPdfSafeText((string) (($bookData['summary'] ?? null) ?: ($isEnglish
            ? 'Bibliographic overview sheet compiled by Book_Store for reader reference.'
            : 'Tai lieu gioi thieu thong tin thu muc co ban cua tac pham tai he thong Book_Store.')));

        $lines = $isEnglish
            ? [
                'BOOK_STORE - ORIGINAL BOOK INTRODUCTION SHEET',
                '====================================================================',
                'Title: '.$title,
                'Author(s): '.$authors,
                'Publisher: '.$publisher.' | Year: '.$year,
                'ISBN: '.$isbn,
                'Categories: '.$categories,
                'Tags: '.$tags,
                '--------------------------------------------------------------------',
                'OVERVIEW:',
            ]
            : [
                'BOOK_STORE - BAN GIOI THIEU SACH (ORIGINAL INTRODUCTION SHEET)',
                '====================================================================',
                'Tac pham: '.$title,
                'Tac gia: '.$authors,
                'Nha xuat ban: '.$publisher.' | Nam XB: '.$year,
                'ISBN: '.$isbn,
                'Danh muc: '.$categories,
                'The mo ta: '.$tags,
                '--------------------------------------------------------------------',
                'TOM TAT GIOI THIEU:',
            ];

        foreach (explode("\n", wordwrap($summary, 76, "\n", true)) as $wrappedLine) {
            if (count($lines) >= 34) {
                break;
            }
            $lines[] = trim($wrappedLine);
        }

        $lines[] = '--------------------------------------------------------------------';
        if ($isEnglish) {
            $lines[] = 'Copyright notice: This original introduction sheet is compiled by';
            $lines[] = 'Book_Store from bibliographic metadata and is NOT a book excerpt.';
        } else {
            $lines[] = 'Luu y ban quyen: Day la Ban gioi thieu sach do Book_Store bien soan';
            $lines[] = 'tu thong tin thu muc hop le, khong phai trich doan nguyen van tac pham.';
        }

        return $lines;
    }

    /**
     * Kết xuất tệp PDF 1.4 chuẩn với bảng xref đầy đủ để mọi trình duyệt và trình đọc PDF đều mở được.
     *
     * @param  list<string>  $lines
     */
    private function renderSimplePdf(array $lines): string
    {
        $streamLines = ["BT\n/F1 11 Tf\n50 780 Td\n16 TL\n"];
        foreach ($lines as $idx => $line) {
            $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
            $streamLines[] = ($idx === 0 ? '' : 'T* ')."({$escaped}) Tj\n";
        }
        $streamLines[] = "ET\n";
        $stream = implode('', $streamLines);
        $streamLength = strlen($stream);

        $objects = [
            1 => "<< /Type /Catalog /Pages 2 0 R >>",
            2 => "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
            4 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
            5 => "<< /Length {$streamLength} >>\nstream\n{$stream}endstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    /**
     * Chuyển tiếng Việt sang ASCII rõ nghĩa cho font Type1 chuẩn PDF 1.4.
     */
    private function toPdfSafeText(string $text): string
    {
        $ascii = Str::ascii($text);
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $ascii) ?? '';

        return trim(preg_replace('/\s+/', ' ', $clean) ?? '');
    }
}
