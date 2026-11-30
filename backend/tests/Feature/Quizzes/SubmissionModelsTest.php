<?php

namespace Tests\Feature\Quizzes;

use App\Enums\AttemptType;
use App\Enums\EnrollmentStatus;
use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\SubmissionAnswer;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * P0.3-1 – enum AttemptType, model Submission/SubmissionAnswer, quan hệ Enrollment::submissions() và factory
 * (đối chiếu migration 2026_11_29_000002/000003). Chạy trên SQLite :memory:.
 */
class SubmissionModelsTest extends TestCase
{
    use RefreshDatabase;

    public function test_attempt_type_values_match_migration_enum(): void
    {
        $this->assertSame(['official', 'practice'], AttemptType::values());
        $this->assertSame(AttemptType::Official, AttemptType::from('official'));
        $this->assertSame(AttemptType::Practice, AttemptType::from('practice'));
    }

    public function test_submission_factory_creates_valid_row_with_user_from_enrollment(): void
    {
        $submission = Submission::factory()->create();

        $this->assertSame($submission->enrollment->user_id, $submission->user_id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $submission->client_attempt_token);
        $this->assertSame(AttemptType::Practice, Submission::factory()->practice()->create()->attempt_type);
    }

    public function test_submission_casts(): void
    {
        $submission = Submission::factory()->create([
            'score' => 66.666, 'question_count_snapshot' => '6', 'correct_count' => '4', 'time_spent_seconds' => '90',
        ])->fresh();

        $this->assertSame(AttemptType::Official, $submission->attempt_type);
        $this->assertSame('66.67', $submission->score);
        $this->assertSame(6, $submission->question_count_snapshot);
        $this->assertSame(4, $submission->correct_count);
        $this->assertSame(90, $submission->time_spent_seconds);
        $this->assertInstanceOf(Carbon::class, $submission->submitted_at);
    }

    public function test_submission_relationships(): void
    {
        $enrollment = Enrollment::factory()->create();
        $quiz = Quiz::factory()->approved()->create();
        $submission = Submission::factory()->for($enrollment)->create(['quiz_id' => $quiz->id]);
        $second = SubmissionAnswer::factory()->for($submission)->create(['question_position' => 2]);
        $first = SubmissionAnswer::factory()->for($submission)->create(['question_position' => 1]);

        $this->assertTrue($submission->quiz->is($quiz));
        $this->assertTrue($submission->user->is($enrollment->user));
        $this->assertTrue($submission->enrollment->is($enrollment));
        $this->assertSame([$first->id, $second->id], $submission->answers->pluck('id')->all(), 'answers theo question_position');
        $this->assertTrue($enrollment->submissions->first()->is($submission));
        $this->assertTrue($enrollment->user->submissions->first()->is($submission));
    }

    public function test_submission_keeps_soft_deleted_quiz_for_history(): void
    {
        $submission = Submission::factory()->create();
        $submission->quiz->delete();

        $this->assertNotNull($submission->fresh()->quiz);
        $this->assertTrue($submission->fresh()->quiz->trashed());
    }

    public function test_submission_hides_owner_enrollment_and_token_when_serialized(): void
    {
        $array = Submission::factory()->create()->toArray();

        foreach (['user_id', 'enrollment_id', 'client_attempt_token'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $array);
        }
        $this->assertSame('official', $array['attempt_type']);
        $this->assertSame('80.00', $array['score']);
    }

    public function test_submission_and_answer_reject_mass_assignment(): void
    {
        foreach ([fn () => new Submission(['score' => 100]), fn () => new SubmissionAnswer(['is_correct' => true])] as $make) {
            try {
                $make();
                $this->fail('Không cột nào được gán hàng loạt.');
            } catch (MassAssignmentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_answer_factory_casts_and_relationships(): void
    {
        $question = Question::factory()->create();
        $answer = SubmissionAnswer::factory()->create(['question_id' => $question->id, 'question_position' => '3'])->fresh();

        $this->assertSame(3, $answer->question_position);
        $this->assertTrue($answer->is_correct);
        $this->assertSame([
            ['key' => 'A', 'text' => 'Lựa chọn A'], ['key' => 'B', 'text' => 'Lựa chọn B'],
            ['key' => 'C', 'text' => 'Lựa chọn C'], ['key' => 'D', 'text' => 'Lựa chọn D'],
        ], $answer->choices_snapshot);
        $this->assertTrue($answer->question->is($question));
        $this->assertTrue($answer->submission->answers->first()->is($answer));

        $this->assertFalse(SubmissionAnswer::factory()->wrong()->create()->fresh()->is_correct);
        $skipped = SubmissionAnswer::factory()->skipped()->create()->fresh();
        $this->assertNull($skipped->selected_answer);
        $this->assertFalse($skipped->is_correct);
    }

    public function test_existing_enrollment_and_user_behaviour_is_unchanged(): void
    {
        $enrollment = Enrollment::factory()->create();

        $this->assertSame(EnrollmentStatus::InProgress, $enrollment->fresh()->status);
        $this->assertCount(0, $enrollment->submissions);
        $this->assertSame([], (new Enrollment)->getFillable());
        $this->assertInstanceOf(User::class, $enrollment->user);
    }
}
