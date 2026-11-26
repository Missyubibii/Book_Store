<?php

declare(strict_types=1);

namespace App\Http\Controllers\Storefront;

use App\Enums\BookStatus;
use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\BookEdition;
use App\Models\BookImage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Điều phối HTTP phục vụ tệp đọc thử công khai (PDF) và hình ảnh sản phẩm sách một cách di động, độc lập với `APP_URL`.
 *
 * Luồng xử lý:
 * - GET /sach/{book:slug}/doc-thu/{edition} (`storefront.books.preview`) -> preview()
 * - GET /phuong-tien-sach/{book}/bia (`storefront.books.cover`) -> cover()
 * - GET /phuong-tien-sach/{book}/anh/{image} (`storefront.books.image`) -> image()
 *
 * Quy tắc bảo mật bắt buộc:
 * - Tác phẩm đã phát hành (`published`) được truy cập công khai.
 * - Tác phẩm ở trạng thái `draft` hoặc `archived` CHỈ cho phép quản trị viên có quyền `view` trên `Book` truy cập;
 *   mọi khách vãng lai hoặc tài khoản không có quyền nhận HTTP 404.
 * - TUYỆT ĐỐI chỉ đọc từ đĩa `public` (`preview_file_path`, `cover_path`, `image_path`); không bao giờ truy cập
 *   đĩa riêng tư `local` hay `full_content_path` của eBook có bản quyền.
 */
class BookMediaController extends Controller
{
    /**
     * Phục vụ tệp đọc thử công khai (PDF) của một phiên bản sách.
     *
     * Entry point: GET /sach/{book:slug}/doc-thu/{edition} (`storefront.books.preview`)
     * Output: HTTP 200 `application/pdf` (inline) hoặc HTTP 404 nếu thiếu tệp / không có quyền xem bản nháp.
     */
    public function preview(Request $request, Book $book, BookEdition $edition): Response
    {
        if ($edition->book_id !== $book->id) {
            abort(404);
        }

        $this->authorizeBookMediaAccess($request, $book);

        $path = $this->sanitizeRelativePath($edition->preview_file_path);
        if ($path === null || ! Storage::disk('public')->exists($path)) {
            abort(404);
        }

        $bytes = Storage::disk('public')->get($path);
        if (! is_string($bytes) || $bytes === '' || ! str_starts_with($bytes, '%PDF-')) {
            abort(404);
        }

        $filename = ($book->slug ?: 'gioi-thieu-sach').'-gioi-thieu.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $book->status === BookStatus::Published
                ? 'public, max-age=3600'
                : 'private, no-store',
        ]);
    }

    /**
     * Phục vụ ảnh bìa chính của tác phẩm sách từ đĩa `public`.
     *
     * Entry point: GET /phuong-tien-sach/{book}/bia (`storefront.books.cover`)
     */
    public function cover(Request $request, Book $book): Response
    {
        $this->authorizeBookMediaAccess($request, $book);

        $path = $this->sanitizeRelativePath($book->cover_path);
        if ($path === null || ! Storage::disk('public')->exists($path)) {
            abort(404);
        }

        return $this->streamPublicImage($book, $path);
    }

    /**
     * Phục vụ một ảnh trong thư viện hình ảnh (`book_images`) của tác phẩm từ đĩa `public`.
     *
     * Entry point: GET /phuong-tien-sach/{book}/anh/{image} (`storefront.books.image`)
     */
    public function image(Request $request, Book $book, BookImage $image): Response
    {
        if ($image->book_id !== $book->id) {
            abort(404);
        }

        $this->authorizeBookMediaAccess($request, $book);

        $path = $this->sanitizeRelativePath($image->image_path);
        if ($path === null || ! Storage::disk('public')->exists($path)) {
            abort(404);
        }

        return $this->streamPublicImage($book, $path, $image->mime_type);
    }

    /**
     * Kiểm tra quyền truy cập tệp công khai: mở cho sách `published`, giới hạn quyền `view` cho sách nháp/ngừng bán.
     */
    private function authorizeBookMediaAccess(Request $request, Book $book): void
    {
        if ($book->status === BookStatus::Published) {
            return;
        }

        if (! ($request->user()?->can('view', $book) ?? false)) {
            abort(404);
        }
    }

    /**
     * Trả về nội dung byte ảnh kèm MIME thực tế và header chống MIME-sniffing.
     */
    private function streamPublicImage(Book $book, string $path, ?string $storedMime = null): Response
    {
        $bytes = Storage::disk('public')->get($path);
        if (! is_string($bytes) || $bytes === '') {
            abort(404);
        }

        $mime = $storedMime;
        if ($mime === null || $mime === '') {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = $finfo->buffer($bytes);
            $mime = is_string($detected) ? strtolower($detected) : 'application/octet-stream';
        }

        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            abort(404);
        }

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $book->status === BookStatus::Published
                ? 'public, max-age=86400'
                : 'private, no-store',
        ]);
    }

    /**
     * Chặn path traversal (`..`), đường dẫn tuyệt đối theo máy cục bộ hoặc URL ngoài.
     */
    private function sanitizeRelativePath(?string $rawPath): ?string
    {
        if ($rawPath === null) {
            return null;
        }

        $normalized = ltrim(str_replace('\\', '/', trim($rawPath)), '/');
        if (
            $normalized === ''
            || str_contains($normalized, '..')
            || str_contains($normalized, ':')
            || str_starts_with($normalized, 'http://')
            || str_starts_with($normalized, 'https://')
        ) {
            return null;
        }

        return $normalized;
    }
}
