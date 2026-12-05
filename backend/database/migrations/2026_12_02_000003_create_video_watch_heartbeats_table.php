<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.5 V3 – nhịp báo xem video, chỉ thêm (append-only) (ERD `video_watch_heartbeats`; thiết kế P0.5a/P0.5b, D5, D6).
 *
 * - FK `session_id` → video_watch_sessions RESTRICT; UNIQUE(`session_id`, `sequence_no`) chống ghi trùng/phát lại (cũng
 *   là chỉ mục cho FK).
 * - `reported_from_seconds` / `reported_to_seconds`: vị trí client tự khai (YouTube IFrame API) – chỉ để kiểm toán; NULL
 *   ở nhịp báo giữ phiên (`keepalive`). `server_elapsed_ms`, `credited_seconds` do máy chủ tính.
 * - Không có created_at/updated_at; thời điểm là `received_at` (máy chủ, TIMESTAMP(3) – mili giây).
 * - CHECK chỉ tạo trên MySQL/MariaDB (mục 8.2): cặp vị trí, giữ phiên, miền vị trí, chỉ accepted/clamped được cộng, số
 *   giây cộng ≤ FLOOR(to) − FLOOR(from), lý do từ chối không rỗng.
 *
 * Guard (chạy thật cả khi --pretend): bảng chưa tồn tại và V2 đã chạy. down(): từ chối khi đã có nhịp báo.
 */
return new class extends Migration
{
    private const TABLE = 'video_watch_heartbeats';

    /** Vị trí tối đa ghi nhận (giây) – bằng thời lượng video tối đa của V1 (4 giờ) */
    public const MAX_POSITION_SECONDS = 14400;

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    public const CHECKS = [
        // from và to cùng có hoặc cùng NULL; NULL ⇔ nhịp báo giữ phiên
        'chk_video_watch_heartbeats_reported_pair' => '(`reported_from_seconds` IS NULL) = (`reported_to_seconds` IS NULL)',
        'chk_video_watch_heartbeats_keepalive' => "(`result` = 'keepalive') = (`reported_from_seconds` IS NULL)",
        // Vị trí trong 0–MAX; to ≥ from, trừ nhịp báo bị từ chối (lưu nguyên giá trị client khai để kiểm toán)
        'chk_video_watch_heartbeats_reported_range' => '`reported_from_seconds` IS NULL OR `reported_to_seconds` IS NULL OR'
            .' (`reported_from_seconds` BETWEEN 0 AND '.self::MAX_POSITION_SECONDS
            .' AND `reported_to_seconds` BETWEEN 0 AND '.self::MAX_POSITION_SECONDS
            ." AND (`reported_to_seconds` >= `reported_from_seconds` OR `result` = 'rejected'))",
        // Chỉ nhịp báo accepted/clamped được cộng thời gian (keepalive, rejected luôn 0)
        'chk_video_watch_heartbeats_credited' => "`credited_seconds` = 0 OR `result` IN ('accepted', 'clamped')",
        // Số giây được cộng không vượt độ dài đoạn báo theo giây nguyên – thuật toán xét đoạn [floor(from), floor(to)] (D8)
        'chk_video_watch_heartbeats_credited_span' => '`credited_seconds` = 0 OR (`reported_from_seconds` IS NOT NULL'
            .' AND `reported_to_seconds` IS NOT NULL'
            .' AND `credited_seconds` <= FLOOR(`reported_to_seconds`) - FLOOR(`reported_from_seconds`))',
        // Bị từ chối ⇒ lý do không rỗng (khoảng trắng cũng là rỗng); kết quả khác ⇒ lý do NULL (kể cả chuỗi rỗng bị cấm)
        'chk_video_watch_heartbeats_reject_reason' => "(`result` = 'rejected' AND `reject_reason` IS NOT NULL AND TRIM(`reject_reason`) <> '')"
            ." OR (`result` <> 'rejected' AND `reject_reason` IS NULL)",
    ];

    /**
     * Biểu thức tương đương trên SQLite – CHỈ dùng để kiểm thử (SQLite không tạo CHECK theo quy ước mục 8.2, và bản SQLite
     * của PHP không có FLOOR). Vị trí luôn ≥ 0 khi được cộng nên CAST(… AS INTEGER) (cắt phần thập phân) = FLOOR.
     *
     * @return array<string, string>
     */
    public function sqliteChecks(): array
    {
        return array_merge(self::CHECKS, [
            'chk_video_watch_heartbeats_credited_span' => '`credited_seconds` = 0 OR (`reported_from_seconds` IS NOT NULL'
                .' AND `reported_to_seconds` IS NOT NULL'
                .' AND `credited_seconds` <= CAST(`reported_to_seconds` AS INTEGER) - CAST(`reported_from_seconds` AS INTEGER))',
        ]);
    }

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration: bảng '.self::TABLE.' đã tồn tại – cần kiểm tra thủ công.');
            }
            if (! Schema::hasTable('video_watch_sessions')) {
                throw new RuntimeException('Dừng migration: bảng video_watch_sessions chưa tồn tại – chạy migration V2 trước.');
            }
        });

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->foreignId('session_id')->constrained('video_watch_sessions')->restrictOnDelete();
            $table->unsignedInteger('sequence_no');
            $table->enum('player_state', ['playing', 'paused', 'buffering', 'ended']);
            $table->decimal('reported_from_seconds', 10, 3)->nullable();
            $table->decimal('reported_to_seconds', 10, 3)->nullable();
            $table->unsignedInteger('server_elapsed_ms');
            $table->unsignedInteger('credited_seconds')->default(0);
            $table->enum('result', ['accepted', 'clamped', 'rejected', 'keepalive']);
            $table->string('reject_reason', 50)->nullable();
            $table->timestamp('received_at', 3); // mili giây (M1)

            $table->unique(['session_id', 'sequence_no']);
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
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; đã có nhịp báo → từ chối; còn lại xóa bảng.
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            if (DB::table(self::TABLE)->exists()) {
                throw new RuntimeException('Không thể rollback V3: bảng '.self::TABLE.' đã có nhịp báo.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop(self::TABLE);
        }
    }
};
