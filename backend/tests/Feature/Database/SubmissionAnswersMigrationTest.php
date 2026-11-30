<?php

namespace Tests\Feature\Database;

use App\Models\Enrollment;
use App\Models\Question;
use App\Models\Quiz;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-1 – migration M2: bảng submission_answers (ERD_DATABASE_STATUS.md P3-D12, mục 4.7, 8.1, 9).
 *
 * Chạy trên SQLite :memory:. CHECK (JSON 4 phần tử, A–D, vị trí 1–20) chỉ tạo trên MySQL (mục 8.2) – ở đây kiểm tra
 * định nghĩa CHECK và việc SQLite không tạo; hành vi CHECK và kiểu JSON/CHAR kiểm chứng riêng trên MySQL.
 */
class SubmissionAnswersMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const M1 = 'database/migrations/2026_11_29_000002_alter_submissions_for_course_quiz_attempts.php';

    private const M2 = 'database/migrations/2026_11_29_000003_create_submission_answers_table.php';

    public function test_up_creates_columns_with_expected_nullability(): void
    {
        $columns = [];
        foreach (Schema::getColumns('submission_answers') as $column) {
            $columns[$column['name']] = [$column['type_name'], $column['nullable']];
        }

        // Kiểu theo SQLite: json → text, char → varchar, boolean → tinyint, tinyint unsigned → integer
        $this->assertSame([
            'id' => ['integer', false],
            'submission_id' => ['integer', false],
            'question_id' => ['integer', false],
            'question_position' => ['integer', false],
            'question_content_snapshot' => ['text', false],
            'choices_snapshot' => ['text', false],
            'explanation_snapshot' => ['text', false],
            'selected_answer' => ['varchar', true],
            'is_correct' => ['tinyint', false],
            'correct_answer_snapshot' => ['varchar', false],
            'created_at' => ['datetime', true],
            'updated_at' => ['datetime', true],
        ], $columns);
    }

    public function test_up_creates_unique_indexes_and_restrict_foreign_keys(): void
    {
        $indexes = [];
        foreach (Schema::getIndexes('submission_answers') as $index) {
            $indexes[$index['name']] = [$index['columns'], (bool) $index['unique']];
        }
        ksort($indexes);
        $this->assertSame([
            'primary' => [['id'], true],
            'submission_answers_submission_id_question_id_unique' => [['submission_id', 'question_id'], true],
            'submission_answers_submission_id_question_position_unique' => [['submission_id', 'question_position'], true],
        ], $indexes);

        $foreignKeys = [];
        foreach (Schema::getForeignKeys('submission_answers') as $foreignKey) {
            $foreignKeys[implode(',', $foreignKey['columns'])] = [$foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete']];
        }
        ksort($foreignKeys);
        $this->assertSame([
            'question_id' => ['questions', ['id'], 'restrict'],
            'submission_id' => ['submissions', ['id'], 'restrict'],
        ], $foreignKeys);
    }

    public function test_position_and_question_are_unique_within_a_submission_only(): void
    {
        [$submissionId, $questions] = $this->fixture();
        $otherSubmissionId = $this->insertSubmission();

        DB::table('submission_answers')->insert($this->answerRow($submissionId, $questions[0], 1));
        DB::table('submission_answers')->insert($this->answerRow($submissionId, $questions[1], 2));
        // Bài nộp khác được dùng lại cùng câu hỏi và cùng vị trí
        DB::table('submission_answers')->insert($this->answerRow($otherSubmissionId, $questions[0], 1));

        foreach ([
            'trùng vị trí' => $this->answerRow($submissionId, $questions[2], 1),
            'trùng câu hỏi' => $this->answerRow($submissionId, $questions[0], 3),
        ] as $case => $row) {
            try {
                DB::table('submission_answers')->insert($row);
                $this->fail("UNIQUE phải từ chối: {$case}.");
            } catch (UniqueConstraintViolationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(3, DB::table('submission_answers')->count());
    }

    public function test_foreign_keys_reject_unknown_parents_and_restrict_delete(): void
    {
        [$submissionId, $questions] = $this->fixture();
        DB::table('submission_answers')->insert($this->answerRow($submissionId, $questions[0], 1));

        $attempts = [
            'submission không tồn tại' => fn () => DB::table('submission_answers')->insert($this->answerRow($submissionId + 1000, $questions[1], 2)),
            'câu hỏi không tồn tại' => fn () => DB::table('submission_answers')->insert(
                ['question_id' => $questions[1]->id + 1000] + $this->answerRow($submissionId, $questions[1], 2)
            ),
            'xóa bài nộp còn câu trả lời' => fn () => DB::table('submissions')->where('id', $submissionId)->delete(),
            'xóa câu hỏi còn câu trả lời' => fn () => DB::table('questions')->where('id', $questions[0]->id)->delete(),
        ];
        foreach ($attempts as $case => $attempt) {
            try {
                $attempt();
                $this->fail("FK phải từ chối: {$case}.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage(), $case);
            }
        }

        $this->assertSame(1, DB::table('submission_answers')->count());
        $this->assertSame(1, DB::table('submissions')->where('id', $submissionId)->count());
        // Câu hỏi không có câu trả lời vẫn xóa được (FK chỉ chặn khi còn tham chiếu)
        $this->assertSame(1, DB::table('questions')->where('id', $questions[2]->id)->delete());
    }

    public function test_check_constraints_are_defined_for_mysql_only(): void
    {
        $this->assertSame([
            'chk_submission_answers_choices' => "JSON_TYPE(`choices_snapshot`) = 'ARRAY' AND JSON_LENGTH(`choices_snapshot`) = 4",
            'chk_submission_answers_correct_answer' => "`correct_answer_snapshot` COLLATE utf8mb4_bin IN ('A', 'B', 'C', 'D')",
            'chk_submission_answers_selected_answer' => "`selected_answer` IS NULL OR `selected_answer` COLLATE utf8mb4_bin IN ('A', 'B', 'C', 'D')",
            'chk_submission_answers_position' => '`question_position` BETWEEN 1 AND 20',
        ], (new ReflectionClass($this->m2()))->getConstant('CHECKS'));

        $sql = (string) DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'submission_answers'")->sql;
        $this->assertStringNotContainsString('chk_submission_answers', $sql);
    }

    public function test_up_refuses_when_m1_has_not_run(): void
    {
        $this->m2()->down();
        $this->load(self::M1)->down();

        try {
            $this->m2()->up();
            $this->fail('up() phải dừng khi M1 chưa chạy.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('chạy M1 trước', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasTable('submission_answers'));
    }

    public function test_up_refuses_when_table_already_exists(): void
    {
        try {
            $this->m2()->up();
            $this->fail('up() phải dừng khi bảng đã tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('submission_answers đã tồn tại', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('submission_answers'));
    }

    public function test_down_refuses_when_table_has_data(): void
    {
        [$submissionId, $questions] = $this->fixture();
        DB::table('submission_answers')->insert($this->answerRow($submissionId, $questions[0], 1));

        try {
            $this->m2()->down();
            $this->fail('down() phải dừng khi bảng có dữ liệu.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('đã có dữ liệu bài làm', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasTable('submission_answers'));
        $this->assertSame(1, DB::table('submission_answers')->count());
    }

    public function test_down_drops_only_its_table_and_is_safe_when_table_is_missing(): void
    {
        $submissionsColumns = Schema::getColumns('submissions');

        $this->m2()->down();
        $this->assertFalse(Schema::hasTable('submission_answers'));
        $this->assertSame($submissionsColumns, Schema::getColumns('submissions'));

        $this->m2()->down(); // không có bảng → không làm gì
        $this->assertFalse(Schema::hasTable('submission_answers'));

        $this->m2()->up();
        $this->assertTrue(Schema::hasTable('submission_answers'));
    }

    public function test_up_and_down_in_pretend_mode_do_not_change_schema(): void
    {
        $queries = array_column(DB::pretend(fn () => $this->m2()->down()), 'query');
        $this->assertContains('drop table "submission_answers"', $queries);
        $this->assertTrue(Schema::hasTable('submission_answers'));

        $this->m2()->down();

        $queries = array_column(DB::pretend(fn () => $this->m2()->up()), 'query');
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'create table "submission_answers"')));
        $this->assertContains(
            'create unique index "submission_answers_submission_id_question_position_unique" on "submission_answers" ("submission_id", "question_position")',
            $queries,
        );
        $this->assertFalse(Schema::hasTable('submission_answers'));
    }

    // ---------- Hỗ trợ ----------

    private function m2(): Migration
    {
        return $this->load(self::M2);
    }

    private function load(string $path): Migration
    {
        return require base_path($path);
    }

    /**
     * Bài nộp hợp lệ (enrollment + quiz approved) và 3 câu hỏi của quiz đó.
     *
     * @return array{0: int, 1: list<Question>}
     */
    private function fixture(): array
    {
        $quiz = Quiz::factory()->approved()->create();
        $questions = Question::factory()->count(3)->for($quiz)->create()->all();

        return [$this->insertSubmission($quiz), $questions];
    }

    private function insertSubmission(?Quiz $quiz = null): int
    {
        $enrollment = Enrollment::factory()->create();

        return DB::table('submissions')->insertGetId([
            'quiz_id' => ($quiz ?? Quiz::factory()->approved()->create())->id,
            'user_id' => $enrollment->user_id,
            'enrollment_id' => $enrollment->id,
            'attempt_type' => 'official',
            'client_attempt_token' => (string) Str::uuid(),
            'score' => '60.00',
            'question_count_snapshot' => 5,
            'correct_count' => 3,
            'time_spent_seconds' => 120,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function answerRow(int $submissionId, Question $question, int $position): array
    {
        return [
            'submission_id' => $submissionId,
            'question_id' => $question->id,
            'question_position' => $position,
            'question_content_snapshot' => 'Nội dung câu hỏi',
            'choices_snapshot' => json_encode([
                ['key' => 'A', 'text' => 'Lựa chọn A'], ['key' => 'B', 'text' => 'Lựa chọn B'],
                ['key' => 'C', 'text' => 'Lựa chọn C'], ['key' => 'D', 'text' => 'Lựa chọn D'],
            ]),
            'explanation_snapshot' => 'Giải thích',
            'selected_answer' => null,
            'is_correct' => false,
            'correct_answer_snapshot' => 'A',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
