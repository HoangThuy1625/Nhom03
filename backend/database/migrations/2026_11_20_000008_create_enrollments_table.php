<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 8/9: đăng ký khóa học (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.6, 4.7 – F14).
 *
 * - UNIQUE(user_id, course_id): đăng ký idempotent; học lại để ôn tập không tạo enrollment mới.
 * - UNIQUE(id, user_id, course_id): đích của khóa ngoại ghép từ submissions/certificates (P0.3).
 * - status 'completed' ⇔ completed_at có giá trị (chỉ logic hoàn thành ở P0.3 đặt).
 * Không có API hủy/xóa enrollment; FK restrict giữ dữ liệu học tập.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();

            $table->enum('status', ['in_progress', 'completed'])->default('in_progress');
            $table->timestamp('enrolled_at');
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->unique(['user_id', 'course_id']);
            $table->unique(['id', 'user_id', 'course_id']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE `enrollments` ADD CONSTRAINT `chk_enrollments_completed_at` '
                ."CHECK ((`status` = 'completed') = (`completed_at` IS NOT NULL))"
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
    }
};
