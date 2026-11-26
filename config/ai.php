<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Cấu hình Bộ công cụ AI Book_Store (Gemini Dynamic Discovery & Fallback)
    |--------------------------------------------------------------------------
    | Toàn bộ ưu tiên model, chế độ chọn tự động theo tác vụ/chi phí và giới hạn
    | thử lại đều cấu hình qua biến môi trường, không cần sửa mã nguồn.
    */

    'provider' => env('AI_PROVIDER', 'gemini'),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'base_url' => rtrim((string) env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'), '/'),

        // Chế độ chọn model: 'auto' (ưu tiên theo tác vụ + chi phí) hoặc 'manual' (chỉ theo danh sách cấu hình)
        'selection_mode' => env('GEMINI_SELECTION_MODE', 'auto'),

        // Model ưu tiên chính (có thể để trống khi dùng chế độ auto hoàn toàn)
        'preferred_model' => env('GEMINI_PREFERRED_MODEL') ?: null,

        // Danh sách model dự phòng theo thứ tự ưu tiên, phân tách bằng dấu phẩy
        'fallback_models' => array_values(array_filter(array_map(
            static fn (string $item): string => trim($item),
            explode(',', (string) env('GEMINI_FALLBACK_MODELS', '')),
        ))),

        // Chính sách tối ưu chi phí: 'economy' (tiết kiệm nhất), 'balanced' (cân bằng), 'quality' (ưu tiên chất lượng)
        'cost_priority' => env('GEMINI_COST_PRIORITY', 'balanced'),

        // Giới hạn vận hành an toàn, chống vòng lặp vô hạn và ngân sách thời gian tổng
        'timeout_seconds' => (int) env('GEMINI_TIMEOUT_SECONDS', 15),
        'max_total_duration_seconds' => max(5, (int) env('GEMINI_MAX_TOTAL_DURATION_SECONDS', 30)),
        'max_retries' => max(0, min(5, (int) env('GEMINI_MAX_RETRIES', 1))),
        'retry_backoff_ms' => max(50, (int) env('GEMINI_RETRY_BACKOFF_MS', 250)),
        'max_fallbacks' => max(0, min(10, (int) env('GEMINI_MAX_FALLBACKS', 3))),

        // Bộ nhớ đệm khám phá danh sách model & thời gian tạm nghỉ cho model gặp lỗi
        'discovery_cache_ttl' => max(60, (int) env('GEMINI_DISCOVERY_CACHE_TTL', 1800)),
        'health_cooldown_seconds' => max(30, (int) env('GEMINI_HEALTH_COOLDOWN_SECONDS', 300)),

        // Giới hạn sử dụng / chi phí mỗi yêu cầu
        'max_output_tokens' => max(128, (int) env('GEMINI_MAX_OUTPUT_TOKENS', 1024)),
        'daily_request_limit' => max(0, (int) env('GEMINI_DAILY_REQUEST_LIMIT', 500)),
    ],
];
