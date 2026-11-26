<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Phân loại lỗi trả về từ nhà cung cấp AI (Gemini) để quyết định chính xác hành động:
 * dừng ngay, thử lại có giới hạn (retry) hay chuyển sang model dự phòng (fallback).
 */
enum AiFailureCategory: string
{
    case InvalidCredentials = 'invalid_credentials';
    case MalformedRequest = 'malformed_request';
    case InvalidSchema = 'invalid_schema';
    case AccountQuotaExhausted = 'account_quota_exhausted';
    case SecurityBlocked = 'security_blocked';
    case ModelUnavailable = 'model_unavailable';
    case ModelAccessDenied = 'model_access_denied';
    case UnsupportedCapability = 'unsupported_capability';
    case RateLimited = 'rate_limited';
    case TransientServerError = 'transient_server_error';
    case Timeout = 'timeout';
    case Unknown = 'unknown';

    /**
     * Xác định lỗi có được phép thử lại trên cùng model (với exponential backoff) hay không.
     */
    public function isRetryEligible(): bool
    {
        return match ($this) {
            self::RateLimited, self::TransientServerError, self::Timeout => true,
            default => false,
        };
    }

    /**
     * Xác định lỗi có đủ điều kiện chuyển sang model dự phòng tương thích hay không.
     *
     * Tuyệt đối KHÔNG chuyển dự phòng với lỗi xác thực khóa API, yêu cầu sai cấu trúc,
     * schema không hợp lệ, cạn hạn mức toàn tài khoản hoặc lỗi bảo mật không thuộc model.
     */
    public function isFallbackEligible(): bool
    {
        return match ($this) {
            self::ModelUnavailable,
            self::ModelAccessDenied,
            self::UnsupportedCapability,
            self::RateLimited,
            self::TransientServerError,
            self::Timeout => true,
            default => false,
        };
    }

    /**
     * Xác định lỗi có nên đánh dấu model tạm không khỏe trong bộ nhớ đệm hay không.
     */
    public function shouldMarkModelUnhealthy(): bool
    {
        return match ($this) {
            self::ModelUnavailable, self::ModelAccessDenied, self::UnsupportedCapability => true,
            default => false,
        };
    }

    /**
     * Thông báo tiếng Việt an toàn, không chứa thông tin nhạy cảm.
     */
    public function label(): string
    {
        return match ($this) {
            self::InvalidCredentials => 'Khóa API Gemini không hợp lệ hoặc đã bị thu hồi.',
            self::MalformedRequest => 'Yêu cầu gửi đến AI không đúng định dạng.',
            self::InvalidSchema => 'Cấu trúc dữ liệu đầu vào/đầu ra (JSON schema) không hợp lệ.',
            self::AccountQuotaExhausted => 'Tài khoản Gemini đã hết hạn mức sử dụng toàn cục hoặc chưa bật thanh toán.',
            self::SecurityBlocked => 'Yêu cầu bị từ chối do chính sách bảo mật hoặc quyền truy cập.',
            self::ModelUnavailable => 'Model được chọn không tồn tại hoặc đã ngừng hỗ trợ.',
            self::ModelAccessDenied => 'Khóa API hiện tại không có quyền truy cập model này.',
            self::UnsupportedCapability => 'Model không hỗ trợ phương thức sinh nội dung hoặc JSON yêu cầu.',
            self::RateLimited => 'Model đang bị giới hạn tần suất tạm thời (HTTP 429).',
            self::TransientServerError => 'Dịch vụ Gemini gặp lỗi tạm thời (HTTP 5xx).',
            self::Timeout => 'Quá thời gian chờ phản hồi từ dịch vụ Gemini.',
            self::Unknown => 'Lỗi không xác định khi gọi dịch vụ Gemini.',
        };
    }
}
