<?php

namespace App\Services\Learning;

use App\Enums\StudyPlanTaskType;
use App\Exceptions\StudyPlanException;

/**
 * Kiểm tra và chuẩn hóa độc lập lộ trình do AI trả về (ROADMAP-B) – không tin tưởng đầu ra của AI.
 *
 * Từ chối (không lưu gì) khi sai cấu trúc: thiếu/sai kiểu trường, số giai đoạn/nhiệm vụ ngoài giới hạn, chuỗi bắt
 * buộc rỗng, loại nhiệm vụ lạ. Chuẩn hóa (không từ chối) các sai lệch nhỏ: tuần ngoài [1, duration] được kẹp vào khoảng,
 * tuần bắt đầu > kết thúc được hoán đổi, số phút được kẹp vào [MIN_MINUTES, MAX_MINUTES], chuỗi dài bị cắt, nhãn tham
 * chiếu không tồn tại bị bỏ qua (ref = null).
 *
 * Nhãn tham chiếu hợp lệ chỉ là những nhãn có trong hồ sơ học tập đã gửi (M1…, Q1…) – AI không thể trỏ tới học liệu
 * ngoài khóa học hay của người khác.
 */
class StudyPlanValidator
{
    public const MAX_STAGES = 8;

    public const MAX_TASKS_PER_STAGE = 10;

    public const MAX_TOTAL_TASKS = 60;

    public const MAX_TIPS = 8;

    public const MIN_MINUTES = 5;

    public const MAX_MINUTES = 600;

    private const OVERVIEW_MAX = 1500;

    private const TITLE_MAX = 200;

    private const TEXT_MAX = 600;

    private const TIP_MAX = 300;

    /**
     * @param  array<string, mixed>  $profile  hồ sơ từ LearnerProfileBuilder (để phân giải nhãn tham chiếu)
     * @return array{overview: string, stages: list<array<string, mixed>>, tips: list<string>}
     */
    public function validate(mixed $payload, int $durationWeeks, array $profile): array
    {
        if (! is_array($payload)) {
            throw StudyPlanException::invalidOutput(['payload_not_object']);
        }

        $overview = $this->text($payload['overview'] ?? null, self::OVERVIEW_MAX);
        if ($overview === null || $overview === '') {
            throw StudyPlanException::invalidOutput(['overview_missing']);
        }

        $stages = $payload['stages'] ?? null;
        if (! is_array($stages) || ! array_is_list($stages) || $stages === [] || count($stages) > self::MAX_STAGES) {
            throw StudyPlanException::invalidOutput(['stages_count']);
        }

        $refs = $this->referenceMap($profile);
        $normalizedStages = [];
        $totalTasks = 0;
        foreach ($stages as $s => $stage) {
            $stageId = 's'.($s + 1);
            if (! is_array($stage)) {
                throw StudyPlanException::invalidOutput(["{$stageId}_not_object"]);
            }
            $title = $this->text($stage['title'] ?? null, self::TITLE_MAX);
            $objective = $this->text($stage['objective'] ?? null, self::TEXT_MAX);
            if ($title === null || $title === '' || $objective === null) {
                throw StudyPlanException::invalidOutput(["{$stageId}_text"]);
            }
            if (! is_int($stage['week_start'] ?? null) || ! is_int($stage['week_end'] ?? null)) {
                throw StudyPlanException::invalidOutput(["{$stageId}_weeks"]);
            }
            $start = max(1, min($durationWeeks, $stage['week_start']));
            $end = max(1, min($durationWeeks, $stage['week_end']));
            if ($start > $end) {
                [$start, $end] = [$end, $start];
            }

            $tasks = $stage['tasks'] ?? null;
            if (! is_array($tasks) || ! array_is_list($tasks) || $tasks === [] || count($tasks) > self::MAX_TASKS_PER_STAGE) {
                throw StudyPlanException::invalidOutput(["{$stageId}_tasks_count"]);
            }
            $totalTasks += count($tasks);
            if ($totalTasks > self::MAX_TOTAL_TASKS) {
                throw StudyPlanException::invalidOutput(['too_many_tasks']);
            }

            $normalizedTasks = [];
            foreach ($tasks as $t => $task) {
                $taskId = $stageId.'t'.($t + 1);
                if (! is_array($task)) {
                    throw StudyPlanException::invalidOutput(["{$taskId}_not_object"]);
                }
                $taskTitle = $this->text($task['title'] ?? null, self::TITLE_MAX);
                $description = $this->text($task['description'] ?? null, self::TEXT_MAX);
                $type = is_string($task['type'] ?? null) ? StudyPlanTaskType::tryFrom($task['type']) : null;
                if ($taskTitle === null || $taskTitle === '' || $description === null || $type === null) {
                    throw StudyPlanException::invalidOutput(["{$taskId}_fields"]);
                }
                if (! is_int($task['minutes'] ?? null)) {
                    throw StudyPlanException::invalidOutput(["{$taskId}_minutes"]);
                }
                $ref = is_string($task['ref'] ?? null) ? strtoupper(trim($task['ref'])) : '';

                $normalizedTasks[] = [
                    'id' => $taskId,
                    'title' => $taskTitle,
                    'description' => $description,
                    'type' => $type->value,
                    'minutes' => max(self::MIN_MINUTES, min(self::MAX_MINUTES, $task['minutes'])),
                    'ref' => $refs[$ref] ?? null,
                    'done' => false,
                    'done_at' => null,
                ];
            }

            $normalizedStages[] = [
                'id' => $stageId,
                'title' => $title,
                'week_start' => $start,
                'week_end' => $end,
                'objective' => $objective,
                'tasks' => $normalizedTasks,
            ];
        }

        $tips = $payload['tips'] ?? null;
        if (! is_array($tips) || ! array_is_list($tips)) {
            throw StudyPlanException::invalidOutput(['tips_not_list']);
        }
        $normalizedTips = [];
        foreach ($tips as $tip) {
            $text = $this->text($tip, self::TIP_MAX);
            if ($text !== null && $text !== '' && count($normalizedTips) < self::MAX_TIPS) {
                $normalizedTips[] = $text;
            }
        }

        return ['overview' => $overview, 'stages' => $normalizedStages, 'tips' => $normalizedTips];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array<string, array{kind: string, id: int, course_id: int, title: string}>
     */
    private function referenceMap(array $profile): array
    {
        if (($profile['mode'] ?? null) !== 'course') {
            return [];
        }
        $courseId = (int) $profile['course']['id'];
        $map = [];
        foreach ($profile['materials'] as $material) {
            $map[$material['ref']] = ['kind' => 'material', 'id' => $material['document_id'], 'course_id' => $courseId,
                'title' => $material['title']];
        }
        foreach ($profile['quizzes'] as $quiz) {
            $map[$quiz['ref']] = ['kind' => 'quiz', 'id' => $quiz['quiz_id'], 'course_id' => $courseId, 'title' => $quiz['title']];
        }

        return $map;
    }

    /**
     * Chuỗi đã bỏ ký tự điều khiển, gộp khoảng trắng thừa và cắt theo độ dài; null nếu không phải chuỗi.
     */
    private function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', $value);
        if ($clean === null) {
            return null;
        }
        $clean = trim((string) preg_replace('/[ \t]+/u', ' ', $clean));

        return mb_strlen($clean) > $max ? rtrim(mb_substr($clean, 0, $max - 1)).'…' : $clean;
    }
}
