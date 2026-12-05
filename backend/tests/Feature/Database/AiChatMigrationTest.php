<?php

namespace Tests\Feature\Database;

use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * CHATBOT-MVP-2 – migration ai_conversations (course_id, timestamps, index user_id+course_id) và ai_messages (sources
 * JSON, content LONGTEXT trên MySQL). Chạy trên SQLite :memory: (phpunit.xml); RefreshDatabase đã chạy migration, các
 * test down()/up() chạy trong transaction của từng test. Đổi kiểu LONGTEXT chỉ thực hiện trên MySQL – ở đây không kiểm
 * chứng được (SQLite không phân biệt TEXT/LONGTEXT).
 */
class AiChatMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_05_000001_alter_ai_chat_tables_for_course_chatbot.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName(), 'Test migration chatbot chỉ chạy trên SQLite.');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    public function test_up_adds_course_id_timestamps_index_and_sources(): void
    {
        $conversations = $this->columns('ai_conversations');
        $this->assertSame(['integer', false], [$conversations['course_id'][0], $conversations['course_id'][1]], 'course_id NOT NULL');
        $this->assertTrue($conversations['created_at'][1]);
        $this->assertTrue($conversations['updated_at'][1]);

        $messages = $this->columns('ai_messages');
        $this->assertTrue($messages['sources'][1], 'sources nullable');
        $this->assertNull($messages['sources'][2]);
        $this->assertArrayHasKey('created_at', $messages, 'Giữ created_at');
        $this->assertArrayNotHasKey('updated_at', $messages);

        $indexes = $this->indexes('ai_conversations');
        $this->assertSame([['user_id', 'course_id'], false], $indexes['ai_conversations_user_id_course_id_index']);

        $foreignKeys = $this->foreignKeys('ai_conversations');
        $this->assertSame(['courses', ['id'], 'restrict'], $foreignKeys['course_id']);
        $this->assertSame(['users', ['id'], 'cascade'], $foreignKeys['user_id'], 'Giữ FK user_id CASCADE');
    }

    public function test_down_restores_previous_schema_and_up_round_trips(): void
    {
        $afterConversations = $this->columns('ai_conversations');
        $afterMessages = $this->columns('ai_messages');
        $afterIndexes = $this->indexes('ai_conversations');
        $afterForeignKeys = $this->foreignKeys('ai_conversations');

        $this->load()->down();

        $before = $this->columns('ai_conversations');
        foreach (['course_id', 'created_at', 'updated_at'] as $column) {
            $this->assertArrayNotHasKey($column, $before);
        }
        $this->assertArrayNotHasKey('sources', $this->columns('ai_messages'));
        $this->assertArrayNotHasKey('ai_conversations_user_id_course_id_index', $this->indexes('ai_conversations'));
        $this->assertSame(['user_id'], array_keys($this->foreignKeys('ai_conversations')));

        $this->load()->up();

        $this->assertSame($afterConversations, $this->columns('ai_conversations'));
        $this->assertSame($afterMessages, $this->columns('ai_messages'));
        $this->assertSame($afterIndexes, $this->indexes('ai_conversations'));
        $this->assertSame($afterForeignKeys, $this->foreignKeys('ai_conversations'));
    }

    public function test_up_refuses_when_chat_tables_contain_data(): void
    {
        $this->load()->down();
        $user = User::factory()->create();
        DB::table('ai_conversations')->insert(['user_id' => $user->id, 'title' => 'Cũ', 'started_at' => now()]);

        $this->assertRefuses(fn () => $this->load()->up(), 'ai_conversations');
        $this->assertArrayNotHasKey('course_id', $this->columns('ai_conversations'), 'Không đổi schema khi dừng');
        $this->assertSame(1, DB::table('ai_conversations')->count(), 'Không xóa dữ liệu');
    }

    public function test_up_refuses_when_messages_table_contains_data(): void
    {
        $this->load()->down();
        $user = User::factory()->create();
        $conversationId = DB::table('ai_conversations')->insertGetId(['user_id' => $user->id, 'title' => 'Cũ', 'started_at' => now()]);
        DB::table('ai_conversations')->delete();
        // Tin nhắn mồ côi chỉ để bảng ai_messages có dòng: hoãn kiểm tra FK tới lúc commit (test luôn rollback)
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('ai_messages')->insert(['conversation_id' => $conversationId, 'role' => 'user', 'content' => 'x', 'created_at' => now()]);

        $this->assertRefuses(fn () => $this->load()->up(), 'ai_messages');
        $this->assertArrayNotHasKey('sources', $this->columns('ai_messages'));
    }

    public function test_up_refuses_when_columns_already_exist(): void
    {
        // Schema hiện tại đã có course_id/sources – chạy lại up() phải dừng, không tạo trùng
        $this->assertRefuses(fn () => $this->load()->up(), 'course_id');
    }

    public function test_down_refuses_when_chatbot_data_exists(): void
    {
        [$user, $course] = $this->userAndCourse();
        $conversation = (new AiConversation)->forceFill([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Hỏi đáp',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $conversation->save();

        try {
            $this->load()->down();
            $this->fail('down() phải từ chối khi có dữ liệu chatbot');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Không thể rollback migration chatbot', $exception->getMessage());
        }
        $this->assertArrayHasKey('course_id', $this->columns('ai_conversations'), 'Không đổi schema khi từ chối');
        $this->assertSame(1, AiConversation::query()->count());
    }

    public function test_course_delete_is_restricted_and_user_delete_cascades(): void
    {
        [$user, $course] = $this->userAndCourse();
        $conversation = (new AiConversation)->forceFill([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Hỏi đáp',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $conversation->save();
        $message = (new AiMessage)->forceFill([
            'conversation_id' => $conversation->id, 'role' => 'assistant', 'content' => 'Trả lời',
            'sources' => [['document_id' => 5, 'title' => 'Chương 1']], 'created_at' => now(),
        ]);
        $message->save();

        $this->assertSame([['document_id' => 5, 'title' => 'Chương 1']], $message->fresh()->sources, 'sources lưu/đọc dạng JSON');

        try {
            DB::table('courses')->where('id', $course->id)->delete();
            $this->fail('Xóa cứng khóa học có hội thoại phải bị chặn (RESTRICT)');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('courses')->where('id', $course->id)->count());
        }

        DB::table('users')->where('id', $user->id)->delete();
        $this->assertSame(0, AiConversation::query()->count(), 'FK user_id CASCADE giữ nguyên');
    }

    // ---------- Trợ giúp ----------

    private function load(): Migration
    {
        return require base_path(self::MIGRATION);
    }

    /** @return array{0: User, 1: Course} */
    private function userAndCourse(): array
    {
        return [User::factory()->create(), Course::factory()->published()->create()];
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
            $foreignKeys[implode(',', $foreignKey['columns'])] = [$foreignKey['foreign_table'], $foreignKey['foreign_columns'], strtolower((string) $foreignKey['on_delete'])];
        }
        ksort($foreignKeys);

        return $foreignKeys;
    }
}
