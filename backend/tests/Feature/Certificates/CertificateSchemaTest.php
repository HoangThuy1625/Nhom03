<?php

namespace Tests\Feature\Certificates;

use App\Models\Certificate;
use App\Models\CertificateStatusHistory;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\Certificates\CertificateCodeGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.3-3B – schema certificates / certificate_status_histories (migration 2026_12_01_000001/000002) trên SQLite.
 * CHECK mẫu mã/lịch sử chỉ tạo trên MySQL/MariaDB – ở đây kiểm tra quy tắc tương đương của backend
 * (CertificateCodeGenerator::isValid) và chỉ các ràng buộc SQLite thực thi được (UNIQUE, FK).
 */
class CertificateSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function certificateFor(Enrollment $enrollment, array $attributes = []): Certificate
    {
        return Certificate::factory()->create([
            'enrollment_id' => $enrollment->id,
            'user_id' => $enrollment->user_id,
            'course_id' => $enrollment->course_id,
            ...$attributes,
        ]);
    }

    public function test_tables_and_columns_exist_after_full_migration(): void
    {
        $this->assertTrue(Schema::hasColumns('certificates', [
            'id', 'enrollment_id', 'user_id', 'course_id', 'certificate_code', 'certificate_code_suffix',
            'student_name_snapshot', 'course_title_snapshot', 'final_score', 'learning_material_percent', 'issued_at',
            'file_path', 'status', 'revoked_at', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('certificate_status_histories', [
            'id', 'certificate_id', 'performed_by', 'action', 'from_status', 'to_status', 'reason', 'performed_at',
        ]));
        $this->assertFalse(Schema::hasColumn('certificate_status_histories', 'updated_at'));
        // Bảng cũ vẫn nguyên (migration mới không đụng tới)
        foreach (['enrollments', 'submissions', 'submission_answers', 'enrollment_document_progress', 'course_completion_requirements'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
    }

    public function test_unique_indexes_and_composite_foreign_key_are_declared(): void
    {
        $unique = collect(Schema::getIndexes('certificates'))->where('unique', true)->pluck('columns')->all();
        foreach ([['enrollment_id'], ['certificate_code'], ['certificate_code_suffix']] as $columns) {
            $this->assertContains($columns, $unique);
        }

        $foreign = collect(Schema::getForeignKeys('certificates'))
            ->map(fn (array $fk) => [$fk['columns'], $fk['foreign_table'], $fk['foreign_columns'], strtolower((string) $fk['on_delete'])]);
        $this->assertContains([['enrollment_id', 'user_id', 'course_id'], 'enrollments', ['id', 'user_id', 'course_id'], 'restrict'], $foreign->all());
        $this->assertContains([['user_id'], 'users', ['id'], 'restrict'], $foreign->all());
        $this->assertContains([['course_id'], 'courses', ['id'], 'restrict'], $foreign->all());

        $historyForeign = collect(Schema::getForeignKeys('certificate_status_histories'))
            ->map(fn (array $fk) => [$fk['columns'], $fk['foreign_table'], strtolower((string) $fk['on_delete'])])->all();
        $this->assertContains([['certificate_id'], 'certificates', 'restrict'], $historyForeign);
        $this->assertContains([['performed_by'], 'users', 'restrict'], $historyForeign);
    }

    public function test_one_certificate_per_enrollment(): void
    {
        $enrollment = Enrollment::factory()->completed()->create();
        $this->certificateFor($enrollment);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->certificateFor($enrollment);
    }

    public function test_certificate_code_is_unique(): void
    {
        Certificate::factory()->withCode('SAME0001')->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Certificate::factory()->create(['certificate_code' => 'EDUAI-2026-SAME0001', 'certificate_code_suffix' => 'OTHER001']);
    }

    public function test_suffix_is_unique_across_years(): void
    {
        Certificate::factory()->withCode('SAME0001', '2025')->create();

        $this->expectException(UniqueConstraintViolationException::class);
        Certificate::factory()->withCode('SAME0001', '2026')->create();
    }

    public function test_composite_foreign_key_rejects_mismatched_owner(): void
    {
        $enrollment = Enrollment::factory()->completed()->create();
        $stranger = User::factory()->create();

        $this->expectException(QueryException::class);
        $this->certificateFor($enrollment, ['user_id' => $stranger->id]);
    }

    public function test_restrict_prevents_deleting_enrollment_user_or_certificate_with_history(): void
    {
        $enrollment = Enrollment::factory()->completed()->create();
        $certificate = $this->certificateFor($enrollment);
        CertificateStatusHistory::factory()->for($certificate)->create();

        foreach ([
            fn () => DB::table('enrollments')->where('id', $enrollment->id)->delete(),
            fn () => DB::table('users')->where('id', $enrollment->user_id)->delete(),
            fn () => DB::table('certificates')->where('id', $certificate->id)->delete(),
        ] as $delete) {
            try {
                $delete();
                $this->fail('FK RESTRICT phải chặn xóa.');
            } catch (QueryException) {
                // đúng: bị chặn
            }
        }
        $this->assertSame(1, Certificate::count());
        $this->assertSame(1, CertificateStatusHistory::count());
    }

    public function test_history_is_append_only(): void
    {
        $history = CertificateStatusHistory::factory()->create();

        foreach ([fn () => $history->forceFill(['reason' => 'sửa'])->save(), fn () => $history->delete()] as $change) {
            try {
                $change();
                $this->fail('Lịch sử chứng chỉ phải chỉ được thêm mới.');
            } catch (LogicException) {
                // đúng
            }
        }
        $this->assertNull($history->fresh()->reason);
    }

    public function test_rollback_refuses_to_drop_tables_with_data(): void
    {
        $history = CertificateStatusHistory::factory()->create();
        $migrations = [
            require database_path('migrations/2026_12_01_000002_create_certificate_status_histories_table.php'),
            require database_path('migrations/2026_12_01_000001_create_certificates_table.php'),
        ];

        foreach ($migrations as $migration) {
            try {
                $migration->down();
                $this->fail('Rollback phải bị từ chối khi bảng đã có dữ liệu.');
            } catch (RuntimeException $exception) {
                $this->assertStringStartsWith('Không thể rollback', $exception->getMessage());
            }
        }
        $this->assertTrue(Schema::hasTable('certificates'));
        $this->assertTrue(Schema::hasTable('certificate_status_histories'));
        $this->assertTrue($history->fresh()->exists);
    }

    public function test_migration_refuses_to_run_when_table_already_exists(): void
    {
        $migration = require database_path('migrations/2026_12_01_000001_create_certificates_table.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('đã tồn tại');
        $migration->up();
    }

    // ---------------------------------------------------------------- mẫu mã (tương đương CHECK MySQL)

    public function test_generator_produces_valid_unique_codes_from_the_allowed_alphabet(): void
    {
        $generator = new CertificateCodeGenerator;
        $issuedAt = Carbon::parse('2026-06-15 10:00:00');
        $suffixes = [];

        for ($i = 0; $i < 200; $i++) {
            ['code' => $code, 'suffix' => $suffix] = $generator->generate($issuedAt);
            $this->assertTrue(CertificateCodeGenerator::isValid($code, $suffix), $code);
            $this->assertSame('EDUAI-2026-'.$suffix, $code);
            $suffixes[] = $suffix;
        }
        $this->assertGreaterThan(195, count(array_unique($suffixes)), 'Đuôi mã phải ngẫu nhiên (36^8 khả năng).');
    }

    #[DataProvider('codeCases')]
    public function test_code_validation_mirrors_mysql_checks(string $code, string $suffix, bool $valid): void
    {
        $this->assertSame($valid, CertificateCodeGenerator::isValid($code, $suffix));
    }

    public static function codeCases(): array
    {
        return [
            'hợp lệ' => ['EDUAI-2026-AB12CD34', 'AB12CD34', true],
            'chỉ chữ số' => ['EDUAI-2026-00000000', '00000000', true],
            'chữ thường' => ['EDUAI-2026-ab12cd34', 'ab12cd34', false],
            'đuôi 7 ký tự' => ['EDUAI-2026-AB12CD3', 'AB12CD3', false],
            'đuôi 9 ký tự' => ['EDUAI-2026-AB12CD345', 'AB12CD345', false],
            'ký tự đặc biệt' => ['EDUAI-2026-AB12CD-4', 'AB12CD-4', false],
            'năm 3 chữ số' => ['EDUAI-202-AB12CD34', 'AB12CD34', false],
            'tiền tố sai' => ['EDUAX-2026-AB12CD34', 'AB12CD34', false],
            'đuôi không khớp mã' => ['EDUAI-2026-AB12CD34', 'AB12CD35', false],
            'xuống dòng cuối' => ["EDUAI-2026-AB12CD34\n", 'AB12CD34', false],
        ];
    }
}
