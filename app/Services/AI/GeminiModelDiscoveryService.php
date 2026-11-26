<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Enums\AiFailureCategory;
use App\Enums\AiTaskType;
use App\Services\AI\Data\GeminiModelInfo;
use App\Services\AI\Exceptions\AiProviderException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Dịch vụ khám phá động danh sách model Gemini khả dụng và kiểm tra năng lực thực tế.
 *
 * Luồng xử lý:
 * SetupAiCommand / GeminiModelRouter
 * -> GeminiModelDiscoveryService::discover()
 * -> GET {base_url}/models (gửi khóa API qua header `x-goog-api-key`, không gắn vào URL)
 * -> Chuẩn hóa năng lực & tầng chi phí -> Lưu bộ nhớ đệm có thời hạn.
 */
class GeminiModelDiscoveryService
{
    public function __construct(
        private readonly GeminiErrorClassifier $classifier,
    ) {}

    /**
     * Khám phá danh sách toàn bộ model từ Gemini Models API (có bộ nhớ đệm).
     *
     * @return list<GeminiModelInfo>
     */
    public function discover(?string $apiKey = null, bool $refresh = false): array
    {
        $resolvedKey = trim((string) ($apiKey ?? config('ai.gemini.api_key', '')));
        if ($resolvedKey === '') {
            throw new AiProviderException(
                'Chưa cấu hình khóa API Gemini (GEMINI_API_KEY).',
                AiFailureCategory::InvalidCredentials,
            );
        }

        $cacheKey = $this->discoveryCacheKey($resolvedKey);
        if ($refresh) {
            Cache::forget($cacheKey);
        }

        $ttl = (int) config('ai.gemini.discovery_cache_ttl', 1800);

        /** @var list<array<string, mixed>> $cached */
        $cached = Cache::remember($cacheKey, $ttl, function () use ($resolvedKey): array {
            $models = $this->fetchModelsFromApi($resolvedKey);

            return array_map(static fn (GeminiModelInfo $model): array => $model->toArray(), $models);
        });

        return array_map(static fn (array $row): GeminiModelInfo => GeminiModelInfo::fromArray($row), $cached);
    }

    /**
     * Xóa bộ nhớ đệm danh sách model khi cấu hình thay đổi hoặc model ưu tiên không còn khả dụng.
     */
    public function clearCache(?string $apiKey = null): void
    {
        $resolvedKey = trim((string) ($apiKey ?? config('ai.gemini.api_key', '')));
        if ($resolvedKey === '') {
            return;
        }

        Cache::forget($this->discoveryCacheKey($resolvedKey));
    }

    /**
     * Lọc và sắp xếp các model tương thích theo yêu cầu tác vụ và chính sách tối ưu chi phí.
     *
     * @param  list<GeminiModelInfo>  $models
     * @return list<GeminiModelInfo>
     */
    public function rankForTask(array $models, AiTaskType $task, ?string $costPriority = null): array
    {
        $compatible = array_values(array_filter(
            $models,
            static fn (GeminiModelInfo $model): bool => $model->supportsTask($task),
        ));

        $priority = $costPriority ?? (string) config('ai.gemini.cost_priority', 'balanced');
        $tierOrder = array_flip($task->preferredCostTiers($priority));

        usort($compatible, static function (GeminiModelInfo $a, GeminiModelInfo $b) use ($tierOrder): int {
            $tierA = $tierOrder[$a->costTier] ?? 99;
            $tierB = $tierOrder[$b->costTier] ?? 99;

            if ($tierA !== $tierB) {
                return $tierA <=> $tierB;
            }

            // Ưu tiên phiên bản mới hơn khi cùng tầng chi phí (so sánh giảm dần theo mã định danh)
            return strcmp($b->id, $a->id);
        });

        return $compatible;
    }

    /**
     * Kiểm tra thực tế khả năng sinh nội dung (và JSON có cấu trúc nếu cần) bằng một yêu cầu tối giản.
     *
     * Lưu ý: Yêu cầu kiểm tra thật có thể tiêu thụ một lượng nhỏ hạn mức API của khóa đang dùng.
     *
     * @return array{ok: bool, model: string, latency_ms: int, category: ?AiFailureCategory, message: string}
     */
    public function verifyModelCapability(string $modelId, bool $requireStructuredJson = true, ?string $apiKey = null): array
    {
        $resolvedKey = trim((string) ($apiKey ?? config('ai.gemini.api_key', '')));
        if ($resolvedKey === '') {
            return [
                'ok' => false,
                'model' => $modelId,
                'latency_ms' => 0,
                'category' => AiFailureCategory::InvalidCredentials,
                'message' => AiFailureCategory::InvalidCredentials->label(),
            ];
        }

        $baseUrl = rtrim((string) config('ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = (int) config('ai.gemini.timeout_seconds', 20);
        $normalizedId = $this->normalizeModelId($modelId);

        $body = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $requireStructuredJson ? 'Trả về JSON {"status":"ok"}' : 'Trả lời ngắn: ok'],
                    ],
                ],
            ],
            'generationConfig' => array_filter([
                'maxOutputTokens' => 32,
                'temperature' => 0,
                'responseMimeType' => $requireStructuredJson ? 'application/json' : null,
            ], static fn ($v): bool => $v !== null),
        ];

        $startedAt = hrtime(true);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['x-goog-api-key' => $resolvedKey])
                ->acceptJson()
                ->post("{$baseUrl}/models/{$normalizedId}:generateContent", $body);
        } catch (ConnectionException) {
            $elapsedMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            return [
                'ok' => false,
                'model' => $normalizedId,
                'latency_ms' => $elapsedMs,
                'category' => AiFailureCategory::Timeout,
                'message' => AiFailureCategory::Timeout->label(),
            ];
        }

        $elapsedMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if (! $response->successful()) {
            $category = $this->classifier->classify($response->status(), $response->json());

            return [
                'ok' => false,
                'model' => $normalizedId,
                'latency_ms' => $elapsedMs,
                'category' => $category,
                'message' => $category->label(),
            ];
        }

        $text = (string) data_get($response->json(), 'candidates.0.content.parts.0.text', '');
        if ($requireStructuredJson) {
            json_decode(trim($text), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                return [
                    'ok' => false,
                    'model' => $normalizedId,
                    'latency_ms' => $elapsedMs,
                    'category' => AiFailureCategory::UnsupportedCapability,
                    'message' => 'Model phản hồi nhưng không trả về JSON hợp lệ theo yêu cầu.',
                ];
            }
        }

        return [
            'ok' => true,
            'model' => $normalizedId,
            'latency_ms' => $elapsedMs,
            'category' => null,
            'message' => 'Kết nối và kiểm tra năng lực thành công.',
        ];
    }

    /**
     * Gọi trực tiếp endpoint chính thức `GET /models` của Gemini API và phân tích năng lực từng model.
     *
     * @return list<GeminiModelInfo>
     */
    private function fetchModelsFromApi(string $apiKey): array
    {
        $baseUrl = rtrim((string) config('ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = (int) config('ai.gemini.timeout_seconds', 20);

        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->get("{$baseUrl}/models");
        } catch (ConnectionException) {
            throw new AiProviderException(
                AiFailureCategory::Timeout->label(),
                AiFailureCategory::Timeout,
            );
        }

        if (! $response->successful()) {
            $category = $this->classifier->classify($response->status(), $response->json());

            throw new AiProviderException(
                $category->label(),
                $category,
                $response->status(),
            );
        }

        $rawModels = $response->json('models', []);
        if (! is_array($rawModels)) {
            return [];
        }

        $results = [];
        foreach ($rawModels as $raw) {
            if (! is_array($raw) || empty($raw['name'])) {
                continue;
            }

            $results[] = $this->parseModelMetadata($raw);
        }

        return $results;
    }

    /**
     * Chuyển đổi siêu dữ liệu thô của một model Gemini sang `GeminiModelInfo` kèm tầng chi phí và lý do không tương thích.
     *
     * @param  array<string, mixed>  $raw
     */
    private function parseModelMetadata(array $raw): GeminiModelInfo
    {
        $id = $this->normalizeModelId((string) $raw['name']);
        $displayName = trim((string) ($raw['displayName'] ?? $id));
        $methods = array_values(array_map('strval', (array) ($raw['supportedGenerationMethods'] ?? [])));
        $inputLimit = (int) ($raw['inputTokenLimit'] ?? 0);
        $outputLimit = (int) ($raw['outputTokenLimit'] ?? 0);

        $lowerId = strtolower($id);
        $supportsText = in_array('generateContent', $methods, true);
        $incompatibleReason = $this->detectIncompatibleSpecialtyReason($lowerId, $supportsText);

        $isCompatible = $supportsText && $incompatibleReason === null;
        $supportsJson = $isCompatible && ! str_contains($lowerId, 'gemini-1.0-pro-vision');

        return new GeminiModelInfo(
            id: $id,
            displayName: $displayName,
            supportedMethods: $methods,
            inputTokenLimit: $inputLimit,
            outputTokenLimit: $outputLimit,
            supportsTextGeneration: $isCompatible,
            supportsStructuredJson: $supportsJson,
            costTier: $this->inferCostTier($lowerId),
            isCompatible: $isCompatible,
            incompatibleReason: $incompatibleReason,
        );
    }

    /**
     * Loại trừ tuyệt đối các model chuyên biệt (TTS, embedding, tạo ảnh, âm nhạc, robotics, computer-use...)
     * không phù hợp cho tác vụ sinh JSON có cấu trúc cho danh mục sách và gợi ý.
     */
    private function detectIncompatibleSpecialtyReason(string $lowerId, bool $supportsText): ?string
    {
        if (! $supportsText) {
            return 'Không hỗ trợ phương thức generateContent.';
        }

        if (str_contains($lowerId, 'embedding') || str_contains($lowerId, 'aqa')) {
            return 'Model chuyên biệt embedding/AQA, không dùng để sinh JSON danh mục.';
        }

        if (str_contains($lowerId, '-tts') || str_contains($lowerId, 'text-to-speech') || str_contains($lowerId, 'transcribe')) {
            return 'Model chuyên biệt giọng nói (TTS/Transcribe), không dùng làm fallback sinh văn bản/JSON.';
        }

        if (str_contains($lowerId, 'imagen') || str_contains($lowerId, '-image') || str_contains($lowerId, 'nano-banana') || str_contains($lowerId, 'veo')) {
            return 'Model chuyên biệt tạo hình ảnh/video, không dùng cho tác vụ văn bản/JSON.';
        }

        if (str_contains($lowerId, 'lyria')) {
            return 'Model chuyên biệt tạo âm thanh/âm nhạc, không tương thích tác vụ văn bản.';
        }

        if (
            str_contains($lowerId, 'robotics')
            || str_contains($lowerId, 'computer-use')
            || str_contains($lowerId, 'deep-research')
            || str_contains($lowerId, 'antigravity')
            || str_contains($lowerId, 'omni')
        ) {
            return 'Model chuyên biệt tác nhân/nghiên cứu, không dùng làm fallback danh mục chuẩn.';
        }

        return null;
    }

    /**
     * Suy luận tầng chi phí tương đối của model phục vụ ưu tiên tự động theo tác vụ và ngân sách.
     */
    private function inferCostTier(string $lowerId): string
    {
        if (
            str_contains($lowerId, 'flash-lite')
            || str_contains($lowerId, 'lite')
            || str_contains($lowerId, '8b')
        ) {
            return 'low';
        }

        if (str_contains($lowerId, 'flash')) {
            return 'medium';
        }

        if (str_contains($lowerId, 'pro') || str_contains($lowerId, 'ultra')) {
            return 'high';
        }

        return 'medium';
    }

    /**
     * Chuẩn hóa tên model dạng `models/gemini-...` về mã định danh gọn `gemini-...`.
     */
    public function normalizeModelId(string $modelName): string
    {
        $trimmed = trim($modelName);

        return str_starts_with($trimmed, 'models/')
            ? substr($trimmed, strlen('models/'))
            : $trimmed;
    }

    /**
     * Tạo khóa bộ nhớ đệm theo hàm băm SHA-256 của API key (không bao giờ lưu nguyên văn khóa vào tên cache).
     */
    private function discoveryCacheKey(string $apiKey): string
    {
        return 'ai:gemini:models:'.hash('sha256', $apiKey);
    }
}
