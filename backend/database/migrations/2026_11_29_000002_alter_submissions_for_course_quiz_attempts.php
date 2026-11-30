<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-1 – migration M1: bài làm quiz khóa học (ERD_DATABASE_STATUS.md mục 1.5 P3-D2/D12/D16/D17/D20, 4.7, 8.1, 9).
 *
 * - enrollment_id NOT NULL + FK ghép (enrollment_id, user_id) → enrollments(id, user_id) (khóa đích UNIQUE của M0),
 *   KHÔNG khai báo ON DELETE (NO ACTION – InnoDB xử lý như RESTRICT).
 * - attempt_type ENUM không mặc định (backend xác định); client_attempt_token CHAR(36) + UNIQUE(user_id, token).
 * - score DOUBLE → DECIMAL(5,2); time_spent_seconds INT → INT UNSIGNED; question_count_snapshot, correct_count; timestamps.
 * - FK quiz_id, user_id: cascade → restrict (không xóa dây chuyền bài làm).
 * - CHECK theo dòng chỉ tạo trên MySQL/MariaDB (quy ước mục 8.2: SQLite kiểm tra tương đương ở backend).
 *
 * Chỉ chạy khi bảng submissions RỖNG: không thể suy ra enrollment/attempt_type/token cho dòng cũ – không backfill, không
 * xóa dữ liệu. MySQL không có DDL transactional: guard đọc metadata TRƯỚC mọi DDL; nếu phát hiện thành phần của M1 còn
 * sót (lần chạy trước dừng giữa chừng) thì dừng để kiểm tra thủ công. Guard chạy thật cả khi `migrate --pretend`
 * (withoutPretending), DDL vẫn chịu chế độ pretend.
 */
return new class extends Migration
{
    private const M0_INDEX = 'enrollments_id_user_id_unique';

    /** Cột do M1 thêm (không tồn tại trong schema gốc của migration 2026_11_06_143337) */
    private const NEW_COLUMNS = [
        'enrollment_id', 'attempt_type', 'client_attempt_token', 'question_count_snapshot', 'correct_count',
        'created_at', 'updated_at',
    ];

    private const TOKEN_UNIQUE = 'submissions_user_id_client_attempt_token_unique';

    private const ENROLLMENT_INDEX = 'submissions_enrollment_id_user_id_index';

    private const HISTORY_INDEX = 'submissions_enrollment_id_submitted_at_index';

    private const ENROLLMENT_FOREIGN = 'submissions_enrollment_id_user_id_foreign';

    /** FK một cột có sẵn: cột => bảng cha */
    private const SINGLE_FOREIGN_KEYS = ['quiz_id' => 'quizzes', 'user_id' => 'users'];

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    private const CHECKS = [
        'chk_submissions_score' => '`score` BETWEEN 0 AND 100',
        'chk_submissions_question_count' => '`question_count_snapshot` BETWEEN 5 AND 20',
        'chk_submissions_correct_count' => '`correct_count` <= `question_count_snapshot`',
        'chk_submissions_time_spent' => '`time_spent_seconds` BETWEEN 0 AND 86400',
    ];

    public function up(): void
    {
        $this->readMetadata(function (): void {
            if (! Schema::hasTable('submissions')) {
                throw new RuntimeException('Dừng migration: bảng submissions không tồn tại.');
            }
            if (DB::table('submissions')->exists()) {
                throw new RuntimeException(
                    'Dừng migration: bảng submissions đã có dữ liệu – không thể tự gán enrollment_id/attempt_type/token, cần phương án riêng được duyệt.'
                );
            }
            if (! Schema::hasIndex('enrollments', self::M0_INDEX)) {
                throw new RuntimeException('Dừng migration: thiếu chỉ mục '.self::M0_INDEX.' của M0 – chạy M0 trước.');
            }

            $leftovers = $this->m1Components();
            if ($leftovers !== []) {
                throw new RuntimeException(
                    'Dừng migration: submissions đã có thành phần của M1 ('.implode(', ', $leftovers).') – trạng thái dở dang, cần kiểm tra thủ công.'
                );
            }

            foreach (self::SINGLE_FOREIGN_KEYS as $column => $parent) {
                $onDelete = $this->singleForeignKey($column, $parent)['on_delete'] ?? null;
                if ($onDelete !== 'cascade') {
                    throw new RuntimeException(
                        "Dừng migration: FK submissions.{$column} không ở trạng thái gốc (cascade), hiện là "
                        .($onDelete ?? 'không tồn tại').' – cần kiểm tra thủ công.'
                    );
                }
            }
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropForeign(['quiz_id']);
            $table->dropForeign(['user_id']);
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->foreign('quiz_id')->references('id')->on('quizzes')->restrictOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();

            $table->decimal('score', 5, 2)->change();
            $table->unsignedInteger('time_spent_seconds')->change();

            $table->unsignedBigInteger('enrollment_id')->after('user_id');
            $table->enum('attempt_type', ['official', 'practice'])->after('enrollment_id');
            $table->char('client_attempt_token', 36)->after('attempt_type');
            $table->unsignedTinyInteger('question_count_snapshot')->after('score');
            $table->unsignedTinyInteger('correct_count')->after('question_count_snapshot');
            $table->timestamps();

            $table->unique(['user_id', 'client_attempt_token'], self::TOKEN_UNIQUE);
            // Tạo trước FK ghép để MySQL dùng đúng chỉ mục này (không tự sinh chỉ mục mang tên FK)
            $table->index(['enrollment_id', 'user_id'], self::ENROLLMENT_INDEX);
            $table->index(['enrollment_id', 'submitted_at'], self::HISTORY_INDEX);
        });

        Schema::table('submissions', function (Blueprint $table) {
            // Không khai báo ON DELETE/ON UPDATE: NO ACTION (không xóa được enrollment còn bài làm)
            $table->foreign(['enrollment_id', 'user_id'], self::ENROLLMENT_FOREIGN)
                ->references(['id', 'user_id'])->on('enrollments');
        });

        if ($this->isMySql()) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `submissions` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: từ chối khi còn submission_answers (M2) hoặc đã có bài làm. Chỉ gỡ thành phần của M1 đang
     * thực sự tồn tại (cũng dùng được sau khi up() dừng giữa chừng), rồi khôi phục kiểu cột và FK cascade gốc.
     * Không đụng chỉ mục M0. Trạng thái không xác định được (thiếu FK quiz_id/user_id, FK có hành vi lạ) → dừng.
     */
    public function down(): void
    {
        $present = $this->readMetadata(function (): array {
            if (! Schema::hasTable('submissions')) {
                throw new RuntimeException('Không thể rollback M1: bảng submissions không tồn tại.');
            }
            if (Schema::hasTable('submission_answers')) {
                throw new RuntimeException('Không thể rollback M1: bảng submission_answers (M2) còn tồn tại – rollback M2 trước.');
            }
            if (DB::table('submissions')->exists()) {
                throw new RuntimeException('Không thể rollback M1: bảng submissions đã có dữ liệu bài làm.');
            }

            $unknown = $this->unknownForeignKeys();
            if ($unknown !== []) {
                throw new RuntimeException(
                    'Không thể rollback M1: submissions có FK không thuộc M1 hay schema gốc ('.implode(', ', $unknown)
                    .') – cần can thiệp thủ công.'
                );
            }

            $restrictForeignKeys = [];
            foreach (self::SINGLE_FOREIGN_KEYS as $column => $parent) {
                $onDelete = $this->singleForeignKey($column, $parent)['on_delete'] ?? null;
                if ($onDelete === 'restrict') {
                    $restrictForeignKeys[] = $column;
                } elseif ($onDelete !== 'cascade') {
                    throw new RuntimeException(
                        "Không thể rollback M1: FK submissions.{$column} ".($onDelete === null ? 'không tồn tại' : "có ON DELETE {$onDelete}")
                        .' – trạng thái không xác định, cần can thiệp thủ công.'
                    );
                }
            }

            return [
                'checks' => $this->existingChecks(),
                'enrollmentForeign' => $this->enrollmentForeignKey() !== null,
                'indexes' => array_values(array_filter(
                    [self::TOKEN_UNIQUE, self::ENROLLMENT_INDEX, self::HISTORY_INDEX],
                    fn (string $index) => Schema::hasIndex('submissions', $index),
                )),
                'columns' => array_values(array_filter(self::NEW_COLUMNS, fn (string $c) => Schema::hasColumn('submissions', $c))),
                'restrictForeignKeys' => $restrictForeignKeys,
            ];
        });

        if ($present['checks'] !== []) {
            DB::statement('ALTER TABLE `submissions` '.implode(', ', array_map(
                fn (string $name) => "DROP CONSTRAINT `{$name}`",
                $present['checks'],
            )));
        }

        if ($present['enrollmentForeign']) {
            Schema::table('submissions', fn (Blueprint $table) => $table->dropForeign(['enrollment_id', 'user_id']));
        }

        // Gỡ FK restrict TRƯỚC khi xóa chỉ mục: trên MySQL, UNIQUE(user_id, client_attempt_token) đang là chỉ mục hỗ trợ
        // FK user_id (MySQL đã bỏ chỉ mục tự sinh submissions_user_id_foreign khi M1 tạo UNIQUE này) – xóa UNIQUE khi FK
        // còn tồn tại sẽ lỗi 1553. FK cascade gốc được tạo lại ở cuối.
        if ($present['restrictForeignKeys'] !== []) {
            Schema::table('submissions', function (Blueprint $table) use ($present) {
                foreach ($present['restrictForeignKeys'] as $column) {
                    $table->dropForeign([$column]);
                }
            });
        }

        if ($present['indexes'] !== []) {
            Schema::table('submissions', function (Blueprint $table) use ($present) {
                foreach ($present['indexes'] as $index) {
                    $index === self::TOKEN_UNIQUE ? $table->dropUnique($index) : $table->dropIndex($index);
                }
            });
        }

        if ($present['columns'] !== []) {
            Schema::table('submissions', fn (Blueprint $table) => $table->dropColumn($present['columns']));
        }

        // Kiểu gốc: float() của Laravel = DOUBLE trên MySQL; integer() = INT có dấu (đổi lại khi đã là kiểu gốc vẫn an toàn)
        Schema::table('submissions', function (Blueprint $table) {
            $table->float('score')->change();
            $table->integer('time_spent_seconds')->change();
        });

        // Tạo lại FK cascade gốc cho FK đã gỡ ở trên (MySQL dùng lại chỉ mục submissions_quiz_id_foreign còn giữ, và tự
        // sinh chỉ mục cho user_id như ở migration gốc 2026_11_06_143337 – kiểm chứng bằng SHOW CREATE trên MySQL)
        if ($present['restrictForeignKeys'] !== []) {
            Schema::table('submissions', function (Blueprint $table) use ($present) {
                foreach ($present['restrictForeignKeys'] as $column) {
                    $table->foreign($column)->references('id')->on(self::SINGLE_FOREIGN_KEYS[$column])->cascadeOnDelete();
                }
            });
        }
    }

    /**
     * Thành phần của M1 đang có trên submissions (cột, chỉ mục, FK ghép, CHECK).
     *
     * @return list<string>
     */
    private function m1Components(): array
    {
        $found = [];
        foreach (self::NEW_COLUMNS as $column) {
            if (Schema::hasColumn('submissions', $column)) {
                $found[] = "cột {$column}";
            }
        }
        foreach ([self::TOKEN_UNIQUE, self::ENROLLMENT_INDEX, self::HISTORY_INDEX] as $index) {
            if (Schema::hasIndex('submissions', $index)) {
                $found[] = "chỉ mục {$index}";
            }
        }
        if ($this->enrollmentForeignKey() !== null) {
            $found[] = 'FK (enrollment_id, user_id) → enrollments';
        }
        foreach ($this->unknownForeignKeys() as $foreignKey) {
            $found[] = "FK lạ {$foreignKey}";
        }
        foreach ($this->existingChecks() as $check) {
            $found[] = "CHECK {$check}";
        }

        return $found;
    }

    /**
     * @return array{columns: list<string>, foreign_table: string, foreign_columns: list<string>, on_delete: string}|null
     */
    private function singleForeignKey(string $column, string $parent): ?array
    {
        foreach (Schema::getForeignKeys('submissions') as $foreignKey) {
            if ($foreignKey['columns'] === [$column] && strtolower($foreignKey['foreign_table']) === $parent
                && $foreignKey['foreign_columns'] === ['id']) {
                return $foreignKey;
            }
        }

        return null;
    }

    /**
     * FK ghép của M1, nhận diện theo cột (SQLite không lưu tên FK): (enrollment_id, user_id) → enrollments(id, user_id).
     *
     * @return array<string, mixed>|null
     */
    private function enrollmentForeignKey(): ?array
    {
        foreach (Schema::getForeignKeys('submissions') as $foreignKey) {
            if ($this->isEnrollmentForeignKey($foreignKey)) {
                return $foreignKey;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $foreignKey
     */
    private function isEnrollmentForeignKey(array $foreignKey): bool
    {
        return $foreignKey['columns'] === ['enrollment_id', 'user_id']
            && strtolower($foreignKey['foreign_table']) === 'enrollments'
            && $foreignKey['foreign_columns'] === ['id', 'user_id'];
    }

    /**
     * FK trên submissions không thuộc schema gốc (quiz_id, user_id) cũng không phải FK ghép của M1 – không rõ chủ sở hữu.
     *
     * @return list<string>
     */
    private function unknownForeignKeys(): array
    {
        $unknown = [];
        foreach (Schema::getForeignKeys('submissions') as $foreignKey) {
            $isOriginal = count($foreignKey['columns']) === 1
                && (self::SINGLE_FOREIGN_KEYS[$foreignKey['columns'][0]] ?? null) === strtolower($foreignKey['foreign_table'])
                && $foreignKey['foreign_columns'] === ['id'];
            if (! $isOriginal && ! $this->isEnrollmentForeignKey($foreignKey)) {
                $unknown[] = '('.implode(', ', $foreignKey['columns']).') → '.$foreignKey['foreign_table'];
            }
        }

        return $unknown;
    }

    /**
     * CHECK của M1 đang tồn tại (chỉ MySQL/MariaDB; SQLite không tạo).
     *
     * @return list<string>
     */
    private function existingChecks(): array
    {
        if (! $this->isMySql()) {
            return [];
        }

        $names = array_column(DB::select(
            "SELECT constraint_name AS name FROM information_schema.table_constraints
             WHERE constraint_schema = DATABASE() AND table_name = 'submissions' AND constraint_type = 'CHECK'"
        ), 'name');

        return array_values(array_intersect(array_keys(self::CHECKS), $names));
    }

    private function isMySql(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Đọc metadata thật kể cả khi đang pretend (ở chế độ pretend mọi SELECT trả rỗng nên guard sẽ quyết định sai).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function readMetadata(Closure $callback): mixed
    {
        return Schema::getConnection()->withoutPretending($callback);
    }
};
