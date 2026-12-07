<?php

namespace App\Services\Quizzes;

use App\Enums\AttemptType;
use App\Exceptions\QuizSubmissionException;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Nộp bài quiz cá nhân: cùng quy tắc với quiz khóa học (ERD mục 4.7) nhưng KHÔNG có enrollment –
 * enrollment_id NULL, attempt_type luôn `practice` (R7; CHECK chk_submissions_enrollment_practice trên MySQL). Không
 * tính tiến độ, điểm hay chứng chỉ khóa học; không gọi logic cấp chứng chỉ.
 *
 *  1. Tra token theo người gọi. Có → REPLAY: chỉ so với dữ liệu đã lưu (bài quiz cá nhân, cùng quiz, thời gian làm, cặp
 *     question_id/selected_answer) – không ghi gì → 200, khác → 409.
 *  2. Request mới: quiz phải là quiz cá nhân của chính người gọi (404), câu trả lời đúng và đủ câu hỏi (422).
 *  3. Transaction: khóa dòng quiz (bị xóa mềm giữa chừng → 404) → tra lại token có khóa → chấm ở server → INSERT bài
 *     nộp + n câu trả lời kèm snapshot → kiểm tra liên dòng. Trùng UNIQUE / tranh chấp → đọc lại theo token → replay
 *     hoặc 503 submission_busy.
 */
class PersonalQuizSubmissionService
{
    public const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly PersonalQuizService $quizzes,
        private readonly QuizGrader $grader,
        private readonly ConcurrencyErrorDetector $concurrency,
    ) {}

    /**
     * @param  array{client_attempt_token: string, time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: ?string}>}  $data
     * @return array{Submission, bool} [bài nộp, có vừa tạo mới hay không]
     */
    public function submit(User $student, string $quizId, array $data): array
    {
        $token = $data['client_attempt_token'];

        $existing = $this->findByToken($student, $token);
        if ($existing !== null) {
            return [$this->replay($existing, $quizId, $data), false];
        }

        $quiz = $this->quizzes->findOwned($student, $quizId);
        $this->orderedAnswers($this->quizzes->questionsOf($quiz), $data['answers']);

        try {
            [$submission, $created] = DB::transaction(function () use ($student, $quiz, $data, $token): array {
                $locked = $this->quizzes->ownedQuery($student)->whereKey($quiz->id)->lockForUpdate()->first()
                    ?? abort(404, PersonalQuizService::NOT_FOUND);

                $stored = Submission::query()->where('user_id', $student->id)->where('client_attempt_token', $token)
                    ->lockForUpdate()->first();
                if ($stored !== null) {
                    return [$stored, false];
                }

                $answers = $this->orderedAnswers($this->quizzes->questionsOf($locked), $data['answers']);

                return [$this->store($student, $locked, $answers, $token, $data['time_spent_seconds']), true];
            }, self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            $found = $this->findByToken($student, $token) ?? throw $exception;

            return [$this->replay($found, $quizId, $data), false];
        } catch (QueryException|DeadlockException $exception) {
            if (! $this->concurrency->causedByConcurrencyError($exception)) {
                throw $exception;
            }
            $found = $this->findByToken($student, $token) ?? throw QuizSubmissionException::busy();

            return [$this->replay($found, $quizId, $data), false];
        }

        if (! $created) {
            return [$this->replay($submission, $quizId, $data), false];
        }

        return [$submission->load('answers'), true];
    }

    /**
     * Bài làm của chính người dùng cho một quiz cá nhân (mới nhất trước).
     *
     * @return Collection<int, Submission>
     */
    public function history(User $student, Quiz $quiz, int $limit = 50): Collection
    {
        return Submission::query()
            ->where('user_id', $student->id)->whereNull('enrollment_id')->where('quiz_id', $quiz->id)
            ->orderByDesc('submitted_at')->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    public function findSubmission(User $student, Quiz $quiz, string $submissionId): Submission
    {
        $id = filter_var(ltrim($submissionId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $submission = $id === false ? null : Submission::query()
            ->where('user_id', $student->id)->whereNull('enrollment_id')->where('quiz_id', $quiz->id)
            ->find($id);

        return ($submission ?? abort(404, 'Không tìm thấy bài làm.'))->load('answers');
    }

    private function findByToken(User $student, string $token): ?Submission
    {
        return Submission::query()->where('user_id', $student->id)->where('client_attempt_token', $token)->first();
    }

    /**
     * @param  array{time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: ?string}>}  $data
     */
    private function replay(Submission $submission, string $quizId, array $data): Submission
    {
        $submission->loadMissing('answers');

        $stored = [];
        foreach ($submission->answers as $answer) {
            $stored[$answer->question_id] = $answer->selected_answer;
        }
        $sent = [];
        foreach ($data['answers'] as $answer) {
            $sent[$answer['question_id']] = $answer['selected_answer'];
        }
        ksort($stored);
        ksort($sent);

        $id = filter_var(ltrim($quizId, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $equivalent = $submission->enrollment_id === null
            && $id === (int) $submission->quiz_id
            && (int) $data['time_spent_seconds'] === $submission->time_spent_seconds
            && count($sent) === count($data['answers'])
            && $sent === $stored;

        if (! $equivalent) {
            throw QuizSubmissionException::tokenConflict();
        }

        return $submission;
    }

    /**
     * @param  Collection<int, Question>  $questions
     * @param  list<array{question_id: int, selected_answer: ?string}>  $answers
     * @return list<array{Question, ?string}>
     */
    private function orderedAnswers(Collection $questions, array $answers): array
    {
        $selected = [];
        foreach ($answers as $answer) {
            if (array_key_exists($answer['question_id'], $selected)) {
                throw ValidationException::withMessages(['answers' => 'Mỗi câu hỏi chỉ được trả lời một lần.']);
            }
            $selected[$answer['question_id']] = $answer['selected_answer'];
        }

        $questionIds = $questions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $sentIds = array_keys($selected);
        sort($sentIds);
        if ($questionIds === [] || $sentIds !== $questionIds) {
            throw ValidationException::withMessages(['answers' => 'Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.']);
        }

        return $questions->map(fn (Question $question) => [$question, $selected[$question->id]])->values()->all();
    }

    /**
     * @param  list<array{Question, ?string}>  $answers
     */
    private function store(User $student, Quiz $quiz, array $answers, string $token, int $timeSpent): Submission
    {
        $total = count($answers);
        $correct = 0;
        foreach ($answers as [$question, $selected]) {
            $correct += $this->grader->isCorrect($selected, $question->correct_answer) ? 1 : 0;
        }

        $submission = new Submission;
        $submission->forceFill([
            'quiz_id' => $quiz->id,
            'user_id' => $student->id,
            'enrollment_id' => null,
            'attempt_type' => AttemptType::Practice,
            'client_attempt_token' => $token,
            'score' => $this->grader->score($correct, $total),
            'question_count_snapshot' => $total,
            'correct_count' => $correct,
            'time_spent_seconds' => $timeSpent,
            'submitted_at' => now(),
        ])->save();

        foreach ($answers as $index => [$question, $selected]) {
            (new SubmissionAnswer)->forceFill([
                'submission_id' => $submission->id,
                'question_id' => $question->id,
                'question_position' => $index + 1,
                'question_content_snapshot' => $question->content,
                'choices_snapshot' => array_map(
                    fn (array $choice) => ['key' => $choice['key'], 'text' => $choice['text']],
                    $question->choices_json,
                ),
                'explanation_snapshot' => $question->explanation,
                'selected_answer' => $selected,
                'is_correct' => $this->grader->isCorrect($selected, $question->correct_answer),
                'correct_answer_snapshot' => $question->correct_answer,
            ])->save();
        }

        $rows = SubmissionAnswer::query()->where('submission_id', $submission->id)->orderBy('question_position')->get();
        $consistent = $rows->count() === $total
            && $rows->where('is_correct', true)->count() === $correct
            && $rows->pluck('question_position')->map(fn ($p) => (int) $p)->all() === range(1, $total)
            && $submission->score === $this->grader->score($correct, $total);
        if (! $consistent) {
            throw new RuntimeException('Bài nộp không nhất quán – đã hủy toàn bộ.');
        }

        return $submission;
    }
}
