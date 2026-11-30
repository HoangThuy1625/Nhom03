<?php

namespace App\Services\Ai;

use App\Exceptions\AiGenerationException;

/**
 * Kiểm tra ĐỘC LẬP đầu ra của AI trước khi lưu (không tin Structured Outputs). Chuẩn hóa về đúng dạng mà
 * QuizAttemptResolver / CoursePublicationChecker coi là câu hỏi hợp lệ:
 *  - 5–20 câu (giới hạn quiz khóa học, CHECK chk_quizzes_question_count);
 *  - nội dung câu hỏi và giải thích không rỗng (giới hạn độ dài);
 *  - đúng 4 lựa chọn, khóa A, B, C, D mỗi khóa đúng một lần (sắp lại theo thứ tự A–D), nội dung không rỗng, không trùng;
 *  - đáp án đúng là một trong A–D (đúng một đáp án);
 *  - không trùng nội dung câu hỏi.
 * Một vi phạm bất kỳ → từ chối TOÀN BỘ bộ câu hỏi (không lưu một phần).
 */
class GeneratedQuizValidator
{
    public const MIN_QUESTIONS = 5;

    public const MAX_QUESTIONS = 20;

    public const KEYS = ['A', 'B', 'C', 'D'];

    private const MAX_TITLE = 255;

    private const MAX_TEXT = 2000;

    /**
     * @return array{title: string, questions: list<array{content: string, choices: list<array{key: string, text: string}>, correct_answer: string, explanation: string}>}
     */
    public function validate(mixed $payload, string $fallbackTitle): array
    {
        if (! is_array($payload) || ! array_key_exists('questions', $payload) || ! is_array($payload['questions']) || ! array_is_list($payload['questions'])) {
            throw AiGenerationException::invalidOutput(['questions_not_a_list']);
        }
        $count = count($payload['questions']);
        if ($count < self::MIN_QUESTIONS || $count > self::MAX_QUESTIONS) {
            throw AiGenerationException::invalidOutput(["question_count_{$count}"]);
        }

        $reasons = [];
        $questions = [];
        $seen = [];
        foreach ($payload['questions'] as $index => $raw) {
            $n = $index + 1;
            $question = $this->question($raw, $n, $reasons);
            if ($question === null) {
                continue;
            }
            $fingerprint = mb_strtolower(preg_replace('/\s+/u', ' ', $question['content']) ?? '');
            if (isset($seen[$fingerprint])) {
                $reasons[] = "q{$n}_duplicate_question";

                continue;
            }
            $seen[$fingerprint] = true;
            $questions[] = $question;
        }
        if ($reasons !== []) {
            throw AiGenerationException::invalidOutput($reasons);
        }

        $title = is_string($payload['title'] ?? null) ? trim($payload['title']) : '';

        return [
            'title' => mb_substr($title !== '' ? $title : $fallbackTitle, 0, self::MAX_TITLE),
            'questions' => $questions,
        ];
    }

    /**
     * @param  list<string>  $reasons
     * @return array{content: string, choices: list<array{key: string, text: string}>, correct_answer: string, explanation: string}|null
     */
    private function question(mixed $raw, int $n, array &$reasons): ?array
    {
        if (! is_array($raw)) {
            $reasons[] = "q{$n}_not_an_object";

            return null;
        }
        $content = $this->text($raw['content'] ?? null);
        $explanation = $this->text($raw['explanation'] ?? null);
        $correct = $raw['correct_answer'] ?? null;
        $before = count($reasons);

        if ($content === null) {
            $reasons[] = "q{$n}_content_invalid";
        }
        if ($explanation === null) {
            $reasons[] = "q{$n}_explanation_invalid";
        }
        if (! is_string($correct) || ! in_array($correct, self::KEYS, true)) {
            $reasons[] = "q{$n}_correct_answer_invalid";
        }

        $choices = $raw['choices'] ?? null;
        $byKey = [];
        if (! is_array($choices) || ! array_is_list($choices) || count($choices) !== count(self::KEYS)) {
            $reasons[] = "q{$n}_choices_not_four";
        } else {
            foreach ($choices as $choice) {
                $key = is_array($choice) ? ($choice['key'] ?? null) : null;
                $text = is_array($choice) ? $this->text($choice['text'] ?? null) : null;
                if (! is_string($key) || ! in_array($key, self::KEYS, true) || isset($byKey[$key])) {
                    $reasons[] = "q{$n}_choice_key_invalid_or_duplicate";

                    break;
                }
                if ($text === null) {
                    $reasons[] = "q{$n}_choice_text_invalid";

                    break;
                }
                $byKey[$key] = $text;
            }
            $texts = array_map(fn (string $t) => mb_strtolower($t), $byKey);
            if (count($byKey) === count(self::KEYS) && count(array_unique($texts)) !== count($texts)) {
                $reasons[] = "q{$n}_choice_text_duplicate";
            }
        }

        if (count($reasons) !== $before) {
            return null;
        }

        return [
            'content' => $content,
            'choices' => array_map(fn (string $key) => ['key' => $key, 'text' => $byKey[$key]], self::KEYS),
            'correct_answer' => $correct,
            'explanation' => $explanation,
        ];
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' || mb_strlen($trimmed) > self::MAX_TEXT ? null : $trimmed;
    }
}
