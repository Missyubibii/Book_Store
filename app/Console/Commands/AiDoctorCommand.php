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
 * Lệnh chẩn đoán sức khỏe và khả năng hoạt động thực tế của Bộ công cụ AI Gemini (`php artisan bookstore:ai:doctor`).
 *
 * Luồng xử lý:
 * CLI -> Kiểm tra cấu hình (không lộ API key) -> Khám phá danh sách model thực tế (`GET /models`)
 * -> Đối chiếu `preferred_model` & `fallback_models` với danh sách khám phá + yêu cầu tác vụ
 * -> Chạy yêu cầu kiểm tra JSON tối giản qua `GeminiModelRouter` để xác minh năng lực thực tế & fallback.
 */
class AiDoctorCommand extends Command
{
    protected $signature = 'bookstore:ai:doctor
                            {--no-probe : Chỉ kiểm tra cấu hình và danh sách model, không gửi yêu cầu sinh nội dung (không tốn quota)}';

    protected $description = 'Chẩn đoán khám phá model Gemini, tính tương thích tác vụ, khả năng sinh JSON và cơ chế tự chuyển model dự phòng.';

    public function handle(GeminiModelDiscoveryService $discovery, GeminiModelRouter $router): int
    {
        $this->line('======================================================================');
        $this->info('  CHẨN ĐOÁN BỘ CÔNG CỤ AI GEMINI — BOOK_STORE');
        $this->line('======================================================================');

        $apiKey = trim((string) config('ai.gemini.api_key', ''));
        if ($apiKey === '') {
            $this->error('Chưa cấu hình GEMINI_API_KEY. Hãy chạy `php artisan bookstore:setup-ai`.');

            return self::FAILURE;
        }

        $preferred = config('ai.gemini.preferred_model');
        $fallbacks = (array) config('ai.gemini.fallback_models', []);
        $selectionMode = (string) config('ai.gemini.selection_mode', 'auto');
        $costPriority = (string) config('ai.gemini.cost_priority', 'balanced');

        $this->info('1. Đang khám phá danh sách model từ Gemini Models API...');

        try {
            $discovered = $discovery->discover($apiKey, refresh: true);
        } catch (AiProviderException $exception) {
            $this->error('Khám phá model thất bại: '.$exception->getMessage());

            return self::FAILURE;
        }

        $discoveredById = [];
        foreach ($discovered as $info) {
            $discoveredById[$info->id] = $info;
        }

        $compatible = array_values(array_filter(
            $discovered,
            static fn (GeminiModelInfo $m): bool => $m->supportsTask(AiTaskType::CatalogEnrichment),
        ));
        $incompatibleCount = count($discovered) - count($compatible);

        $this->line("   - Tổng số model phát hiện: ".count($discovered));
        $this->line('   - Tương thích sinh JSON danh mục: '.count($compatible));
        $this->line("   - Bị loại trừ (TTS/ảnh/embedding/chuyên biệt): {$incompatibleCount}");

        // 2. Đối chiếu từng model đã cấu hình với danh sách thực tế
        $this->newLine();
        $this->info('2. Kiểm tra tính hợp lệ của cấu hình hiện tại:');

        $configuredIds = array_values(array_filter(array_merge(
            is_string($preferred) && $preferred !== '' ? [$preferred] : [],
            $fallbacks,
        )));

        $configRows = [];
        foreach ($configuredIds as $idx => $rawId) {
            $normalized = $discovery->normalizeModelId($rawId);
            $meta = $discoveredById[$normalized] ?? null;
            $role = $idx === 0 && is_string($preferred) && $preferred !== '' ? 'Model ưu tiên' : 'Dự phòng';

            if ($meta === null) {
                $status = 'Không tồn tại trong danh sách API';
            } elseif (! $meta->supportsTask(AiTaskType::CatalogEnrichment)) {
                $status = 'Không tương thích: '.($meta->incompatibleReason ?? 'Thiếu năng lực JSON');
            } else {
                $status = 'Hợp lệ ('.$meta->costTierLabel().')';
            }

            $configRows[] = [$role, $normalized, $status];
        }

        if ($configRows !== []) {
            $this->table(['Vai trò', 'Mã model', 'Trạng thái đối chiếu'], $configRows);
        } else {
            $this->line("   - Chưa cố định model thủ công; đang dùng chế độ {$selectionMode} (ưu tiên chi phí: {$costPriority}).");
        }

        if ((bool) $this->option('no-probe')) {
            $this->info('Đã bỏ qua bước gửi yêu cầu sinh nội dung (--no-probe).');

            return self::SUCCESS;
        }

        // 3. Kiểm tra sinh JSON thực tế & cơ chế fallback qua GeminiModelRouter
        $this->newLine();
        $this->info('3. Đang kiểm tra sinh JSON có cấu trúc và cơ chế fallback qua GeminiModelRouter...');

        try {
            $result = $router->generate(
                task: AiTaskType::CatalogEnrichment,
                prompt: 'Trả về JSON tối giản đúng cấu trúc: {"status":"ok"}',
                jsonSchema: null,
                options: [
                    'api_key' => $apiKey,
                    'max_output_tokens' => 64,
                    'temperature' => 0.0,
                ],
            );

            $this->info('Xác minh thành công: Bộ công cụ AI sẵn sàng hoạt động.');
            $this->table(
                ['Chỉ số chẩn đoán', 'Kết quả'],
                [
                    ['Model yêu cầu ban đầu', $result->requestedModel],
                    ['Model hoạt động thực tế', $result->actualModel],
                    ['Chuyển đổi dự phòng (Fallback)', $result->fallbackOccurred ? "Có (chuyển {$result->fallbackCount} lần)" : 'Không'],
                    ['Tổng số lượt gọi', (string) $result->attempts],
                    ['Xác minh JSON có cấu trúc', "Hợp lệ ({$result->durationMs} ms)"],
                ],
            );

            return self::SUCCESS;
        } catch (AiProviderException $exception) {
            $this->error('Cấu hình AI đã được lưu nhưng chưa xác minh được kết nối.');
            $this->warn('Nguyên nhân: '.$exception->getMessage());

            if ($exception->attemptFailures !== []) {
                $this->table(
                    ['Model đã thử', 'Mã HTTP', 'Trạng thái provider', 'Chi tiết lỗi'],
                    array_map(static fn (array $row): array => [
                        $row['model'],
                        $row['http_status'] !== null ? (string) $row['http_status'] : 'Timeout/Network',
                        $row['provider_status'] ?? '—',
                        $row['detail'],
                    ], $exception->attemptFailures),
                );
            }

            return self::FAILURE;
        }
    }
}
