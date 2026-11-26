<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Loại tác vụ AI được hỗ trợ bởi lớp cung cấp AI dùng chung của Book_Store.
 *
 * Mỗi tác vụ định nghĩa yêu cầu năng lực (sinh văn bản, JSON có cấu trúc) và
 * mức độ ưu tiên chi phí/chất lượng mặc định để bộ định tuyến chọn model phù hợp nhất.
 */
enum AiTaskType: string
{
    case CatalogEnrichment = 'catalog_enrichment';
    case BookRecommendation = 'book_recommendation';
    case QuickSummary = 'quick_summary';

    /**
     * Nhãn tiếng Việt hiển thị trong giao diện và nhật ký vận hành.
     */
    public function label(): string
    {
        return match ($this) {
            self::CatalogEnrichment => 'Làm giàu dữ liệu danh mục sách',
            self::BookRecommendation => 'Gợi ý sách cá nhân hóa',
            self::QuickSummary => 'Tóm tắt nhanh nội dung',
        };
    }

    /**
     * Kiểm tra tác vụ có yêu cầu đầu ra JSON có cấu trúc hay không.
     */
    public function requiresStructuredJson(): bool
    {
        return match ($this) {
            self::CatalogEnrichment, self::BookRecommendation => true,
            self::QuickSummary => false,
        };
    }

    /**
     * Thứ tự ưu tiên tầng chi phí phù hợp với đặc thù từng tác vụ.
     *
     * @return list<string> Danh sách tầng chi phí ('low', 'medium', 'high') theo thứ tự ưu tiên giảm dần
     */
    public function preferredCostTiers(string $costPriority = 'balanced'): array
    {
        if ($costPriority === 'economy') {
            return ['low', 'medium', 'high'];
        }

        if ($costPriority === 'quality') {
            return match ($this) {
                self::QuickSummary => ['medium', 'low', 'high'],
                self::CatalogEnrichment, self::BookRecommendation => ['high', 'medium', 'low'],
            };
        }

        // Mặc định cân bằng theo tác vụ: tóm tắt/làm giàu ưu tiên tiết kiệm; gợi ý cân bằng chất lượng & chi phí
        return match ($this) {
            self::QuickSummary => ['low', 'medium', 'high'],
            self::CatalogEnrichment => ['low', 'medium', 'high'],
            self::BookRecommendation => ['medium', 'low', 'high'],
        };
    }
}
