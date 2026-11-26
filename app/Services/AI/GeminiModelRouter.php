<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Enums\AiFailureCategory;
use App\Enums\AiTaskType;
use App\Services\AI\Data\AiGenerationResult;
use App\Services\AI\Exceptions\AiProviderException;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Bộ định tuyến model Gemini dùng chung cho toàn bộ tính năng AI của Book_Store
 * (Làm giàu dữ liệu danh mục sách, Gợi ý sách, Trình thiết lập & Lệnh chẩn đoán).
 *
 * Luồng xử lý:
 * Caller (Catalog / Recommendation / SetupAiCommand / AiDoctorCommand)
 * -> GeminiModelRouter::generate(AiTaskType, prompt, jsonSchema, options)
 * -> Khám phá động & đối chiếu mọi model cấu hình với kết quả thực tế (loại trừ model không tương thích/không tồn tại)
 * -> Thử lần lượt model ưu tiên -> dự phòng cấu hình -> ứng viên tự động theo tác vụ & chi phí
 * -> Retry có giới hạn kèm exponential backoff cho lỗi tạm thời (429 theo model, 500/502/503/504, timeout)
 * -> Chuyển dự phòng an toàn tối đa `max_fallbacks`, dừng ngay khi gặp lỗi không thể fallback
 * -> Ghi nhật ký siêu dữ liệu vận hành an toàn (không bao giờ ghi khóa API).
 */
class GeminiModelRouter
{
    private ?Closure $sleeper = null;

    public function __construct(
        private readonly GeminiModelDiscoveryService $discovery,
        private readonly GeminiErrorClassifier $classifier,
    ) {}

    /**
     * Cho phép tiêm hàm chờ tùy biến (phục vụ kiểm thử tự động không tốn thời gian sleep thật).
     *
     * @param  Closure(int): void  $sleeper
     */
    public function useSleeper(Closure $sleeper): self
    {
        $this->sleeper = $sleeper;

        return $this;
    }

    /**
     * Thực thi yêu cầu sinh nội dung AI với tự động chọn model theo tác vụ/chi phí và cơ chế fallback an toàn.
     *
     * @param  array<string, mixed>|null  $jsonSchema
     * @param  array{
     *     api_key?: ?string,
     *     selection_mode?: ?string,
     *     preferred_model?: ?string,
     *     fallback_models?: ?list<string>,
     *     cost_priority?: ?string,
     *     max_output_tokens?: ?int,
     *     temperature?: ?float,
     *     max_retries?: ?int,
     *     max_fallbacks?: ?int,
     *     refresh_discovery?: bool
     * }  $options
     */
    public function generate(
        AiTaskType $task,
        string $prompt,
        ?array $jsonSchema = null,
        array $options = [],
    ): AiGenerationResult {
        $apiKey = trim((string) ($options['api_key'] ?? config('ai.gemini.api_key', '')));
        if ($apiKey === '') {
            throw new AiProviderException(
                AiFailureCategory::InvalidCredentials->label(),
                AiFailureCategory::InvalidCredentials,
                401,
            );
        }

        $candidates = $this->resolveCandidateModels($task, $apiKey, $options);
        if ($candidates === []) {
            throw new AiProviderException(
                'Không tìm thấy model Gemini nào tương thích và khả dụng cho tác vụ '.$task->label().'.',
                AiFailureCategory::ModelUnavailable,
                404,
            );
        }

        $requestedModel = $candidates[0];
        $maxRetries = max(0, (int) ($options['max_retries'] ?? config('ai.gemini.max_retries', 1)));
        $baseBackoffMs = max(10, (int) config('ai.gemini.retry_backoff_ms', 250));
        $maxFallbacks = max(0, (int) ($options['max_fallbacks'] ?? config('ai.gemini.max_fallbacks', 3)));
        $maxTotalDurationMs = max(5000, (int) ($options['max_total_duration_seconds'] ?? config('ai.gemini.max_total_duration_seconds', 30)) * 1000);

        // Cắt giới hạn số ứng viên = 1 model chính + tối đa `max_fallbacks` model dự phòng để chống vòng lặp vô hạn
        $boundedCandidates = array_slice($candidates, 0, $maxFallbacks + 1);

        $startedAt = hrtime(true);
        $totalAttempts = 0;
        $attemptedModels = [];
        $attemptFailures = [];
        $lastCategory = AiFailureCategory::Unknown;
        $lastStatus = null;
        $lastDetail = AiFailureCategory::Unknown->label();

        foreach ($boundedCandidates as $candidateIndex => $modelId) {
            if (in_array($modelId, $attemptedModels, true)) {
                continue;
            }

            // Kiểm tra ngân sách thời gian tổng trước khi chuyển sang model kế tiếp
            $elapsedSoFarMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
            if ($candidateIndex > 0 && $elapsedSoFarMs >= $maxTotalDurationMs) {
                $lastCategory = AiFailureCategory::Timeout;
                $lastDetail = "Đã vượt ngân sách thời gian tổng ({$maxTotalDurationMs} ms) khi chuyển model dự phòng.";
                break;
            }

            $attemptedModels[] = $modelId;

            for ($retry = 0; $retry <= $maxRetries; $retry++) {
                $totalAttempts++;
                $attempt = $this->callModel($apiKey, $modelId, $task, $prompt, $jsonSchema, $options);

                if ($attempt['ok']) {
                    $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
                    $fallbackOccurred = $candidateIndex > 0 || $modelId !== $requestedModel;

                    $result = new AiGenerationResult(
                        text: $attempt['text'],
                        json: $attempt['json'],
                        taskType: $task,
                        requestedModel: $requestedModel,
                        actualModel: $modelId,
                        fallbackOccurred: $fallbackOccurred,
                        fallbackCount: $candidateIndex,
                        attempts: $totalAttempts,
                        attemptedModels: $attemptedModels,
                        durationMs: $durationMs,
                        promptTokens: $attempt['prompt_tokens'],
                        completionTokens: $attempt['completion_tokens'],
                        totalTokens: $attempt['total_tokens'],
                    );

                    $this->logSafeTelemetry($result, null);

                    return $result;
                }

                /** @var AiFailureCategory $category */
                $category = $attempt['category'];
                $httpStatus = $attempt['http_status'];
                $providerStatus = $attempt['provider_status'] ?? null;
                $detail = $this->classifier->describeHttpStatus($httpStatus, $category, $providerStatus);

                $lastCategory = $category;
                $lastStatus = $httpStatus;
                $lastDetail = $detail;

                // 1. Lỗi không được phép fallback (khóa API sai, sai schema, hết quota toàn tài khoản...) -> Dừng ngay
                if (! $category->isFallbackEligible()) {
                    $attemptFailures[] = [
                        'model' => $modelId,
                        'http_status' => $httpStatus,
                        'provider_status' => $providerStatus,
                        'category' => $category->value,
                        'detail' => $detail,
                    ];

                    $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
                    $this->logSafeFailure($task, $requestedModel, $modelId, $candidateIndex > 0, $category, $httpStatus, $durationMs);

                    throw new AiProviderException(
                        $detail,
                        $category,
                        $httpStatus,
                        $requestedModel,
                        $attemptedModels,
                        $attemptFailures,
                    );
                }

                // 2. Nếu lỗi đủ điều kiện thử lại trên cùng model và còn lượt retry -> Chờ theo exponential backoff
                if ($category->isRetryEligible() && $retry < $maxRetries) {
                    $delayMs = $baseBackoffMs * (2 ** $retry);
                    $this->sleepMs($delayMs);

                    continue;
                }

                // Hết lượt retry cho model này -> ghi nhận thất bại của model và chuyển sang dự phòng kế tiếp
                $attemptFailures[] = [
                    'model' => $modelId,
                    'http_status' => $httpStatus,
                    'provider_status' => $providerStatus,
                    'category' => $category->value,
                    'detail' => $detail,
                ];

                if ($category->shouldMarkModelUnhealthy()) {
                    $this->markModelUnhealthy($modelId);
                    $this->discovery->clearCache($apiKey);
                }

                break;
            }
        }

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $this->logSafeFailure($task, $requestedModel, end($attemptedModels) ?: $requestedModel, count($attemptedModels) > 1, $lastCategory, $lastStatus, $durationMs);

        throw new AiProviderException(
            'Tất cả các model Gemini tương thích đều không thể hoàn thành yêu cầu. Nguyên nhân gần nhất: '.$lastDetail,
            $lastCategory,
            $lastStatus,
            $requestedModel,
            $attemptedModels,
            $attemptFailures,
        );
    }

    /**
     * Lập danh sách ứng viên model hợp lệ bằng cách đối chiếu chặt với kết quả khám phá động thực tế.
     *
     * Quy tắc bảo vệ:
     * - Mọi mã model cấu hình (ưu tiên hoặc dự phòng) PHẢI tồn tại trong danh sách khám phá từ API
     *   và PHẢI hỗ trợ đầy đủ năng lực của `$task` (loại bỏ tuyệt đối model TTS, ảnh, embedding, không tồn tại).
     *
     * @param  array{
     *     selection_mode?: ?string,
     *     preferred_model?: ?string,
     *     fallback_models?: ?list<string>,
     *     cost_priority?: ?string,
     *     refresh_discovery?: bool
     * }  $options
     * @return list<string>
     */
    public function resolveCandidateModels(AiTaskType $task, string $apiKey, array $options = []): array
    {
        $discovered = $this->discovery->discover($apiKey, (bool) ($options['refresh_discovery'] ?? false));
        $discoveredById = [];
        foreach ($discovered as $info) {
            $discoveredById[$info->id] = $info;
        }

        $selectionMode = (string) ($options['selection_mode'] ?? config('ai.gemini.selection_mode', 'auto'));
        $preferredRaw = array_key_exists('preferred_model', $options)
            ? $options['preferred_model']
            : config('ai.gemini.preferred_model');
        $preferredId = is_string($preferredRaw) && trim($preferredRaw) !== ''
            ? $this->discovery->normalizeModelId($preferredRaw)
            : null;

        $configuredFallbacksRaw = array_key_exists('fallback_models', $options) && is_array($options['fallback_models'])
            ? $options['fallback_models']
            : (array) config('ai.gemini.fallback_models', []);

        $configuredFallbacks = array_map(
            fn (string $id): string => $this->discovery->normalizeModelId($id),
            $configuredFallbacksRaw,
        );

        $ordered = [];

        // 1. Model ưu tiên (chỉ chấp nhận khi tồn tại trong danh sách khám phá thực tế và tương thích tác vụ)
        if ($preferredId !== null && ! $this->isModelUnhealthy($preferredId)) {
            $meta = $discoveredById[$preferredId] ?? null;
            if ($meta !== null && $meta->supportsTask($task)) {
                $ordered[] = $preferredId;
            }
        }

        // 2. Các model dự phòng được cấu hình theo đúng thứ tự ưu tiên (đối chiếu thực tế + lọc năng lực)
        foreach ($configuredFallbacks as $fallbackId) {
            if ($fallbackId === '' || in_array($fallbackId, $ordered, true) || $this->isModelUnhealthy($fallbackId)) {
                continue;
            }

            $meta = $discoveredById[$fallbackId] ?? null;
            if ($meta !== null && $meta->supportsTask($task)) {
                $ordered[] = $fallbackId;
            }
        }

        // 3. Chế độ tự động: bổ sung các model tương thích còn lại xếp hạng theo tác vụ và chi phí
        if ($selectionMode === 'auto') {
            $ranked = $this->discovery->rankForTask($discovered, $task, $options['cost_priority'] ?? null);
            foreach ($ranked as $modelInfo) {
                if (! in_array($modelInfo->id, $ordered, true) && ! $this->isModelUnhealthy($modelInfo->id)) {
                    $ordered[] = $modelInfo->id;
                }
            }
        }

        return $ordered;
    }

    /**
     * Gọi trực tiếp một model Gemini cụ thể và chuẩn hóa kết quả hoặc phân loại lỗi kèm mã HTTP chính xác.
     *
     * @param  array<string, mixed>|null  $jsonSchema
     * @param  array{max_output_tokens?: ?int, temperature?: ?float}  $options
     * @return array{
     *     ok: bool,
     *     text?: string,
     *     json?: ?array<string, mixed>,
     *     prompt_tokens?: ?int,
     *     completion_tokens?: ?int,
     *     total_tokens?: ?int,
     *     category?: AiFailureCategory,
     *     http_status?: ?int,
     *     provider_status?: ?string
     * }
     */
    private function callModel(
        string $apiKey,
        string $modelId,
        AiTaskType $task,
        string $prompt,
        ?array $jsonSchema,
        array $options,
    ): array {
        $baseUrl = rtrim((string) config('ai.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $timeout = (int) config('ai.gemini.timeout_seconds', 20);
        $maxTokens = (int) ($options['max_output_tokens'] ?? config('ai.gemini.max_output_tokens', 1024));
        $requireJson = $task->requiresStructuredJson() || $jsonSchema !== null;

        $generationConfig = [
            'maxOutputTokens' => $maxTokens,
            'temperature' => (float) ($options['temperature'] ?? 0.3),
        ];

        if ($requireJson) {
            $generationConfig['responseMimeType'] = 'application/json';
            if ($jsonSchema !== null) {
                $generationConfig['responseSchema'] = $jsonSchema;
            }
        }

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                    ],
                ],
            ],
            'generationConfig' => $generationConfig,
        ];

        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->acceptJson()
                ->post("{$baseUrl}/models/{$modelId}:generateContent", $payload);
        } catch (ConnectionException) {
            return [
                'ok' => false,
                'category' => AiFailureCategory::Timeout,
                'http_status' => null,
                'provider_status' => 'CONNECTION_TIMEOUT',
            ];
        }

        if (! $response->successful()) {
            $errorPayload = $response->json();

            return [
                'ok' => false,
                'category' => $this->classifier->classify($response->status(), is_array($errorPayload) ? $errorPayload : null),
                'http_status' => $response->status(),
                'provider_status' => is_array($errorPayload) ? (string) data_get($errorPayload, 'error.status', '') ?: null : null,
            ];
        }

        $data = $response->json();
        $text = (string) data_get($data, 'candidates.0.content.parts.0.text', '');
        $decodedJson = null;

        if ($requireJson) {
            $parsed = json_decode(trim($text), true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($parsed)) {
                return [
                    'ok' => false,
                    'category' => AiFailureCategory::UnsupportedCapability,
                    'http_status' => $response->status(),
                    'provider_status' => 'INVALID_JSON_OUTPUT',
                ];
            }
            $decodedJson = $parsed;
        }

        return [
            'ok' => true,
            'text' => $text,
            'json' => $decodedJson,
            'prompt_tokens' => is_numeric(data_get($data, 'usageMetadata.promptTokenCount'))
                ? (int) data_get($data, 'usageMetadata.promptTokenCount')
                : null,
            'completion_tokens' => is_numeric(data_get($data, 'usageMetadata.candidatesTokenCount'))
                ? (int) data_get($data, 'usageMetadata.candidatesTokenCount')
                : null,
            'total_tokens' => is_numeric(data_get($data, 'usageMetadata.totalTokenCount'))
                ? (int) data_get($data, 'usageMetadata.totalTokenCount')
                : null,
        ];
    }

    /**
     * Đánh dấu tạm thời một model không khỏe để tránh lặp lại lỗi tức thì trong các yêu cầu kế tiếp.
     */
    private function markModelUnhealthy(string $modelId): void
    {
        $ttl = (int) config('ai.gemini.health_cooldown_seconds', 300);
        Cache::put($this->healthCacheKey($modelId), true, $ttl);
    }

    /**
     * Kiểm tra model có đang trong thời gian tạm nghỉ do lỗi trước đó hay không.
     */
    private function isModelUnhealthy(string $modelId): bool
    {
        return (bool) Cache::get($this->healthCacheKey($modelId), false);
    }

    private function healthCacheKey(string $modelId): string
    {
        return 'ai:gemini:unhealthy:'.$modelId;
    }

    /**
     * Tạm dừng theo mili-giây cho cơ chế exponential backoff.
     */
    private function sleepMs(int $milliseconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($milliseconds);

            return;
        }

        usleep($milliseconds * 1000);
    }

    /**
     * Ghi nhận siêu dữ liệu vận hành an toàn khi yêu cầu AI thành công (không ghi khóa API hay nội dung nhạy cảm).
     */
    private function logSafeTelemetry(AiGenerationResult $result, ?AiFailureCategory $failureCategory): void
    {
        Log::info('ai_generation_completed', [
            'task_type' => $result->taskType->value,
            'requested_model' => $result->requestedModel,
            'actual_model' => $result->actualModel,
            'fallback_occurred' => $result->fallbackOccurred,
            'fallback_count' => $result->fallbackCount,
            'attempts' => $result->attempts,
            'failure_category' => $failureCategory?->value,
            'duration_ms' => $result->durationMs,
            'prompt_tokens' => $result->promptTokens,
            'completion_tokens' => $result->completionTokens,
            'total_tokens' => $result->totalTokens,
        ]);
    }

    /**
     * Ghi nhận siêu dữ liệu vận hành an toàn khi yêu cầu AI thất bại.
     */
    private function logSafeFailure(
        AiTaskType $task,
        string $requestedModel,
        string $actualModel,
        bool $fallbackOccurred,
        AiFailureCategory $category,
        ?int $httpStatus,
        int $durationMs,
    ): void {
        Log::warning('ai_generation_failed', [
            'task_type' => $task->value,
            'requested_model' => $requestedModel,
            'actual_model' => $actualModel,
            'fallback_occurred' => $fallbackOccurred,
            'failure_category' => $category->value,
            'http_status' => $httpStatus,
            'duration_ms' => $durationMs,
        ]);
    }
}
