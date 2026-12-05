<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Vi phạm quy tắc nghiệp vụ của khóa học (ERD_DATABASE_STATUS.md mục 4.1, 4.2, 4.2.1).
 * Trả { message, code } và với course_not_publishable thêm failed_conditions.
 */
class CourseRuleException extends RuntimeException
{
    public const STRUCTURE_LOCKED = 'course_structure_locked';

    public const HAS_ENROLLMENTS = 'course_has_enrollments';

    public const NOT_PUBLISHABLE = 'course_not_publishable';

    public const ALREADY_PUBLISHED = 'course_already_published';

    public const NOT_PUBLISHED = 'course_not_published';

    // P0.2b-3 – học liệu khóa học (mục 4.3, 4.3.1)
    public const MATERIAL_ALREADY_RETIRED = 'course_material_already_retired';

    public const MATERIAL_RETIRED = 'course_material_retired';

    public const MATERIAL_REQUIRED_QUIZ_SOURCE = 'course_material_required_quiz_source';

    public const MATERIAL_LAST_ACTIVE = 'course_material_last_active';

    public const MATERIAL_ALREADY_ATTACHED = 'course_material_already_attached';

    public const MATERIAL_FILE_INVALID = 'course_material_file_invalid';

    // P0.2b-4 – quiz của khóa học (mục 4.2, 4.2.1, 4.4)
    public const QUIZ_ALREADY_LINKED = 'course_quiz_already_linked';

    public const QUIZ_SOURCE_INVALID = 'course_quiz_source_invalid';

    public const QUIZ_NOT_ELIGIBLE_REQUIRED = 'course_quiz_not_eligible_required';

    public const QUIZ_LAST_REQUIRED = 'course_quiz_last_required';

    public const QUIZ_REQUIRES_APPROVAL = 'course_quiz_requires_approval';

    // P0.3-2 – mốc phạm vi tiến độ khi đăng ký (mục 4.3.2)
    public const NO_PROGRESS_SCOPE = 'course_no_materials';

    // AI-MVP – duyệt quiz AI: chỉ quiz đang chờ duyệt mới được duyệt/từ chối
    public const QUIZ_NOT_PENDING = 'course_quiz_not_pending';

    // P2-3 – sinh viên xác nhận hoàn thành học liệu (mục 4.3.2, P3-D5)
    public const MATERIAL_COMPLETION_NOT_SUPPORTED = 'material_completion_not_supported';

    public const ENROLLMENT_COMPLETED = 'enrollment_completed';

    // P0.5 V-2 – học liệu video YouTube: không đi vào các luồng chỉ dành cho tài liệu
    public const MATERIAL_NOT_DOCUMENT = 'course_material_not_document';

    public const MATERIAL_VIDEO_ATTACH_NOT_SUPPORTED = 'course_material_video_attach_not_supported';

    // P0.5c V-3 – theo dõi thời gian xem video
    public const MATERIAL_NOT_VIDEO = 'course_material_not_video';

    public const COMPLETION_REQUIREMENTS_MISSING = 'course_completion_requirements_missing';

    public const VIDEO_WATCH_SESSION_SUPERSEDED = 'video_watch_session_superseded';

    public const VIDEO_WATCH_SESSION_EXPIRED = 'video_watch_session_expired';

    public const VIDEO_WATCH_SESSION_ENDED = 'video_watch_session_ended';

    public const VIDEO_WATCH_CONFLICT = 'video_watch_conflict';

    /**
     * @param  list<array{code: string, message: string, quiz_id?: int}>  $failedConditions
     */
    private function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $failedConditions = [],
    ) {
        parent::__construct($message);
    }

    public static function structureLocked(): self
    {
        return new self(self::STRUCTURE_LOCKED, 'Khóa học đã có sinh viên đăng ký nên không thể thay đổi cấu trúc này.', 422);
    }

    public static function hasEnrollments(): self
    {
        return new self(self::HAS_ENROLLMENTS, 'Khóa học đã có sinh viên đăng ký nên không thể xóa.', 422);
    }

    /**
     * @param  list<array{code: string, message: string, quiz_id?: int}>  $failedConditions
     */
    public static function notPublishable(array $failedConditions): self
    {
        return new self(self::NOT_PUBLISHABLE, 'Khóa học chưa đủ điều kiện để công bố.', 422, $failedConditions);
    }

    public static function alreadyPublished(): self
    {
        return new self(self::ALREADY_PUBLISHED, 'Khóa học đã được công bố.', 409);
    }

    public static function notPublished(): self
    {
        return new self(self::NOT_PUBLISHED, 'Khóa học chưa được công bố.', 409);
    }

    public static function materialAlreadyRetired(): self
    {
        return new self(self::MATERIAL_ALREADY_RETIRED, 'Học liệu đã ngừng sử dụng trước đó.', 409);
    }

    public static function materialRetired(): self
    {
        return new self(self::MATERIAL_RETIRED, 'Học liệu đã ngừng sử dụng nên không thể thực hiện thao tác này.', 409);
    }

    public static function materialIsRequiredQuizSource(): self
    {
        return new self(self::MATERIAL_REQUIRED_QUIZ_SOURCE, 'Học liệu là tài liệu nguồn của quiz bắt buộc nên không thể ngừng sử dụng hoặc gỡ khỏi khóa học.', 422);
    }

    public static function lastActiveMaterial(): self
    {
        return new self(self::MATERIAL_LAST_ACTIVE, 'Không thể bỏ học liệu đang sử dụng cuối cùng của khóa học đã công bố hoặc đã có sinh viên đăng ký.', 422);
    }

    public static function materialAlreadyAttached(): self
    {
        return new self(self::MATERIAL_ALREADY_ATTACHED, 'Học liệu đã được gắn vào khóa học này.', 409);
    }

    public static function materialFileInvalid(): self
    {
        return new self(self::MATERIAL_FILE_INVALID, 'Tệp của học liệu không hợp lệ hoặc không còn trên máy chủ nên không thể gắn.', 422);
    }

    public static function quizAlreadyLinked(): self
    {
        return new self(self::QUIZ_ALREADY_LINKED, 'Quiz đã được gắn vào một khóa học (mỗi quiz chỉ thuộc một khóa học).', 409);
    }

    public static function quizSourceInvalid(): self
    {
        return new self(self::QUIZ_SOURCE_INVALID, 'Tài liệu nguồn của quiz không phải học liệu đang sử dụng của khóa học này.', 422);
    }

    /**
     * Quiz không đủ điều kiện làm quiz bắt buộc – failed_conditions dùng đúng mã của điều kiện công bố 7–9.
     *
     * @param  list<array{code: string, message: string, quiz_id?: int}>  $failedConditions
     */
    public static function quizNotEligibleRequired(array $failedConditions): self
    {
        return new self(self::QUIZ_NOT_ELIGIBLE_REQUIRED, 'Quiz chưa đủ điều kiện để làm quiz bắt buộc.', 422, $failedConditions);
    }

    public static function lastRequiredQuiz(): self
    {
        return new self(self::QUIZ_LAST_REQUIRED, 'Không thể bỏ quiz bắt buộc cuối cùng của khóa học đã công bố.', 422);
    }

    public static function quizRequiresApproval(): self
    {
        return new self(self::QUIZ_REQUIRES_APPROVAL, 'Khóa học đã có sinh viên đăng ký nên chỉ được thêm quiz không bắt buộc đã được duyệt.', 422);
    }

    /**
     * Khóa học không có liên kết học liệu nào nên không xác định được mốc phạm vi tiến độ – không tạo enrollment.
     * Thực tế không xảy ra với khóa học published (điều kiện công bố yêu cầu học liệu).
     */
    public static function noProgressScope(): self
    {
        return new self(self::NO_PROGRESS_SCOPE, 'Khóa học chưa có học liệu nên chưa thể đăng ký.', 409);
    }

    public static function quizNotPending(): self
    {
        return new self(self::QUIZ_NOT_PENDING, 'Quiz này đã được duyệt hoặc từ chối trước đó.', 409);
    }

    /**
     * Học liệu video hoàn thành theo thời gian xem (P0.3-4, completion_method = watch_time), không qua xác nhận.
     */
    public static function materialCompletionNotSupported(): self
    {
        return new self(self::MATERIAL_COMPLETION_NOT_SUPPORTED, 'Học liệu video được ghi nhận hoàn thành theo thời gian xem, không thể tự xác nhận.', 422);
    }

    /**
     * Lượt đăng ký đã hoàn thành: không thay đổi tiến độ chính thức (mục 4.7, "Không reset tiến độ chính thức").
     */
    public static function enrollmentCompleted(): self
    {
        return new self(self::ENROLLMENT_COMPLETED, 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', 409);
    }

    /**
     * Học liệu video không có tệp/văn bản: không trích xuất, không đọc nội dung văn bản (P0.5 V-2).
     */
    public static function materialNotDocument(): self
    {
        return new self(self::MATERIAL_NOT_DOCUMENT, 'Học liệu video không có nội dung văn bản để trích xuất hoặc đọc.', 422);
    }

    /**
     * Gắn học liệu có sẵn chỉ áp dụng cho tài liệu (D9) – video được thêm bằng API thêm video.
     */
    public static function videoAttachNotSupported(): self
    {
        return new self(self::MATERIAL_VIDEO_ATTACH_NOT_SUPPORTED, 'Không thể gắn học liệu video có sẵn. Hãy thêm video bằng liên kết YouTube.', 422);
    }

    /**
     * Chỉ học liệu video YouTube hợp lệ mới có phiên xem (P0.5c V-3).
     */
    public static function materialNotVideo(): self
    {
        return new self(self::MATERIAL_NOT_VIDEO, 'Học liệu này không phải video nên không theo dõi thời gian xem.', 422);
    }

    /**
     * Khóa học chưa có điều kiện hoàn thành nên không xác định được ngưỡng xem video (V-3A, Q3).
     */
    public static function completionRequirementsMissing(): self
    {
        return new self(self::COMPLETION_REQUIREMENTS_MISSING, 'Khóa học chưa có điều kiện hoàn thành nên chưa thể ghi nhận thời gian xem video.', 409);
    }

    /**
     * Phiên xem đã bị thay bởi phiên mở sau (tab/thiết bị khác – D7).
     */
    public static function videoWatchSessionSuperseded(): self
    {
        return new self(self::VIDEO_WATCH_SESSION_SUPERSEDED, 'Video đang được xem ở một tab hoặc thiết bị khác. Hãy mở lại video để tiếp tục ghi nhận.', 409);
    }

    public static function videoWatchSessionExpired(): self
    {
        return new self(self::VIDEO_WATCH_SESSION_EXPIRED, 'Phiên xem video đã hết hạn do quá lâu không có tín hiệu. Hãy mở lại video để tiếp tục ghi nhận.', 409);
    }

    public static function videoWatchSessionEnded(): self
    {
        return new self(self::VIDEO_WATCH_SESSION_ENDED, 'Phiên xem video đã kết thúc. Hãy mở lại video để tiếp tục ghi nhận.', 409);
    }

    /**
     * Ghi phiên xem/nhịp báo vẫn xung đột sau khi đã thử lại (request song song).
     */
    public static function videoWatchConflict(): self
    {
        return new self(self::VIDEO_WATCH_CONFLICT, 'Không thể ghi nhận do có thao tác xem video khác đang diễn ra. Hãy thử lại.', 409);
    }

    public function render(): JsonResponse
    {
        $body = ['message' => $this->getMessage(), 'code' => $this->errorCode];
        if ($this->errorCode === self::NOT_PUBLISHABLE || $this->errorCode === self::QUIZ_NOT_ELIGIBLE_REQUIRED) {
            $body['failed_conditions'] = $this->failedConditions;
        }

        return response()->json($body, $this->status);
    }

    /**
     * Lỗi nghiệp vụ do người dùng, không ghi log lỗi hệ thống.
     */
    public function report(): bool
    {
        return true;
    }
}
