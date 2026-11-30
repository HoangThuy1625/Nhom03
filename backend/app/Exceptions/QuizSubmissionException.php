<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Lỗi nghiệp vụ khi nộp quiz (ERD mục 4.7 – P3-D18/D19, N9). Trả { message, code } như các exception nghiệp vụ hiện có.
 * Không ghi log (report() = true): thông báo không chứa token hay câu trả lời.
 */
class QuizSubmissionException extends RuntimeException
{
    public const TOKEN_CONFLICT = 'submission_token_conflict';

    public const BUSY = 'submission_busy';

    public const RETRY_AFTER_SECONDS = 2;

    /**
     * @param  array<string, string>  $headers
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        private readonly array $headers = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Cùng người dùng + token nhưng khác khóa học, quiz, thời gian làm hoặc câu trả lời so với bài đã lưu.
     */
    public static function tokenConflict(): self
    {
        return new self(self::TOKEN_CONFLICT, 'Mã lượt nộp này đã được dùng cho một bài nộp khác.', 409);
    }

    /**
     * Hết số lần thử lại do tranh chấp đồng thời và không tìm thấy bài nộp đã lưu – client gửi lại với cùng token.
     */
    public static function busy(): self
    {
        return new self(
            self::BUSY,
            'Hệ thống đang bận xử lý bài nộp, vui lòng gửi lại sau giây lát.',
            503,
            ['Retry-After' => (string) self::RETRY_AFTER_SECONDS],
        );
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], $this->status, $this->headers);
    }

    public function report(): bool
    {
        return true;
    }
}
