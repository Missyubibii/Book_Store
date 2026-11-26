<?php

declare(strict_types=1);

namespace App\Services\AI\Data;

use App\Enums\AiTaskType;

/**
 * Kết quả trả về chuẩn hóa từ lớp định tuyến AI dùng chung (bao gồm siêu dữ liệu giám sát an toàn).
 */
final readonly class AiGenerationResult
{
    /**
     * @param  array<string, mixed>|null  $json
     * @param  list<string>  $attemptedModels
     */
    public function __construct(
        public string $text,
        public ?array $json,
        public AiTaskType $taskType,
        public string $requestedModel,
        public string $actualModel,
        public bool $fallbackOccurred,
        public int $fallbackCount,
        public int $attempts,
        public array $attemptedModels,
        public int $durationMs,
        public ?int $promptTokens = null,
        public ?int $completionTokens = null,
        public ?int $totalTokens = null,
    ) {}
}
