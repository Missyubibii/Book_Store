<?php

declare(strict_types=1);

namespace App\Services\AI\Data;

use App\Enums\AiTaskType;

/**
 * Thông tin siêu dữ liệu và năng lực của một model Gemini được khám phá động từ API chính thức.
 */
final readonly class GeminiModelInfo
{
    /**
     * @param  list<string>  $supportedMethods
     */
    public function __construct(
        public string $id,
        public string $displayName,
        public array $supportedMethods,
        public int $inputTokenLimit,
        public int $outputTokenLimit,
        public bool $supportsTextGeneration,
        public bool $supportsStructuredJson,
        public string $costTier,
        public bool $isCompatible,
        public ?string $incompatibleReason = null,
    ) {}

    /**
     * Kiểm tra model có đáp ứng đầy đủ yêu cầu năng lực của một tác vụ cụ thể hay không.
     */
    public function supportsTask(AiTaskType $task): bool
    {
        if (! $this->isCompatible || ! $this->supportsTextGeneration) {
            return false;
        }

        if ($task->requiresStructuredJson() && ! $this->supportsStructuredJson) {
            return false;
        }

        return true;
    }

    /**
     * Nhãn tiếng Việt mô tả mức chi phí tương đối của model.
     */
    public function costTierLabel(): string
    {
        return match ($this->costTier) {
            'low' => 'Tiết kiệm (Chi phí thấp)',
            'medium' => 'Cân bằng (Chi phí trung bình)',
            'high' => 'Cao cấp (Chi phí cao)',
            default => 'Chưa phân loại',
        };
    }

    /**
     * Chuyển sang mảng thuần phục vụ lưu bộ nhớ đệm (Cache).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'display_name' => $this->displayName,
            'supported_methods' => $this->supportedMethods,
            'input_token_limit' => $this->inputTokenLimit,
            'output_token_limit' => $this->outputTokenLimit,
            'supports_text_generation' => $this->supportsTextGeneration,
            'supports_structured_json' => $this->supportsStructuredJson,
            'cost_tier' => $this->costTier,
            'is_compatible' => $this->isCompatible,
            'incompatible_reason' => $this->incompatibleReason,
        ];
    }

    /**
     * Khôi phục đối tượng từ mảng lưu trong bộ nhớ đệm.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (string) $data['id'],
            displayName: (string) $data['display_name'],
            supportedMethods: array_values(array_map('strval', (array) ($data['supported_methods'] ?? []))),
            inputTokenLimit: (int) ($data['input_token_limit'] ?? 0),
            outputTokenLimit: (int) ($data['output_token_limit'] ?? 0),
            supportsTextGeneration: (bool) ($data['supports_text_generation'] ?? false),
            supportsStructuredJson: (bool) ($data['supports_structured_json'] ?? false),
            costTier: (string) ($data['cost_tier'] ?? 'medium'),
            isCompatible: (bool) ($data['is_compatible'] ?? false),
            incompatibleReason: isset($data['incompatible_reason']) ? (string) $data['incompatible_reason'] : null,
        );
    }
}
