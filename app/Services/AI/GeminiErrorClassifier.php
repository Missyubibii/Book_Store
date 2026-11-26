<?php

declare(strict_types=1);

namespace App\Services\AI;

use App\Enums\AiFailureCategory;

/**
 * Bộ phân loại lỗi phản hồi từ Gemini API để quyết định dừng ngay, thử lại hay chuyển model dự phòng.
 *
 * Quy tắc bảo mật & an toàn:
 * - Dừng ngay (KHÔNG fallback) với: khóa API không hợp lệ, lỗi cấu trúc yêu cầu/schema,
 *   cạn hạn mức toàn tài khoản/thanh toán, hoặc lỗi bảo mật không gắn với một model cụ thể.
 * - Chỉ thử lại có giới hạn (429 tạm thời, 5xx, timeout) hoặc chuyển dự phòng với lỗi theo từng model.
 */
class GeminiErrorClassifier
{
    /**
     * Phân loại lỗi dựa trên mã HTTP và nội dung phản hồi lỗi từ Gemini API.
     *
     * @param  array<string, mixed>|null  $payload
     */
    public function classify(int $httpStatus, ?array $payload = null): AiFailureCategory
    {
        $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $statusText = strtoupper((string) ($error['status'] ?? ''));
        $message = strtolower((string) ($error['message'] ?? ''));
        $reason = $this->extractReason($error);

        // 1. Lỗi khóa API / xác thực -> Dừng ngay
        if (
            $httpStatus === 401
            || $reason === 'API_KEY_INVALID'
            || str_contains($message, 'api key not valid')
            || str_contains($message, 'invalid api key')
            || str_contains($message, 'api key expired')
            || $statusText === 'UNAUTHENTICATED'
        ) {
            return AiFailureCategory::InvalidCredentials;
        }

        // 2. Hết hạn mức toàn tài khoản / lỗi thanh toán -> Dừng ngay
        if (
            str_contains($message, 'billing')
            || str_contains($message, 'account-wide')
            || str_contains($message, 'quota exceeded for quota metric')
            || str_contains($message, 'exceeded your current quota')
            || str_contains($message, 'free tier quota')
            || $reason === 'BILLING_DISABLED'
            || $reason === 'ACCOUNT_QUOTA_EXHAUSTED'
        ) {
            return AiFailureCategory::AccountQuotaExhausted;
        }

        // 3. Lỗi HTTP 404 hoặc model đã ngừng hỗ trợ -> Chuyển dự phòng
        if (
            $httpStatus === 404
            || $statusText === 'NOT_FOUND'
            || str_contains($message, 'is not found for api version')
            || str_contains($message, 'model not found')
            || str_contains($message, 'deprecated')
            || str_contains($message, 'no longer available')
        ) {
            return AiFailureCategory::ModelUnavailable;
        }

        // 4. Lỗi model không hỗ trợ phương thức sinh nội dung / JSON có cấu trúc -> Chuyển dự phòng
        if (
            str_contains($message, 'not supported for generatecontent')
            || str_contains($message, 'json mode is not enabled')
            || str_contains($message, 'response_mime_type')
            || str_contains($message, 'does not support structured')
            || str_contains($message, 'unsupported generation method')
        ) {
            return AiFailureCategory::UnsupportedCapability;
        }

        // 5. Lỗi 403: phân biệt quyền truy cập model cụ thể (fallback được) vs lỗi bảo mật chung (dừng ngay)
        if ($httpStatus === 403 || $statusText === 'PERMISSION_DENIED') {
            if (
                str_contains($message, 'model')
                && (str_contains($message, 'access') || str_contains($message, 'not available') || str_contains($message, 'not enabled'))
            ) {
                return AiFailureCategory::ModelAccessDenied;
            }

            return AiFailureCategory::SecurityBlocked;
        }

        // 6. Lỗi HTTP 400: schema không hợp lệ hoặc yêu cầu sai định dạng -> Dừng ngay
        if ($httpStatus === 400 || $statusText === 'INVALID_ARGUMENT') {
            if (str_contains($message, 'schema') || str_contains($message, 'json')) {
                return AiFailureCategory::InvalidSchema;
            }

            return AiFailureCategory::MalformedRequest;
        }

        // 7. Lỗi giới hạn tần suất tạm thời theo model (HTTP 429) -> Thử lại có giới hạn rồi fallback
        if ($httpStatus === 429 || $statusText === 'RESOURCE_EXHAUSTED') {
            return AiFailureCategory::RateLimited;
        }

        // 8. Lỗi dịch vụ tạm thời phía nhà cung cấp (HTTP 500, 502, 503, 504 / 5xx) -> Thử lại có giới hạn rồi fallback
        if ($httpStatus === 504 || $statusText === 'DEADLINE_EXCEEDED') {
            return AiFailureCategory::Timeout;
        }

        if ($httpStatus >= 500 && $httpStatus <= 599) {
            return AiFailureCategory::TransientServerError;
        }

        return AiFailureCategory::Unknown;
    }

    /**
     * Diễn giải chi tiết mã HTTP cụ thể (500, 502, 503, 504, 429, 401, 403, 404) phục vụ chẩn đoán an toàn.
     */
    public function describeHttpStatus(?int $httpStatus, AiFailureCategory $category, ?string $providerStatus = null): string
    {
        $suffix = $providerStatus !== null && $providerStatus !== '' ? " ({$providerStatus})" : '';

        return match ($httpStatus) {
            401 => "HTTP 401{$suffix}: Khóa API không hợp lệ hoặc chưa được xác thực.",
            403 => "HTTP 403{$suffix}: ".$category->label(),
            404 => "HTTP 404{$suffix}: Model không tồn tại hoặc không còn hỗ trợ cho khóa API này.",
            429 => "HTTP 429{$suffix}: ".$category->label(),
            500 => "HTTP 500{$suffix}: Lỗi nội bộ phía máy chủ Gemini.",
            502 => "HTTP 502{$suffix}: Cổng kết nối Gemini trả về phản hồi không hợp lệ (Bad Gateway).",
            503 => "HTTP 503{$suffix}: Model Gemini đang quá tải tạm thời (Service Unavailable).",
            504 => "HTTP 504{$suffix}: Quá thời gian chờ phản hồi từ cổng Gemini (Gateway Timeout).",
            default => ($httpStatus !== null ? "HTTP {$httpStatus}{$suffix}: " : '').$category->label(),
        };
    }

    /**
     * Trích xuất mã lý do chuẩn hóa từ trường `details` của phản hồi lỗi Google API (nếu có).
     *
     * @param  array<string, mixed>  $error
     */
    private function extractReason(array $error): string
    {
        $details = $error['details'] ?? [];
        if (! is_array($details)) {
            return '';
        }

        foreach ($details as $detail) {
            if (is_array($detail) && isset($detail['reason']) && is_string($detail['reason'])) {
                return strtoupper(trim($detail['reason']));
            }
        }

        return '';
    }
}
