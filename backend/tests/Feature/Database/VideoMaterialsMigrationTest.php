<?php

namespace Tests\Feature\Database;

use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Enrollment;
use App\Models\VideoWatchHeartbeat;
use App\Models\VideoWatchSession;
use Database\Factories\VideoWatchSessionFactory;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

/**
 * P0.5 V-1 – migration V1 (documents: cột video, cột file nullable), V2 (video_watch_sessions), V3
 * (video_watch_heartbeats); model và factory tương ứng. Thiết kế P0.5a/P0.5b.
 *
 * Chạy trên SQLite :memory: (phpunit.xml). RefreshDatabase đã chạy V1–V3; các test rollback/up bằng chính down()/up()
 * trong transaction của từng test. CHECK chỉ tạo trên MySQL (mục 8.2) – ở đây kiểm tra định nghĩa và đánh giá chính các
 * biểu thức đó trên SQLite (giá trị phải luôn là 0/1, không bao giờ NULL – MySQL coi UNKNOWN là đạt CHECK). Hành vi CHECK,
 * MODIFY cột và FK thật kiểm chứng riêng trên MySQL ở giai đoạn sau (cần phê duyệt).
 */
class VideoMaterialsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const V1 = 'database/migrations/2026_12_02_000001_alter_documents_for_video_materials.php';

    private const V2 = 'database/migrations/2026_12_02_000002_create_video_watch_sessions_table.php';

    private const V3 = 'database/migrations/2026_12_02_000003_create_video_watch_heartbeats_table.php';

    private const FILE_COLUMNS = ['file_path', 'original_name', 'mime_type', 'file_size'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Test migration P0.5 chỉ chạy trên SQLite.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    // ================= V1 – documents =================

    public function test_v1_adds_video_columns_and_only_relaxes_nullability_of_file_columns(): void
    {
        $after = $this->columns('documents');
        $this->rollbackAll();
        $before = $this->columns('documents');

        // Cột video mới: nullable, không default; kiểu theo SQLite (enum → varchar, int unsigned → integer)
        $this->assertSame(['varchar', true, null], $after['video_source']);
        $this->assertSame(['varchar', true, null], $after['video_url']);
        $this->assertSame(['integer', true, null], $after['duration_seconds']);
        foreach (['video_source', 'video_url', 'duration_seconds'] as $column) {
            $this->assertArrayNotHasKey($column, $before);
        }

        // 4 cột file: trước NOT NULL, sau nullable; kiểu và default giữ nguyên
        foreach (self::FILE_COLUMNS as $column) {
            $this->assertFalse($before[$column][1], "{$column} trước V1 là NOT NULL");
            $this->assertTrue($after[$column][1], "{$column} sau V1 cho phép NULL");
            $this->assertSame([$before[$column][0], $before[$column][2]], [$after[$column][0], $after[$column][2]], "{$column}: giữ kiểu/default");
        }

        // Mọi cột khác giữ nguyên hoàn toàn
        $others = array_diff(array_keys($before), self::FILE_COLUMNS);
        foreach ($others as $column) {
            $this->assertSame($before[$column], $after[$column], "Cột {$column} không đổi");
        }
    }

    /**
     * SQLite thực hiện change() bằng cách dựng lại bảng (tạo bảng tạm → chép → DROP bảng cũ). Trong transaction của
     * RefreshDatabase không tắt được kiểm tra FK (PRAGMA foreign_keys bị bỏ qua), nên DROP sẽ bị chặn nếu đang có dòng con
     * tham chiếu tới documents – giới hạn riêng của môi trường test SQLite; MySQL dùng ALTER … MODIFY, không dựng lại bảng.
     * Vì vậy dữ liệu kiểm tra ở đây là tài liệu chưa được tham chiếu; FK của bảng con được kiểm tra SAU khi dựng lại.
     */
    public function test_v1_keeps_data_indexes_foreign_keys_and_enum_checks_of_documents(): void
    {
        $this->rollbackAll();
        $course = Course::factory()->published()->create();
        $material = Document::factory()->courseMaterial($course->id)->create();
        $personal = Document::factory()->create();
        $rowsBefore = DB::table('documents')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $definitionBefore = $this->sqliteDefinition('documents');
        $indexes = $this->indexes('documents');
        $foreignKeys = $this->foreignKeys('documents');
        $referencing = $this->foreignKeysReferencing('documents');

        $this->load(self::V1)->up();

        $rowsAfter = DB::table('documents')->orderBy('id')->get()
            ->map(fn ($row) => array_diff_key((array) $row, array_flip(['video_source', 'video_url', 'duration_seconds'])))->all();
        $this->assertSame($rowsBefore, $rowsAfter, 'Dữ liệu tài liệu giữ nguyên');
        $this->assertSame([null], DB::table('documents')->distinct()->pluck('video_source')->all());
        $this->assertSame($indexes, $this->indexes('documents'));
        $this->assertSame($foreignKeys, $this->foreignKeys('documents'));
        $this->assertSame($referencing, $this->foreignKeysReferencing('documents'));

        // FK trỏ tới documents vẫn RESTRICT sau khi SQLite dựng lại bảng; FK của documents vẫn kiểm tra cha
        $link = CourseDocument::factory()->create(['course_id' => $course->id, 'document_id' => $material->id]);
        $this->assertThrows(fn () => DB::table('documents')->where('id', $link->document_id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('course_documents')->insert(['course_id' => $course->id, 'document_id' => 999999,
            'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]), QueryException::class);
        $this->assertThrows(fn () => DB::table('documents')->where('id', $personal->id)->update(['user_id' => 999999]), QueryException::class);
        // Cột enum mới có CHECK do Laravel tạo trên SQLite
        $this->assertThrows(fn () => DB::table('documents')->where('id', $personal->id)->update(['video_source' => 'vimeo']), QueryException::class);

        // Định nghĩa bảng sau V1 = trước V1, chỉ bỏ NOT NULL của 4 cột file và thêm 3 cột video (không mất ràng buộc nào
        // khác khi dựng lại bảng). Ghi chú: CHECK enum của scope/material_type đã không còn trên SQLite TỪ TRƯỚC V1 (do lần
        // dựng lại bảng ở migration cũ) – trên MySQL kiểu ENUM vẫn ràng buộc; V1 không làm thay đổi tình trạng này.
        $expected = $definitionBefore;
        foreach (['"file_path" varchar', '"original_name" varchar', '"mime_type" varchar', '"file_size" integer'] as $column) {
            $this->assertStringContainsString($column.' not null', $expected);
            $expected = str_replace($column.' not null', $column, $expected);
        }
        $expected = str_replace('"deleted_at" datetime, foreign key',
            '"deleted_at" datetime, "video_source" varchar check ("video_source" in (\'youtube\')), "video_url" varchar, '
            .'"duration_seconds" integer, foreign key', $expected);
        $this->assertSame($expected, $this->sqliteDefinition('documents'));
    }

    public function test_v1_check_constraints_are_defined_for_mysql_only_and_their_expressions_hold(): void
    {
        $checks = $this->checks(self::V1);
        $this->assertSame(['chk_documents_material_shape', 'chk_documents_video_duration', 'chk_documents_video_url'], array_keys($checks));
        $this->assertSqliteTableHasNoNamedChecks('documents', 'chk_documents_');
        $this->assertStringEndsWith('BETWEEN 1 AND 14400', $this->mysqlChecks(self::V1)['chk_documents_video_duration'],
            'Giới hạn dựng từ MAX_DURATION_SECONDS');

        $shape = fn (array $row) => $this->evaluate($checks['chk_documents_material_shape'], array_merge([
            'material_type' => 'document', 'scope' => 'personal', 'video_source' => null, 'video_url' => null,
            'duration_seconds' => null, 'file_path' => 'documents/1/a.pdf', 'original_name' => 'a.pdf',
            'mime_type' => 'application/pdf', 'file_size' => 10,
        ], $row));
        $video = ['material_type' => 'video', 'scope' => 'course', 'video_source' => 'youtube',
            'video_url' => 'https://www.youtube.com/watch?v=abcdefghijk', 'duration_seconds' => 600,
            'file_path' => null, 'original_name' => null, 'mime_type' => null, 'file_size' => null];

        $this->assertTrue($shape([]), 'Tài liệu cá nhân hợp lệ');
        $this->assertTrue($shape(['scope' => 'course']), 'Học liệu tài liệu hợp lệ');
        foreach (self::FILE_COLUMNS as $column) {
            $this->assertFalse($shape([$column => null]), "Tài liệu thiếu {$column}");
        }
        $this->assertFalse($shape(['video_source' => 'youtube']), 'Tài liệu không có cột video');
        $this->assertFalse($shape(['video_url' => 'https://www.youtube.com/watch?v=abcdefghijk']));
        $this->assertFalse($shape(['duration_seconds' => 60]));

        $this->assertTrue($shape($video), 'Video YouTube hợp lệ');
        $this->assertFalse($shape(['scope' => 'personal'] + $video), 'Video chỉ là học liệu khóa học');
        $this->assertFalse($shape(['video_source' => null] + $video), 'Video thiếu nguồn (vế NULL không được lọt)');
        $this->assertFalse($shape(['video_source' => 'vimeo'] + $video));
        $this->assertFalse($shape(['video_url' => null] + $video));
        $this->assertFalse($shape(['duration_seconds' => null] + $video));
        foreach (self::FILE_COLUMNS as $column) {
            $this->assertFalse($shape([$column => 'x'] + $video), "Video không có {$column}");
        }
        $this->assertFalse($shape(['material_type' => 'audio']), 'Loại học liệu khác');

        $duration = fn (?int $value) => $this->evaluate($checks['chk_documents_video_duration'], ['duration_seconds' => $value]);
        $this->assertSame([true, false, true, true, false], array_map($duration, [null, 0, 1, 14400, 14401]));
    }

    public function test_v1_video_url_check_accepts_only_the_canonical_youtube_url(): void
    {
        $this->assertSame(
            "`video_url` IS NULL OR (CHAR_LENGTH(`video_url`) = 43 AND `video_url` COLLATE utf8mb4_bin REGEXP '^https://www[.]youtube[.]com/watch[?]v=[A-Za-z0-9_-]{11}$')",
            $this->mysqlChecks(self::V1)['chk_documents_video_url'],
        );
        $check = $this->checks(self::V1)['chk_documents_video_url'];
        $url = fn (?string $value) => $this->evaluate($check, ['video_url' => $value]);

        $this->assertTrue($url(null), 'Tài liệu không có URL');
        $this->assertTrue($url('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertTrue($url('https://www.youtube.com/watch?v=a_b-C_d-E_f'), 'ID gồm A–Z, a–z, 0–9, _ và -');
        $this->assertSame(43, strlen('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));

        foreach ([
            '' => 'rỗng',
            'https://www.youtube.com/watch?v=dQw4w9WgXc' => 'ID 10 ký tự',
            'https://www.youtube.com/watch?v=dQw4w9WgXcQQ' => 'ID 12 ký tự',
            "https://www.youtube.com/watch?v=dQw4w9WgXcQ\n" => 'xuống dòng ở cuối',
            'https://www.youtube.com/watch?v=dQw4w9WgX!Q' => 'ký tự ngoài [A-Za-z0-9_-]',
            'https://www.youtube.com/watch?v=dQw4w9 gXcQ' => 'khoảng trắng',
            'HTTPS://WWW.YOUTUBE.COM/WATCH?V=dQw4w9WgXcQ' => 'sai hoa thường',
            'http://www.youtube.com/watch?v=dQw4w9WgXcQ1' => 'http',
            'https://youtu.be/dQw4w9WgXcQ' => 'dạng rút gọn chưa chuẩn hóa',
            'https://www.youtube.com/watchXv=dQw4w9WgXcQ' => 'ký tự ? bị thay',
            'https://wwwXyoutube.com/watch?v=dQw4w9WgXcQ' => 'ký tự . bị thay',
            'https://www.youtube.com/embed/dQw4w9WgXcQ1' => 'dạng embed',
        ] as $value => $label) {
            $this->assertFalse($url((string) $value), "Từ chối URL: {$label}");
        }
    }

    public function test_v1_factory_video_material_satisfies_the_check_expressions(): void
    {
        $link = VideoWatchSessionFactory::videoMaterialFor(Course::factory()->published()->create()->id);
        Document::factory()->create();
        Document::factory()->courseMaterial()->create();

        $this->assertSame('video', DB::table('documents')->where('id', $link->document_id)->value('material_type'));
        $this->assertTableSatisfiesChecks('documents', $this->checks(self::V1));
    }

    public function test_v1_up_stops_before_any_ddl_when_video_columns_already_exist(): void
    {
        $this->rollbackAll();
        Schema::table('documents', fn (Blueprint $table) => $table->string('video_url', 500)->nullable());
        $columns = $this->columns('documents');

        $this->assertStops(fn () => $this->load(self::V1)->up(), 'cột video đã tồn tại (video_url)');
        $this->assertSame($columns, $this->columns('documents'));
    }

    public function test_v1_up_stops_when_a_video_row_already_exists(): void
    {
        $this->rollbackAll();
        $document = Document::factory()->courseMaterial()->create(['material_type' => 'video']);
        $columns = $this->columns('documents');

        $this->assertStops(fn () => $this->load(self::V1)->up(), "đã có dòng material_type = 'video'");
        $this->assertSame($columns, $this->columns('documents'));
        $this->assertTrue(DB::table('documents')->where('id', $document->id)->exists(), 'Guard không sửa dữ liệu');
    }

    public function test_v1_guard_runs_for_real_in_pretend_mode_and_pretend_does_not_change_schema(): void
    {
        $this->rollbackAll();
        $columns = $this->columns('documents');

        $queries = array_column(DB::pretend(fn () => $this->load(self::V1)->up()), 'query');
        $this->assertNotEmpty($queries);
        $this->assertSame($columns, $this->columns('documents'), 'pretend không đổi schema');

        Document::factory()->courseMaterial()->create(['material_type' => 'video']);
        $this->assertStops(fn () => DB::pretend(fn () => $this->load(self::V1)->up()), "material_type = 'video'");
    }

    public function test_v1_down_refuses_while_sessions_table_exists_or_unsafe_rows_exist(): void
    {
        $this->assertStops(fn () => $this->load(self::V1)->down(), 'rollback V2 trước', 'Không thể rollback V1');

        $this->load(self::V3)->down();
        $this->load(self::V2)->down();

        $link = VideoWatchSessionFactory::videoMaterialFor(Course::factory()->published()->create()->id);
        $this->assertStops(fn () => $this->load(self::V1)->down(), 'đã có học liệu video', 'Không thể rollback V1');
        $this->assertTrue(Schema::hasColumn('documents', 'video_url'));

        DB::table('course_documents')->where('id', $link->id)->delete(); // chỉ để kiểm tra nhánh dòng thiếu dữ liệu file
        DB::table('documents')->where('id', $link->document_id)->update(['material_type' => 'document', 'video_source' => null,
            'video_url' => null, 'duration_seconds' => null]);
        $this->assertStops(fn () => $this->load(self::V1)->down(), 'thiếu dữ liệu file', 'Không thể rollback V1');
        $this->assertTrue(Schema::hasColumn('documents', 'video_url'));
    }

    public function test_v1_down_restores_the_original_documents_schema_and_is_repeatable(): void
    {
        $this->rollbackAll();
        $original = $this->columns('documents');
        $indexes = $this->indexes('documents');
        $this->load(self::V1)->up();
        Document::factory()->create();

        $this->load(self::V1)->down();
        $this->assertSame($original, $this->columns('documents'));
        $this->assertSame($indexes, $this->indexes('documents'));
        $this->assertSame(1, DB::table('documents')->count());

        // Trạng thái dở dang: chỉ còn một cột video → down() vẫn đưa về schema gốc; chạy lại khi không còn gì → không đổi
        Schema::table('documents', fn (Blueprint $table) => $table->unsignedInteger('duration_seconds')->nullable());
        $this->load(self::V1)->down();
        $this->assertSame($original, $this->columns('documents'));
        $this->load(self::V1)->down();
        $this->assertSame($original, $this->columns('documents'));
    }

    // ================= V2 – video_watch_sessions =================

    public function test_v2_creates_columns_with_expected_types_defaults_and_nullability(): void
    {
        $this->assertSame([
            'id' => ['integer', false, null],
            'enrollment_id' => ['integer', false, null],
            'document_id' => ['integer', false, null],
            'session_token' => ['varchar', false, null],
            'active_key' => ['varchar', true, null],
            'status' => ['varchar', false, "'active'"],
            'started_at' => ['datetime', false, null],
            'last_heartbeat_at' => ['datetime', true, null],
            'ended_at' => ['datetime', true, null],
            'last_sequence_no' => ['integer', false, "'0'"],
            'last_position_seconds' => ['integer', true, null],
            'credited_seconds' => ['integer', false, "'0'"],
            'rejected_seconds' => ['integer', false, "'0'"],
            'created_at' => ['datetime', true, null],
            'updated_at' => ['datetime', true, null],
        ], $this->columns('video_watch_sessions'));
    }

    public function test_v2_creates_unique_indexes_composite_index_and_restrict_foreign_keys(): void
    {
        $this->assertSame([
            'primary' => [['id'], true],
            'video_watch_sessions_active_key_unique' => [['active_key'], true],
            'video_watch_sessions_enrollment_id_document_id_status_index' => [['enrollment_id', 'document_id', 'status'], false],
            'video_watch_sessions_session_token_unique' => [['session_token'], true],
        ], $this->indexes('video_watch_sessions'));
        $this->assertSame([
            'document_id' => ['documents', ['id'], 'restrict'],
            'enrollment_id' => ['enrollments', ['id'], 'restrict'],
        ], $this->foreignKeys('video_watch_sessions'));
    }

    public function test_v2_session_token_is_unique_and_only_one_active_session_per_enrollment_and_document(): void
    {
        $session = VideoWatchSession::factory()->create();
        $attributes = ['enrollment_id' => $session->enrollment_id, 'document_id' => $session->document_id];

        $this->assertThrows(fn () => VideoWatchSession::factory()->create($attributes + ['session_token' => $session->session_token,
            'active_key' => null, 'status' => 'ended', 'ended_at' => now()]), UniqueConstraintViolationException::class);
        $this->assertThrows(fn () => VideoWatchSession::factory()->create($attributes), UniqueConstraintViolationException::class);

        // Phiên đã kết thúc có active_key NULL – nhiều NULL hợp lệ
        VideoWatchSession::factory()->ended()->create($attributes);
        VideoWatchSession::factory()->superseded()->create($attributes);
        VideoWatchSession::factory()->expired()->create($attributes);
        $this->assertSame(4, VideoWatchSession::query()->count());
        $this->assertSame(1, VideoWatchSession::query()->whereNotNull('active_key')->count());
    }

    public function test_v2_foreign_keys_reject_unknown_parents_and_restrict_delete(): void
    {
        $session = VideoWatchSession::factory()->create();

        $this->assertThrows(fn () => VideoWatchSession::factory()->create(['enrollment_id' => 999999, 'document_id' => $session->document_id,
            'active_key' => null, 'status' => 'ended', 'ended_at' => now()]), QueryException::class);
        $this->assertThrows(fn () => VideoWatchSession::factory()->create(['enrollment_id' => $session->enrollment_id, 'document_id' => 999999,
            'active_key' => null, 'status' => 'ended', 'ended_at' => now()]), QueryException::class);
        $this->assertThrows(fn () => DB::table('enrollments')->where('id', $session->enrollment_id)->delete(), QueryException::class);
        $this->assertThrows(fn () => DB::table('documents')->where('id', $session->document_id)->delete(), QueryException::class);
        $this->assertSame(1, VideoWatchSession::query()->count());
    }

    public function test_v2_status_only_accepts_known_values(): void
    {
        $session = VideoWatchSession::factory()->create();

        $this->assertThrows(fn () => DB::table('video_watch_sessions')->where('id', $session->id)->update(['status' => 'paused']), QueryException::class);
        $this->assertSame(['active', 'ended', 'expired', 'superseded'], VideoWatchSession::STATUSES);
    }

    public function test_v2_check_constraints_are_defined_for_mysql_only_and_their_expressions_hold(): void
    {
        $checks = $this->checks(self::V2);
        $this->assertSame(['chk_video_watch_sessions_active_key', 'chk_video_watch_sessions_ended_at',
            'chk_video_watch_sessions_active_key_value'], array_keys($checks));
        $this->assertSqliteTableHasNoNamedChecks('video_watch_sessions', 'chk_video_watch_sessions_');
        $this->assertSame("`active_key` IS NULL OR `active_key` = CONCAT(`enrollment_id`, ':', `document_id`)",
            $this->mysqlChecks(self::V2)['chk_video_watch_sessions_active_key_value']);

        $value = fn (?string $key) => $this->evaluate($checks['chk_video_watch_sessions_active_key_value'],
            ['active_key' => $key, 'enrollment_id' => 5, 'document_id' => 17]);
        $this->assertTrue($value(null), 'Phiên đã kết thúc không có khóa');
        $this->assertTrue($value('5:17'));
        foreach (['5:18', '17:5', '6:17', '5:17 ', ' 5:17', '5-17', '', '0005:17'] as $wrong) {
            $this->assertFalse($value($wrong), "Khóa phải đúng enrollment:document – {$wrong}");
        }

        $row = fn (string $status, ?string $key, ?string $endedAt) => [
            $this->evaluate($checks['chk_video_watch_sessions_active_key'], ['status' => $status, 'active_key' => $key]),
            $this->evaluate($checks['chk_video_watch_sessions_ended_at'], ['status' => $status, 'ended_at' => $endedAt]),
        ];
        $this->assertSame([true, true], $row('active', '1:2', null));
        $this->assertSame([false, true], $row('active', null, null), 'Active phải có active_key');
        $this->assertSame([true, false], $row('active', '1:2', '2026-12-02 10:00:00'), 'Active không có ended_at');
        foreach (['ended', 'expired', 'superseded'] as $status) {
            $this->assertSame([true, true], $row($status, null, '2026-12-02 10:00:00'), $status);
            $this->assertSame([false, true], $row($status, '1:2', '2026-12-02 10:00:00'), "{$status} không giữ active_key");
            $this->assertSame([true, false], $row($status, null, null), "{$status} phải có ended_at");
        }
    }

    public function test_v2_factory_states_satisfy_the_check_expressions(): void
    {
        $session = VideoWatchSession::factory()->create();
        $attributes = ['enrollment_id' => $session->enrollment_id, 'document_id' => $session->document_id];
        VideoWatchSession::factory()->ended()->create($attributes);
        VideoWatchSession::factory()->expired()->create($attributes);
        VideoWatchSession::factory()->superseded()->create($attributes);

        $this->assertSame(VideoWatchSession::activeKeyFor($session->enrollment_id, $session->document_id),
            DB::table('video_watch_sessions')->where('id', $session->id)->value('active_key'));
        $this->assertTableSatisfiesChecks('video_watch_sessions', $this->checks(self::V2));
        $this->assertTableSatisfiesChecks('documents', $this->checks(self::V1));
    }

    public function test_v2_model_refuses_to_save_inconsistent_states_without_fixing_them(): void
    {
        $session = VideoWatchSession::factory()->create();
        $key = VideoWatchSession::activeKeyFor($session->enrollment_id, $session->document_id);
        $violations = [
            'active thiếu active_key' => ['active_key' => null],
            'active sai active_key' => ['active_key' => $session->enrollment_id.':'.($session->document_id + 1)],
            'active có ended_at' => ['ended_at' => now()],
            'ended còn active_key' => ['status' => 'ended', 'ended_at' => now()],
            'ended thiếu ended_at' => ['status' => 'ended', 'active_key' => null],
            'expired thiếu ended_at' => ['status' => 'expired', 'active_key' => null],
            'superseded còn active_key' => ['status' => 'superseded', 'ended_at' => now()],
            'trạng thái lạ' => ['status' => 'paused', 'active_key' => null, 'ended_at' => now()],
        ];

        foreach ($violations as $label => $changes) {
            $fresh = $session->fresh();
            try {
                $fresh->forceFill($changes)->save();
                $this->fail("Model phải từ chối: {$label}");
            } catch (LogicException $exception) {
                $this->assertStringContainsString('Phiên xem video', $exception->getMessage(), $label);
            }
            $this->assertSame([VideoWatchSession::STATUS_ACTIVE, $key, null],
                (array) array_values((array) DB::table('video_watch_sessions')->where('id', $session->id)
                    ->first(['status', 'active_key', 'ended_at'])), "Không ghi gì khi vi phạm: {$label}");
        }

        // Chuyển trạng thái hợp lệ (kết thúc phiên) được lưu; model không tự sửa dữ liệu sai thành đúng
        $session->fresh()->forceFill(['status' => 'ended', 'active_key' => null, 'ended_at' => now()])->save();
        $this->assertSame('ended', DB::table('video_watch_sessions')->where('id', $session->id)->value('status'));
        $this->assertThrows(fn () => VideoWatchSession::factory()->create(['status' => 'ended']), LogicException::class);
    }

    public function test_v2_with_status_factory_states_are_consistent(): void
    {
        $session = VideoWatchSession::factory()->withStatus('active')->create();
        $attributes = ['enrollment_id' => $session->enrollment_id, 'document_id' => $session->document_id];
        foreach (['ended', 'expired', 'superseded'] as $status) {
            $row = VideoWatchSession::factory()->withStatus($status)->create($attributes);
            $this->assertSame([$status, null], [$row->status, $row->active_key]);
            $this->assertNotNull($row->ended_at);
        }

        $this->assertSame(VideoWatchSession::activeKeyFor($session->enrollment_id, $session->document_id), $session->active_key);
        $this->assertNull($session->ended_at);
        $this->assertTableSatisfiesChecks('video_watch_sessions', $this->checks(self::V2));
    }

    public function test_v2_and_v3_timestamps_keep_milliseconds(): void
    {
        $startedAt = now()->setTime(10, 0, 0, 123000);
        $session = VideoWatchSession::factory()->create(['started_at' => $startedAt, 'last_heartbeat_at' => $startedAt->copy()->addMilliseconds(15456)]);
        $heartbeat = VideoWatchHeartbeat::factory()->create(['session_id' => $session->id, 'received_at' => $startedAt->copy()->addMilliseconds(789)]);

        $raw = DB::table('video_watch_sessions')->where('id', $session->id)->first(['started_at', 'last_heartbeat_at']);
        $this->assertStringEndsWith('10:00:00.123', $raw->started_at);
        $this->assertStringEndsWith('10:00:15.579', $raw->last_heartbeat_at);
        $this->assertStringEndsWith('10:00:00.912', DB::table('video_watch_heartbeats')->where('id', $heartbeat->id)->value('received_at'));
        $this->assertSame(15456, (int) $session->fresh()->started_at->diffInMilliseconds($session->fresh()->last_heartbeat_at));
    }

    public function test_models_refuse_mass_assignment(): void
    {
        $this->assertThrows(fn () => VideoWatchSession::query()->create(['status' => 'active']), MassAssignmentException::class);
        $this->assertThrows(fn () => new VideoWatchHeartbeat(['sequence_no' => 1]), MassAssignmentException::class);
        $this->assertSame(0, VideoWatchSession::query()->count());
    }

    public function test_v2_and_v3_guards_run_for_real_in_pretend_mode(): void
    {
        // V3 còn dữ liệu → down() ở chế độ pretend vẫn từ chối (guard chạy thật), không xóa gì
        VideoWatchHeartbeat::factory()->create();
        $this->assertStops(fn () => DB::pretend(fn () => $this->load(self::V3)->down()), 'đã có nhịp báo', 'Không thể rollback V3');
        $this->assertSame(1, DB::table('video_watch_heartbeats')->count());
        $this->assertStops(fn () => DB::pretend(fn () => $this->load(self::V3)->up()), 'video_watch_heartbeats đã tồn tại', 'Dừng migration');
        $this->assertStops(fn () => DB::pretend(fn () => $this->load(self::V2)->down()), 'rollback V3 trước', 'Không thể rollback V2');
        $this->assertStops(fn () => DB::pretend(fn () => $this->load(self::V2)->up()), 'video_watch_sessions đã tồn tại', 'Dừng migration');

        // Bảng rỗng: pretend down/up chỉ sinh câu lệnh, không đổi schema
        DB::table('video_watch_heartbeats')->delete();
        DB::table('video_watch_sessions')->delete();
        $queries = array_column(DB::pretend(fn () => $this->load(self::V3)->down()), 'query');
        $this->assertContains('drop table "video_watch_heartbeats"', $queries);
        $this->assertTrue(Schema::hasTable('video_watch_heartbeats'));

        $this->load(self::V3)->down();
        $queries = array_column(DB::pretend(fn () => $this->load(self::V2)->down()), 'query');
        $this->assertContains('drop table "video_watch_sessions"', $queries);
        $this->assertTrue(Schema::hasTable('video_watch_sessions'));
        $queries = array_column(DB::pretend(fn () => $this->load(self::V3)->up()), 'query');
        $this->assertNotEmpty(array_filter($queries, fn (string $sql) => str_starts_with($sql, 'create table "video_watch_heartbeats"')));
        $this->assertFalse(Schema::hasTable('video_watch_heartbeats'));
    }

    public function test_v2_up_refuses_when_table_exists_or_v1_has_not_run(): void
    {
        $this->load(self::V3)->down();
        $this->assertStops(fn () => $this->load(self::V2)->up(), 'video_watch_sessions đã tồn tại', 'Dừng migration');

        $this->load(self::V2)->down();
        $this->load(self::V1)->down();
        $this->assertStops(fn () => $this->load(self::V2)->up(), 'chạy migration V1 trước', 'Dừng migration');
        $this->assertFalse(Schema::hasTable('video_watch_sessions'));
    }

    public function test_v2_down_refuses_while_heartbeats_table_exists_or_with_sessions_and_drops_when_empty(): void
    {
        $this->assertStops(fn () => $this->load(self::V2)->down(), 'rollback V3 trước', 'Không thể rollback V2');

        $this->load(self::V3)->down();
        VideoWatchSession::factory()->create();
        $this->assertStops(fn () => $this->load(self::V2)->down(), 'đã có phiên xem', 'Không thể rollback V2');
        $this->assertSame(1, DB::table('video_watch_sessions')->count());

        DB::table('video_watch_sessions')->delete(); // chỉ để kiểm tra nhánh bảng rỗng
        $this->load(self::V2)->down();
        $this->assertFalse(Schema::hasTable('video_watch_sessions'));
        $this->load(self::V2)->down(); // không có bảng → không làm gì
        $this->load(self::V2)->up();
        $this->assertTrue(Schema::hasTable('video_watch_sessions'));
    }

    // ================= V3 – video_watch_heartbeats =================

    public function test_v3_creates_columns_unique_index_and_restrict_foreign_key(): void
    {
        $this->assertSame([
            'id' => ['integer', false, null],
            'session_id' => ['integer', false, null],
            'sequence_no' => ['integer', false, null],
            'player_state' => ['varchar', false, null],
            'reported_from_seconds' => ['numeric', true, null],
            'reported_to_seconds' => ['numeric', true, null],
            'server_elapsed_ms' => ['integer', false, null],
            'credited_seconds' => ['integer', false, "'0'"],
            'result' => ['varchar', false, null],
            'reject_reason' => ['varchar', true, null],
            'received_at' => ['datetime', false, null],
        ], $this->columns('video_watch_heartbeats'));
        $this->assertSame([
            'primary' => [['id'], true],
            'video_watch_heartbeats_session_id_sequence_no_unique' => [['session_id', 'sequence_no'], true],
        ], $this->indexes('video_watch_heartbeats'));
        $this->assertSame(['session_id' => ['video_watch_sessions', ['id'], 'restrict']], $this->foreignKeys('video_watch_heartbeats'));
    }

    public function test_v3_sequence_is_unique_per_session_and_foreign_key_restricts(): void
    {
        $heartbeat = VideoWatchHeartbeat::factory()->create(['sequence_no' => 1]);

        $this->assertThrows(fn () => VideoWatchHeartbeat::factory()->create(['session_id' => $heartbeat->session_id, 'sequence_no' => 1]),
            UniqueConstraintViolationException::class);
        VideoWatchHeartbeat::factory()->create(['session_id' => $heartbeat->session_id, 'sequence_no' => 2]);
        VideoWatchHeartbeat::factory()->create(['sequence_no' => 1]); // phiên khác: cùng số thứ tự được

        $this->assertThrows(fn () => VideoWatchHeartbeat::factory()->create(['session_id' => 999999]), QueryException::class);
        $this->assertThrows(fn () => DB::table('video_watch_sessions')->where('id', $heartbeat->session_id)->delete(), QueryException::class);
        $this->assertSame(3, VideoWatchHeartbeat::query()->count());
    }

    public function test_v3_enums_only_accept_known_values(): void
    {
        $heartbeat = VideoWatchHeartbeat::factory()->create();

        $this->assertThrows(fn () => DB::table('video_watch_heartbeats')->where('id', $heartbeat->id)->update(['result' => 'duplicate']), QueryException::class);
        $this->assertThrows(fn () => DB::table('video_watch_heartbeats')->where('id', $heartbeat->id)->update(['player_state' => 'seeking']), QueryException::class);
        $this->assertSame(['accepted', 'clamped', 'rejected', 'keepalive'], VideoWatchHeartbeat::RESULTS);
    }

    public function test_v3_check_constraints_are_defined_for_mysql_only_and_their_expressions_hold(): void
    {
        $checks = $this->checks(self::V3);
        $this->assertSame([
            'chk_video_watch_heartbeats_reported_pair',
            'chk_video_watch_heartbeats_keepalive',
            'chk_video_watch_heartbeats_reported_range',
            'chk_video_watch_heartbeats_credited',
            'chk_video_watch_heartbeats_credited_span',
            'chk_video_watch_heartbeats_reject_reason',
        ], array_keys($checks));
        $mysql = $this->mysqlChecks(self::V3);
        $this->assertStringContainsString('FLOOR(`reported_to_seconds`) - FLOOR(`reported_from_seconds`)', $mysql['chk_video_watch_heartbeats_credited_span']);
        $this->assertStringContainsString("TRIM(`reject_reason`) <> ''", $mysql['chk_video_watch_heartbeats_reject_reason']);
        $this->assertSame(2, substr_count($mysql['chk_video_watch_heartbeats_reported_range'], 'BETWEEN 0 AND 14400'), 'Dựng từ MAX_POSITION_SECONDS');
        $this->assertSqliteTableHasNoNamedChecks('video_watch_heartbeats', 'chk_video_watch_heartbeats_');

        $valid = fn (array $row) => $this->satisfiesAll($checks, array_merge([
            'reported_from_seconds' => 0, 'reported_to_seconds' => 15, 'credited_seconds' => 15,
            'result' => 'accepted', 'reject_reason' => null,
        ], $row));

        $this->assertTrue($valid([]), 'accepted 0 → 15');
        $this->assertTrue($valid(['result' => 'clamped', 'credited_seconds' => 32, 'reported_to_seconds' => 120]));
        $this->assertTrue($valid(['result' => 'keepalive', 'reported_from_seconds' => null, 'reported_to_seconds' => null, 'credited_seconds' => 0]));
        $this->assertTrue($valid(['result' => 'rejected', 'reject_reason' => 'negative_span', 'credited_seconds' => 0,
            'reported_from_seconds' => 20, 'reported_to_seconds' => 10]), 'Bị từ chối: lưu nguyên giá trị khai để kiểm toán');
        $this->assertTrue($valid(['reported_from_seconds' => 14400, 'reported_to_seconds' => 14400, 'credited_seconds' => 0]));

        $this->assertFalse($valid(['reported_to_seconds' => null]), 'from/to phải cùng có');
        $this->assertFalse($valid(['reported_from_seconds' => null]), 'from/to phải cùng có');
        $this->assertFalse($valid(['result' => 'keepalive', 'credited_seconds' => 0]), 'keepalive không có vị trí');
        $this->assertFalse($valid(['reported_from_seconds' => null, 'reported_to_seconds' => null, 'credited_seconds' => 0]),
            'Không có vị trí thì phải là keepalive');
        $this->assertFalse($valid(['reported_from_seconds' => 20, 'reported_to_seconds' => 10]), 'to < from chỉ khi bị từ chối');
        $this->assertFalse($valid(['reported_from_seconds' => -1]));
        $this->assertFalse($valid(['reported_to_seconds' => 14400.001]));
        $this->assertFalse($valid(['result' => 'rejected', 'credited_seconds' => 0]), 'Bị từ chối phải có lý do');
        $this->assertFalse($valid(['reject_reason' => 'negative_span']), 'Chỉ nhịp báo bị từ chối có lý do');
        $this->assertFalse($valid(['result' => 'rejected', 'reject_reason' => 'x', 'credited_seconds' => 5]), 'Bị từ chối không được cộng');
        $this->assertFalse($valid(['result' => 'keepalive', 'reported_from_seconds' => null, 'reported_to_seconds' => null, 'credited_seconds' => 1]),
            'Giữ phiên không được cộng');

        // L8 – số giây cộng ≤ floor(to) − floor(from) (thuật toán xét đoạn giây nguyên [floor(from), floor(to)])
        $span = fn (float $from, float $to, int $credited, string $result = 'accepted') => $valid([
            'reported_from_seconds' => $from, 'reported_to_seconds' => $to, 'credited_seconds' => $credited, 'result' => $result]);
        $this->assertTrue($span(0, 15, 15));
        $this->assertFalse($span(0, 15, 16));
        $this->assertTrue($span(0.5, 15.4, 15), 'floor(15.4) − floor(0.5) = 15');
        $this->assertFalse($span(0.5, 15.4, 16));
        $this->assertTrue($span(14.9, 15.1, 1), 'Đoạn rất ngắn qua mốc giây: tối đa 1');
        $this->assertFalse($span(14.9, 15.1, 2));
        $this->assertTrue($span(15.1, 15.9, 0), 'Đoạn trong cùng một giây: không cộng');
        $this->assertFalse($span(15.1, 15.9, 1));
        $this->assertTrue($span(0, 120, 32, 'clamped'), 'Bị cắt theo hạn mức: ≤ độ dài đoạn');
        $this->assertTrue($span(14399.5, 14400, 1));
        $this->assertTrue($span(30, 30, 0), 'Đoạn độ dài 0');

        // L8 – lý do từ chối không rỗng; chỉ nhịp báo bị từ chối có lý do
        foreach (['', '   '] as $blank) {
            $this->assertFalse($valid(['result' => 'rejected', 'reject_reason' => $blank, 'credited_seconds' => 0]), 'Lý do rỗng');
        }
        $this->assertFalse($valid(['reject_reason' => '']), 'Chuỗi rỗng ở nhịp báo không bị từ chối cũng không hợp lệ');
        $this->assertTrue($valid(['result' => 'rejected', 'reject_reason' => 'too_fast', 'credited_seconds' => 0]));
    }

    public function test_v3_factory_states_satisfy_the_check_expressions_and_heartbeats_are_append_only(): void
    {
        $heartbeat = VideoWatchHeartbeat::factory()->create(['sequence_no' => 1]);
        VideoWatchHeartbeat::factory()->keepalive()->create(['session_id' => $heartbeat->session_id, 'sequence_no' => 3]);
        VideoWatchHeartbeat::factory()->rejected()->create(['session_id' => $heartbeat->session_id, 'sequence_no' => 2]);

        $this->assertTableSatisfiesChecks('video_watch_heartbeats', $this->checks(self::V3));
        $this->assertSame([1, 2, 3], $heartbeat->session->heartbeats->pluck('sequence_no')->all(), 'Quan hệ sắp theo sequence_no');
        $this->assertSame('15.000', $heartbeat->fresh()->reported_to_seconds);

        $this->assertThrows(fn () => $heartbeat->forceFill(['credited_seconds' => 99])->save(), LogicException::class);
        $this->assertThrows(fn () => $heartbeat->delete(), LogicException::class);
        $this->assertSame(15, (int) DB::table('video_watch_heartbeats')->where('id', $heartbeat->id)->value('credited_seconds'));
    }

    public function test_v3_up_refuses_when_table_exists_or_v2_has_not_run(): void
    {
        $this->assertStops(fn () => $this->load(self::V3)->up(), 'video_watch_heartbeats đã tồn tại', 'Dừng migration');

        $this->load(self::V3)->down();
        $this->load(self::V2)->down();
        $this->assertStops(fn () => $this->load(self::V3)->up(), 'chạy migration V2 trước', 'Dừng migration');
        $this->assertFalse(Schema::hasTable('video_watch_heartbeats'));
    }

    public function test_v3_down_refuses_with_heartbeats_and_drops_only_its_table_when_empty(): void
    {
        VideoWatchHeartbeat::factory()->create();
        $this->assertStops(fn () => $this->load(self::V3)->down(), 'đã có nhịp báo', 'Không thể rollback V3');
        $this->assertSame(1, DB::table('video_watch_heartbeats')->count());

        DB::table('video_watch_heartbeats')->delete(); // chỉ để kiểm tra nhánh bảng rỗng
        $this->load(self::V3)->down();
        $this->assertFalse(Schema::hasTable('video_watch_heartbeats'));
        $this->assertTrue(Schema::hasTable('video_watch_sessions'));
        $this->load(self::V3)->down(); // không có bảng → không làm gì
    }

    // ================= V1 → V3 cùng nhau =================

    public function test_full_rollback_and_reapply_restores_identical_schema(): void
    {
        $tables = ['documents', 'video_watch_sessions', 'video_watch_heartbeats'];
        $snapshot = fn () => array_map(fn (string $table) => [
            $this->columns($table), $this->indexes($table), $this->foreignKeys($table),
        ], $tables);
        $before = $snapshot();

        $this->rollbackAll();
        $this->assertFalse(Schema::hasTable('video_watch_sessions'));
        $this->assertFalse(Schema::hasTable('video_watch_heartbeats'));
        $this->assertFalse(Schema::hasColumn('documents', 'video_url'));

        $this->load(self::V1)->up();
        $this->load(self::V2)->up();
        $this->load(self::V3)->up();
        $this->assertSame($before, $snapshot());
    }

    public function test_session_relations_and_hidden_internal_fields(): void
    {
        $session = VideoWatchSession::factory()->create();

        $this->assertSame($session->enrollment_id, $session->enrollment->id);
        $this->assertSame('video', $session->document->material_type->value);
        $this->assertTrue($session->isActive());
        $this->assertSame(Enrollment::query()->whereKey($session->enrollment_id)->value('course_id'),
            CourseDocument::query()->where('document_id', $session->document_id)->value('course_id'),
            'Factory gắn video vào chính khóa học của enrollment');
        $this->assertArrayNotHasKey('session_token', $session->toArray());
        $this->assertArrayNotHasKey('active_key', $session->toArray());
    }

    // ---------- Hỗ trợ ----------

    private function load(string $path): Migration
    {
        return require base_path($path);
    }

    /** Rollback V3 → V2 → V1 – trạng thái trước P0.5. */
    private function rollbackAll(): void
    {
        $this->load(self::V3)->down();
        $this->load(self::V2)->down();
        $this->load(self::V1)->down();
    }

    /**
     * Biểu thức CHECK để ĐÁNH GIÁ trên SQLite (bản tương đương của migration – sqliteChecks()).
     *
     * @return array<string, string>
     */
    private function checks(string $path): array
    {
        $checks = $this->load($path)->sqliteChecks();
        $this->assertSame(array_keys($this->mysqlChecks($path)), array_keys($checks), 'Cùng tập CHECK với MySQL');

        return $checks;
    }

    /**
     * Định nghĩa CHECK thật sẽ tạo trên MySQL (hằng số CHECKS).
     *
     * @return array<string, string>
     */
    private function mysqlChecks(string $path): array
    {
        return (new ReflectionClass($this->load($path)))->getConstant('CHECKS');
    }

    /**
     * Đánh giá MỘT biểu thức CHECK trên SQLite với các giá trị cột cho trước; kết quả phải là 0/1, không bao giờ NULL.
     *
     * @param  array<string, mixed>  $values
     */
    private function evaluate(string $expression, array $values): bool
    {
        // PDO bind số thực thành chuỗi; cột của SELECT không có kiểu nên SQLite sẽ so sánh chuỗi với số (TEXT > số).
        // Số thực (giá trị do chính test đặt) được đưa vào dưới dạng literal số để giữ đúng kiểu NUMERIC như cột thật.
        $columns = [];
        $bindings = [];
        foreach ($values as $name => $value) {
            if (is_float($value)) {
                $this->assertTrue(is_finite($value));
                $columns[] = sprintf('%.6F as `%s`', $value, $name);
            } else {
                $columns[] = "? as `{$name}`";
                $bindings[] = $value;
            }
        }
        $result = DB::selectOne("select ({$expression}) as ok from (select ".implode(', ', $columns).')', $bindings)->ok;
        $this->assertNotNull($result, "CHECK không được cho kết quả NULL: {$expression}");

        return (bool) $result;
    }

    /**
     * @param  array<string, string>  $checks
     * @param  array<string, mixed>  $values
     */
    private function satisfiesAll(array $checks, array $values): bool
    {
        foreach ($checks as $expression) {
            if (! $this->evaluate($expression, $values)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Mọi dòng thật của bảng thỏa mọi biểu thức CHECK (dữ liệu factory khớp ràng buộc MySQL).
     *
     * @param  array<string, string>  $checks
     */
    private function assertTableSatisfiesChecks(string $table, array $checks): void
    {
        $this->assertGreaterThan(0, DB::table($table)->count());
        foreach ($checks as $name => $expression) {
            $violations = DB::table($table)->whereRaw("not ({$expression})")->orWhereRaw("({$expression}) is null")->count();
            $this->assertSame(0, $violations, "{$table}: {$name}");
        }
    }

    private function assertSqliteTableHasNoNamedChecks(string $table, string $prefix): void
    {
        $this->assertStringNotContainsString($prefix, $this->sqliteDefinition($table), 'CHECK có tên chỉ tạo trên MySQL');
    }

    private function sqliteDefinition(string $table): string
    {
        return (string) DB::selectOne("select sql from sqlite_master where type = 'table' and name = ?", [$table])->sql;
    }

    private function assertStops(\Closure $action, string $expected, string $prefix = 'Dừng migration (chưa đổi schema)'): void
    {
        try {
            $action();
            $this->fail('Migration phải dừng: '.$expected);
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($prefix, $exception->getMessage());
            $this->assertStringContainsString($expected, $exception->getMessage());
        }
    }

    /** @return array<string, array{0: string, 1: bool, 2: mixed}> */
    private function columns(string $table): array
    {
        $columns = [];
        foreach (Schema::getColumns($table) as $column) {
            $columns[$column['name']] = [$column['type_name'], $column['nullable'], $column['default']];
        }

        return $columns;
    }

    /** @return array<string, array{0: list<string>, 1: bool}> */
    private function indexes(string $table): array
    {
        $indexes = [];
        foreach (Schema::getIndexes($table) as $index) {
            $indexes[$index['name']] = [$index['columns'], (bool) $index['unique']];
        }
        ksort($indexes);

        return $indexes;
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: string}> */
    private function foreignKeys(string $table): array
    {
        $foreignKeys = [];
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $foreignKeys[implode(',', $foreignKey['columns'])] = [$foreignKey['foreign_table'], $foreignKey['foreign_columns'], $foreignKey['on_delete']];
        }
        ksort($foreignKeys);

        return $foreignKeys;
    }

    /** @return list<string> FK của các bảng khác trỏ tới $table */
    private function foreignKeysReferencing(string $table): array
    {
        $found = [];
        foreach (Schema::getTableListing() as $other) {
            $name = str_contains($other, '.') ? substr($other, strrpos($other, '.') + 1) : $other;
            foreach (Schema::getForeignKeys($name) as $foreignKey) {
                if ($foreignKey['foreign_table'] === $table) {
                    $found[] = $name.'('.implode(',', $foreignKey['columns']).') '.$foreignKey['on_delete'];
                }
            }
        }
        sort($found);

        return $found;
    }
}
