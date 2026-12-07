<?php

namespace Tests\Feature\Database;

use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * QUIZ-CÁ-NHÂN C1 – migration cho phép submissions.enrollment_id NULL (bài làm practice của quiz cá nhân).
 *
 * Chạy trên SQLite :memory: (phpunit.xml); RefreshDatabase đã chạy migration, down()/up() chạy trong transaction của
 * từng test. CHECK `chk_submissions_enrollment_practice` chỉ tạo trên MySQL/MariaDB (mục 8.2) – ở đây chỉ kiểm tra
 * SQLite không tạo; hành vi CHECK trên MySQL kiểm chứng riêng trên database kiểm thử MySQL.
 */
class PersonalPracticeSubmissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_07_000001_allow_personal_practice_submissions.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Test migration quiz cá nhân chỉ chạy trên SQLite.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_up_makes_enrollment_id_nullable_and_keeps_keys(): void
    {
        $columns = $this->columns();
        $this->assertTrue($columns['enrollment_id']['nullable'], 'enrollment_id cho phép NULL');
        $this->assertFalse($columns['attempt_type']['nullable'], 'attempt_type vẫn NOT NULL');

        $this->assertSame([
            'enrollment_id,user_id' => ['enrollments', ['id', 'user_id'], 'no action'],
            'quiz_id' => ['quizzes', ['id'], 'restrict'],
            'user_id' => ['users', ['id'], 'restrict'],
        ], $this->foreignKeys(), 'Giữ nguyên FK ghép và FK restrict');

        $indexes = $this->indexes();
        $this->assertSame([['user_id', 'client_attempt_token'], true], $indexes['submissions_user_id_client_attempt_token_unique']);
        $this->assertSame([['enrollment_id', 'user_id'], false], $indexes['submissions_enrollment_id_user_id_index']);
        $this->assertSame([['enrollment_id', 'submitted_at'], false], $indexes['submissions_enrollment_id_submitted_at_index']);
    }

    public function test_practice_row_without_enrollment_is_accepted(): void
    {
        $user = User::factory()->create();
        $quiz = Quiz::factory()->create();

        DB::table('submissions')->insert($this->row($user->id, $quiz->id, null, 'practice'));

        $this->assertSame(1, DB::table('submissions')->whereNull('enrollment_id')->count());
    }

    public function test_composite_foreign_key_still_enforced_when_enrollment_is_set(): void
    {
        $enrollment = Enrollment::factory()->create();
        $other = User::factory()->create();
        $quiz = Quiz::factory()->approved()->create();

        try {
            DB::table('submissions')->insert($this->row($other->id, $quiz->id, $enrollment->id, 'official'));
            $this->fail('Bài làm gắn enrollment của người khác phải bị từ chối.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }

        DB::table('submissions')->insert($this->row($enrollment->user_id, $quiz->id, $enrollment->id, 'official'));
        $this->assertSame(1, DB::table('submissions')->count());
    }

    public function test_check_constraint_is_not_created_on_sqlite(): void
    {
        $sql = (string) DB::table('sqlite_master')->where('type', 'table')->where('name', 'submissions')->value('sql');

        $this->assertStringNotContainsString('chk_submissions_enrollment_practice', $sql);
    }

    public function test_down_restores_not_null_and_up_round_trips(): void
    {
        $after = [$this->columns(), $this->indexes(), $this->foreignKeys()];

        $this->load()->down();

        $this->assertFalse($this->columns()['enrollment_id']['nullable'], 'down() đưa enrollment_id về NOT NULL');
        $this->assertSame($after[1], $this->indexes(), 'down() giữ chỉ mục');
        $this->assertSame($after[2], $this->foreignKeys(), 'down() giữ khóa ngoại');

        $this->load()->up();

        $this->assertSame($after, [$this->columns(), $this->indexes(), $this->foreignKeys()]);
    }

    public function test_down_keeps_existing_course_submissions(): void
    {
        $enrollment = Enrollment::factory()->create();
        $quiz = Quiz::factory()->approved()->create();
        DB::table('submissions')->insert($this->row($enrollment->user_id, $quiz->id, $enrollment->id, 'official'));

        $this->load()->down();

        $this->assertSame(1, DB::table('submissions')->count(), 'Không xóa bài làm khóa học');
    }

    public function test_down_refuses_when_personal_submissions_exist(): void
    {
        $user = User::factory()->create();
        $quiz = Quiz::factory()->create();
        DB::table('submissions')->insert($this->row($user->id, $quiz->id, null, 'practice'));

        $this->assertRefuses(fn () => $this->load()->down(), 'Không thể rollback');
        $this->assertTrue($this->columns()['enrollment_id']['nullable'], 'Không đổi schema khi từ chối');
        $this->assertSame(1, DB::table('submissions')->count(), 'Không xóa dữ liệu');
    }

    public function test_up_refuses_when_already_applied(): void
    {
        $before = [$this->columns(), $this->indexes(), $this->foreignKeys()];

        $this->assertRefuses(fn () => $this->load()->up(), 'đã cho phép NULL');
        $this->assertSame($before, [$this->columns(), $this->indexes(), $this->foreignKeys()]);
    }

    // ---------- Trợ giúp ----------

    private function load(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    private function assertRefuses(\Closure $action, string $expected): void
    {
        try {
            $action();
            $this->fail('Migration phải dừng: '.$expected);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($expected, $exception->getMessage());
        }
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $quizId, ?int $enrollmentId, string $attemptType): array
    {
        return [
            'quiz_id' => $quizId,
            'user_id' => $userId,
            'enrollment_id' => $enrollmentId,
            'attempt_type' => $attemptType,
            'client_attempt_token' => (string) Str::uuid(),
            'score' => '80.00',
            'question_count_snapshot' => 5,
            'correct_count' => 4,
            'time_spent_seconds' => 60,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** @return array<string, array{type_name: string, nullable: bool}> */
    private function columns(): array
    {
        $columns = [];
        foreach (Schema::getColumns('submissions') as $column) {
            $columns[$column['name']] = ['type_name' => $column['type_name'], 'nullable' => (bool) $column['nullable']];
        }

        return $columns;
    }

    /** @return array<string, array{0: list<string>, 1: bool}> */
    private function indexes(): array
    {
        $indexes = [];
        foreach (Schema::getIndexes('submissions') as $index) {
            $indexes[$index['name']] = [$index['columns'], (bool) $index['unique']];
        }
        ksort($indexes);

        return $indexes;
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> */
    private function foreignKeys(): array
    {
        $result = [];
        foreach (Schema::getForeignKeys('submissions') as $foreignKey) {
            $result[implode(',', $foreignKey['columns'])] = [
                $foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete'],
            ];
        }
        ksort($result);

        return $result;
    }
}
