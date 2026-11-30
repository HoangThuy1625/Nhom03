<?php

namespace Tests\Feature\Database;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-1 – migration M0: UNIQUE(id, user_id) trên enrollments (ERD_DATABASE_STATUS.md P3-D16, mục 9).
 *
 * Chạy trên SQLite :memory: (phpunit.xml). Hành vi riêng của MySQL 8.4 (online DDL, lỗi 1553 khi xóa chỉ mục FK
 * đang dùng, restrict_fk_on_non_standard_key) kiểm chứng riêng trên database kiểm thử MySQL.
 *
 * RefreshDatabase chạy mọi migration (cả M1, M2 phụ thuộc M0). setUp() rollback M2 rồi M1 bằng chính down() của
 * chúng để mỗi test bắt đầu ở trạng thái "M0 là migration cuối"; DDL này nằm trong transaction RefreshDatabase mở cho
 * từng test (SQLite DDL có transaction) nên được hoàn tác khi test kết thúc.
 */
class EnrollmentIdUserIdUniqueMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX = 'enrollments_id_user_id_unique';

    private const MIGRATION = 'database/migrations/2026_11_29_000001_add_id_user_id_unique_to_enrollments_table.php';

    private const M1 = 'database/migrations/2026_11_29_000002_alter_submissions_for_course_quiz_attempts.php';

    private const M2 = 'database/migrations/2026_11_29_000003_create_submission_answers_table.php';

    /** P0.3-2 – migration A (progress_scope_link_id) và B (enrollment_document_progress) chạy sau M2 */
    private const P2_A = 'database/migrations/2026_11_29_000004_add_progress_scope_link_id_to_enrollments_table.php';

    private const P2_B = 'database/migrations/2026_11_29_000005_create_enrollment_document_progress_table.php';

    /** Cột M1 thêm vào submissions */
    private const M1_COLUMNS = [
        'enrollment_id', 'attempt_type', 'client_attempt_token', 'question_count_snapshot', 'correct_count',
        'created_at', 'updated_at',
    ];

    /** Chỉ mục M1 tạo trên submissions */
    private const M1_INDEXES = [
        'submissions_user_id_client_attempt_token_unique',
        'submissions_enrollment_id_user_id_index',
        'submissions_enrollment_id_submitted_at_index',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Test migration M0 chỉ chạy trên SQLite.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName(), 'Test migration M0 chỉ chạy trên SQLite :memory:.');
        $this->assertSame(1, DB::transactionLevel(), 'RefreshDatabase phải mở transaction trước khi rollback M2/M1.');

        // Trạng thái sau RefreshDatabase: M1, M2 và P0.3-2 (A, B) đã chạy – rollback theo đúng thứ tự ngược
        $this->assertTrue(Schema::hasTable('enrollment_document_progress'), 'P0.3-2 B phải đã chạy trước khi rollback.');
        $this->assertTrue(Schema::hasColumn('enrollments', 'progress_scope_link_id'), 'P0.3-2 A phải đã chạy trước khi rollback.');
        $this->assertTrue(Schema::hasTable('submission_answers'), 'M2 phải đã chạy trước khi rollback.');
        $this->assertNotNull($this->m1CompositeForeignKey(), 'M1 phải đã chạy trước khi rollback.');

        $this->load(self::P2_B)->down();
        $this->load(self::P2_A)->down();
        $this->assertFalse(Schema::hasTable('enrollment_document_progress'));
        $this->assertFalse(Schema::hasColumn('enrollments', 'progress_scope_link_id'));

        $this->load(self::M2)->down();
        $this->load(self::M1)->down();

        $this->assertFalse(Schema::hasTable('submission_answers'));
        foreach (self::M1_COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('submissions', $column), "Cột M1 {$column} phải đã được gỡ.");
        }
        foreach (self::M1_INDEXES as $index) {
            $this->assertFalse(Schema::hasIndex('submissions', $index), "Chỉ mục M1 {$index} phải đã được gỡ.");
        }
        $this->assertNull($this->m1CompositeForeignKey());
        // CHECK của M1 chỉ tạo trên MySQL – SQLite không có
        $this->assertStringNotContainsString(
            'chk_submissions',
            (string) DB::selectOne("select sql from sqlite_master where type = 'table' and name = 'submissions'")->sql,
        );
        $this->assertTrue(Schema::hasIndex('enrollments', self::INDEX), 'Rollback M1/M2 không được xóa chỉ mục M0.');
    }

    public function test_down_refuses_while_real_m1_composite_foreign_key_exists(): void
    {
        $this->load(self::M1)->up();
        $this->assertNotNull($this->m1CompositeForeignKey());
        $before = $this->schemaSignature();

        try {
            $this->migration()->down();
            $this->fail('down() của M0 phải dừng khi FK ghép thật của M1 còn tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('còn khóa ngoại tham chiếu enrollments(id, user_id)', $exception->getMessage());
            $this->assertStringContainsString('submissions.', $exception->getMessage());
            $this->assertStringContainsString('rollback M1 trước', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasIndex('enrollments', self::INDEX));
        $this->assertSame($before, $this->schemaSignature());
        $this->assertSame(0, DB::table('submissions')->count());
        $this->assertSame(0, DB::table('enrollments')->count());
    }

    public function test_up_creates_unique_index_on_id_then_user_id_and_keeps_existing_indexes(): void
    {
        $indexes = $this->indexes();

        $this->assertSame(['id', 'user_id'], $indexes[self::INDEX]['columns']);
        $this->assertTrue($indexes[self::INDEX]['unique']);
        $this->assertFalse($indexes[self::INDEX]['primary']);
        $this->assertSame($this->expectedPreexistingIndexes(), array_diff_key($indexes, [self::INDEX => true]));
    }

    public function test_up_refuses_to_run_when_index_already_exists(): void
    {
        $before = $this->indexes();

        try {
            $this->migration()->up();
            $this->fail('up() phải dừng khi chỉ mục đã tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(self::INDEX.' đã tồn tại', $exception->getMessage());
        }

        $this->assertSame($before, $this->indexes());
    }

    public function test_down_drops_only_m0_index_and_up_restores_it(): void
    {
        $before = $this->indexes();

        $this->migration()->down();

        $this->assertSame($this->expectedPreexistingIndexes(), $this->indexes());
        $this->assertFalse(Schema::hasIndex('enrollments', self::INDEX));

        $this->migration()->up();

        $this->assertSame($before, $this->indexes());
    }

    public function test_down_refuses_while_composite_foreign_key_references_id_user_id(): void
    {
        $enrollment = $this->enrollmentRow();
        // Bảng thử mô phỏng FK ghép của M1 (submissions chưa có enrollment_id ở bước này)
        Schema::create('m0_composite_fk_probe', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->unsignedBigInteger('user_id');
            $table->foreign(['enrollment_id', 'user_id'])->references(['id', 'user_id'])->on('enrollments');
        });
        $before = $this->indexes();

        try {
            $this->migration()->down();
            $this->fail('down() phải dừng khi còn FK ghép tham chiếu enrollments(id, user_id).');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('rollback M1 trước', $exception->getMessage());
            $this->assertStringContainsString('m0_composite_fk_probe', $exception->getMessage());
        }

        $this->assertSame($before, $this->indexes());
        // FK ghép dùng được chỉ mục M0: cặp đúng được nhận, cặp lệch user bị từ chối
        DB::table('m0_composite_fk_probe')->insert(['enrollment_id' => $enrollment->id, 'user_id' => $enrollment->user_id]);
        $this->expectException(QueryException::class);
        DB::table('m0_composite_fk_probe')->insert(['enrollment_id' => $enrollment->id, 'user_id' => $enrollment->user_id + 1000]);
    }

    public function test_down_refuses_when_index_is_missing(): void
    {
        $this->migration()->down();

        try {
            $this->migration()->down();
            $this->fail('down() phải dừng khi chỉ mục không tồn tại.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(self::INDEX.' không tồn tại', $exception->getMessage());
        }

        $this->assertSame($this->expectedPreexistingIndexes(), $this->indexes());
    }

    public function test_up_in_pretend_mode_records_create_index_without_executing_it(): void
    {
        $this->migration()->down();

        $queries = DB::pretend(fn () => $this->migration()->up());

        $this->assertCount(1, $this->ddlFor($queries, 'create unique index'));
        $this->assertFalse(Schema::hasIndex('enrollments', self::INDEX));
        $this->assertSame($this->expectedPreexistingIndexes(), $this->indexes());
    }

    public function test_down_in_pretend_mode_records_drop_index_without_executing_it(): void
    {
        $before = $this->indexes();
        $this->assertArrayHasKey(self::INDEX, $before);

        $queries = DB::pretend(fn () => $this->migration()->down());

        $this->assertCount(1, $this->ddlFor($queries, 'drop index'));
        $this->assertTrue(Schema::hasIndex('enrollments', self::INDEX));
        $this->assertSame($before, $this->indexes());
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function nonMatchingForeignKeys(): array
    {
        return [
            'enrollments(id)' => [['id']],
            'enrollments(id, user_id, course_id)' => [['id', 'user_id', 'course_id']],
        ];
    }

    /**
     * @param  list<string>  $referenced
     */
    #[DataProvider('nonMatchingForeignKeys')]
    public function test_down_is_not_blocked_by_foreign_keys_on_other_enrollment_keys(array $referenced): void
    {
        $enrollment = $this->enrollmentRow();
        $local = array_map(fn (string $column) => 'ref_'.$column, $referenced);
        Schema::create('m0_other_fk_probe', function (Blueprint $table) use ($local, $referenced) {
            $table->id();
            foreach ($local as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->foreign($local)->references($referenced)->on('enrollments');
        });
        // FK hợp lệ trên SQLite (đích là khóa chính / UNIQUE 3 cột sẵn có): bản ghi khớp được chèn
        DB::table('m0_other_fk_probe')->insert(array_combine($local, array_map(fn (string $c) => $enrollment->{$c}, $referenced)));

        $this->migration()->down();

        $this->assertFalse(Schema::hasIndex('enrollments', self::INDEX));
        $this->assertSame($this->expectedPreexistingIndexes(), $this->indexes());
        $this->assertSame(1, DB::table('m0_other_fk_probe')->count());
    }

    public function test_existing_user_id_course_id_unique_is_still_enforced(): void
    {
        $enrollment = $this->enrollmentRow();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->enrollmentRow(['user_id' => $enrollment->user_id, 'course_id' => $enrollment->course_id]);
    }

    private function migration(): Migration
    {
        return $this->load(self::MIGRATION);
    }

    private function load(string $path): Migration
    {
        return require base_path($path);
    }

    /**
     * Enrollment theo schema ở thời điểm M0 là migration cuối (P0.3-2 đã rollback nên chưa có progress_scope_link_id –
     * EnrollmentFactory luôn ghi cột này nên không dùng được ở đây).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function enrollmentRow(array $attributes = []): Enrollment
    {
        $attributes += [
            'user_id' => User::factory()->create()->id,
            'course_id' => Course::factory()->published()->create()->id,
        ];
        $id = DB::table('enrollments')->insertGetId($attributes + [
            'status' => 'in_progress', 'enrolled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Enrollment::query()->select(['id', 'user_id', 'course_id'])->findOrFail($id);
    }

    /**
     * FK ghép của M1: submissions(enrollment_id, user_id) → enrollments(id, user_id).
     *
     * @return array<string, mixed>|null
     */
    private function m1CompositeForeignKey(): ?array
    {
        foreach (Schema::getForeignKeys('submissions') as $foreignKey) {
            if ($foreignKey['columns'] === ['enrollment_id', 'user_id'] && $foreignKey['foreign_table'] === 'enrollments'
                && $foreignKey['foreign_columns'] === ['id', 'user_id']) {
                return $foreignKey;
            }
        }

        return null;
    }

    private function schemaSignature(): string
    {
        return json_encode([
            $this->indexes(), Schema::getColumns('submissions'), Schema::getForeignKeys('submissions'),
            Schema::getIndexes('submissions'),
        ]);
    }

    /**
     * Câu DDL đã ghi nhận (khi pretend) có thao tác $operation trên đúng chỉ mục M0 của bảng enrollments.
     *
     * @param  array<int, array{query: string}>  $queries
     * @return list<string>
     */
    private function ddlFor(array $queries, string $operation): array
    {
        return array_values(array_filter(
            array_column($queries, 'query'),
            fn (string $sql) => str_contains(strtolower($sql), $operation) && str_contains($sql, self::INDEX),
        ));
    }

    /**
     * @return array<string, array{columns: list<string>, unique: bool, primary: bool}>
     */
    private function indexes(): array
    {
        $result = [];
        foreach (Schema::getIndexes('enrollments') as $index) {
            $result[$index['name']] = [
                'columns' => $index['columns'],
                'unique' => (bool) $index['unique'],
                'primary' => (bool) $index['primary'],
            ];
        }
        ksort($result);

        return $result;
    }

    /**
     * Chỉ mục có sẵn từ migration 2026_11_20_000008 (khóa chính + hai UNIQUE) – M0 không được đụng tới.
     *
     * @return array<string, array{columns: list<string>, unique: bool, primary: bool}>
     */
    private function expectedPreexistingIndexes(): array
    {
        $expected = [
            'enrollments_id_user_id_course_id_unique' => ['columns' => ['id', 'user_id', 'course_id'], 'unique' => true, 'primary' => false],
            'enrollments_user_id_course_id_unique' => ['columns' => ['user_id', 'course_id'], 'unique' => true, 'primary' => false],
            'primary' => ['columns' => ['id'], 'unique' => true, 'primary' => true],
        ];
        ksort($expected);

        return $expected;
    }
}
