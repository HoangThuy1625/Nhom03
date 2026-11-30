<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-2 – migration A: enrollments.progress_scope_link_id (ERD_DATABASE_STATUS.md mục 4.3.2, P3-D6, P3-D15).
 *
 * Mốc phạm vi tiến độ của enrollment = id liên kết course_documents lớn nhất của khóa học tại thời điểm đăng ký. Học
 * liệu thêm SAU khi đăng ký (id > mốc) không thuộc mẫu số tiến độ của enrollment đó.
 *
 * Trình tự (MySQL không có DDL transactional – guard đọc toàn bộ dữ liệu TRƯỚC DDL đầu tiên):
 *  1. Guard chỉ đọc: tính mốc cho MỌI enrollment theo lịch sử, không tự đoán. Với enrollment E của khóa học C, xét mọi
 *     liên kết của C (kể cả đã ngừng sử dụng): B = created_at < E.enrolled_at, A = created_at > E.enrolled_at,
 *     mốc = MAX(B.id). Dừng toàn bộ (không ghi gì) nếu: B rỗng; có liên kết của C với created_at NULL; có liên kết với
 *     created_at = E.enrolled_at; có liên kết trong A với id < mốc (thứ tự id không khớp thứ tự thời gian).
 *     KHÔNG dùng MAX(id) hiện tại của khóa học thay cho lịch sử.
 *  2. Thêm cột nullable (CHƯA có FK).
 *  3. Ghi mốc đã tính; kiểm tra lại: không còn NULL, mốc tồn tại, mốc thuộc đúng khóa học của enrollment.
 *  4. Chuyển cột sang NOT NULL (chỉ khi bước 3 đạt).
 *  5. Thêm FK RESTRICT tới course_documents(id) – SAU khi cột đã NOT NULL: MySQL 8.4 không cho MODIFY cột đang thuộc
 *     một FK (lỗi 1832, kiểm chứng S5.5-5), nên không thể thêm FK trước rồi mới đổi nullability.
 *
 * Guard chạy thật cả khi `migrate --pretend` (withoutPretending); DDL và UPDATE vẫn chịu chế độ pretend, bước kiểm tra
 * sau backfill bị bỏ qua khi pretend (không có dữ liệu thật để kiểm tra).
 */
return new class extends Migration
{
    private const COLUMN = 'progress_scope_link_id';

    private const FOREIGN = 'enrollments_progress_scope_link_id_foreign';

    /** Số id enrollment tối đa liệt kê trong thông báo dừng (chỉ id, không dữ liệu cá nhân) */
    private const MAX_LISTED = 20;

    public function up(): void
    {
        $marks = Schema::getConnection()->withoutPretending(function (): array {
            if (! Schema::hasTable('enrollments') || ! Schema::hasTable('course_documents')) {
                throw new RuntimeException('Dừng migration: thiếu bảng enrollments hoặc course_documents.');
            }
            if (Schema::hasColumn('enrollments', self::COLUMN)) {
                throw new RuntimeException(
                    'Dừng migration: enrollments.'.self::COLUMN.' đã tồn tại – schema lệch lịch sử migration hoặc lần chạy trước dừng giữa chừng, cần kiểm tra thủ công.'
                );
            }

            return $this->computeMarks();
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->unsignedBigInteger(self::COLUMN)->nullable()->after('course_id');
        });

        foreach ($marks as $enrollmentId => $mark) {
            DB::table('enrollments')->where('id', $enrollmentId)->update([self::COLUMN => $mark]);
        }

        if (! Schema::getConnection()->pretending()) {
            $this->assertBackfilled();
        }

        Schema::table('enrollments', function (Blueprint $table) {
            $table->unsignedBigInteger(self::COLUMN)->nullable(false)->change();
        });

        Schema::table('enrollments', function (Blueprint $table) {
            $table->foreign(self::COLUMN, self::FOREIGN)->references('id')->on('course_documents')->restrictOnDelete();
        });
    }

    /**
     * Rollback có kiểm soát: từ chối khi bảng tiến độ (migration B) còn tồn tại – rollback B trước, B tự từ chối nếu đã
     * có dữ liệu tiến độ. Gỡ FK (nếu còn) TRƯỚC khi xóa cột; xử lý được trạng thái dở dang: cột nullable chưa có FK
     * (up() dừng ở bước kiểm tra sau backfill), cột NOT NULL chưa có FK (up() dừng ở bước thêm FK), cột có FK (trạng
     * thái của phiên bản cũ thêm FK trước). Mốc của enrollment bị bỏ cùng cột (tính lại được bằng guard ở up()).
     */
    public function down(): void
    {
        $state = Schema::getConnection()->withoutPretending(function (): array {
            if (Schema::hasTable('enrollment_document_progress')) {
                throw new RuntimeException(
                    'Không thể rollback migration A: bảng enrollment_document_progress (migration B) còn tồn tại – rollback B trước.'
                );
            }

            return [
                'column' => Schema::hasColumn('enrollments', self::COLUMN),
                'foreign' => $this->scopeForeignKey() !== null,
            ];
        });

        if (! $state['column']) {
            return; // up() dừng trước DDL đầu tiên hoặc đã rollback – không có gì để gỡ
        }

        if ($state['foreign']) {
            Schema::table('enrollments', fn (Blueprint $table) => $table->dropForeign([self::COLUMN]));
        }

        Schema::table('enrollments', fn (Blueprint $table) => $table->dropColumn(self::COLUMN));
    }

    /**
     * Guard chỉ đọc theo ERD 4.3.2. Trả [enrollment_id => mốc] hoặc dừng với danh sách enrollment theo từng lý do.
     *
     * @return array<int, int>
     */
    private function computeMarks(): array
    {
        $linksByCourse = [];
        foreach (DB::table('course_documents')->orderBy('id')->get(['id', 'course_id', 'created_at']) as $link) {
            $linksByCourse[(int) $link->course_id][] = [
                'id' => (int) $link->id,
                'created_at' => $link->created_at === null ? null : CarbonImmutable::parse($link->created_at),
            ];
        }

        $marks = [];
        $failures = [];
        foreach (DB::table('enrollments')->orderBy('id')->get(['id', 'course_id', 'enrolled_at']) as $enrollment) {
            $id = (int) $enrollment->id;
            $links = $linksByCourse[(int) $enrollment->course_id] ?? [];
            if ($enrollment->enrolled_at === null) {
                $failures['enrolled_at NULL'][] = $id;

                continue;
            }
            $enrolledAt = CarbonImmutable::parse($enrollment->enrolled_at);

            if (array_filter($links, fn (array $l) => $l['created_at'] === null) !== []) {
                $failures['khóa học có liên kết created_at NULL'][] = $id;

                continue;
            }
            if (array_filter($links, fn (array $l) => $l['created_at']->equalTo($enrolledAt)) !== []) {
                $failures['có liên kết created_at trùng enrolled_at'][] = $id;

                continue;
            }

            $before = array_filter($links, fn (array $l) => $l['created_at']->lessThan($enrolledAt));
            if ($before === []) {
                $failures['không có liên kết tạo trước thời điểm đăng ký'][] = $id;

                continue;
            }
            $mark = max(array_column($before, 'id'));
            $after = array_filter($links, fn (array $l) => $l['created_at']->greaterThan($enrolledAt));
            if (array_filter($after, fn (array $l) => $l['id'] < $mark) !== []) {
                $failures['thứ tự id liên kết không khớp thứ tự thời gian'][] = $id;

                continue;
            }

            $marks[$id] = $mark;
        }

        if ($failures !== []) {
            $parts = [];
            foreach ($failures as $reason => $ids) {
                $listed = implode(', ', array_slice($ids, 0, self::MAX_LISTED));
                $parts[] = "{$reason}: enrollment {$listed}".(count($ids) > self::MAX_LISTED ? ' …(+'.(count($ids) - self::MAX_LISTED).')' : '');
            }
            throw new RuntimeException(
                'Dừng migration (chưa đổi schema): không xác định được mốc phạm vi tiến độ – '.implode('; ', $parts).'. Cần phương án riêng được duyệt.'
            );
        }

        return $marks;
    }

    /**
     * Kiểm tra lại sau backfill (trước khi chuyển NOT NULL): không còn NULL, mốc tồn tại và thuộc đúng khóa học.
     */
    private function assertBackfilled(): void
    {
        $nulls = DB::table('enrollments')->whereNull(self::COLUMN)->pluck('id')->all();
        $invalid = DB::table('enrollments')
            ->leftJoin('course_documents', 'course_documents.id', '=', 'enrollments.'.self::COLUMN)
            ->whereNotNull('enrollments.'.self::COLUMN)
            ->where(fn ($q) => $q->whereNull('course_documents.id')
                ->orWhereColumn('course_documents.course_id', '<>', 'enrollments.course_id'))
            ->pluck('enrollments.id')->all();

        if ($nulls !== [] || $invalid !== []) {
            throw new RuntimeException(
                'Dừng migration sau backfill (cột còn nullable, chưa chuyển NOT NULL, chưa có FK): '
                .($nulls !== [] ? 'enrollment chưa có mốc: '.implode(', ', array_slice($nulls, 0, self::MAX_LISTED)).'. ' : '')
                .($invalid !== [] ? 'mốc không tồn tại hoặc thuộc khóa học khác: '.implode(', ', array_slice($invalid, 0, self::MAX_LISTED)).'. ' : '')
                .'Rollback migration này rồi kiểm tra dữ liệu.'
            );
        }
    }

    /**
     * FK của cột mốc, nhận diện theo cột (SQLite không lưu tên FK).
     *
     * @return array<string, mixed>|null
     */
    private function scopeForeignKey(): ?array
    {
        foreach (Schema::getForeignKeys('enrollments') as $foreignKey) {
            if ($foreignKey['columns'] === [self::COLUMN] && strtolower($foreignKey['foreign_table']) === 'course_documents') {
                return $foreignKey;
            }
        }

        return null;
    }
};
