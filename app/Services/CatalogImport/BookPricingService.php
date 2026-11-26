<?php

declare(strict_types=1);

namespace App\Services\CatalogImport;

use Illuminate\Support\Str;

/**
 * Dịch vụ xác thực giá bán tham chiếu và đề xuất giá bán lẻ chuẩn VNĐ cho Book_Store.
 *
 * Quy tắc nghiệp vụ:
 * - Ưu tiên giá bán lẻ tham chiếu xác thực từ nguồn API hợp lệ (quy đổi về số nguyên VNĐ làm tròn 1.000 ₫).
 * - Nếu nguồn không có giá tin cậy, tính giá đề xuất tất định (deterministic) theo nhóm danh mục & số trang
 *   trong khung giá thị trường hợp lý, tuyệt đối KHÔNG ngẫu nhiên khi tải trang và KHÔNG tự bịa giá gốc so sánh.
 * - Không bao giờ ghi đè giá đã được quản trị viên chỉnh sửa thủ công (`price_verification_status = manual`).
 */
class BookPricingService
{
    /**
     * Tỷ giá quy đổi tham chiếu sang VNĐ (số nguyên) cho giá bán lẻ quốc tế.
     *
     * @var array<string, int>
     */
    private const CURRENCY_RATES_VND = [
        'VND' => 1,
        'USD' => 25000,
        'EUR' => 27000,
        'GBP' => 31500,
    ];

    /**
     * Khung giá đề xuất (VNĐ nguyên) theo slug danh mục cha.
     *
     * @var array<string, array{min: int, max: int}>
     */
    private const CATEGORY_PRICE_RANGES = [
        'van-hoc' => ['min' => 65000, 'max' => 189000],
        'kinh-te' => ['min' => 89000, 'max' => 299000],
        'cong-nghe-thong-tin' => ['min' => 129000, 'max' => 399000],
        'khoa-hoc' => ['min' => 79000, 'max' => 289000],
        'thieu-nhi' => ['min' => 35000, 'max' => 149000],
    ];

    /**
     * Xác định giá bán Book_Store, giá gốc so sánh (chỉ khi có giá tham chiếu thật) và nguồn gốc giá.
     *
     * @param  array{
     *     title: string,
     *     parent_category_slug?: ?string,
     *     page_count?: ?int,
     *     reference_amount?: float|int|null,
     *     reference_currency?: ?string,
     *     reference_source?: ?string
     * }  $context
     * @return array{
     *     price_vnd: int,
     *     compare_at_price_vnd: ?int,
     *     reference_price_vnd: ?int,
     *     price_source: string,
     *     price_verification_status: string,
     *     price_observed_at: string
     * }
     */
    public function resolvePrice(array $context): array
    {
        $observedAt = now()->toIso8601String();
        $refAmount = $context['reference_amount'] ?? null;
        $refCurrency = strtoupper(trim((string) ($context['reference_currency'] ?? '')));

        if (is_numeric($refAmount) && (float) $refAmount > 0 && isset(self::CURRENCY_RATES_VND[$refCurrency])) {
            $rawVnd = (float) $refAmount * self::CURRENCY_RATES_VND[$refCurrency];
            $referenceVnd = $this->roundToThousand($rawVnd);

            // Chỉ chấp nhận giá tham chiếu hợp lý (>= 25.000 ₫ và <= 5.000.000 ₫)
            if ($referenceVnd >= 25000 && $referenceVnd <= 5000000) {
                // Áp dụng chính sách chiết khấu chuẩn 5% trên giá tham chiếu thật (không tự bịa giá gốc cao hơn)
                $sellingVnd = $this->roundToThousand($referenceVnd * 0.95);
                if ($sellingVnd < 25000) {
                    $sellingVnd = $referenceVnd;
                }

                return [
                    'price_vnd' => $sellingVnd,
                    'compare_at_price_vnd' => $referenceVnd > $sellingVnd ? $referenceVnd : null,
                    'reference_price_vnd' => $referenceVnd,
                    'price_source' => (string) ($context['reference_source'] ?? 'external_retail_reference'),
                    'price_verification_status' => 'verified_reference',
                    'price_observed_at' => $observedAt,
                ];
            }
        }

        // Không có giá tham chiếu tin cậy -> Tính giá bán đề xuất tất định theo danh mục & số trang (KHÔNG tạo giá gốc giả)
        $parentSlug = Str::slug((string) ($context['parent_category_slug'] ?? 'van-hoc'));
        $range = self::CATEGORY_PRICE_RANGES[$parentSlug] ?? self::CATEGORY_PRICE_RANGES['van-hoc'];
        $recommendedVnd = $this->deterministicCategoryPrice(
            title: (string) $context['title'],
            minVnd: $range['min'],
            maxVnd: $range['max'],
            pageCount: isset($context['page_count']) && is_numeric($context['page_count']) ? (int) $context['page_count'] : null,
        );

        return [
            'price_vnd' => $recommendedVnd,
            'compare_at_price_vnd' => null,
            'reference_price_vnd' => null,
            'price_source' => 'category_recommendation',
            'price_verification_status' => 'recommended',
            'price_observed_at' => $observedAt,
        ];
    }

    /**
     * Tính giá đề xuất tất định trong khung danh mục (dựa trên số trang nếu có và hàm băm ổn định của tiêu đề).
     */
    private function deterministicCategoryPrice(string $title, int $minVnd, int $maxVnd, ?int $pageCount): int
    {
        if ($pageCount !== null && $pageCount > 0) {
            // Nội suy tuyến tính theo số trang (60 -> 600 trang) trong khung giá danh mục
            $ratio = max(0.0, min(1.0, ($pageCount - 60) / 540));
            $interpolated = $minVnd + (($maxVnd - $minVnd) * $ratio);

            return $this->roundToThousand($interpolated);
        }

        $hash = crc32(Str::lower(trim($title)));
        $steps = max(1, (int) floor(($maxVnd - $minVnd) / 5000));
        $offset = ($hash % ($steps + 1)) * 5000;

        return min($maxVnd, max($minVnd, $minVnd + $offset));
    }

    /**
     * Làm tròn số tiền sang bội số nguyên của 1.000 ₫.
     */
    private function roundToThousand(float $amount): int
    {
        return (int) (round($amount / 1000) * 1000);
    }
}
