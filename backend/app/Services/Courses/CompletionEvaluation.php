<?php

namespace App\Services\Courses;

/**
 * Kết quả xét điều kiện hoàn thành khóa học của MỘT lượt đăng ký (P0.3-3A, ERD_DATABASE_STATUS.md mục 4.8).
 * Bất biến; chỉ chứa số liệu học tập dẫn xuất, không chứa thông tin cá nhân (tên, email, id người dùng).
 *
 *  - eligible: đủ mọi điều kiện → reason = 'eligible', unmet rỗng.
 *  - reason: điều kiện chưa đạt đầu tiên theo thứ tự ưu tiên (xem CourseCompletionEvaluator), hoặc 'eligible'.
 *  - unmet: MỌI điều kiện chưa đạt, cùng thứ tự ưu tiên (phục vụ kiểm thử/hiển thị nội bộ).
 *  - finalScore: chuỗi 2 chữ số thập phân ("85.00"); null khi chưa xác định được (không có quiz bắt buộc hợp lệ, có
 *    quiz bắt buộc chưa có bài official, hoặc dừng sớm ở điều kiện tiên quyết).
 *  - learningMaterialPercent: floor(N/D × 100) theo C1; null khi D = 0 hoặc dừng sớm.
 *  - requiredQuizIds / missingRequiredQuizIds: quiz bắt buộc hợp lệ của khóa học và những quiz chưa có bài official.
 */
final readonly class CompletionEvaluation
{
    public const ELIGIBLE = 'eligible';

    public const NOT_IN_PROGRESS = 'not_in_progress';

    public const MISSING_PROGRESS_SCOPE = 'missing_progress_scope';

    /** Bổ sung so với danh sách tối thiểu: khóa học không có course_completion_requirements thì không xét được ngưỡng. */
    public const MISSING_COMPLETION_REQUIREMENTS = 'missing_completion_requirements';

    public const NO_REQUIRED_QUIZ = 'no_required_quiz';

    /** Bổ sung: có liên kết quiz bắt buộc nhưng quiz không còn hợp lệ (chưa duyệt/đã xóa mềm/không phải quiz khóa học). */
    public const INVALID_REQUIRED_QUIZ = 'invalid_required_quiz';

    public const MISSING_REQUIRED_QUIZ = 'missing_required_quiz';

    public const SCORE_BELOW_MIN = 'score_below_min';

    public const NO_MATERIAL_SCOPE = 'no_material_scope';

    public const MATERIALS_BELOW_MIN = 'materials_below_min';

    /**
     * @param  list<string>  $unmet
     * @param  list<int>  $requiredQuizIds
     * @param  list<int>  $missingRequiredQuizIds
     */
    private function __construct(
        public bool $eligible,
        public string $reason,
        public array $unmet,
        public ?string $finalScore,
        public ?int $learningMaterialPercent,
        public array $requiredQuizIds,
        public array $missingRequiredQuizIds,
    ) {}

    /**
     * Không đạt điều kiện tiên quyết → dừng sớm, không tính điểm hay tiến độ.
     */
    public static function blocked(string $reason): self
    {
        return new self(false, $reason, [$reason], null, null, [], []);
    }

    /**
     * @param  list<string>  $unmet  điều kiện chưa đạt theo thứ tự ưu tiên; rỗng → đủ điều kiện
     * @param  list<int>  $requiredQuizIds
     * @param  list<int>  $missingRequiredQuizIds
     */
    public static function evaluated(
        array $unmet,
        ?string $finalScore,
        ?int $learningMaterialPercent,
        array $requiredQuizIds,
        array $missingRequiredQuizIds,
    ): self {
        $unmet = array_values($unmet);

        return new self(
            $unmet === [],
            $unmet[0] ?? self::ELIGIBLE,
            $unmet,
            $finalScore,
            $learningMaterialPercent,
            array_values($requiredQuizIds),
            array_values($missingRequiredQuizIds),
        );
    }
}
