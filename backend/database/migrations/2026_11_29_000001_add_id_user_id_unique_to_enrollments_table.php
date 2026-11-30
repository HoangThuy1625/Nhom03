<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-1 – migration M0: UNIQUE(id, user_id) trên enrollments (ERD_DATABASE_STATUS.md mục 1.5 P3-D16, 4.7, 9).
 *
 * Là khóa đích của FK ghép submissions(enrollment_id, user_id) → enrollments(id, user_id) ở M1: MySQL 8.4
 * (restrict_fk_on_non_standard_key = ON) và SQLite đều cần UNIQUE khớp ĐÚNG các cột được tham chiếu, nên
 * UNIQUE(id, user_id, course_id) sẵn có (đích FK 3 cột của certificates – P0.3-3) không dùng thay được.
 *
 * Chỉ thêm chỉ mục: id là khóa chính nên (id, user_id) luôn duy nhất – không cần backfill, không đổi dữ liệu,
 * không đụng khóa chính, các UNIQUE/FK/CHECK khác.
 */
return new class extends Migration
{
    private const INDEX = 'enrollments_id_user_id_unique';

    /**
     * Guard chỉ ĐỌC metadata và chạy thật cả khi `migrate --pretend` (ở chế độ pretend mọi SELECT trả rỗng nên guard
     * sẽ dừng sai); DDL nằm ngoài withoutPretending() nên vẫn chỉ được ghi nhận, không thực thi khi pretend.
     */
    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (! Schema::hasTable('enrollments')) {
                throw new RuntimeException('Dừng migration: bảng enrollments không tồn tại.');
            }

            if (Schema::hasIndex('enrollments', self::INDEX)) {
                throw new RuntimeException(
                    'Dừng migration: chỉ mục '.self::INDEX.' đã tồn tại – schema lệch với lịch sử migration, cần kiểm tra.'
                );
            }
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->unique(['id', 'user_id'], self::INDEX);
        });
    }

    /**
     * Rollback có kiểm soát: chỉ gỡ chỉ mục của M0, sau khi M1 đã gỡ FK ghép trỏ tới enrollments(id, user_id).
     * MySQL tự từ chối xóa chỉ mục đang được FK dùng, SQLite thì không – nên kiểm tra tường minh.
     * Guard đọc metadata thật cả khi `migrate:rollback --pretend`; dropUnique() vẫn chịu chế độ pretend.
     */
    public function down(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            $dependents = $this->foreignKeysReferencingIdUserId();
            if ($dependents !== []) {
                throw new RuntimeException(
                    'Không thể rollback M0: còn khóa ngoại tham chiếu enrollments(id, user_id) ('.implode(', ', $dependents)
                    .') – rollback M1 trước.'
                );
            }

            if (! Schema::hasIndex('enrollments', self::INDEX)) {
                throw new RuntimeException('Không thể rollback M0: chỉ mục '.self::INDEX.' không tồn tại.');
            }
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->dropUnique(self::INDEX);
        });
    }

    /**
     * Mọi khóa ngoại (ở bất kỳ bảng nào của schema hiện tại) tham chiếu đúng cặp enrollments(id, user_id).
     *
     * @return list<string> "bảng.tên_khóa_ngoại"
     */
    private function foreignKeysReferencingIdUserId(): array
    {
        $found = [];
        foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), false) as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (strtolower($foreignKey['foreign_table']) === 'enrollments'
                    && array_map('strtolower', $foreignKey['foreign_columns']) === ['id', 'user_id']) {
                    $found[] = $table.'.'.($foreignKey['name'] ?? '?');
                }
            }
        }

        return $found;
    }
};
