<?php

declare(strict_types=1);

namespace App\Services\CatalogImport\Contracts;

/**
 * Giao diện chuẩn cho mọi bộ cung cấp dữ liệu sách và hình ảnh công khai hợp pháp.
 *
 * Cho phép mở rộng thêm nguồn thư mục mới mà không cần sửa logic lõi trong
 * `BookAutoFillService` hay `BookMediaRepairService`.
 */
interface BookSourceProviderInterface
{
    /**
     * Mã định danh duy nhất của nguồn dữ liệu (ví dụ: `apple_books`, `internet_archive`, `open_library`, `google_books`, `gutendex`).
     */
    public function providerKey(): string;

    /**
     * Tìm kiếm ứng viên sách theo từ khóa và ngôn ngữ ưu tiên (`vi`, `en` hoặc `null`).
     *
     * @return array{ok: bool, items: list<array<string, mixed>>, warning: ?string}
     */
    public function search(string $query, ?string $language = 'vi', int $limit = 8): array;
}
