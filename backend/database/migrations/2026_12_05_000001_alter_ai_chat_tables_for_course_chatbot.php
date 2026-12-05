<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CHATBOT-MVP – gắn cuộc trò chuyện AI với một khóa học và lưu nguồn tham chiếu của câu trả lời.
 *
 * ai_conversations:
 *  - `course_id` BIGINT UNSIGNED NOT NULL, FK → courses ON DELETE RESTRICT (khóa học dùng xóa mềm; không xóa dây chuyền
 *    hội thoại khi có ai xóa cứng khóa học). FK `user_id` CASCADE có sẵn GIỮ NGUYÊN (ERD: dữ liệu riêng của sinh viên).
 *  - `created_at`, `updated_at` (ứng dụng ghi bằng giờ PHP/Laravel).
 *  - Chỉ mục (`user_id`, `course_id`) – liệt kê hội thoại của sinh viên theo khóa học.
 * ai_messages:
 *  - `sources` JSON NULL – danh sách {document_id, title} học liệu đã đưa vào ngữ cảnh của câu trả lời.
 *  - `content` TEXT → LONGTEXT (ERD). Chỉ đổi trên MySQL/MariaDB; SQLite không phân biệt độ dài TEXT.
 *  - `created_at` (DEFAULT CURRENT_TIMESTAMP) giữ nguyên; ứng dụng luôn ghi giá trị tường minh, không dựa vào default.
 *
 * Guard (chạy thật cả khi --pretend): hai bảng tồn tại, chưa có cột/chỉ mục/khóa ngoại sẽ tạo, và CẢ HAI bảng RỖNG
 * (không tự chuyển đổi hay xóa dữ liệu). down(): từ chối khi đã có dữ liệu chatbot (tránh mất hội thoại).
 */
return new class extends Migration
{
    public const CONVERSATIONS = 'ai_conversations';

    public const MESSAGES = 'ai_messages';

    public const INDEX = 'ai_conversations_user_id_course_id_index';

    public const FOREIGN = 'ai_conversations_course_id_foreign';

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            foreach ([self::CONVERSATIONS, self::MESSAGES] as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException("Dừng migration chatbot: thiếu bảng {$table}.");
                }
            }
            $this->assertEmpty('Dừng migration chatbot');
            foreach (['course_id', 'created_at', 'updated_at'] as $column) {
                if (Schema::hasColumn(self::CONVERSATIONS, $column)) {
                    throw new RuntimeException("Dừng migration chatbot: cột ai_conversations.{$column} đã tồn tại – cần kiểm tra thủ công.");
                }
            }
            if (Schema::hasColumn(self::MESSAGES, 'sources')) {
                throw new RuntimeException('Dừng migration chatbot: cột ai_messages.sources đã tồn tại – cần kiểm tra thủ công.');
            }
            if (in_array(self::INDEX, Schema::getIndexListing(self::CONVERSATIONS), true)) {
                throw new RuntimeException('Dừng migration chatbot: chỉ mục '.self::INDEX.' đã tồn tại.');
            }
            $foreignNames = array_column(Schema::getForeignKeys(self::CONVERSATIONS), 'name');
            if (in_array(self::FOREIGN, $foreignNames, true)) {
                throw new RuntimeException('Dừng migration chatbot: khóa ngoại '.self::FOREIGN.' đã tồn tại.');
            }
        });

        Schema::table(self::CONVERSATIONS, function (Blueprint $table): void {
            $table->foreignId('course_id')->after('user_id')->constrained('courses')->restrictOnDelete();
            $table->timestamps();
            $table->index(['user_id', 'course_id'], self::INDEX);
        });

        Schema::table(self::MESSAGES, function (Blueprint $table): void {
            $table->json('sources')->nullable()->after('content');
        });

        if ($this->isMysql()) {
            Schema::table(self::MESSAGES, function (Blueprint $table): void {
                $table->longText('content')->change();
            });
        }
    }

    /**
     * Rollback có kiểm soát: đã có hội thoại hoặc tin nhắn → từ chối; còn lại hoàn tác đúng các thay đổi của up().
     */
    public function down(): void
    {
        Schema::getConnection()->withoutPretending(fn () => $this->assertEmpty('Không thể rollback migration chatbot'));

        if ($this->isMysql()) {
            Schema::table(self::MESSAGES, function (Blueprint $table): void {
                $table->text('content')->change();
            });
        }

        Schema::table(self::MESSAGES, function (Blueprint $table): void {
            $table->dropColumn('sources');
        });

        // MySQL bỏ chỉ mục ngầm của FK user_id khi chỉ mục ghép (user_id, course_id) đã bao phủ nó; FK vẫn cần một chỉ
        // mục bắt đầu bằng user_id → tạo lại trước khi xóa chỉ mục ghép (nếu không MySQL báo lỗi 1553).
        $userIdIndexed = collect(Schema::getIndexes(self::CONVERSATIONS))
            ->contains(fn (array $index) => $index['name'] !== self::INDEX && ($index['columns'][0] ?? null) === 'user_id');
        Schema::table(self::CONVERSATIONS, function (Blueprint $table) use ($userIdIndexed): void {
            $table->dropForeign(['course_id']); // tên sinh ra = self::FOREIGN (SQLite không hỗ trợ xóa FK theo tên)
            if (! $userIdIndexed && $this->isMysql()) {
                $table->index('user_id', 'ai_conversations_user_id_foreign');
            }
        });
        Schema::table(self::CONVERSATIONS, function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });

        Schema::table(self::CONVERSATIONS, function (Blueprint $table): void {
            $table->dropColumn(['course_id', 'created_at', 'updated_at']);
        });
    }

    private function assertEmpty(string $prefix): void
    {
        foreach ([self::CONVERSATIONS, self::MESSAGES] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("{$prefix}: bảng {$table} đã có dữ liệu (không tự chuyển đổi hoặc xóa).");
            }
        }
    }

    private function isMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
