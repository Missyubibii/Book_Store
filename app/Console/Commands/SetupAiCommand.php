<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\AiTaskType;
use App\Services\AI\Data\GeminiModelInfo;
use App\Services\AI\Exceptions\AiProviderException;
use App\Services\AI\GeminiModelDiscoveryService;
use App\Services\AI\GeminiModelRouter;
use Illuminate\Console\Command;

/**
 * Trình thuật sĩ CLI tương tác thiết lập Bộ công cụ AI Book_Store (`php artisan bookstore:setup-ai`).
 *
 * Luồng xử lý:
 * Quản trị viên chạy CLI -> Nhập khóa API Gemini (ẩn ký tự) -> Khám phá động danh sách model từ Gemini API
 * -> Lọc chặt model không tương thích (TTS, ảnh, embedding...) -> Chọn chế độ ưu tiên theo tác vụ/chi phí,
 * model ưu tiên chính & danh sách dự phòng -> Xác minh năng lực JSON thực tế thông qua `GeminiModelRouter` dùng chung
 * (tự thử lại có giới hạn và kiểm tra model dự phòng nếu model chính lỗi tạm thời)
 * -> Ghi an toàn vào `.env` (sao lưu `.env.backup`), báo cáo trung thực trạng thái xác minh (không bao giờ in khóa API).
 */
class SetupAiCommand extends Command
{
    protected $signature = 'bookstore:setup-ai
                            {--env-file= : Đường dẫn tệp môi trường tùy chọn (chỉ phục vụ kiểm thử cô lập)}';

    protected $description = 'Khám phá động model Gemini khả dụng, cấu hình ưu tiên theo tác vụ/chi phí và xác minh fallback qua bộ định tuyến dùng chung.';

    public function handle(GeminiModelDiscoveryService $discovery, GeminiModelRouter $router): int
    {
        if (! $this->laravel->runningInConsole()) {
            $this->error('Lệnh này chỉ được phép thực thi trong môi trường dòng lệnh (CLI).');

            return self::FAILURE;
        }

        $envPathOption = $this->option('env-file');
        $envPath = is_string($envPathOption) && trim($envPathOption) !== ''
            ? trim($envPathOption)
            : base_path('.env');

        $this->line('======================================================================');
        $this->info('  TRÌNH THIẾT LẬP BỘ CÔNG CỤ AI GEMINI — BOOK_STORE');
        $this->line('======================================================================');
        $this->line('Hệ thống sẽ tự động khám phá các model khả dụng theo khóa API của bạn,');
        $this->line('ưu tiên model phù hợp tác vụ & chi phí, và xác minh tự động chuyển dự phòng.');
        $this->newLine();

        $existingKey = trim((string) config('ai.gemini.api_key', ''));
        $apiKeyInput = $this->secret('Nhập khóa API Gemini (để trống nếu muốn giữ khóa hiện tại)');
        $apiKey = is_string($apiKeyInput) && trim($apiKeyInput) !== ''
            ? trim($apiKeyInput)
            : $existingKey;

        if ($apiKey === '') {
            $this->error('Chưa có khóa API Gemini. Vui lòng tạo khóa tại Google AI Studio và thử lại.');

            return self::FAILURE;
        }

        $this->info('Đang kết nối Gemini Models API để khám phá danh sách model khả dụng...');

        try {
            $allModels = $discovery->discover($apiKey, refresh: true);
        } catch (AiProviderException $exception) {
            $this->error('Không thể khám phá danh sách model: '.$exception->getMessage());
            $this->printTroubleshootingTips();

            return self::FAILURE;
        }

        $compatible = $discovery->rankForTask($allModels, AiTaskType::CatalogEnrichment, 'balanced');
        $incompatible = array_values(array_filter(
            $allModels,
            static fn (GeminiModelInfo $model): bool => ! $model->isCompatible,
        ));

        $this->renderDiscoveredModels($compatible, $incompatible);

        if ($compatible === []) {
            $this->error('Không tìm thấy model nào hỗ trợ sinh văn bản và JSON có cấu trúc cho khóa API này.');
            $this->printTroubleshootingTips();

            return self::FAILURE;
        }

        $selectionChoice = (string) $this->choice(
            'Chọn chế độ điều phối model',
            [
                'auto' => 'Tự động (Ưu tiên model phù hợp tác vụ & chi phí, tự chuyển dự phòng khi cần)',
                'manual' => 'Thủ công (Chỉ sử dụng đúng model ưu tiên và danh sách dự phòng đã chọn)',
            ],
            'auto',
        );
        $selectionMode = $selectionChoice === 'manual' ? 'manual' : 'auto';

        $costChoice = (string) $this->choice(
            'Chọn chính sách ưu tiên chi phí',
            [
                'economy' => 'Tiết kiệm chi phí tối đa (ưu tiên model nhẹ/giá thấp trước)',
                'balanced' => 'Cân bằng theo tác vụ & chi phí (khuyến nghị)',
                'quality' => 'Ưu tiên chất lượng phân tích cao nhất',
            ],
            'balanced',
        );
        $costPriority = in_array($costChoice, ['economy', 'balanced', 'quality'], true) ? $costChoice : 'balanced';

        $rankedForPreference = $discovery->rankForTask($allModels, AiTaskType::CatalogEnrichment, $costPriority);
        $compatibleIds = array_map(static fn (GeminiModelInfo $m): string => $m->id, $rankedForPreference);

        $preferredModel = (string) $this->choice(
            'Chọn model ưu tiên chính từ danh sách đã khám phá',
            $compatibleIds,
            $compatibleIds[0],
        );

        $remainingIds = array_values(array_filter(
            $compatibleIds,
            static fn (string $id): bool => $id !== $preferredModel,
        ));

        $fallbackModels = [];
        if ($remainingIds !== []) {
            $defaultFallbacks = implode(',', array_slice($remainingIds, 0, 3));
            $fallbackInput = (string) $this->ask(
                'Nhập danh sách model dự phòng theo thứ tự ưu tiên (cách nhau bằng dấu phẩy, để trống nếu không chọn thêm)',
                $defaultFallbacks,
            );

            foreach (explode(',', $fallbackInput) as $candidate) {
                $normalized = $discovery->normalizeModelId($candidate);
                if (
                    $normalized !== ''
                    && $normalized !== $preferredModel
                    && in_array($normalized, $compatibleIds, true)
                    && ! in_array($normalized, $fallbackModels, true)
                ) {
                    $fallbackModels[] = $normalized;
                }
            }
        }

        // Xác minh khả năng sinh JSON có cấu trúc qua GeminiModelRouter dùng chung (bao gồm cả fallback)
        $this->newLine();
        $this->warn('Lưu ý: Kiểm tra sinh nội dung thực tế có thể tiêu thụ một phần nhỏ hạn mức (quota) của khóa API.');

        $verified = false;
        $verificationRan = false;
        $requestedModelReport = $preferredModel;
        $actualWorkingModel = 'Chưa xác minh';
        $fallbackOccurredText = 'Chưa kiểm tra';
        $jsonValidationText = 'Chưa chạy kiểm tra trực tiếp';

        if ($this->confirm('Bạn có muốn gửi yêu cầu kiểm tra tối giản qua bộ định tuyến (kèm fallback tự động) để xác nhận năng lực JSON không?', true)) {
            $verificationRan = true;
            $this->info('Đang kiểm tra năng lực sinh JSON có cấu trúc qua GeminiModelRouter...');

            try {
                $result = $router->generate(
                    task: AiTaskType::CatalogEnrichment,
                    prompt: 'Trả về JSON tối giản đúng cấu trúc: {"status":"ok"}',
                    jsonSchema: null,
                    options: [
                        'api_key' => $apiKey,
                        'selection_mode' => $selectionMode,
                        'preferred_model' => $preferredModel,
                        'fallback_models' => $fallbackModels,
                        'cost_priority' => $costPriority,
                        'max_output_tokens' => 64,
                        'temperature' => 0.0,
                    ],
                );

                $verified = true;
                $requestedModelReport = $result->requestedModel;
                $actualWorkingModel = $result->actualModel;
                $fallbackOccurredText = $result->fallbackOccurred
                    ? "Có (chuyển {$result->fallbackCount} lần)"
                    : 'Không (model ưu tiên thành công ngay)';
                $jsonValidationText = "Hợp lệ ({$result->durationMs} ms)";
            } catch (AiProviderException $exception) {
                $verified = false;
                $requestedModelReport = $exception->requestedModel ?? $preferredModel;
                $actualWorkingModel = 'Không có model nào vượt qua kiểm tra';
                $fallbackOccurredText = count($exception->attemptedModels) > 1
                    ? 'Có (đã thử '.count($exception->attemptedModels).' model nhưng đều thất bại)'
                    : 'Không';
                $jsonValidationText = 'Thất bại — '.$exception->getMessage();

                if ($exception->attemptFailures !== []) {
                    $this->newLine();
                    $this->warn('Chi tiết lỗi theo từng model đã thử:');
                    $this->table(
                        ['Model', 'Mã HTTP', 'Trạng thái provider', 'Phân loại lỗi'],
                        array_map(static fn (array $row): array => [
                            $row['model'],
                            $row['http_status'] !== null ? (string) $row['http_status'] : 'Timeout/Network',
                            $row['provider_status'] ?? '—',
                            $row['detail'],
                        ], $exception->attemptFailures),
                    );
                }

                $this->printTroubleshootingTips();
            }
        }

        // Lưu cấu hình an toàn vào tệp môi trường (sao lưu trước khi ghi, không bao giờ in khóa API)
        $this->persistEnvironmentConfig($envPath, [
            'AI_PROVIDER' => 'gemini',
            'GEMINI_API_KEY' => $apiKey,
            'GEMINI_SELECTION_MODE' => $selectionMode,
            'GEMINI_COST_PRIORITY' => $costPriority,
            'GEMINI_PREFERRED_MODEL' => $preferredModel,
            'GEMINI_FALLBACK_MODELS' => implode(',', $fallbackModels),
        ]);

        $discovery->clearCache($apiKey);

        $this->newLine();
        if ($verificationRan && ! $verified) {
            $this->warn('Cấu hình AI đã được lưu nhưng chưa xác minh được kết nối.');
        } elseif ($verified) {
            $this->info('Cấu hình AI đã được lưu và xác minh thành công (khóa API được ẩn bảo mật).');
        } else {
            $this->warn('Cấu hình AI đã được lưu nhưng chưa xác minh được kết nối.');
        }

        $this->table(
            ['Hạng mục xác minh', 'Kết quả'],
            [
                ['Chế độ điều phối', $selectionMode === 'auto' ? 'Tự động (theo tác vụ & chi phí)' : 'Thủ công'],
                ['Chính sách chi phí', $costPriority],
                ['Model yêu cầu ban đầu', $requestedModelReport],
                ['Model hoạt động thực tế', $actualWorkingModel],
                ['Chuyển đổi dự phòng (Fallback)', $fallbackOccurredText],
                ['Thứ tự model dự phòng đã lưu', $fallbackModels !== [] ? implode(' -> ', $fallbackModels) : 'Tự động chọn từ danh sách khả dụng'],
                ['Kết quả xác minh JSON', $jsonValidationText],
            ],
        );

        return self::SUCCESS;
    }

    /**
     * Hiển thị bảng các model tương thích và không tương thích được khám phá từ Gemini API.
     *
     * @param  list<GeminiModelInfo>  $compatible
     * @param  list<GeminiModelInfo>  $incompatible
     */
    private function renderDiscoveredModels(array $compatible, array $incompatible): void
    {
        $this->newLine();
        $this->info('Các model Gemini tương thích sinh văn bản & JSON ('.count($compatible).'):');

        if ($compatible !== []) {
            $rows = [];
            foreach ($compatible as $model) {
                $capabilities = array_filter([
                    $model->supportsTextGeneration ? 'Sinh văn bản' : null,
                    $model->supportsStructuredJson ? 'JSON có cấu trúc' : null,
                ]);

                $rows[] = [
                    $model->id,
                    $model->displayName,
                    implode(', ', $capabilities),
                    $model->costTierLabel(),
                ];
            }

            $this->table(['Mã model', 'Tên hiển thị', 'Năng lực hỗ trợ', 'Mức chi phí'], $rows);
        }

        if ($incompatible !== []) {
            $this->newLine();
            $this->warn('Các model bị loại trừ khỏi danh mục/fallback ('.count($incompatible).'):');
            $rows = array_map(static fn (GeminiModelInfo $m): array => [
                $m->id,
                $m->incompatibleReason ?? 'Không tương thích với tác vụ biên mục/gợi ý.',
            ], $incompatible);
            $this->table(['Mã model', 'Lý do loại trừ'], $rows);
        }
    }

    /**
     * Hiển thị hướng dẫn khắc phục sự cố an toàn (không bao giờ yêu cầu in hoặc chia sẻ khóa API).
     */
    private function printTroubleshootingTips(): void
    {
        $this->newLine();
        $this->line('Hướng dẫn khắc phục an toàn:');
        $this->line('  1. Nếu gặp HTTP 503 / Timeout, model preview/mới có thể đang quá tải tạm thời từ phía Google; hãy thử lại sau ít phút hoặc chạy `php artisan bookstore:ai:doctor`.');
        $this->line('  2. Nếu gặp HTTP 404 (không còn khả dụng cho khóa mới), hãy chọn model khác từ danh sách khám phá thực tế.');
        $this->line('  3. Nếu gặp HTTP 429 hết quota toàn tài khoản hoặc 401/403, kiểm tra khóa API và hạn mức trên Google AI Studio.');
    }

    /**
     * Cập nhật an toàn các khóa cấu hình trong tệp `.env` (tạo bản sao lưu `.env.backup` nếu tệp đã tồn tại).
     *
     * @param  array<string, string>  $values
     */
    private function persistEnvironmentConfig(string $envPath, array $values): void
    {
        $content = file_exists($envPath) ? (string) file_get_contents($envPath) : '';

        if (file_exists($envPath)) {
            @copy($envPath, $envPath.'.backup');
        }

        foreach ($values as $key => $value) {
            $escaped = str_contains($value, ' ') || str_contains($value, '#')
                ? '"'.addslashes($value).'"'
                : $value;
            $line = "{$key}={$escaped}";

            if (preg_match("/^{$key}=.*/m", $content) === 1) {
                $content = (string) preg_replace("/^{$key}=.*/m", $line, $content, 1);
            } else {
                $content = rtrim($content).($content !== '' ? PHP_EOL : '').$line.PHP_EOL;
            }
        }

        file_put_contents($envPath, $content);
    }
}
