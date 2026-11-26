<?php

declare(strict_types=1);

namespace App\Services\AI\Exceptions;

use App\Enums\AiFailureCategory;
use RuntimeException;

/**
 * Ngoại lệ an toàn khi quá trình gọi AI thất bại hoặc không còn model dự phòng khả dụng.
 *
 * Bảo đảm không bao giờ chứa khóa API hay dữ liệu nhạy cảm trong thông điệp lỗi.
 */
class AiProviderException extends RuntimeException
{
    /**
     * @param  list<string>  $attemptedModels
     * @param  list<array{model: string, http_status: ?int, provider_status: ?string, category: string, detail: string}>  $attemptFailures
     */
    public function __construct(
        string $message,
        public readonly AiFailureCategory $category,
        public readonly ?int $httpStatus = null,
        public readonly ?string $requestedModel = null,
        public readonly array $attemptedModels = [],
        public readonly array $attemptFailures = [],
    ) {
        parent::__construct($message, $httpStatus ?? 0);
    }
}
