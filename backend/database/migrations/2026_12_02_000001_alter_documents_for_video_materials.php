<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.5 V1 – học liệu video YouTube (ERD_DATABASE_STATUS.md mục 4.9; thiết kế P0.5a/P0.5b, quyết định D1, D2, D10).
 *
 * - Thêm `video_source` ENUM('youtube') NULL, `video_url` VARCHAR(500) NULL, `duration_seconds` INT UNSIGNED NULL.
 *   Không thêm `thumbnail_path` (D10 – ảnh thu nhỏ suy ra từ ID YouTube).
 * - Cho phép NULL ở 4 cột file (`file_path`, `original_name`, `mime_type`, `file_size`) – giữ nguyên kiểu/độ dài/unsigned;
 *   không đổi dữ liệu. Tài liệu (document) vẫn bắt buộc đủ 4 cột nhờ CHECK.
 * - CHECK chỉ tạo trên MySQL (quy ước mục 8.2: SQLite kiểm tra tương đương ở backend; không tạo trên MariaDB vì cú pháp
 *   DROP CHECK). Mọi vế so sánh có thể NULL đều được chặn bằng IS [NOT] NULL trước (MySQL coi UNKNOWN là đạt CHECK –
 *   mục 8.1). `video_url` phải ở dạng chuẩn `https://www.youtube.com/watch?v=` + ID 11 ký tự (43 ký tự) – ứng dụng
 *   vẫn phải tự xác thực và chuẩn hóa URL/ID (CHECK là lớp bảo vệ cuối).
 *
 * Guard (chạy thật cả khi --pretend): dừng TRƯỚC DDL đầu tiên nếu đã có cột video (kể cả dở dang), đã có dòng
 * `material_type = 'video'` hoặc có dòng thiếu dữ liệu file. down(): từ chối nếu đã có học liệu video hoặc dòng thiếu dữ
 * liệu file (không thể khôi phục NOT NULL); ngược lại gỡ CHECK → khôi phục NOT NULL → xóa cột video (chịu được trạng thái
 * dở dang). Phải rollback video_watch_sessions (V2) trước.
 */
return new class extends Migration
{
    private const TABLE = 'documents';

    private const VIDEO_COLUMNS = ['video_source', 'video_url', 'duration_seconds'];

    private const FILE_COLUMNS = ['file_path', 'original_name', 'mime_type', 'file_size'];

    /** Giới hạn thời lượng video (giây): 1 giây – 4 giờ (D2) */
    public const MAX_DURATION_SECONDS = 14400;

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ tạo trên MySQL) */
    public const CHECKS = [
        // document: đủ 4 cột file, không có cột video; video: học liệu khóa học YouTube, có URL + thời lượng, không có file
        'chk_documents_material_shape' => "(`material_type` = 'document'"
            .' AND `video_source` IS NULL AND `video_url` IS NULL AND `duration_seconds` IS NULL'
            .' AND `file_path` IS NOT NULL AND `original_name` IS NOT NULL AND `mime_type` IS NOT NULL AND `file_size` IS NOT NULL)'
            ." OR (`material_type` = 'video' AND `scope` = 'course'"
            ." AND `video_source` IS NOT NULL AND `video_source` = 'youtube'"
            .' AND `video_url` IS NOT NULL AND `duration_seconds` IS NOT NULL'
            .' AND `file_path` IS NULL AND `original_name` IS NULL AND `mime_type` IS NULL AND `file_size` IS NULL)',
        'chk_documents_video_duration' => '`duration_seconds` IS NULL OR `duration_seconds` BETWEEN 1 AND '.self::MAX_DURATION_SECONDS,
        // Dạng chuẩn (D11): `https://www.youtube.com/watch?v=` + ID YouTube 11 ký tự [A-Za-z0-9_-] = 43 ký tự; so sánh nhị
        // phân (phân biệt hoa thường). CHAR_LENGTH chặn ký tự xuống dòng ở cuối mà `$` của REGEXP (ICU) vẫn cho qua.
        'chk_documents_video_url' => '`video_url` IS NULL OR (CHAR_LENGTH(`video_url`) = 43'
            ." AND `video_url` COLLATE utf8mb4_bin REGEXP '^https://www[.]youtube[.]com/watch[?]v=[A-Za-z0-9_-]{11}$')",
    ];

    /**
     * Biểu thức tương đương trên SQLite – CHỈ dùng để kiểm thử (SQLite không tạo CHECK theo quy ước mục 8.2, và không có
     * CHAR_LENGTH / REGEXP). GLOB phân biệt hoa thường; `[?]` là ký tự `?` theo nghĩa đen.
     *
     * @return array<string, string>
     */
    public function sqliteChecks(): array
    {
        return array_merge(self::CHECKS, [
            'chk_documents_video_url' => "`video_url` IS NULL OR `video_url` GLOB 'https://www.youtube.com/watch[?]v="
                .str_repeat('[A-Za-z0-9_-]', 11)."'",
        ]);
    }

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (! Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration (chưa đổi schema): bảng documents không tồn tại.');
            }
            $existing = array_values(array_filter(self::VIDEO_COLUMNS, fn (string $column) => Schema::hasColumn(self::TABLE, $column)));
            if ($existing !== []) {
                throw new RuntimeException('Dừng migration (chưa đổi schema): cột video đã tồn tại ('.implode(', ', $existing)
                    .') – schema lệch lịch sử migration hoặc lần chạy trước dừng giữa chừng, cần kiểm tra thủ công.');
            }
            $problems = [];
            if (DB::table(self::TABLE)->where('material_type', 'video')->exists()) {
                $problems[] = "đã có dòng material_type = 'video'";
            }
            if (DB::table(self::TABLE)->where(function ($query): void {
                foreach (self::FILE_COLUMNS as $column) {
                    $query->orWhereNull($column);
                }
            })->exists()) {
                $problems[] = 'có dòng thiếu dữ liệu file';
            }
            if ($problems !== []) {
                throw new RuntimeException('Dừng migration (chưa đổi schema): '.implode('; ', $problems).'.');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->string('file_path')->nullable()->change();
            $table->string('original_name')->nullable()->change();
            $table->string('mime_type', 150)->nullable()->change();
            $table->unsignedBigInteger('file_size')->nullable()->change();
        });

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->enum('video_source', ['youtube'])->nullable()->after('file_size');
            $table->string('video_url', 500)->nullable()->after('video_source');
            $table->unsignedInteger('duration_seconds')->nullable()->after('video_url');
        });

        if ($this->supportsChecks()) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ', $clauses));
        }
    }

    public function down(): void
    {
        $state = Schema::getConnection()->withoutPretending(function (): array {
            if (Schema::hasTable('video_watch_sessions')) {
                throw new RuntimeException('Không thể rollback V1: bảng video_watch_sessions còn tồn tại – rollback V2 trước.');
            }
            $columns = array_values(array_filter(self::VIDEO_COLUMNS, fn (string $column) => Schema::hasColumn(self::TABLE, $column)));
            if (DB::table(self::TABLE)->where('material_type', 'video')->exists()) {
                throw new RuntimeException('Không thể rollback V1: đã có học liệu video.');
            }
            if (DB::table(self::TABLE)->where(function ($query): void {
                foreach (self::FILE_COLUMNS as $column) {
                    $query->orWhereNull($column);
                }
            })->exists()) {
                throw new RuntimeException('Không thể rollback V1: có dòng thiếu dữ liệu file (không khôi phục được NOT NULL).');
            }

            return ['columns' => $columns, 'checks' => $this->existingChecks()];
        });

        if ($state['checks'] !== []) {
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ',
                array_map(fn (string $name) => "DROP CHECK `{$name}`", $state['checks'])));
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->string('file_path')->nullable(false)->change();
            $table->string('original_name')->nullable(false)->change();
            $table->string('mime_type', 150)->nullable(false)->change();
            $table->unsignedBigInteger('file_size')->nullable(false)->change();
        });

        if ($state['columns'] !== []) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($state['columns']));
        }
    }

    /**
     * Chỉ MySQL: down() dùng cú pháp `DROP CHECK` (MariaDB dùng `DROP CONSTRAINT`) – không tạo CHECK trên MariaDB để
     * up()/down() luôn đối xứng. Mục tiêu triển khai là MySQL 8.4; SQLite (test) không tạo CHECK.
     */
    private function supportsChecks(): bool
    {
        return DB::getDriverName() === 'mysql';
    }

    /**
     * CHECK của migration này đang có trên bảng (chỉ MySQL; SQLite không tạo).
     *
     * @return list<string>
     */
    private function existingChecks(): array
    {
        if (! $this->supportsChecks()) {
            return [];
        }

        return array_values(array_intersect(array_keys(self::CHECKS), array_column(DB::select(
            "SELECT CONSTRAINT_NAME AS name FROM information_schema.TABLE_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'",
            [self::TABLE],
        ), 'name')));
    }
};
