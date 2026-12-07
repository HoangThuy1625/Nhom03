<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Lỗi khi tạo lộ trình học bằng AI (ROADMAP-B). Trả { message, code } như các exception nghiệp vụ khác.
 * Thông báo KHÔNG chứa API key, header, prompt, dữ liệu học tập hay phản hồi thô của provider.
 */
class StudyPlanException extends RuntimeException
{
    public const NOT_CONFIGURED = 'ai_not_configured';

    public const TIMEOUT = 'ai_timeout';

    public const PROVIDER_ERROR = 'ai_provider_error';

    public const PROVIDER_BUSY = 'ai_provider_busy';

    public const INVALID_OUTPUT = 'ai_invalid_output';

    public const DAILY_LIMIT = 'study_plan_daily_limit';

    public const IN_PROGRESS = 'study_plan_generation_in_progress';

    public const LIMIT_REACHED = 'study_plan_limit_reached';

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
        return new self(self::NOT_CONFIGURED, 'Chức năng AI chưa được cấu hình trên máy chủ.', 503);
    }

    public static function timeout(): self
    {
        return new self(self::TIMEOUT, 'Dịch vụ AI phản hồi quá lâu. Vui lòng thử lại.', 504);
    }

    public static function providerBusy(int $httpStatus = 429): self
    {
        return new self(self::PROVIDER_BUSY, 'Dịch vụ AI đang quá tải. Vui lòng thử lại sau ít phút.', 503, ["provider_http_{$httpStatus}"]);
    }

    public static function providerError(?int $httpStatus = null): self
    {
        return new self(self::PROVIDER_ERROR, 'Dịch vụ AI tạm thời không xử lý được yêu cầu. Vui lòng thử lại sau.', 502,
            $httpStatus === null ? [] : ["provider_http_{$httpStatus}"]);
    }

    /**
     * @param  list<string>  $reasons
     */
    public static function invalidOutput(array $reasons): self
    {
        return new self(self::INVALID_OUTPUT, 'AI trả về lộ trình không hợp lệ nên chưa được lưu. Vui lòng tạo lại.', 502, $reasons);
    }

    public static function dailyLimit(int $limit): self
    {
        return new self(self::DAILY_LIMIT, "Bạn đã dùng hết {$limit} lượt tạo lộ trình bằng AI trong 24 giờ. Vui lòng quay lại sau.", 429);
    }

    public static function inProgress(): self
    {
        return new self(self::IN_PROGRESS, 'Một lộ trình khác đang được tạo. Vui lòng chờ hoàn tất rồi thử lại.', 409);
    }

    public static function limitReached(int $limit): self
    {
        return new self(self::LIMIT_REACHED, "Bạn đã lưu tối đa {$limit} lộ trình. Hãy xóa bớt lộ trình cũ trước khi tạo mới.", 422);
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
