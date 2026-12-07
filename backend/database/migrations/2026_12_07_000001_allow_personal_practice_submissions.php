<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * QUIZ-CÁ-NHÂN C1 – cho phép bài làm quiz cá nhân không gắn lượt đăng ký (ERD_DATABASE_STATUS.md mục 4.7, R7, P3-D17).
 *
 * - `submissions.enrollment_id` NOT NULL → NULL. NULL chỉ dành cho lượt `practice` của quiz cá nhân (người làm =
 *   quizzes.created_by); quiz khóa học vẫn luôn có enrollment hợp lệ (backend quyết định, không nhận từ client).
 * - CHECK `chk_submissions_enrollment_practice`: `enrollment_id IS NOT NULL OR attempt_type = 'practice'` (chỉ
 *   MySQL/MariaDB – quy ước mục 8.2: SQLite kiểm tra tương đương ở backend). Lượt `official` luôn có enrollment.
 * - FK ghép (enrollment_id, user_id) → enrollments(id, user_id) GIỮ NGUYÊN: khi enrollment_id NULL, MySQL/SQLite bỏ qua
 *   kiểm tra FK (MATCH SIMPLE); khi có giá trị, vẫn bảo đảm bài làm thuộc enrollment của chính người làm.
 *
 * Không đổi dữ liệu: mọi dòng hiện có đều có enrollment_id nên thỏa CHECK. Guard (chạy thật cả khi --pretend): bảng và
 * FK ghép tồn tại, cột đang NOT NULL, CHECK chưa tồn tại – trạng thái khác → dừng để kiểm tra thủ công.
 * down(): từ chối khi đã có bài làm enrollment_id NULL (không tự xóa hay gán enrollment cho bài làm quiz cá nhân).
 */
return new class extends Migration
{
    public const TABLE = 'submissions';

    public const CHECK = 'chk_submissions_enrollment_practice';

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (! Schema::hasTable(self::TABLE) || ! Schema::hasColumn(self::TABLE, 'enrollment_id')
                || ! Schema::hasColumn(self::TABLE, 'attempt_type')) {
                throw new RuntimeException('Dừng migration quiz cá nhân: thiếu bảng submissions hoặc cột enrollment_id/attempt_type.');
            }
            if ($this->enrollmentNullable()) {
                throw new RuntimeException('Dừng migration quiz cá nhân: submissions.enrollment_id đã cho phép NULL – cần kiểm tra thủ công.');
            }
            if (! $this->hasEnrollmentForeignKey()) {
                throw new RuntimeException('Dừng migration quiz cá nhân: thiếu FK (enrollment_id, user_id) → enrollments của M1.');
            }
            if ($this->hasCheck()) {
                throw new RuntimeException('Dừng migration quiz cá nhân: CHECK '.self::CHECK.' đã tồn tại – cần kiểm tra thủ công.');
            }
        });

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('enrollment_id')->nullable()->change();
        });

        if ($this->isMysql()) {
            DB::statement('ALTER TABLE `submissions` ADD CONSTRAINT `'.self::CHECK
                ."` CHECK (`enrollment_id` IS NOT NULL OR `attempt_type` = 'practice')");
        }
    }

    /**
     * Rollback có kiểm soát: còn bài làm không gắn enrollment → từ chối; còn lại bỏ CHECK và đưa cột về NOT NULL.
     */
    public function down(): void
    {
        $hasCheck = Schema::getConnection()->withoutPretending(function (): bool {
            if (DB::table(self::TABLE)->whereNull('enrollment_id')->exists()) {
                throw new RuntimeException('Không thể rollback: đã có bài làm quiz cá nhân (submissions.enrollment_id NULL).');
            }

            return $this->hasCheck();
        });

        if ($hasCheck) {
            DB::statement('ALTER TABLE `submissions` DROP CONSTRAINT `'.self::CHECK.'`');
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->unsignedBigInteger('enrollment_id')->nullable(false)->change();
        });
    }

    private function enrollmentNullable(): bool
    {
        foreach (Schema::getColumns(self::TABLE) as $column) {
            if ($column['name'] === 'enrollment_id') {
                return (bool) $column['nullable'];
            }
        }

        return false;
    }

    private function hasEnrollmentForeignKey(): bool
    {
        foreach (Schema::getForeignKeys(self::TABLE) as $foreignKey) {
            if ($foreignKey['columns'] === ['enrollment_id', 'user_id']
                && strtolower($foreignKey['foreign_table']) === 'enrollments'
                && $foreignKey['foreign_columns'] === ['id', 'user_id']) {
                return true;
            }
        }

        return false;
    }

    private function hasCheck(): bool
    {
        if (! $this->isMysql()) {
            return false;
        }

        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::raw('DATABASE()'))
            ->where('table_name', self::TABLE)
            ->where('constraint_type', 'CHECK')
            ->where('constraint_name', self::CHECK)
            ->exists();
    }

    private function isMysql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }
};
