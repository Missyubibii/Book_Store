<?php

declare(strict_types=1);

namespace App\Support;

use Normalizer;

/**
 * Tiện ích chuẩn hóa Unicode tiếng Việt về dạng chuẩn NFC (Canonical Composition).
 *
 * Giải quyết triệt để hai nguồn lỗi dấu tiếng Việt từ dữ liệu thư mục bên ngoài:
 * 1. Chuỗi phân tách NFD (ví dụ: `e` + dấu mũ + dấu sắc chưa tổ hợp).
 * 2. Chuỗi đảo thứ tự dấu tổ hợp theo chuẩn MARC-8 / Open Library / WorldCat
 *    (ví dụ: `Tiẻ̂u thuyé̂t` có dấu thanh `U+0309`/`U+0301` đứng TRƯỚC dấu mũ `U+0302`,
 *    khiến `Normalizer::FORM_C` đơn thuần không thể tự gộp về `ể`/`ế`).
 *
 * Quy tắc:
 * - Tận dụng PHP `ext-intl` (`Normalizer::FORM_D` -> sắp xếp lại thứ tự dấu phụ âm/nguyên âm
 *   về chuẩn Unicode tiếng Việt -> `Normalizer::FORM_C`).
 * - Không xóa dấu tiếng Việt khỏi tên hiển thị.
 */
final class UnicodeText
{
    /**
     * Chuẩn hóa một chuỗi văn bản tùy chọn về Unicode NFC tiếng Việt chuẩn và bỏ khoảng trắng thừa hai đầu.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = self::normalizeString($value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Chuẩn hóa một chuỗi văn bản bắt buộc về Unicode NFC tiếng Việt chuẩn.
     */
    public static function normalizeString(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        if (! class_exists(Normalizer::class)) {
            return $trimmed;
        }

        // Bước 1: Phân tách NFD để bóc tách các ký tự đã gộp một phần nhưng sai thứ tự (vd: ẻ + U+0302 -> e + U+0309 + U+0302)
        $nfd = Normalizer::normalize($trimmed, Normalizer::FORM_D);
        if (! is_string($nfd)) {
            $nfd = $trimmed;
        }

        // Bước 2: Đưa dấu biến đổi nguyên âm (mũ ^ U+0302, trăng ˘ U+0306, móc ̛ U+031B)
        // về trước dấu thanh điệu (huyền U+0300, sắc U+0301, ngã U+0303, hỏi U+0309, nặng U+0323)
        // theo đúng thứ tự chuẩn Unicode để FORM_C tổ hợp thành ký tự tiếng Việt dựng sẵn.
        $reordered = preg_replace(
            '/([aAeEoOuU])([\x{0300}\x{0301}\x{0303}\x{0309}\x{0323}])([\x{0302}\x{0306}\x{031B}])/u',
            '$1$3$2',
            $nfd,
        );
        if (! is_string($reordered)) {
            $reordered = $nfd;
        }

        // Bước 3: Tổ hợp chuẩn NFC
        $nfc = Normalizer::normalize($reordered, Normalizer::FORM_C);

        return is_string($nfc) ? $nfc : $reordered;
    }

    /**
     * Chuẩn hóa danh sách chuỗi về Unicode NFC và loại bỏ phần tử rỗng.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<string>
     */
    public static function normalizeList(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (! is_string($item) && ! is_numeric($item)) {
                continue;
            }
            $normalized = self::normalizeString((string) $item);
            if ($normalized !== '') {
                $result[] = $normalized;
            }
        }

        return $result;
    }

    /**
     * Kiểm tra một chuỗi đã đạt chuẩn tiếng Việt NFC hoàn chỉnh chưa (không còn NFD hay lỗi đảo dấu MARC-8).
     */
    public static function isCanonicalNfc(string $value): bool
    {
        return self::normalizeString($value) === trim($value);
    }
}
