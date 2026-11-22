<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 6/9: câu hỏi do AI tạo (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.5 – F9, R3).
 *
 * - choices_json: VARCHAR(255) → JSON, đúng 4 phần tử [{"key":"A","text":"..."}, … "D"] (cấu trúc do backend kiểm tra).
 * - correct_answer: VARCHAR(255) → CHAR(1), chỉ 'A'–'D' (key của đáp án đúng duy nhất).
 * - explanation: bắt buộc.
 * - questions.quiz_id: cascade → restrict (giữ căn cứ của câu trả lời ở P0.3).
 *
 * Chỉ chạy khi bảng questions RỖNG: dữ liệu VARCHAR cũ có thể không phải JSON hợp lệ/không phải A–D và chưa có
 * giải thích – nếu có dữ liệu thì dừng, cần phương án riêng được duyệt.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const CHECKS = [
        // Phải là mảng JSON đúng 4 phần tử (JSON_LENGTH của object đếm số khóa nên cần JSON_TYPE)
        'chk_questions_choices_count' => "JSON_TYPE(`choices_json`) = 'ARRAY' AND JSON_LENGTH(`choices_json`) = 4",
        // So sánh nhị phân: collation của cột (utf8mb4_unicode_ci) không phân biệt hoa thường
        'chk_questions_correct_answer' => "`correct_answer` COLLATE utf8mb4_bin IN ('A', 'B', 'C', 'D')",
    ];

    public function up(): void
    {
        if (DB::table('questions')->exists()) {
            throw new RuntimeException(
                'Dừng migration: bảng questions đã có dữ liệu, cần kiểm tra/chuyển đổi riêng trước khi đổi kiểu cột.'
            );
        }

        Schema::table('questions', function (Blueprint $table) {
            $table->dropForeign(['quiz_id']);
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->foreign('quiz_id')->references('id')->on('quizzes')->restrictOnDelete();
            $table->json('choices_json')->change();
            $table->char('correct_answer', 1)->change();
            $table->text('explanation')->after('correct_answer');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `questions` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: từ chối khi đã có câu hỏi (JSON dài có thể bị cắt khi về VARCHAR(255), mất giải thích).
     */
    public function down(): void
    {
        if (DB::table('questions')->exists()) {
            throw new RuntimeException('Không thể rollback: bảng questions đã có dữ liệu.');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = array_map(fn (string $name) => "DROP CONSTRAINT `{$name}`", array_keys(self::CHECKS));
            DB::statement('ALTER TABLE `questions` '.implode(', ', $clauses));
        }

        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn('explanation');
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->dropForeign(['quiz_id']);
            $table->string('choices_json')->change();
            $table->string('correct_answer')->change();
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->foreign('quiz_id')->references('id')->on('quizzes')->cascadeOnDelete();
        });
    }
};
