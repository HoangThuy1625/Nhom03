<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 5/9: quiz cá nhân/khóa học và quy trình AI tạo → admin duyệt
 * (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.4, 4.5 – F1, F2, F9, R2).
 *
 * - created_by: NGƯỜI YÊU CẦU tạo quiz (admin với quiz khóa học, sinh viên với quiz cá nhân), không phải AI.
 * - generated_by_ai, ai_model, generated_at: thông tin AI.
 * - review_status: NULL với quiz cá nhân; 'pending' → 'approved' | 'rejected' (một chiều) với quiz khóa học.
 * - question_count: backend duy trì = số dòng questions (CHECK chỉ giới hạn 5–20, không đếm được bảng khác).
 * - quizzes.document_id: cascade → restrict (xóa tài liệu không kéo theo quiz/câu hỏi/bài làm).
 *
 * Chỉ chạy khi bảng quizzes RỖNG: các cột NOT NULL (created_by, question_count) không có giá trị đúng để tự điền
 * cho dòng cũ – nếu có dữ liệu thì dừng, cần phương án riêng được duyệt.
 */
return new class extends Migration
{
    /** @var array<string, string> Tên CHECK => biểu thức (chỉ tạo trên MySQL/MariaDB) */
    private const CHECKS = [
        'chk_quizzes_question_count' => '`question_count` BETWEEN 5 AND 20',
        'chk_quizzes_ai_metadata' => '`generated_by_ai` = 0 OR (`ai_model` IS NOT NULL AND `generated_at` IS NOT NULL)',
        'chk_quizzes_scope_review' => "(`scope` = 'course') = (`review_status` IS NOT NULL)",
        // approved/rejected ⇔ có người và thời điểm duyệt; reviewed_by và reviewed_at luôn đi cùng nhau
        'chk_quizzes_reviewed' => "(COALESCE(`review_status`, 'none') IN ('approved', 'rejected')) "
            .'= (`reviewed_by` IS NOT NULL AND `reviewed_at` IS NOT NULL) '
            .'AND (`reviewed_by` IS NULL) = (`reviewed_at` IS NULL)',
        'chk_quizzes_reject_note' => "`review_status` <> 'rejected' OR `review_note` IS NOT NULL",
        'chk_quizzes_course_ai' => "`scope` <> 'course' OR `generated_by_ai` = 1",
    ];

    public function up(): void
    {
        if (DB::table('quizzes')->exists()) {
            throw new RuntimeException(
                'Dừng migration: bảng quizzes đã có dữ liệu, không thể tự gán created_by/question_count.'
            );
        }

        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropForeign(['document_id']);
        });

        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreign('document_id')->references('id')->on('documents')->restrictOnDelete();
        });

        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreignId('created_by')->after('document_id')->constrained('users')->restrictOnDelete();
            $table->enum('scope', ['personal', 'course'])->default('personal')->after('created_by');
            $table->unsignedTinyInteger('question_count')->after('title');

            $table->boolean('generated_by_ai')->default(true)->after('question_count');
            $table->string('ai_model', 100)->nullable()->after('generated_by_ai');
            $table->timestamp('generated_at')->nullable()->after('ai_model');

            $table->enum('review_status', ['pending', 'approved', 'rejected'])->nullable()->after('generated_at');
            // Không khai báo ON DELETE: MySQL cấm referential action trên cột dùng trong CHECK
            // (chk_quizzes_reviewed); mặc định NO ACTION của InnoDB có hiệu lực như RESTRICT
            $table->foreignId('reviewed_by')->nullable()->after('review_status')->constrained('users');
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->text('review_note')->nullable()->after('reviewed_at');

            $table->softDeletes();

            $table->index(['scope', 'review_status']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `quizzes` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: từ chối khi đã có quiz (bỏ cột sẽ mất người tạo, trạng thái duyệt, thông tin AI).
     */
    public function down(): void
    {
        if (DB::table('quizzes')->exists()) {
            throw new RuntimeException('Không thể rollback: bảng quizzes đã có dữ liệu.');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = array_map(fn (string $name) => "DROP CONSTRAINT `{$name}`", array_keys(self::CHECKS));
            DB::statement('ALTER TABLE `quizzes` '.implode(', ', $clauses));
        }

        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropIndex(['scope', 'review_status']);
            $table->dropForeign(['created_by']);
            $table->dropForeign(['reviewed_by']);
        });

        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn([
                'created_by', 'scope', 'question_count', 'generated_by_ai', 'ai_model', 'generated_at',
                'review_status', 'reviewed_by', 'reviewed_at', 'review_note',
            ]);
        });

        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropForeign(['document_id']);
        });

        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreign('document_id')->references('id')->on('documents')->cascadeOnDelete();
        });
    }
};
