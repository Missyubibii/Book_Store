<?php

declare(strict_types=1);

namespace Tests\Feature\AI;

use App\Enums\AiFailureCategory;
use App\Enums\AiTaskType;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelRouter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kiểm thử toàn diện cho khám phá model Gemini động, ưu tiên theo tác vụ/chi phí và cơ chế fallback tự động.
 *
 * Bảo đảm 100% sử dụng phản hồi HTTP giả lập (`Http::fake`), tuyệt đối không tiêu thụ quota Gemini thật.
 */
class GeminiModelDiscoveryAndFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        config([
            'ai.gemini.api_key' => 'test-secret-gemini-key-9999',
            'ai.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'ai.gemini.selection_mode' => 'auto',
            'ai.gemini.preferred_model' => 'gemini-2.5-flash',
            'ai.gemini.fallback_models' => ['gemini-2.5-flash-lite', 'gemini-2.5-pro'],
            'ai.gemini.cost_priority' => 'balanced',
            'ai.gemini.max_retries' => 2,
            'ai.gemini.retry_backoff_ms' => 10,
            'ai.gemini.max_fallbacks' => 3,
            'ai.gemini.discovery_cache_ttl' => 600,
            'ai.gemini.health_cooldown_seconds' => 300,
        ]);
    }

    /**
     * Danh sách phản hồi giả lập chuẩn từ endpoint chính thức GET /models.
     *
     * @return array<string, mixed>
     */
    private function fakeModelsPayload(): array
    {
        return [
            'models' => [
                [
                    'name' => 'models/gemini-2.5-flash-lite',
                    'displayName' => 'Gemini 2.5 Flash-Lite',
                    'supportedGenerationMethods' => ['generateContent', 'countTokens'],
                    'inputTokenLimit' => 1000000,
                    'outputTokenLimit' => 8192,
                ],
                [
                    'name' => 'models/gemini-2.5-flash',
                    'displayName' => 'Gemini 2.5 Flash',
                    'supportedGenerationMethods' => ['generateContent', 'countTokens'],
                    'inputTokenLimit' => 1000000,
                    'outputTokenLimit' => 8192,
                ],
                [
                    'name' => 'models/gemini-2.5-pro',
                    'displayName' => 'Gemini 2.5 Pro',
                    'supportedGenerationMethods' => ['generateContent', 'countTokens'],
                    'inputTokenLimit' => 2000000,
                    'outputTokenLimit' => 8192,
                ],
                [
                    'name' => 'models/text-embedding-004',
                    'displayName' => 'Text Embedding 004',
                    'supportedGenerationMethods' => ['embedContent'],
                    'inputTokenLimit' => 2048,
                    'outputTokenLimit' => 0,
                ],
            ],
        ];
    }

    /**
     * Phản hồi thành công giả lập cho `generateContent`.
     *
     * @return array<string, mixed>
     */
    private function fakeSuccessGeneration(string $text = '{"summary":"Tóm tắt mẫu"}'): array
    {
        return [
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['text' => $text],
                        ],
                    ],
                ],
            ],
            'usageMetadata' => [
                'promptTokenCount' => 42,
                'candidatesTokenCount' => 18,
                'totalTokenCount' => 60,
            ],
        ];
    }

    public function test_preferred_model_succeeds_without_fallback_and_reports_usage(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        /** @var GeminiModelRouter $router */
        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});

        $result = $router->generate(AiTaskType::CatalogEnrichment, 'Gợi ý tóm tắt cho cuốn sách Mắt Biếc');

        $this->assertSame('gemini-2.5-flash', $result->requestedModel);
        $this->assertSame('gemini-2.5-flash', $result->actualModel);
        $this->assertFalse($result->fallbackOccurred);
        $this->assertSame(0, $result->fallbackCount);
        $this->assertSame(['summary' => 'Tóm tắt mẫu'], $result->json);
        $this->assertSame(60, $result->totalTokens);
    }

    public function test_auto_mode_prioritizes_cost_effective_model_for_task_and_falls_back_when_needed(): void
    {
        config([
            'ai.gemini.preferred_model' => null,
            'ai.gemini.fallback_models' => [],
            'ai.gemini.cost_priority' => 'economy',
        ]);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            // Model tiết kiệm nhất (flash-lite) được chọn trước cho tác vụ làm giàu danh mục
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::CatalogEnrichment, 'Chuẩn hóa mô tả sách');

        $this->assertSame('gemini-2.5-flash-lite', $result->requestedModel);
        $this->assertSame('gemini-2.5-flash-lite', $result->actualModel);
        $this->assertFalse($result->fallbackOccurred);
    }

    public function test_preferred_model_unavailable_triggers_fallback_to_next_compatible_model(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['status' => 'NOT_FOUND', 'message' => 'Model is not found for API version v1beta'],
            ], 404),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::CatalogEnrichment, 'Phân loại sách');

        $this->assertSame('gemini-2.5-flash', $result->requestedModel);
        $this->assertSame('gemini-2.5-flash-lite', $result->actualModel);
        $this->assertTrue($result->fallbackOccurred);
        $this->assertSame(1, $result->fallbackCount);
    }

    public function test_preferred_model_lacking_required_capability_is_skipped_or_falls_back(): void
    {
        // Trường hợp 1: Preferred là model embedding (không hỗ trợ generateContent) -> bị lọc bỏ ngay khi lập ứng viên
        config(['ai.gemini.preferred_model' => 'text-embedding-004']);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::BookRecommendation, 'Gợi ý sách tương tự');

        $this->assertSame('gemini-2.5-flash-lite', $result->actualModel);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'text-embedding-004:generateContent'));
    }

    public function test_first_fallback_fails_and_second_fallback_succeeds(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['status' => 'NOT_FOUND', 'message' => 'Model deprecated'],
            ], 404),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response([
                'error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'JSON mode is not enabled for this model'],
            ], 400),
            '*/models/gemini-2.5-pro:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::BookRecommendation, 'Gợi ý sách cho độc giả');

        $this->assertSame('gemini-2.5-flash', $result->requestedModel);
        $this->assertSame('gemini-2.5-pro', $result->actualModel);
        $this->assertTrue($result->fallbackOccurred);
        $this->assertSame(2, $result->fallbackCount);
        $this->assertSame(['gemini-2.5-flash', 'gemini-2.5-flash-lite', 'gemini-2.5-pro'], $result->attemptedModels);
    }

    public function test_invalid_api_key_stops_immediately_without_fallback(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => [
                    'status' => 'UNAUTHENTICATED',
                    'message' => 'API key not valid. Please pass a valid API key.',
                    'details' => [['reason' => 'API_KEY_INVALID']],
                ],
            ], 401),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});

        try {
            $router->generate(AiTaskType::CatalogEnrichment, 'Test');
            $this->fail('Kỳ vọng ném ngoại lệ AiProviderException với lỗi InvalidCredentials.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiFailureCategory::InvalidCredentials, $exception->category);
            $this->assertSame(['gemini-2.5-flash'], $exception->attemptedModels);
            $this->assertStringNotContainsString('test-secret-gemini-key-9999', $exception->getMessage());
        }

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'gemini-2.5-flash-lite:generateContent'));
    }

    public function test_account_wide_quota_exhaustion_stops_immediately_without_fallback(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => [
                    'status' => 'RESOURCE_EXHAUSTED',
                    'message' => 'You exceeded your current quota, please check your plan and billing details.',
                ],
            ], 429),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});

        try {
            $router->generate(AiTaskType::CatalogEnrichment, 'Test');
            $this->fail('Kỳ vọng dừng ngay khi hết quota toàn tài khoản.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiFailureCategory::AccountQuotaExhausted, $exception->category);
            $this->assertSame(['gemini-2.5-flash'], $exception->attemptedModels);
        }

        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'gemini-2.5-flash-lite:generateContent'));
    }

    public function test_temporary_429_uses_bounded_retries_then_succeeds_or_falls_back(): void
    {
        $sleptMs = [];

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::sequence()
                ->push(['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Rate limit exceeded temporarily']], 429)
                ->push(['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Rate limit exceeded temporarily']], 429)
                ->push($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (int $ms) use (&$sleptMs): void {
            $sleptMs[] = $ms;
        });

        $result = $router->generate(AiTaskType::QuickSummary, 'Tóm tắt ngắn');

        $this->assertSame('gemini-2.5-flash', $result->actualModel);
        $this->assertFalse($result->fallbackOccurred);
        $this->assertSame(3, $result->attempts);
        $this->assertSame([10, 20], $sleptMs);
    }

    public function test_temporary_5xx_triggers_bounded_retries_and_fallback(): void
    {
        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'Service temporarily unavailable'],
            ], 503),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::CatalogEnrichment, 'Làm giàu dữ liệu');

        $this->assertSame('gemini-2.5-flash', $result->requestedModel);
        $this->assertSame('gemini-2.5-flash-lite', $result->actualModel);
        $this->assertTrue($result->fallbackOccurred);
        // 3 lần thử cho model chính (1 + 2 retry) + 1 lần thành công trên fallback
        $this->assertSame(4, $result->attempts);
    }

    public function test_all_compatible_models_fail_safely_without_infinite_loops(): void
    {
        config(['ai.gemini.max_retries' => 0, 'ai.gemini.max_fallbacks' => 2]);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/*:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'Internal error'],
            ], 500),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});

        try {
            $router->generate(AiTaskType::CatalogEnrichment, 'Test');
            $this->fail('Kỳ vọng ném ngoại lệ khi mọi model đều lỗi.');
        } catch (AiProviderException $exception) {
            $this->assertSame(AiFailureCategory::TransientServerError, $exception->category);
            // Tối đa 1 model chính + 2 fallback = 3 model, tuyệt đối không lặp vô hạn
            $this->assertCount(3, $exception->attemptedModels);
            $this->assertStringContainsString('Tất cả các model Gemini tương thích', $exception->getMessage());
        }
    }

    public function test_setup_ai_wizard_discovers_models_saves_isolated_env_and_never_exposes_api_key(): void
    {
        $tempEnv = storage_path('framework/testing/setup_ai_test.env');
        @mkdir(dirname($tempEnv), 0755, true);
        file_put_contents($tempEnv, "APP_NAME=Book_Store\n");

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
        ]);

        try {
            $this->artisan('bookstore:setup-ai', ['--env-file' => $tempEnv])
                ->expectsQuestion('Nhập khóa API Gemini (để trống nếu muốn giữ khóa hiện tại)', 'secret-wizard-api-key-12345')
                ->expectsChoice(
                    'Chọn chế độ điều phối model',
                    'auto',
                    [
                        'auto' => 'Tự động (Ưu tiên model phù hợp tác vụ & chi phí, tự chuyển dự phòng khi cần)',
                        'manual' => 'Thủ công (Chỉ sử dụng đúng model ưu tiên và danh sách dự phòng đã chọn)',
                    ],
                )
                ->expectsChoice(
                    'Chọn chính sách ưu tiên chi phí',
                    'economy',
                    [
                        'economy' => 'Tiết kiệm chi phí tối đa (ưu tiên model nhẹ/giá thấp trước)',
                        'balanced' => 'Cân bằng theo tác vụ & chi phí (khuyến nghị)',
                        'quality' => 'Ưu tiên chất lượng phân tích cao nhất',
                    ],
                )
                ->expectsChoice(
                    'Chọn model ưu tiên chính từ danh sách đã khám phá',
                    'gemini-2.5-flash-lite',
                    ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'],
                )
                ->expectsQuestion(
                    'Nhập danh sách model dự phòng theo thứ tự ưu tiên (cách nhau bằng dấu phẩy, để trống nếu không chọn thêm)',
                    'gemini-2.5-flash,gemini-2.5-pro',
                )
                ->expectsConfirmation(
                    'Bạn có muốn gửi yêu cầu kiểm tra tối giản qua bộ định tuyến (kèm fallback tự động) để xác nhận năng lực JSON không?',
                    'no',
                )
                ->expectsOutputToContain('gemini-2.5-flash-lite')
                ->expectsOutputToContain('text-embedding-004')
                ->expectsOutputToContain('Cấu hình AI đã được lưu nhưng chưa xác minh được kết nối.')
                ->doesntExpectOutputToContain('secret-wizard-api-key-12345')
                ->assertSuccessful();

            $savedEnv = (string) file_get_contents($tempEnv);
            $this->assertStringContainsString('GEMINI_SELECTION_MODE=auto', $savedEnv);
            $this->assertStringContainsString('GEMINI_COST_PRIORITY=economy', $savedEnv);
            $this->assertStringContainsString('GEMINI_PREFERRED_MODEL=gemini-2.5-flash-lite', $savedEnv);
            $this->assertStringContainsString('GEMINI_FALLBACK_MODELS=gemini-2.5-flash,gemini-2.5-pro', $savedEnv);
        } finally {
            @unlink($tempEnv);
            @unlink($tempEnv.'.backup');
        }
    }

    public function test_setup_ai_wizard_validates_fallback_through_shared_router_and_reports_working_model(): void
    {
        $tempEnv = storage_path('framework/testing/setup_ai_fallback_test.env');
        @mkdir(dirname($tempEnv), 0755, true);
        file_put_contents($tempEnv, "APP_NAME=Book_Store\n");

        config(['ai.gemini.max_retries' => 0]);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'High demand'],
            ], 503),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration('{"status":"ok"}'), 200),
        ]);

        try {
            $this->artisan('bookstore:setup-ai', ['--env-file' => $tempEnv])
                ->expectsQuestion('Nhập khóa API Gemini (để trống nếu muốn giữ khóa hiện tại)', 'secret-fallback-key-8888')
                ->expectsChoice(
                    'Chọn chế độ điều phối model',
                    'auto',
                    [
                        'auto' => 'Tự động (Ưu tiên model phù hợp tác vụ & chi phí, tự chuyển dự phòng khi cần)',
                        'manual' => 'Thủ công (Chỉ sử dụng đúng model ưu tiên và danh sách dự phòng đã chọn)',
                    ],
                )
                ->expectsChoice(
                    'Chọn chính sách ưu tiên chi phí',
                    'balanced',
                    [
                        'economy' => 'Tiết kiệm chi phí tối đa (ưu tiên model nhẹ/giá thấp trước)',
                        'balanced' => 'Cân bằng theo tác vụ & chi phí (khuyến nghị)',
                        'quality' => 'Ưu tiên chất lượng phân tích cao nhất',
                    ],
                )
                ->expectsChoice(
                    'Chọn model ưu tiên chính từ danh sách đã khám phá',
                    'gemini-2.5-flash',
                    ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'],
                )
                ->expectsQuestion(
                    'Nhập danh sách model dự phòng theo thứ tự ưu tiên (cách nhau bằng dấu phẩy, để trống nếu không chọn thêm)',
                    'gemini-2.5-flash-lite,gemini-2.5-pro',
                )
                ->expectsConfirmation(
                    'Bạn có muốn gửi yêu cầu kiểm tra tối giản qua bộ định tuyến (kèm fallback tự động) để xác nhận năng lực JSON không?',
                    'yes',
                )
                ->expectsOutputToContain('Cấu hình AI đã được lưu và xác minh thành công')
                ->expectsOutputToContain('Model yêu cầu ban đầu')
                ->expectsOutputToContain('Model hoạt động thực tế')
                ->expectsOutputToContain('Có (chuyển 1 lần)')
                ->expectsOutputToContain('Hợp lệ')
                ->doesntExpectOutputToContain('secret-fallback-key-8888')
                ->assertSuccessful();

            $savedEnv = (string) file_get_contents($tempEnv);
            $this->assertStringContainsString('GEMINI_PREFERRED_MODEL=gemini-2.5-flash', $savedEnv);
            $this->assertStringContainsString('GEMINI_FALLBACK_MODELS=gemini-2.5-flash-lite,gemini-2.5-pro', $savedEnv);
        } finally {
            @unlink($tempEnv);
            @unlink($tempEnv.'.backup');
        }
    }

    public function test_setup_ai_wizard_reports_unverified_when_all_models_fail(): void
    {
        $tempEnv = storage_path('framework/testing/setup_ai_allfail_test.env');
        @mkdir(dirname($tempEnv), 0755, true);
        file_put_contents($tempEnv, "APP_NAME=Book_Store\n");

        config(['ai.gemini.max_retries' => 0]);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/*:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'Service overloaded'],
            ], 503),
        ]);

        try {
            $this->artisan('bookstore:setup-ai', ['--env-file' => $tempEnv])
                ->expectsQuestion('Nhập khóa API Gemini (để trống nếu muốn giữ khóa hiện tại)', 'secret-fail-key-7777')
                ->expectsChoice(
                    'Chọn chế độ điều phối model',
                    'manual',
                    [
                        'auto' => 'Tự động (Ưu tiên model phù hợp tác vụ & chi phí, tự chuyển dự phòng khi cần)',
                        'manual' => 'Thủ công (Chỉ sử dụng đúng model ưu tiên và danh sách dự phòng đã chọn)',
                    ],
                )
                ->expectsChoice(
                    'Chọn chính sách ưu tiên chi phí',
                    'balanced',
                    [
                        'economy' => 'Tiết kiệm chi phí tối đa (ưu tiên model nhẹ/giá thấp trước)',
                        'balanced' => 'Cân bằng theo tác vụ & chi phí (khuyến nghị)',
                        'quality' => 'Ưu tiên chất lượng phân tích cao nhất',
                    ],
                )
                ->expectsChoice(
                    'Chọn model ưu tiên chính từ danh sách đã khám phá',
                    'gemini-2.5-flash',
                    ['gemini-2.5-flash-lite', 'gemini-2.5-flash', 'gemini-2.5-pro'],
                )
                ->expectsQuestion(
                    'Nhập danh sách model dự phòng theo thứ tự ưu tiên (cách nhau bằng dấu phẩy, để trống nếu không chọn thêm)',
                    'gemini-2.5-flash-lite',
                )
                ->expectsConfirmation(
                    'Bạn có muốn gửi yêu cầu kiểm tra tối giản qua bộ định tuyến (kèm fallback tự động) để xác nhận năng lực JSON không?',
                    'yes',
                )
                ->expectsOutputToContain('Cấu hình AI đã được lưu nhưng chưa xác minh được kết nối.')
                ->expectsOutputToContain('503')
                ->doesntExpectOutputToContain('xác minh thành công')
                ->doesntExpectOutputToContain('secret-fail-key-7777')
                ->assertSuccessful();
        } finally {
            @unlink($tempEnv);
            @unlink($tempEnv.'.backup');
        }
    }

    public function test_incompatible_tts_image_and_undiscovered_models_are_rejected_as_fallbacks(): void
    {
        $payload = $this->fakeModelsPayload();
        $payload['models'][] = [
            'name' => 'models/gemini-3.8-flash-tts',
            'displayName' => 'Gemini 3.8 Flash TTS',
            'supportedGenerationMethods' => ['generateContent'],
        ];
        $payload['models'][] = [
            'name' => 'models/gemini-3.1-flash-image',
            'displayName' => 'Gemini 3.1 Flash Image',
            'supportedGenerationMethods' => ['generateContent'],
        ];
        $payload['models'][] = [
            'name' => 'models/lyria-3.5',
            'displayName' => 'Lyria 3.5',
            'supportedGenerationMethods' => ['generateContent'],
        ];

        config([
            'ai.gemini.selection_mode' => 'manual',
            'ai.gemini.preferred_model' => 'non-existent-model-xyz',
            'ai.gemini.fallback_models' => ['gemini-3.8-flash-tts', 'gemini-3.1-flash-image', 'lyria-3.5', 'gemini-2.5-flash-lite'],
        ]);

        Http::fake([
            '*/models' => Http::response($payload, 200),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration(), 200),
        ]);

        $router = app(GeminiModelRouter::class)->useSleeper(static function (): void {});
        $result = $router->generate(AiTaskType::CatalogEnrichment, 'Chuẩn hóa danh mục');

        $this->assertSame('gemini-2.5-flash-lite', $result->actualModel);
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'non-existent-model-xyz'));
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'gemini-3.8-flash-tts'));
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'gemini-3.1-flash-image'));
        Http::assertNotSent(static fn ($req): bool => str_contains($req->url(), 'lyria-3.5'));
    }

    public function test_http_status_classification_distinguishes_500_502_503_504_429_401_403_404(): void
    {
        $classifier = app(\App\Services\AI\GeminiErrorClassifier::class);

        $this->assertSame(AiFailureCategory::InvalidCredentials, $classifier->classify(401, ['error' => ['status' => 'UNAUTHENTICATED']]));
        $this->assertSame(AiFailureCategory::SecurityBlocked, $classifier->classify(403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'IP blocked']]));
        $this->assertSame(AiFailureCategory::ModelAccessDenied, $classifier->classify(403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'Model access not enabled']]));
        $this->assertSame(AiFailureCategory::ModelUnavailable, $classifier->classify(404, ['error' => ['status' => 'NOT_FOUND']]));
        $this->assertSame(AiFailureCategory::RateLimited, $classifier->classify(429, ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Rate limit']]));
        $this->assertSame(AiFailureCategory::TransientServerError, $classifier->classify(500, ['error' => ['status' => 'INTERNAL']]));
        $this->assertSame(AiFailureCategory::TransientServerError, $classifier->classify(502, null));
        $this->assertSame(AiFailureCategory::TransientServerError, $classifier->classify(503, ['error' => ['status' => 'UNAVAILABLE']]));
        $this->assertSame(AiFailureCategory::Timeout, $classifier->classify(504, ['error' => ['status' => 'DEADLINE_EXCEEDED']]));

        $this->assertStringContainsString('HTTP 503 (UNAVAILABLE)', $classifier->describeHttpStatus(503, AiFailureCategory::TransientServerError, 'UNAVAILABLE'));
        $this->assertStringContainsString('HTTP 504 (DEADLINE_EXCEEDED)', $classifier->describeHttpStatus(504, AiFailureCategory::Timeout, 'DEADLINE_EXCEEDED'));
    }

    public function test_ai_doctor_command_verifies_discovery_and_fallback(): void
    {
        config(['ai.gemini.max_retries' => 0]);

        Http::fake([
            '*/models' => Http::response($this->fakeModelsPayload(), 200),
            '*/models/gemini-2.5-flash:generateContent' => Http::response([
                'error' => ['status' => 'UNAVAILABLE', 'message' => 'Overloaded'],
            ], 503),
            '*/models/gemini-2.5-flash-lite:generateContent' => Http::response($this->fakeSuccessGeneration('{"status":"ok"}'), 200),
        ]);

        $this->artisan('bookstore:ai:doctor')
            ->expectsOutputToContain('Xác minh thành công')
            ->expectsOutputToContain('gemini-2.5-flash-lite')
            ->expectsOutputToContain('Có (chuyển 1 lần)')
            ->doesntExpectOutputToContain('test-secret-gemini-key-9999')
            ->assertSuccessful();
    }

    public function test_ai_doctor_command_fails_safely_on_invalid_credentials(): void
    {
        Http::fake([
            '*/models' => Http::response([
                'error' => ['status' => 'UNAUTHENTICATED', 'message' => 'API key not valid'],
            ], 401),
        ]);

        $this->artisan('bookstore:ai:doctor')
            ->expectsOutputToContain('Khám phá model thất bại')
            ->doesntExpectOutputToContain('test-secret-gemini-key-9999')
            ->assertFailed();
    }
}
