<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-1 – migration M2: câu trả lời từng câu kèm snapshot (ERD_DATABASE_STATUS.md mục 1.5 P3-D12, 4.7, 8.1, 9).
 *
 * - Một dòng cho mỗi câu hỏi của quiz lúc nộp (kể cả câu bỏ qua: selected_answer NULL, is_correct = false).
 * - Snapshot câu hỏi, 4 lựa chọn A–D, đáp án đúng, giải thích, vị trí – NOT NULL; xem lại không phụ thuộc questions hiện tại.
 * - UNIQUE(submission_id, question_id) và UNIQUE(submission_id, question_position) – ghép với submission_id.
 * - FK submission_id, question_id: restrict. CHECK theo dòng chỉ tạo trên MySQL/MariaDB (mục 8.2); điều kiện liên dòng
 *   (số dòng, số câu đúng, vị trí liên tục) do backend kiểm tra trong transaction nộp bài.
 *
 * Guard đọc metadata chạy thật cả khi `migrate --pretend` (withoutPretending); DDL vẫn chịu chế độ pretend.
 */
return new class extends Migration
{
    /** Cột M1 thêm vào submissions – M2 chỉ chạy sau M1 */
    private const M1_COLUMNS = ['enrollment_id', 'attempt_type', 'client_attempt_token', 'question_count_snapshot', 'correct_count'];

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    private const CHECKS = [
        // Mảng JSON đúng 4 phần tử (JSON_LENGTH của object đếm số khóa nên cần JSON_TYPE)
        'chk_submission_answers_choices' => "JSON_TYPE(`choices_snapshot`) = 'ARRAY' AND JSON_LENGTH(`choices_snapshot`) = 4",
        // So sánh nhị phân: collation utf8mb4_unicode_ci không phân biệt hoa thường
        'chk_submission_answers_correct_answer' => "`correct_answer_snapshot` COLLATE utf8mb4_bin IN ('A', 'B', 'C', 'D')",
        'chk_submission_answers_selected_answer' => "`selected_answer` IS NULL OR `selected_answer` COLLATE utf8mb4_bin IN ('A', 'B', 'C', 'D')",
        'chk_submission_answers_position' => '`question_position` BETWEEN 1 AND 20',
    ];

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable('submission_answers')) {
                throw new RuntimeException('Dừng migration: bảng submission_answers đã tồn tại – cần kiểm tra thủ công.');
            }
            if (! Schema::hasTable('submissions') || ! Schema::hasColumns('submissions', self::M1_COLUMNS)) {
                throw new RuntimeException('Dừng migration: submissions chưa có các cột của M1 – chạy M1 trước.');
            }
        });

        Schema::create('submission_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('submission_id')->constrained('submissions')->restrictOnDelete();
            $table->foreignId('question_id')->constrained('questions')->restrictOnDelete();
            $table->unsignedTinyInteger('question_position');
            $table->text('question_content_snapshot');
            $table->json('choices_snapshot');
            $table->text('explanation_snapshot');
            $table->char('selected_answer', 1)->nullable();
            $table->boolean('is_correct');
            $table->char('correct_answer_snapshot', 1);
            $table->timestamps();

            $table->unique(['submission_id', 'question_id'], 'submission_answers_submission_id_question_id_unique');
            $table->unique(['submission_id', 'question_position'], 'submission_answers_submission_id_question_position_unique');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `submission_answers` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; có dữ liệu → từ chối; còn lại chỉ xóa bảng của M2
     * (CHECK, chỉ mục, FK của bảng bị xóa theo). Không đụng submissions hay bảng cha.
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable('submission_answers')) {
                return false;
            }
            if (DB::table('submission_answers')->exists()) {
                throw new RuntimeException('Không thể rollback M2: bảng submission_answers đã có dữ liệu bài làm.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop('submission_answers');
        }
    }
};
