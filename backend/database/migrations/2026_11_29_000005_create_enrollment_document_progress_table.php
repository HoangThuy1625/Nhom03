<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-2 – migration B: enrollment_document_progress (ERD_DATABASE_STATUS.md mục 4.3.2, bảng 13; plantuml_export.puml).
 *
 * Một dòng tổng hợp cho mỗi (enrollment, học liệu): xác nhận hoàn thành của sinh viên (P0.3-2) và các cột xem video
 * (P0.3-4 – tạo sẵn đúng ERD để không phải sửa bảng lần nữa). Tiến độ không bao giờ bị xóa hay đặt lại
 * is_completed = false (mục 4.3.2) – không có cascade, FK RESTRICT.
 *
 * - UNIQUE(enrollment_id, document_id).
 * - FK enrollment_id → enrollments(id), document_id → documents(id): RESTRICT.
 * - CHECK theo dòng chỉ tạo trên MySQL/MariaDB (quy ước mục 8.2: SQLite kiểm tra tương đương ở backend).
 *
 * Chỉ chạy sau migration A đã HOÀN TẤT (enrollments.progress_scope_link_id tồn tại và NOT NULL). Guard đọc metadata
 * chạy thật cả khi `migrate --pretend` (withoutPretending); DDL vẫn chịu chế độ pretend.
 */
return new class extends Migration
{
    private const TABLE = 'enrollment_document_progress';

    private const UNIQUE = 'enrollment_document_progress_enrollment_id_document_id_unique';

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    public const CHECKS = [
        'chk_enrollment_document_progress_percent' => '`progress_percent` BETWEEN 0 AND 100',
        // Hoàn thành ⇔ có thời điểm hoàn thành ⇔ có cách hoàn thành
        'chk_enrollment_document_progress_completion' => '`is_completed` IN (0, 1)'
            .' AND `is_completed` = (`completed_at` IS NOT NULL)'
            .' AND `is_completed` = (`completion_method` IS NOT NULL)',
    ];

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration: bảng '.self::TABLE.' đã tồn tại – cần kiểm tra thủ công.');
            }
            $column = collect(Schema::getColumns('enrollments'))->firstWhere('name', 'progress_scope_link_id');
            if ($column === null || $column['nullable']) {
                throw new RuntimeException(
                    'Dừng migration: enrollments.progress_scope_link_id chưa tồn tại hoặc còn nullable – chạy xong migration A trước.'
                );
            }
        });

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('enrollment_id')->constrained('enrollments')->restrictOnDelete();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();
            // Cột video (P0.3-4)
            $table->unsignedInteger('last_position_seconds')->nullable();
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->json('watched_segments')->nullable();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            // Hoàn thành
            $table->boolean('is_completed')->default(false);
            $table->enum('completion_method', ['student_confirmation', 'watch_time'])->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['enrollment_id', 'document_id'], self::UNIQUE);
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
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; đã có dữ liệu tiến độ → từ chối (không xóa tiến độ đã
     * ghi nhận); còn lại chỉ xóa bảng của migration B (CHECK, chỉ mục, FK đi theo bảng).
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            if (DB::table(self::TABLE)->exists()) {
                throw new RuntimeException('Không thể rollback migration B: bảng '.self::TABLE.' đã có dữ liệu tiến độ.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop(self::TABLE);
        }
    }
};
