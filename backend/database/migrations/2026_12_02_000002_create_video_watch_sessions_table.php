<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.5 V2 – phiên xem video (ERD `video_watch_sessions`; thiết kế P0.5a/P0.5b, quyết định D6, D7).
 *
 * - Một phiên thuộc một enrollment và một học liệu video; FK RESTRICT (không xóa dây chuyền dữ liệu học tập).
 * - `session_token` CHAR(36) UNIQUE – máy chủ cấp (UUID), client chỉ dùng để gửi nhịp báo.
 * - `active_key` VARCHAR(64) NULL UNIQUE = "{enrollment_id}:{document_id}" khi phiên đang active, NULL khi đã kết thúc
 *   → mỗi cặp enrollment–học liệu có tối đa MỘT phiên active (MySQL/SQLite cho phép nhiều NULL trong UNIQUE).
 * - `status`: active | ended | expired | superseded (D7: tab mở sau thay phiên của tab trước – bổ sung so với ERD).
 * - Số giây do máy chủ tính (`credited_seconds`, `rejected_seconds`), không nhận từ client.
 * - CHECK chỉ tạo trên MySQL/MariaDB (mục 8.2): active ⇔ có active_key ⇔ chưa có ended_at; active_key (nếu có) đúng
 *   bằng "{enrollment_id}:{document_id}". Model kiểm tra cùng bất biến trước khi lưu (mọi DB, kể cả SQLite).
 * - `started_at`, `last_heartbeat_at` là TIMESTAMP(3) (mili giây) để máy chủ tính thời gian trôi qua chính xác.
 *
 * Guard (chạy thật cả khi --pretend): bảng chưa tồn tại và V1 đã chạy (cột video của documents). down(): từ chối khi
 * còn bảng nhịp báo (rollback V3 trước) hoặc đã có phiên.
 */
return new class extends Migration
{
    private const TABLE = 'video_watch_sessions';

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    public const CHECKS = [
        'chk_video_watch_sessions_active_key' => "(`status` = 'active') = (`active_key` IS NOT NULL)",
        'chk_video_watch_sessions_ended_at' => "(`status` = 'active') = (`ended_at` IS NULL)",
        // active_key (nếu có) đúng bằng "{enrollment_id}:{document_id}" – hai cột NOT NULL nên vế phải không bao giờ NULL
        'chk_video_watch_sessions_active_key_value' => "`active_key` IS NULL OR `active_key` = CONCAT(`enrollment_id`, ':', `document_id`)",
    ];

    /**
     * Biểu thức tương đương trên SQLite – CHỈ dùng để kiểm thử (SQLite không tạo CHECK theo quy ước mục 8.2); nối chuỗi
     * bằng toán tử `||`.
     *
     * @return array<string, string>
     */
    public function sqliteChecks(): array
    {
        return array_merge(self::CHECKS, [
            'chk_video_watch_sessions_active_key_value' => "`active_key` IS NULL OR `active_key` = (`enrollment_id` || ':' || `document_id`)",
        ]);
    }

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration: bảng '.self::TABLE.' đã tồn tại – cần kiểm tra thủ công.');
            }
            if (! Schema::hasTable('enrollments') || ! Schema::hasColumn('documents', 'duration_seconds')) {
                throw new RuntimeException('Dừng migration: thiếu bảng enrollments hoặc cột video của documents – chạy migration V1 trước.');
            }
        });

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();
            $table->char('session_token', 36)->unique();
            $table->string('active_key', 64)->nullable()->unique();
            $table->enum('status', ['active', 'ended', 'expired', 'superseded'])->default('active');
            // Mili giây: thời gian trôi qua giữa hai nhịp báo do máy chủ tính từ các cột này (M1)
            $table->timestamp('started_at', 3);
            $table->timestamp('last_heartbeat_at', 3)->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('last_sequence_no')->default(0);
            $table->unsignedInteger('last_position_seconds')->nullable();
            $table->unsignedInteger('credited_seconds')->default(0);
            $table->unsignedInteger('rejected_seconds')->default(0);
            $table->timestamps();

            $table->index(['enrollment_id', 'document_id', 'status']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; còn bảng nhịp báo hoặc đã có phiên → từ chối.
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            if (Schema::hasTable('video_watch_heartbeats')) {
                throw new RuntimeException('Không thể rollback V2: bảng video_watch_heartbeats còn tồn tại – rollback V3 trước.');
            }
            if (DB::table(self::TABLE)->exists()) {
                throw new RuntimeException('Không thể rollback V2: bảng '.self::TABLE.' đã có phiên xem.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop(self::TABLE);
        }
    }
};
