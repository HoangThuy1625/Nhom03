<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Lỗi của trợ lý AI hỏi đáp học liệu (CHATBOT-MVP). Trả { message, code } như các exception nghiệp vụ khác.
 * Thông báo KHÔNG chứa API key, header, prompt, nội dung học liệu hay phản hồi thô của provider.
 */
class AiChatException extends RuntimeException
{
    public const NOT_CONFIGURED = 'ai_not_configured';

    public const TIMEOUT = 'ai_timeout';

    public const PROVIDER_ERROR = 'ai_provider_error';

    public const PROVIDER_BUSY = 'ai_provider_busy';

    public const INVALID_OUTPUT = 'ai_invalid_output';

    public const ENROLLMENT_REQUIRED = 'chat_enrollment_required';

    /**
     * @param  list<string>  $reasons  lý do kỹ thuật ngắn (không dữ liệu nhạy cảm) – chỉ để ghi log/kiểm thử
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $reasons = [],
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self(self::NOT_CONFIGURED, 'Trợ lý AI chưa được cấu hình trên máy chủ.', 503);
    }

    public static function timeout(): self
    {
        return new self(self::TIMEOUT, 'Trợ lý AI phản hồi quá lâu. Vui lòng thử lại.', 504);
    }

    /** 429 của provider – hết hạn mức tạm thời (không thử lại tự động để tránh tăng chi phí) */
    public static function providerBusy(): self
    {
        return new self(self::PROVIDER_BUSY, 'Trợ lý AI đang quá tải. Vui lòng thử lại sau ít phút.', 503, ['provider_http_429']);
    }

    /** 401/403 (khóa sai), 404 (model/endpoint sai), 5xx và các mã khác của provider */
    public static function providerError(?int $httpStatus = null): self
    {
        return new self(self::PROVIDER_ERROR, 'Trợ lý AI tạm thời không xử lý được câu hỏi. Vui lòng thử lại sau.', 502,
            $httpStatus === null ? [] : ["provider_http_{$httpStatus}"]);
    }

    /**
     * @param  list<string>  $reasons
     */
    public static function invalidOutput(array $reasons): self
    {
        return new self(self::INVALID_OUTPUT, 'Trợ lý AI trả về câu trả lời không hợp lệ. Vui lòng hỏi lại.', 502, $reasons);
    }

    public static function enrollmentRequired(): self
    {
        return new self(self::ENROLLMENT_REQUIRED, 'Bạn cần ghi danh khóa học này để hỏi đáp với trợ lý AI.', 403);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], $this->status);
    }

    /**
     * Ghi log ngắn gọn (mã lỗi + lý do kỹ thuật), không có dữ liệu nhạy cảm.
     */
    public function context(): array
    {
        return ['code' => $this->errorCode, 'reasons' => array_slice($this->reasons, 0, 10)];
    }
}
