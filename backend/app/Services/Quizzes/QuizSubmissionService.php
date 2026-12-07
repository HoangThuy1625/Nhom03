<?php

namespace App\Services\Quizzes;

use App\Enums\AttemptType;
use App\Enums\EnrollmentStatus;
use App\Exceptions\QuizSubmissionException;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use App\Services\Certificates\CertificateIssuer;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Nộp bài quiz khóa học một lần, chấm ở server, idempotent theo (user_id, client_attempt_token)
 * (ERD mục 4.7 – P3-D2/D12/D13/D18/D19/D20, N1/N2/N9).
 *
 *  1. Định dạng đã kiểm ở SubmitQuizRequest; token đã chuyển chữ thường.
 *  2. Tra token theo người gọi. Có → REPLAY: chỉ so với dữ liệu đã lưu (khóa học, quiz, thời gian làm, toàn bộ cặp
 *     question_id/selected_answer) – không đọc quiz/câu hỏi hiện tại, không ghi gì → 200, khác → 409.
 *  3. Chưa có → request mới: QuizAttemptResolver (404) và đối chiếu câu trả lời với câu hỏi của quiz (422).
 *  4. DB::transaction(attempts: 3): khóa enrollment → tra lại token bằng đọc có khóa (có → replay) → kiểm tra lại quiz và
 *     câu trả lời → attempt_type theo status đã khóa → INSERT submission + đủ n answer kèm snapshot → kiểm tra liên dòng.
 *     201 chỉ trả sau khi transaction commit.
 *  5. Ngoài transaction: trùng UNIQUE → đọc lại theo token → replay; lỗi tranh chấp (deadlock/lock wait) đã hết lượt thử
 *     → đọc lại → replay, không thấy → 503 submission_busy. Mọi lỗi khác ném lại nguyên trạng.
 *
 *  6. Chứng chỉ (P0.3-3B, mục 4.7 bước 7 / 4.8): sau khi có kết quả – bài mới 201 hoặc mọi nhánh replay 200 – và
 *     bài là official, gọi CertificateIssuer trong transaction RIÊNG qua DB::afterCommit (chạy ngay khi không còn
 *     transaction mở; hoãn tới khi commit nếu có transaction bao ngoài). Lỗi cấp chứng chỉ chỉ ghi log an toàn
 *     (issueSafely) – không đổi HTTP status, không ảnh hưởng bài nộp đã lưu. Nhánh lỗi (404/409/422/503) không gọi.
 *     Bài practice (enrollment đã completed) không gọi logic cấp chứng chỉ (mục 4.7).
 *
 * Không ghi log token hay câu trả lời.
 */
class QuizSubmissionService
{
    public const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly QuizAttemptResolver $resolver,
        private readonly QuizGrader $grader,
        private readonly ConcurrencyErrorDetector $concurrency,
        private readonly CertificateIssuer $certificates,
    ) {}

    /**
     * @param  array{client_attempt_token: string, time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: ?string}>}  $data
     * @return array{Submission, bool} [bài nộp, có vừa tạo mới hay không]
     */
    public function submit(User $student, string $courseId, string $quizId, array $data): array
    {
        [$submission, $created] = $this->record($student, $courseId, $quizId, $data);

        if ($submission->attempt_type === AttemptType::Official) {
            $enrollmentId = (int) $submission->enrollment_id;
            DB::afterCommit(fn () => $this->certificates->issueSafely($enrollmentId));
        }

        return [$submission, $created];
    }

    /**
     * Ghi nhận bài nộp (bước 1–5) – chỉ trả về sau khi transaction ghi bài đã commit hoặc đã rollback và đọc lại bài
     * đã commit của request song song.
     *
     * @param  array{client_attempt_token: string, time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: ?string}>}  $data
     * @return array{Submission, bool}
     */
    private function record(User $student, string $courseId, string $quizId, array $data): array
    {
        $token = $data['client_attempt_token'];

        $existing = $this->findByToken($student, $token);
        if ($existing !== null) {
            return [$this->replay($existing, $courseId, $quizId, $data), false];
        }

        // Request mới: 404 / 422 trước khi mở transaction
        $initial = $this->resolver->resolve($student, $courseId, $quizId);
        $this->orderedAnswers($initial, $data['answers']);

        try {
            [$submission, $created] = DB::transaction(function () use ($student, $courseId, $quizId, $data, $token, $initial): array {
                $enrollment = Enrollment::query()->whereKey($initial->enrollment->id)->lockForUpdate()->first();
                if ($enrollment === null || (int) $enrollment->user_id !== (int) $student->id) {
                    abort(404, QuizAttemptResolver::NOT_FOUND);
                }

                // Đọc sau khi đã chờ khóa phải là đọc có khóa để thấy bản đã commit mới nhất (mục 4.2.2)
                $locked = Submission::query()->where('user_id', $student->id)->where('client_attempt_token', $token)
                    ->lockForUpdate()->first();
                if ($locked !== null) {
                    return [$locked, false];
                }

                // Kiểm tra lại khóa học, quiz và câu hỏi SAU khi khóa (quiz có thể vừa bị gỡ liên kết/xóa mềm)
                $attempt = $this->resolver->resolve($student, $courseId, $quizId);

                return [$this->store($enrollment, $attempt, $this->orderedAnswers($attempt, $data['answers']), $token, $data['time_spent_seconds']), true];
            }, self::TRANSACTION_ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            // Request song song cùng token đã commit trước (transaction đã rollback toàn bộ): đọc lại bằng câu SELECT mới
            $found = $this->findByToken($student, $token) ?? throw $exception;

            return [$this->replay($found, $courseId, $quizId, $data), false];
        } catch (QueryException|DeadlockException $exception) {
            if (! $this->concurrency->causedByConcurrencyError($exception)) {
                throw $exception;
            }
            $found = $this->findByToken($student, $token) ?? throw QuizSubmissionException::busy();

            return [$this->replay($found, $courseId, $quizId, $data), false];
        }

        if (! $created) {
            return [$this->replay($submission, $courseId, $quizId, $data), false];
        }

        return [$submission->load(['enrollment', 'answers']), true];
    }

    private function findByToken(User $student, string $token): ?Submission
    {
        return Submission::query()->where('user_id', $student->id)->where('client_attempt_token', $token)->first();
    }

    /**
     * Nhánh replay: so sánh HOÀN TOÀN với dữ liệu đã lưu, không đọc quiz/câu hỏi hiện tại, không ghi gì.
     *
     * @param  array{time_spent_seconds: int, answers: list<array{question_id: int, selected_answer: ?string}>}  $data
     */
    private function replay(Submission $submission, string $courseId, string $quizId, array $data): Submission
    {
        $submission->loadMissing(['enrollment', 'answers']);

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

        // Bài quiz cá nhân (không enrollment) cùng token → không phải bài của API quiz khóa học → xung đột, không lỗi 500
        $equivalent = $submission->enrollment !== null
            && $this->parseId($courseId) === (int) $submission->enrollment->course_id
            && $this->parseId($quizId) === (int) $submission->quiz_id
            && (int) $data['time_spent_seconds'] === $submission->time_spent_seconds
            && count($sent) === count($data['answers']) // question_id trùng trong request → xung đột
            && $sent === $stored;

        if (! $equivalent) {
            throw QuizSubmissionException::tokenConflict();
        }

        return $submission;
    }

    /**
     * Đối chiếu câu trả lời của request mới với câu hỏi của quiz: không trùng, không ngoài quiz, đủ đúng số câu.
     * Trả về [Question, selected_answer] theo thứ tự questions.id tăng dần (thứ tự hiển thị).
     *
     * @param  list<array{question_id: int, selected_answer: ?string}>  $answers
     * @return list<array{Question, ?string}>
     */
    private function orderedAnswers(QuizAttempt $attempt, array $answers): array
    {
        $selected = [];
        foreach ($answers as $answer) {
            if (array_key_exists($answer['question_id'], $selected)) {
                throw ValidationException::withMessages(['answers' => 'Mỗi câu hỏi chỉ được trả lời một lần.']);
            }
            $selected[$answer['question_id']] = $answer['selected_answer'];
        }

        $questionIds = $attempt->questions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $sentIds = array_keys($selected);
        sort($sentIds);
        if ($sentIds !== $questionIds) {
            throw ValidationException::withMessages(['answers' => 'Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.']);
        }

        return $attempt->questions->map(fn (Question $question) => [$question, $selected[$question->id]])->values()->all();
    }

    /**
     * INSERT bài nộp + đủ n câu trả lời kèm snapshot, rồi kiểm tra liên dòng (mục 4.7) – vi phạm → ném lỗi, rollback.
     *
     * @param  list<array{Question, ?string}>  $answers
     */
    private function store(Enrollment $enrollment, QuizAttempt $attempt, array $answers, string $token, int $timeSpent): Submission
    {
        $total = count($answers);
        $correct = 0;
        foreach ($answers as [$question, $selected]) {
            $correct += $this->grader->isCorrect($selected, $question->correct_answer) ? 1 : 0;
        }

        $submission = new Submission;
        $submission->forceFill([
            'quiz_id' => $attempt->quiz->id,
            'user_id' => $enrollment->user_id,
            'enrollment_id' => $enrollment->id,
            'attempt_type' => $enrollment->status === EnrollmentStatus::Completed ? AttemptType::Practice : AttemptType::Official,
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

        $this->assertConsistent($submission, $total, $correct);

        return $submission;
    }

    /**
     * Kiểm tra liên dòng trước COMMIT (CHECK của MySQL chỉ ràng buộc trong một dòng): số dòng, số câu đúng, điểm, vị trí
     * liên tục 1…n.
     */
    private function assertConsistent(Submission $submission, int $total, int $correct): void
    {
        $rows = SubmissionAnswer::query()->where('submission_id', $submission->id)->orderBy('question_position')->get();
        $consistent = $rows->count() === $total
            && $rows->where('is_correct', true)->count() === $correct
            && $rows->pluck('question_position')->map(fn ($p) => (int) $p)->all() === range(1, $total)
            && $submission->score === $this->grader->score($correct, $total);

        if (! $consistent) {
            throw new RuntimeException('Bài nộp không nhất quán – đã hủy toàn bộ.');
        }
    }

    private function parseId(string $value): ?int
    {
        $id = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }
}
