<?php

namespace Tests\Feature\Database;

use App\Models\Enrollment;
use App\Models\Quiz;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-1 – migration M1: sửa bảng submissions (ERD_DATABASE_STATUS.md P3-D2/D12/D16/D17, mục 4.7, 8.1, 9).
 *
 * Chạy trên SQLite :memory: (phpunit.xml). CHECK chỉ tạo trên MySQL (mục 8.2) – ở đây kiểm tra định nghĩa CHECK và
 * việc SQLite không tạo; kiểu cột MySQL (DECIMAL(5,2), INT UNSIGNED, CHAR(36), ENUM), CHECK, NO ACTION và DDL không
 * transactional kiểm chứng riêng trên database kiểm thử MySQL.
 */
class SubmissionsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const M0 = 'database/migrations/2026_11_29_000001_add_id_user_id_unique_to_enrollments_table.php';

    private const M1 = 'database/migrations/2026_11_29_000002_alter_submissions_for_course_quiz_attempts.php';

    private const M2 = 'database/migrations/2026_11_29_000003_create_submission_answers_table.php';

    /** Migration sau M1 (quiz cá nhân: enrollment_id nullable) – hoàn tác ở setUp để test đúng schema M1 để lại */
    private const PERSONAL_PRACTICE = 'database/migrations/2026_12_07_000001_allow_personal_practice_submissions.php';

    private const ORIGINAL_COLUMNS = ['id', 'quiz_id', 'user_id', 'score', 'time_spent_seconds', 'submitted_at'];

    private const NEW_COLUMNS = [
        'enrollment_id', 'attempt_type', 'client_attempt_token', 'question_count_snapshot', 'correct_count',
        'created_at', 'updated_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase chạy mọi migration; bỏ thay đổi của migration quiz cá nhân (chạy sau M1) để các test dưới đây
        // kiểm tra đúng schema M1 tạo ra. Thực hiện trong transaction của từng test (SQLite DDL có transaction).
        (require base_path(self::PERSONAL_PRACTICE))->down();
    }

    // ---------- Schema sau M1 ----------

    public function test_up_adds_new_columns_and_keeps_original_ones(): void
    {
        $columns = $this->columns();

        $this->assertSame([...self::ORIGINAL_COLUMNS, ...self::NEW_COLUMNS], array_keys($columns));
        foreach (['enrollment_id', 'attempt_type', 'client_attempt_token', 'question_count_snapshot', 'correct_count'] as $column) {
            $this->assertFalse($columns[$column]['nullable'], "{$column} phải NOT NULL");
            $this->assertNull($columns[$column]['default'], "{$column} không có giá trị mặc định");
        }
        $this->assertTrue($columns['created_at']['nullable']);
        $this->assertTrue($columns['updated_at']['nullable']);
        // Kiểu theo SQLite: decimal → numeric, char/enum → varchar, tinyint/int unsigned → integer
        $this->assertSame('numeric', $columns['score']['type_name']);
        $this->assertSame('integer', $columns['time_spent_seconds']['type_name']);
        $this->assertSame('varchar', $columns['attempt_type']['type_name']);
        $this->assertSame('varchar', $columns['client_attempt_token']['type_name']);
    }

    public function test_up_creates_expected_indexes_and_foreign_keys(): void
    {
        $this->assertSame([
            'primary' => [['id'], true],
            'submissions_enrollment_id_submitted_at_index' => [['enrollment_id', 'submitted_at'], false],
            'submissions_enrollment_id_user_id_index' => [['enrollment_id', 'user_id'], false],
            'submissions_user_id_client_attempt_token_unique' => [['user_id', 'client_attempt_token'], true],
        ], $this->indexes());

        $this->assertSame([
            'enrollment_id,user_id' => ['enrollments', ['id', 'user_id'], 'no action'],
            'quiz_id' => ['quizzes', ['id'], 'restrict'],
            'user_id' => ['users', ['id'], 'restrict'],
        ], $this->foreignKeys());
        $this->assertTrue(Schema::hasIndex('enrollments', 'enrollments_id_user_id_unique'));
    }

    public function test_enrollment_id_and_attempt_type_are_required(): void
    {
        [$enrollment, $quiz] = $this->fixture();

        foreach (['enrollment_id', 'attempt_type'] as $column) {
            $row = $this->submissionRow($enrollment, $quiz);
            unset($row[$column]);
            try {
                DB::table('submissions')->insert($row);
                $this->fail("Thiếu {$column} phải bị từ chối.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('NOT NULL constraint failed: submissions.'.$column, $exception->getMessage());
            }
        }
        $this->assertSame(0, DB::table('submissions')->count());
    }

    public function test_client_attempt_token_is_unique_per_user_only(): void
    {
        [$enrollment, $quiz] = $this->fixture();
        $other = Enrollment::factory()->create();
        $token = (string) Str::uuid();

        DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz, ['client_attempt_token' => $token]));
        DB::table('submissions')->insert($this->submissionRow($other, $quiz, ['client_attempt_token' => $token]));
        $this->assertSame(2, DB::table('submissions')->count());

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz, ['client_attempt_token' => $token]));
    }

    public function test_composite_foreign_key_requires_enrollment_of_the_same_user(): void
    {
        [$enrollment, $quiz] = $this->fixture();
        $other = Enrollment::factory()->create();

        DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz));

        foreach ([
            'enrollment của người khác' => ['enrollment_id' => $other->id],
            'enrollment không tồn tại' => ['enrollment_id' => $other->id + 1000],
        ] as $case => $overrides) {
            try {
                DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz, $overrides));
                $this->fail("FK ghép phải từ chối: {$case}.");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage(), $case);
            }
        }

        // NO ACTION: không xóa được enrollment còn bài làm
        $this->expectException(QueryException::class);
        DB::table('enrollments')->where('id', $enrollment->id)->delete();
    }

    public function test_quiz_and_user_foreign_keys_restrict_delete(): void
    {
        [$enrollment, $quiz] = $this->fixture();
        DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz));

        // user_id: chỉ kiểm tra metadata – user còn bị enrollments (restrict) giữ nên xóa user không cô lập được FK này
        $this->assertSame('restrict', $this->foreignKeys()['user_id'][2]);

        try {
            DB::table('quizzes')->where('id', $quiz->id)->delete();
            $this->fail('Xóa quiz còn bài làm phải bị chặn.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('submissions')->count());
    }

    public function test_check_constraints_are_defined_for_mysql_only(): void
    {
        $this->assertSame([
            'chk_submissions_score' => '`score` BETWEEN 0 AND 100',
            'chk_submissions_question_count' => '`question_count_snapshot` BETWEEN 5 AND 20',
            'chk_submissions_correct_count' => '`correct_count` <= `question_count_snapshot`',
            'chk_submissions_time_spent' => '`time_spent_seconds` BETWEEN 0 AND 86400',
        ], (new ReflectionClass($this->m1()))->getConstant('CHECKS'));

        // SQLite (mục 8.2): không tạo CHECK – quy tắc tương đương kiểm tra ở backend
        $this->assertStringNotContainsString('chk_submissions', $this->tableSql());
    }

    // ---------- Guard của up() ----------

    public function test_up_refuses_when_submissions_has_data(): void
    {
        $this->rollbackToBeforeM1();
        [$enrollment, $quiz] = $this->fixture();
        DB::table('submissions')->insert([
            'quiz_id' => $quiz->id, 'user_id' => $enrollment->user_id, 'score' => 80, 'time_spent_seconds' => 60,
            'submitted_at' => now(),
        ]);

        $this->assertUpRefused('đã có dữ liệu');
        $this->assertSame(self::ORIGINAL_COLUMNS, Schema::getColumnListing('submissions'));
    }

    public function test_up_refuses_without_m0_index(): void
    {
        $this->rollbackToBeforeM1();
        $this->load(self::M0)->down();

        $this->assertUpRefused('thiếu chỉ mục enrollments_id_user_id_unique');
        $this->assertSame(self::ORIGINAL_COLUMNS, Schema::getColumnListing('submissions'));
    }

    public function test_up_refuses_when_a_new_column_already_exists(): void
    {
        $this->rollbackToBeforeM1();
        Schema::table('submissions', fn (Blueprint $table) => $table->unsignedTinyInteger('correct_count')->nullable());

        $this->assertUpRefused('cột correct_count');
    }

    public function test_up_refuses_when_original_foreign_key_was_already_changed(): void
    {
        $this->rollbackToBeforeM1();
        $this->replaceSingleForeignKeys(['quiz_id'], restrict: true);

        $this->assertUpRefused('FK submissions.quiz_id không ở trạng thái gốc (cascade), hiện là restrict');
    }

    public function test_up_refuses_when_already_applied(): void
    {
        $before = $this->signature();
        $this->assertUpRefused('trạng thái dở dang');
        $this->assertSame($before, $this->signature());
    }

    // ---------- Guard của down() ----------

    public function test_down_refuses_while_submission_answers_exists(): void
    {
        $before = $this->signature();

        try {
            $this->m1()->down();
            $this->fail('down() phải dừng khi còn submission_answers.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rollback M2 trước', $exception->getMessage());
        }
        $this->assertSame($before, $this->signature());
    }

    public function test_down_refuses_when_submissions_has_data(): void
    {
        $this->load(self::M2)->down();
        [$enrollment, $quiz] = $this->fixture();
        DB::table('submissions')->insert($this->submissionRow($enrollment, $quiz));
        $before = $this->signature();

        try {
            $this->m1()->down();
            $this->fail('down() phải dừng khi đã có bài làm.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('đã có dữ liệu bài làm', $exception->getMessage());
        }
        $this->assertSame($before, $this->signature());
    }

    public function test_down_refuses_when_original_foreign_key_is_missing(): void
    {
        $this->rollbackToBeforeM1();
        Schema::table('submissions', fn (Blueprint $table) => $table->dropForeign(['quiz_id']));

        try {
            $this->m1()->down();
            $this->fail('down() phải dừng khi không xác định được trạng thái FK quiz_id.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('FK submissions.quiz_id không tồn tại', $exception->getMessage());
        }
    }

    // ---------- Rollback, trạng thái dở dang, pretend ----------

    public function test_down_restores_original_schema_and_up_reapplies(): void
    {
        $applied = $this->signature();

        $this->rollbackToBeforeM1();

        $this->assertSame(self::ORIGINAL_COLUMNS, array_keys($this->columns()));
        $this->assertSame('float', $this->columns()['score']['type_name']);
        $this->assertSame('integer', $this->columns()['time_spent_seconds']['type_name']);
        $this->assertSame(['primary' => [['id'], true]], $this->indexes());
        $this->assertSame([
            'quiz_id' => ['quizzes', ['id'], 'cascade'],
            'user_id' => ['users', ['id'], 'cascade'],
        ], $this->foreignKeys());
        $this->assertTrue(Schema::hasIndex('enrollments', 'enrollments_id_user_id_unique'), 'Không được xóa chỉ mục M0');

        $this->m1()->up();
        $this->load(self::M2)->up();

        $this->assertSame($applied, $this->signature());
    }

    /**
     * Thứ tự down() (S5.4b-22a-F1): FK quiz_id/user_id phải được gỡ TRƯỚC khi xóa UNIQUE(user_id, client_attempt_token) –
     * trên MySQL UNIQUE này là chỉ mục hỗ trợ FK user_id (lỗi 1553 nếu xóa khi FK còn). SQLite không có cơ chế chỉ mục
     * hỗ trợ FK của MySQL nên test chỉ kiểm tra THỨ TỰ câu lệnh thực thi; hành vi MySQL kiểm chứng riêng trên MySQL.
     */
    public function test_down_drops_restrict_foreign_keys_before_token_unique_and_restores_cascade_last(): void
    {
        $this->load(self::M2)->down();
        $executed = [];
        DB::listen(function ($query) use (&$executed) {
            $executed[] = $query->sql;
        });

        $this->m1()->down();

        $dropToken = $this->firstIndexOf($executed, 'drop index "submissions_user_id_client_attempt_token_unique"');
        $dropEnrollmentIndex = $this->firstIndexOf($executed, 'drop index "submissions_enrollment_id_user_id_index"');
        $this->assertNotNull($dropToken, 'down() phải xóa UNIQUE token.');
        $this->assertNotNull($dropEnrollmentIndex);

        // Lần dựng lại bảng gần nhất TRƯỚC khi xóa UNIQUE: không còn FK nào (đã gỡ FK ghép rồi FK restrict)
        $rebuildsBeforeDrop = array_filter(
            array_slice($executed, 0, $dropToken, true),
            fn (string $sql) => str_starts_with($sql, 'create table "__temp__submissions"'),
        );
        $this->assertNotEmpty($rebuildsBeforeDrop);
        $lastRebuild = end($rebuildsBeforeDrop);
        $this->assertStringNotContainsString('references "users"', $lastRebuild);
        $this->assertStringNotContainsString('references "quizzes"', $lastRebuild);
        $this->assertStringNotContainsString('references "enrollments"', $lastRebuild);
        // Trước đó vẫn còn một lần dựng lại giữ FK restrict (bước gỡ FK ghép), chứng tỏ FK restrict bị gỡ ở bước riêng
        $this->assertNotEmpty(array_filter(
            $rebuildsBeforeDrop,
            fn (string $sql) => str_contains($sql, 'references "users"("id") on delete restrict'),
        ));

        // FK cascade gốc chỉ được tạo lại SAU khi đã xóa chỉ mục và cột của M1
        $restoreCascade = $this->lastIndexOf($executed, 'references "users"("id") on delete cascade');
        $this->assertNotNull($restoreCascade);
        $this->assertGreaterThan(max($dropToken, $dropEnrollmentIndex), $restoreCascade);
        $this->assertGreaterThan($this->firstIndexOf($executed, 'alter table "submissions" drop column "enrollment_id"'), $restoreCascade);

        // Kết quả cuối: schema gốc, chỉ mục M0 không bị đụng
        $this->assertSame(self::ORIGINAL_COLUMNS, array_keys($this->columns()));
        $this->assertSame(['primary' => [['id'], true]], $this->indexes());
        $this->assertSame([
            'quiz_id' => ['quizzes', ['id'], 'cascade'],
            'user_id' => ['users', ['id'], 'cascade'],
        ], $this->foreignKeys());
        $this->assertTrue(Schema::hasIndex('enrollments', 'enrollments_id_user_id_unique'));
        $this->assertFalse($this->containsSql($executed, 'enrollments_id_user_id_unique'), 'down() không được chạm chỉ mục M0.');
    }

    public function test_down_cleans_up_after_up_stopped_before_composite_foreign_key(): void
    {
        $this->rollbackToBeforeM1();
        $original = $this->signature();
        // Mô phỏng up() dừng sau bước 2 (FK restrict, cột, chỉ mục đã tạo; chưa có FK ghép)
        $this->replaceSingleForeignKeys(['quiz_id', 'user_id'], restrict: true);
        Schema::table('submissions', function (Blueprint $table) {
            $table->decimal('score', 5, 2)->change();
            $table->unsignedBigInteger('enrollment_id');
            $table->char('client_attempt_token', 36);
            $table->unique(['user_id', 'client_attempt_token'], 'submissions_user_id_client_attempt_token_unique');
            $table->index(['enrollment_id', 'user_id'], 'submissions_enrollment_id_user_id_index');
        });

        $this->assertUpRefused('trạng thái dở dang');

        $this->m1()->down();

        $this->assertSame($original, $this->signature());
        $this->m1()->up();
        $this->assertSame(self::NEW_COLUMNS, array_slice(array_keys($this->columns()), count(self::ORIGINAL_COLUMNS)));
    }

    public function test_up_in_pretend_mode_records_ddl_without_executing_it(): void
    {
        $this->rollbackToBeforeM1();
        $before = $this->signature();

        $queries = $this->pretend(fn () => $this->m1()->up());

        $this->assertSame($before, $this->signature());
        $this->assertContainsSql($queries, 'alter table "submissions" add column "enrollment_id" integer not null');
        $this->assertContainsSql($queries, 'create unique index "submissions_user_id_client_attempt_token_unique"');
        $this->assertContainsSql($queries, 'foreign key("enrollment_id", "user_id") references "enrollments"("id", "user_id")');
    }

    public function test_down_in_pretend_mode_records_ddl_without_executing_it(): void
    {
        $this->load(self::M2)->down();
        $before = $this->signature();

        $queries = $this->pretend(fn () => $this->m1()->down());

        $this->assertSame($before, $this->signature());
        $this->assertContainsSql($queries, 'drop index "submissions_user_id_client_attempt_token_unique"');
        $this->assertContainsSql($queries, 'alter table "submissions" drop column "enrollment_id"');
        $this->assertContainsSql($queries, 'references "quizzes"("id") on delete cascade');
    }

    // ---------- Hỗ trợ ----------

    private function m1(): Migration
    {
        return $this->load(self::M1);
    }

    private function load(string $path): Migration
    {
        return require base_path($path);
    }

    private function rollbackToBeforeM1(): void
    {
        $this->load(self::M2)->down();
        $this->m1()->down();
    }

    private function assertUpRefused(string $message): void
    {
        try {
            $this->m1()->up();
            $this->fail('up() phải dừng: '.$message);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * Thay FK một cột gốc bằng bản restrict (mô phỏng trạng thái dở dang) hoặc cascade.
     *
     * @param  list<string>  $columns
     */
    private function replaceSingleForeignKeys(array $columns, bool $restrict): void
    {
        $parents = ['quiz_id' => 'quizzes', 'user_id' => 'users'];
        Schema::table('submissions', function (Blueprint $table) use ($columns) {
            foreach ($columns as $column) {
                $table->dropForeign([$column]);
            }
        });
        Schema::table('submissions', function (Blueprint $table) use ($columns, $parents, $restrict) {
            foreach ($columns as $column) {
                $foreign = $table->foreign($column)->references('id')->on($parents[$column]);
                $restrict ? $foreign->restrictOnDelete() : $foreign->cascadeOnDelete();
            }
        });
    }

    /**
     * @return array{0: Enrollment, 1: Quiz}
     */
    private function fixture(): array
    {
        return [Enrollment::factory()->create(), Quiz::factory()->approved()->create()];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function submissionRow(Enrollment $enrollment, Quiz $quiz, array $overrides = []): array
    {
        return [
            'quiz_id' => $quiz->id,
            'user_id' => $enrollment->user_id,
            'enrollment_id' => $enrollment->id,
            'attempt_type' => 'official',
            'client_attempt_token' => (string) Str::uuid(),
            'score' => '80.00',
            'question_count_snapshot' => 5,
            'correct_count' => 4,
            'time_spent_seconds' => 60,
            'submitted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
            ...$overrides,
        ];
    }

    /**
     * @return array<string, array{type_name: string, nullable: bool, default: mixed}>
     */
    private function columns(): array
    {
        $result = [];
        foreach (Schema::getColumns('submissions') as $column) {
            $result[$column['name']] = [
                'type_name' => $column['type_name'],
                'nullable' => $column['nullable'],
                'default' => $column['default'],
            ];
        }

        return $result;
    }

    /**
     * @return array<string, array{list<string>, bool}>
     */
    private function indexes(): array
    {
        $result = [];
        foreach (Schema::getIndexes('submissions') as $index) {
            $result[$index['name']] = [$index['columns'], (bool) $index['unique']];
        }
        ksort($result);

        return $result;
    }

    /**
     * @return array<string, array{string, list<string>, string}>
     */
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

    private function signature(): string
    {
        return json_encode([
            Schema::getColumns('submissions'), $this->indexes(), $this->foreignKeys(),
            Schema::hasTable('submission_answers'), Schema::getIndexes('enrollments'),
        ]);
    }

    private function tableSql(): string
    {
        return (string) DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'submissions'")->sql;
    }

    /**
     * @return list<string>
     */
    private function pretend(callable $callback): array
    {
        return array_column(DB::pretend($callback), 'query');
    }

    /**
     * @param  list<string>  $queries
     */
    private function firstIndexOf(array $queries, string $fragment): ?int
    {
        foreach ($queries as $index => $sql) {
            if (str_contains($sql, $fragment)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $queries
     */
    private function lastIndexOf(array $queries, string $fragment): ?int
    {
        $found = null;
        foreach ($queries as $index => $sql) {
            if (str_contains($sql, $fragment)) {
                $found = $index;
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $queries
     */
    private function containsSql(array $queries, string $fragment): bool
    {
        return $this->firstIndexOf($queries, $fragment) !== null;
    }

    /**
     * @param  list<string>  $queries
     */
    private function assertContainsSql(array $queries, string $fragment): void
    {
        $this->assertNotEmpty(
            array_filter($queries, fn (string $sql) => str_contains($sql, $fragment)),
            "Không thấy câu SQL chứa: {$fragment}",
        );
    }
}
