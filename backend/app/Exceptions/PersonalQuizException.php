<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Lỗi nghiệp vụ của quiz cá nhân (sinh viên tự tạo bằng AI). Trả { message, code } như các exception nghiệp vụ khác.
 * Lỗi phía AI dùng AiGenerationException (dùng chung với quiz khóa học).
 */
class PersonalQuizException extends RuntimeException
{
    public const DAILY_LIMIT = 'personal_quiz_daily_limit';

    public const LIMIT_REACHED = 'personal_quiz_limit_reached';

    public const GENERATION_IN_PROGRESS = 'personal_quiz_generation_in_progress';

    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function dailyLimit(int $limit): self
    {
        return new self(self::DAILY_LIMIT, "Bạn đã dùng hết {$limit} lượt tạo quiz bằng AI hôm nay. Vui lòng quay lại vào ngày mai.", 429);
    }

    public static function limitReached(int $max): self
    {
        return new self(self::LIMIT_REACHED, "Bạn đã lưu tối đa {$max} quiz cá nhân. Hãy xóa bớt quiz cũ trước khi tạo mới.", 422);
    }

    public static function generationInProgress(): self
    {
        return new self(self::GENERATION_IN_PROGRESS, 'Một quiz khác đang được tạo. Vui lòng chờ hoàn tất rồi thử lại.', 409);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], $this->status);
    }

    public function report(): bool
    {
        return true;
    }
}
