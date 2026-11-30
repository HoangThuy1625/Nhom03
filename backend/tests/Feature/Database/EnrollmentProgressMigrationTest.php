<?php

namespace Tests\Feature\Database;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-2 – migration A (enrollments.progress_scope_link_id) và B (enrollment_document_progress) – ERD mục 4.3.2,
 * P3-D6, P3-D15.
 *
 * Chạy trên SQLite :memory: (phpunit.xml). RefreshDatabase đã chạy cả A và B; test của A rollback B rồi A bằng chính
 * down() của chúng để dựng dữ liệu lịch sử (enrollment chưa có mốc). DDL nằm trong transaction RefreshDatabase mở cho
 * từng test nên được hoàn tác khi test kết thúc. CHECK của B chỉ tạo trên MySQL (mục 8.2) – ở đây kiểm tra định nghĩa và
 * đánh giá chính các biểu thức đó trên SQLite; hành vi CHECK, MODIFY NOT NULL và FK thật kiểm chứng riêng trên MySQL.
 */
class EnrollmentProgressMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'database/migrations/2026_11_29_000004_add_progress_scope_link_id_to_enrollments_table.php';

    private const B = 'database/migrations/2026_11_29_000005_create_enrollment_document_progress_table.php';

    private const COLUMN = 'progress_scope_link_id';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Test migration P0.3-2 chỉ chạy trên SQLite.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    // ================= Migration A =================

    public function test_up_backfills_historical_mark_adds_restrict_fk_and_makes_column_not_null(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $l1 = $this->link($course, '2026-11-01 08:00:00');
        $l2 = $this->link($course, '2026-11-02 08:00:00', retired: true); // đã ngừng sử dụng vẫn tính
        $l3 = $this->link($course, '2026-11-05 08:00:00'); // thêm SAU khi đăng ký – không phải mốc
        $other = Course::factory()->published()->create();
        $o1 = $this->link($other, '2026-11-01 09:00:00');
        $e1 = $this->enrollmentRow($course, '2026-11-03 10:00:00');
        $e2 = $this->enrollmentRow($course, '2026-11-06 10:00:00');
        $e3 = $this->enrollmentRow($other, '2026-11-02 10:00:00');

        $this->a()->up();

        $this->assertSame([$e1 => $l2->id, $e2 => $l3->id, $e3 => $o1->id], $this->marks());
        $this->assertNotSame($l1->id, $this->marks()[$e1]);
        $column = collect(Schema::getColumns('enrollments'))->firstWhere('name', self::COLUMN);
        $this->assertSame(['integer', false], [$column['type_name'], $column['nullable']]);
        $foreignKey = $this->scopeForeignKey();
        $this->assertNotNull($foreignKey);
        $this->assertSame(['course_documents', ['id'], 'restrict'], [$foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete']]);
    }

    /**
     * Thứ tự thao tác (S5.5-5: MySQL 8.4 trả lỗi 1832 khi MODIFY cột đang thuộc FK): thêm cột nullable KHÔNG kèm FK →
     * backfill → chuyển NOT NULL → SAU ĐÓ mới thêm FK RESTRICT. Kiểm tra trên các câu SQL SQLite thực thi (SQLite dựng lại
     * bảng cho cả hai bước) – đây là kiểm tra THỨ TỰ câu lệnh của migration, không thay thế kiểm chứng trên MySQL thật.
     */
    public function test_up_makes_column_not_null_before_adding_the_foreign_key(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $link = $this->link($course, '2026-11-01 08:00:00');
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            if (preg_match('/^(alter|create|drop|update)\b/i', $query->sql)) {
                $statements[] = $query->sql;
            }
        });

        $this->a()->up();

        $foreignKey = 'foreign key("progress_scope_link_id") references "course_documents"("id") on delete restrict';
        $addColumn = $this->firstIndex($statements, fn (string $sql) => str_starts_with($sql, 'alter table "enrollments" add column "progress_scope_link_id"'));
        $backfill = $this->firstIndex($statements, fn (string $sql) => str_starts_with($sql, 'update "enrollments" set "progress_scope_link_id"'));
        $notNull = $this->firstIndex($statements, fn (string $sql) => str_contains($sql, '"progress_scope_link_id" integer not null'));
        $addForeign = $this->firstIndex($statements, fn (string $sql) => str_contains($sql, $foreignKey));

        $this->assertNotNull($addColumn);
        $this->assertStringNotContainsString('not null', $statements[$addColumn], 'Cột được thêm ở dạng nullable');
        $this->assertNotNull($backfill);
        $this->assertNotNull($notNull);
        $this->assertNotNull($addForeign);
        $this->assertTrue($addColumn < $backfill && $backfill < $notNull && $notNull < $addForeign,
            "Thứ tự phải là thêm cột → backfill → NOT NULL → FK (thực tế: {$addColumn}, {$backfill}, {$notNull}, {$addForeign})");
        foreach (array_slice($statements, 0, $addForeign) as $sql) {
            $this->assertStringNotContainsString('references "course_documents"', $sql, 'Không có FK của mốc trước bước thêm FK');
        }
        $this->assertSame([$id => $link->id], $this->marks());
        $fk = $this->scopeForeignKey();
        $this->assertSame(['course_documents', ['id'], 'restrict'], [$fk['foreign_table'], $fk['foreign_columns'], $fk['on_delete']]);
    }

    public function test_up_with_no_enrollments_only_changes_schema(): void
    {
        $this->rollbackToBeforeA();

        $this->a()->up();

        $this->assertTrue(Schema::hasColumn('enrollments', self::COLUMN));
        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_guard_stops_before_ddl_when_course_has_no_material(): void
    {
        $this->rollbackToBeforeA();
        $id = $this->enrollmentRow(Course::factory()->published()->create(), '2026-11-03 10:00:00');

        $this->assertGuardStops("không có liên kết tạo trước thời điểm đăng ký: enrollment {$id}");
    }

    public function test_guard_stops_when_only_links_created_after_enrollment_exist(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $this->link($course, '2026-11-05 08:00:00');
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');

        $this->assertGuardStops("không có liên kết tạo trước thời điểm đăng ký: enrollment {$id}");
    }

    public function test_guard_stops_when_a_link_of_the_course_has_null_created_at(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $this->link($course, '2026-11-01 08:00:00');
        $this->link($course, null);
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');

        $this->assertGuardStops("khóa học có liên kết created_at NULL: enrollment {$id}");
    }

    public function test_guard_stops_when_a_link_was_created_at_the_same_moment(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $this->link($course, '2026-11-01 08:00:00');
        $this->link($course, '2026-11-03 10:00:00');
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');

        $this->assertGuardStops("có liên kết created_at trùng enrolled_at: enrollment {$id}");
    }

    public function test_guard_stops_when_id_order_does_not_match_time_order(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $this->link($course, '2026-11-05 08:00:00'); // id nhỏ hơn nhưng tạo SAU khi đăng ký
        $this->link($course, '2026-11-01 08:00:00'); // id lớn hơn, tạo TRƯỚC – mốc sẽ mơ hồ
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');

        $this->assertGuardStops("thứ tự id liên kết không khớp thứ tự thời gian: enrollment {$id}");
    }

    public function test_guard_reports_every_failing_enrollment_and_writes_nothing(): void
    {
        $this->rollbackToBeforeA();
        $good = Course::factory()->published()->create();
        $this->link($good, '2026-11-01 08:00:00');
        $this->enrollmentRow($good, '2026-11-03 10:00:00');
        $bad1 = $this->enrollmentRow(Course::factory()->published()->create(), '2026-11-03 10:00:00');
        $bad2 = $this->enrollmentRow(Course::factory()->published()->create(), '2026-11-04 10:00:00');

        $this->assertGuardStops("enrollment {$bad1}, {$bad2}");
    }

    public function test_guard_runs_for_real_in_pretend_mode(): void
    {
        $this->rollbackToBeforeA();
        $this->enrollmentRow(Course::factory()->published()->create(), '2026-11-03 10:00:00');

        try {
            DB::pretend(fn () => $this->a()->up());
            $this->fail('Guard phải chạy thật và dừng cả khi pretend.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Dừng migration (chưa đổi schema)', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasColumn('enrollments', self::COLUMN));
    }

    public function test_up_and_down_in_pretend_mode_do_not_change_schema_or_data(): void
    {
        $this->rollbackToBeforeA();
        $course = Course::factory()->published()->create();
        $this->link($course, '2026-11-01 08:00:00');
        $id = $this->enrollmentRow($course, '2026-11-03 10:00:00');

        $queries = array_column(DB::pretend(fn () => $this->a()->up()), 'query');
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_contains($sql, 'update "enrollments" set "progress_scope_link_id"')));
        $this->assertFalse(Schema::hasColumn('enrollments', self::COLUMN));

        $this->a()->up();
        $mark = $this->marks()[$id];
        DB::pretend(fn () => $this->a()->down());
        $this->assertTrue(Schema::hasColumn('enrollments', self::COLUMN));
        $this->assertSame($mark, $this->marks()[$id]);
    }

    public function test_backfill_verification_rejects_mark_of_another_course(): void
    {
        $course = Course::factory()->published()->create();
        $enrollment = Enrollment::factory()->for($course)->create();
        $foreignLink = CourseDocument::factory()->for(Course::factory()->published()->create())->create();
        DB::table('enrollments')->where('id', $enrollment->id)->update([self::COLUMN => $foreignLink->id]);

        $verify = new ReflectionMethod($this->a(), 'assertBackfilled');
        try {
            $verify->invoke($this->a());
            $this->fail('Kiểm tra sau backfill phải từ chối mốc thuộc khóa học khác.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("thuộc khóa học khác: {$enrollment->id}", $exception->getMessage());
        }
    }

    public function test_scope_link_cannot_be_deleted_or_point_to_a_missing_link(): void
    {
        $enrollment = Enrollment::factory()->create();

        $this->assertThrows(fn () => DB::table('course_documents')->where('id', $enrollment->progress_scope_link_id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('enrollments')->where('id', $enrollment->id)->update([self::COLUMN => 999999]), QueryException::class);
        $this->assertThrows(fn () => DB::table('enrollments')->where('id', $enrollment->id)->update([self::COLUMN => null]), QueryException::class);
        $this->assertTrue(DB::table('course_documents')->where('id', $enrollment->progress_scope_link_id)->exists());
    }

    public function test_up_refuses_when_column_already_exists_partial_state(): void
    {
        $this->rollbackToBeforeA();
        Schema::table('enrollments', fn (Blueprint $table) => $table->unsignedBigInteger(self::COLUMN)->nullable());

        try {
            $this->a()->up();
            $this->fail('up() phải dừng khi cột đã tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('đã tồn tại', $exception->getMessage());
        }
    }

    public function test_down_handles_partial_states_and_missing_column(): void
    {
        $this->rollbackToBeforeA();
        $before = Schema::getColumns('enrollments');

        // Dở dang 1: cột nullable + FK (trạng thái phiên bản cũ thêm FK trước – S5.5-5 đã gặp trên MySQL)
        Schema::table('enrollments', function (Blueprint $table) {
            $table->unsignedBigInteger(self::COLUMN)->nullable();
            $table->foreign(self::COLUMN)->references('id')->on('course_documents')->restrictOnDelete();
        });
        $this->a()->down();
        $this->assertSame($before, Schema::getColumns('enrollments'));
        $this->assertNull($this->scopeForeignKey());

        // Dở dang 2: cột nullable không có FK (up() dừng ở bước kiểm tra sau backfill)
        Schema::table('enrollments', fn (Blueprint $table) => $table->unsignedBigInteger(self::COLUMN)->nullable());
        $this->a()->down();
        $this->assertSame($before, Schema::getColumns('enrollments'));

        // Dở dang 3: cột đã NOT NULL nhưng chưa có FK (up() dừng ở bước thêm FK)
        Schema::table('enrollments', fn (Blueprint $table) => $table->unsignedBigInteger(self::COLUMN)->default(0));
        Schema::table('enrollments', fn (Blueprint $table) => $table->unsignedBigInteger(self::COLUMN)->default(null)->nullable(false)->change());
        $this->assertFalse(collect(Schema::getColumns('enrollments'))->firstWhere('name', self::COLUMN)['nullable']);
        $this->assertNull($this->scopeForeignKey());
        $this->a()->down();
        $this->assertSame($before, Schema::getColumns('enrollments'));

        // Không có cột → không làm gì
        $this->a()->down();
        $this->assertSame($before, Schema::getColumns('enrollments'));
    }

    public function test_down_refuses_while_progress_table_exists(): void
    {
        try {
            $this->a()->down();
            $this->fail('down() phải từ chối khi bảng tiến độ (B) còn tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rollback B trước', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('enrollments', self::COLUMN));
    }

    public function test_rebuilding_enrollments_keeps_data_indexes_and_the_submissions_composite_fk(): void
    {
        $enrollment = Enrollment::factory()->create();
        DB::table('course_documents')->where('id', $enrollment->progress_scope_link_id)->update(['created_at' => '2026-11-01 08:00:00']);
        DB::table('enrollments')->where('id', $enrollment->id)->update(['enrolled_at' => '2026-11-03 10:00:00']);
        $indexes = $this->indexNames('enrollments');

        // A down + up dựng lại bảng cha enrollments trên SQLite (đang được submissions tham chiếu bằng FK ghép)
        $this->load(self::B)->down();
        $this->a()->down();
        $this->a()->up();
        $this->load(self::B)->up();

        $this->assertSame($enrollment->progress_scope_link_id, $this->marks()[$enrollment->id]);
        $this->assertSame($indexes, $this->indexNames('enrollments'));
        $composite = collect(Schema::getForeignKeys('submissions'))
            ->first(fn (array $fk) => $fk['columns'] === ['enrollment_id', 'user_id']);
        $this->assertSame(['enrollments', ['id', 'user_id']], [$composite['foreign_table'], $composite['foreign_columns']]);

        $quiz = Quiz::factory()->approved()->create();
        $this->assertThrows(fn () => $this->insertSubmission($enrollment->id, User::factory()->create()->id, $quiz->id), QueryException::class);
        $this->insertSubmission($enrollment->id, $enrollment->user_id, $quiz->id);
        $this->assertSame(1, DB::table('submissions')->count());
    }

    // ================= Migration B =================

    public function test_b_creates_columns_with_expected_types_defaults_and_nullability(): void
    {
        $columns = [];
        foreach (Schema::getColumns('enrollment_document_progress') as $column) {
            $columns[$column['name']] = [$column['type_name'], $column['nullable'], $column['default']];
        }

        // Kiểu theo SQLite: json → text, boolean → tinyint, enum → varchar (CHECK do Laravel tạo), timestamp → datetime
        $this->assertSame([
            'id' => ['integer', false, null],
            'enrollment_id' => ['integer', false, null],
            'document_id' => ['integer', false, null],
            'last_position_seconds' => ['integer', true, null],
            'watched_seconds' => ['integer', false, "'0'"],
            'watched_segments' => ['text', true, null],
            'progress_percent' => ['integer', false, "'0'"],
            'is_completed' => ['tinyint', false, "'0'"],
            'completion_method' => ['varchar', true, null],
            'completed_at' => ['datetime', true, null],
            'created_at' => ['datetime', true, null],
            'updated_at' => ['datetime', true, null],
        ], $columns);
    }

    public function test_b_creates_unique_index_and_restrict_foreign_keys(): void
    {
        $indexes = [];
        foreach (Schema::getIndexes('enrollment_document_progress') as $index) {
            $indexes[$index['name']] = [$index['columns'], (bool) $index['unique']];
        }
        ksort($indexes);
        $this->assertSame([
            'enrollment_document_progress_enrollment_id_document_id_unique' => [['enrollment_id', 'document_id'], true],
            'primary' => [['id'], true],
        ], $indexes);

        $foreignKeys = [];
        foreach (Schema::getForeignKeys('enrollment_document_progress') as $foreignKey) {
            $foreignKeys[implode(',', $foreignKey['columns'])] = [$foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete']];
        }
        ksort($foreignKeys);
        $this->assertSame([
            'document_id' => ['documents', ['id'], 'restrict'],
            'enrollment_id' => ['enrollments', ['id'], 'restrict'],
        ], $foreignKeys);
    }

    public function test_b_progress_is_unique_per_enrollment_and_document(): void
    {
        $enrollment = Enrollment::factory()->create();
        $documentId = CourseDocument::query()->where('id', $enrollment->progress_scope_link_id)->value('document_id');
        DB::table('enrollment_document_progress')->insert($this->progressRow($enrollment->id, $documentId));

        $this->assertThrows(
            fn () => DB::table('enrollment_document_progress')->insert($this->progressRow($enrollment->id, $documentId)),
            UniqueConstraintViolationException::class,
        );
        $other = Enrollment::factory()->for($enrollment->course)->create();
        DB::table('enrollment_document_progress')->insert($this->progressRow($other->id, $documentId)); // enrollment khác: được
        $this->assertSame(2, DB::table('enrollment_document_progress')->count());
    }

    public function test_b_foreign_keys_reject_unknown_parents_and_restrict_delete(): void
    {
        $enrollment = Enrollment::factory()->create();
        $documentId = CourseDocument::query()->where('id', $enrollment->progress_scope_link_id)->value('document_id');

        $this->assertThrows(fn () => DB::table('enrollment_document_progress')->insert($this->progressRow(999999, $documentId)), QueryException::class);
        $this->assertThrows(fn () => DB::table('enrollment_document_progress')->insert($this->progressRow($enrollment->id, 999999)), QueryException::class);

        DB::table('enrollment_document_progress')->insert($this->progressRow($enrollment->id, $documentId));
        $this->assertThrows(fn () => DB::table('enrollments')->where('id', $enrollment->id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('documents')->where('id', $documentId)->delete(), QueryException::class);
        $this->assertSame(1, DB::table('enrollment_document_progress')->count());
    }

    public function test_b_check_constraints_are_defined_for_mysql_only_and_their_expressions_hold(): void
    {
        $checks = (new ReflectionClass($this->load(self::B)))->getConstant('CHECKS');
        $this->assertSame([
            'chk_enrollment_document_progress_percent' => '`progress_percent` BETWEEN 0 AND 100',
            'chk_enrollment_document_progress_completion' => '`is_completed` IN (0, 1) AND `is_completed` = (`completed_at` IS NOT NULL) AND `is_completed` = (`completion_method` IS NOT NULL)',
        ], $checks);

        $sql = (string) DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'enrollment_document_progress'")->sql;
        $this->assertStringNotContainsString('chk_enrollment_document_progress', $sql);

        // Đánh giá CHÍNH các biểu thức CHECK trên SQLite (tương đương kiểm tra ở backend cho SQLite)
        $percent = fn (int $value) => (bool) DB::selectOne(
            'select ('.$checks['chk_enrollment_document_progress_percent'].') as ok from (select ? as progress_percent)', [$value])->ok;
        $this->assertSame([false, true, true, true, false], array_map($percent, [-1, 0, 50, 100, 101]));

        $completion = fn (int $done, ?string $at, ?string $method) => (bool) DB::selectOne(
            'select ('.$checks['chk_enrollment_document_progress_completion'].') as ok from (select ? as is_completed, ? as completed_at, ? as completion_method)',
            [$done, $at, $method])->ok;
        $this->assertTrue($completion(0, null, null));
        $this->assertTrue($completion(1, '2026-11-29 10:00:00', 'student_confirmation'));
        $this->assertTrue($completion(1, '2026-11-29 10:00:00', 'watch_time'));
        $this->assertFalse($completion(1, null, 'student_confirmation'), 'Hoàn thành phải có completed_at');
        $this->assertFalse($completion(1, '2026-11-29 10:00:00', null), 'Hoàn thành phải có completion_method');
        $this->assertFalse($completion(0, '2026-11-29 10:00:00', null), 'Chưa hoàn thành không có completed_at');
        $this->assertFalse($completion(0, null, 'watch_time'), 'Chưa hoàn thành không có completion_method');
        $this->assertFalse($completion(2, '2026-11-29 10:00:00', 'watch_time'), 'is_completed chỉ 0/1');
    }

    public function test_b_completion_method_only_accepts_known_values(): void
    {
        $enrollment = Enrollment::factory()->create();
        $documentId = CourseDocument::query()->where('id', $enrollment->progress_scope_link_id)->value('document_id');

        $this->assertThrows(fn () => DB::table('enrollment_document_progress')->insert(
            $this->progressRow($enrollment->id, $documentId, ['is_completed' => true, 'completed_at' => now(), 'completion_method' => 'manual'])), QueryException::class);
        DB::table('enrollment_document_progress')->insert(
            $this->progressRow($enrollment->id, $documentId, ['is_completed' => true, 'completed_at' => now(), 'completion_method' => 'student_confirmation']));
        $this->assertSame(1, DB::table('enrollment_document_progress')->count());
    }

    public function test_b_up_refuses_when_table_exists_or_migration_a_is_incomplete(): void
    {
        try {
            $this->load(self::B)->up();
            $this->fail('up() phải dừng khi bảng đã tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('enrollment_document_progress đã tồn tại', $exception->getMessage());
        }

        $this->rollbackToBeforeA();
        $this->assertBRefusesBecauseOfA();

        // A dở dang: cột còn nullable
        Schema::table('enrollments', fn (Blueprint $table) => $table->unsignedBigInteger(self::COLUMN)->nullable());
        $this->assertBRefusesBecauseOfA();
    }

    public function test_b_down_refuses_with_progress_data_and_drops_only_its_table_when_empty(): void
    {
        $enrollment = Enrollment::factory()->create();
        $documentId = CourseDocument::query()->where('id', $enrollment->progress_scope_link_id)->value('document_id');
        DB::table('enrollment_document_progress')->insert($this->progressRow($enrollment->id, $documentId));

        try {
            $this->load(self::B)->down();
            $this->fail('down() phải từ chối khi đã có dữ liệu tiến độ.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('đã có dữ liệu tiến độ', $exception->getMessage());
        }
        $this->assertSame(1, DB::table('enrollment_document_progress')->count());

        DB::table('enrollment_document_progress')->delete(); // chỉ để kiểm tra nhánh bảng rỗng
        $enrollmentColumns = Schema::getColumns('enrollments');
        $this->load(self::B)->down();
        $this->assertFalse(Schema::hasTable('enrollment_document_progress'));
        $this->assertSame($enrollmentColumns, Schema::getColumns('enrollments'));

        $this->load(self::B)->down(); // không có bảng → không làm gì
        $this->load(self::B)->up();
        $this->assertTrue(Schema::hasTable('enrollment_document_progress'));
    }

    public function test_b_up_and_down_in_pretend_mode_do_not_change_schema(): void
    {
        $queries = array_column(DB::pretend(fn () => $this->load(self::B)->down()), 'query');
        $this->assertContains('drop table "enrollment_document_progress"', $queries);
        $this->assertTrue(Schema::hasTable('enrollment_document_progress'));

        $this->load(self::B)->down();
        $queries = array_column(DB::pretend(fn () => $this->load(self::B)->up()), 'query');
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'create table "enrollment_document_progress"')));
        $this->assertFalse(Schema::hasTable('enrollment_document_progress'));
    }

    // ---------- Hỗ trợ ----------

    private function a(): Migration
    {
        return $this->load(self::A);
    }

    private function load(string $path): Migration
    {
        return require base_path($path);
    }

    /** Rollback B rồi A – trạng thái trước P0.3-2 (enrollments chưa có mốc). */
    private function rollbackToBeforeA(): void
    {
        $this->load(self::B)->down();
        $this->a()->down();
        $this->assertFalse(Schema::hasColumn('enrollments', self::COLUMN));
    }

    private function assertGuardStops(string $expected): void
    {
        $columns = Schema::getColumns('enrollments');
        try {
            $this->a()->up();
            $this->fail('Guard phải dừng migration.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Dừng migration (chưa đổi schema)', $exception->getMessage());
            $this->assertStringContainsString($expected, $exception->getMessage());
        }
        $this->assertSame($columns, Schema::getColumns('enrollments'), 'Guard dừng TRƯỚC DDL đầu tiên');
    }

    private function assertBRefusesBecauseOfA(): void
    {
        try {
            $this->load(self::B)->up();
            $this->fail('B phải dừng khi A chưa hoàn tất.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('chạy xong migration A trước', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasTable('enrollment_document_progress'));
    }

    /** Liên kết học liệu với created_at cố định (null = dữ liệu lỗi). */
    private function link(Course $course, ?string $createdAt, bool $retired = false): CourseDocument
    {
        $link = ($retired ? CourseDocument::factory()->retired() : CourseDocument::factory())->for($course)->create();
        DB::table('course_documents')->where('id', $link->id)->update(['created_at' => $createdAt]);

        return $link;
    }

    /** Enrollment dạng dữ liệu lịch sử (chưa có cột mốc) – ghi trực tiếp, không qua factory. */
    private function enrollmentRow(Course $course, string $enrolledAt): int
    {
        return DB::table('enrollments')->insertGetId([
            'user_id' => User::factory()->create()->id,
            'course_id' => $course->id,
            'status' => 'in_progress',
            'enrolled_at' => $enrolledAt,
            'created_at' => $enrolledAt,
            'updated_at' => $enrolledAt,
        ]);
    }

    /** @return array<int, int> enrollment id => mốc */
    private function marks(): array
    {
        return DB::table('enrollments')->orderBy('id')->pluck(self::COLUMN, 'id')
            ->map(fn ($mark) => $mark === null ? null : (int) $mark)->all();
    }

    /** @return array<string, mixed>|null */
    private function scopeForeignKey(): ?array
    {
        return collect(Schema::getForeignKeys('enrollments'))->first(fn (array $fk) => $fk['columns'] === [self::COLUMN]);
    }

    /**
     * @param  list<string>  $statements
     */
    private function firstIndex(array $statements, \Closure $matches): ?int
    {
        foreach ($statements as $index => $sql) {
            if ($matches($sql)) {
                return $index;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function indexNames(string $table): array
    {
        $names = array_column(Schema::getIndexes($table), 'name');
        sort($names);

        return $names;
    }

    private function insertSubmission(int $enrollmentId, int $userId, int $quizId): void
    {
        DB::table('submissions')->insert([
            'quiz_id' => $quizId,
            'user_id' => $userId,
            'enrollment_id' => $enrollmentId,
            'attempt_type' => 'official',
            'client_attempt_token' => (string) Str::uuid(),
            'score' => 80,
            'question_count_snapshot' => 5,
            'correct_count' => 4,
            'time_spent_seconds' => 120,
            'submitted_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function progressRow(int $enrollmentId, int $documentId, array $overrides = []): array
    {
        return array_merge([
            'enrollment_id' => $enrollmentId,
            'document_id' => $documentId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides);
    }
}
