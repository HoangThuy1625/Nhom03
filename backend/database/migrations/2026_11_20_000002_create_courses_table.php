<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 2/9: khóa học do admin quản lý (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.1, 4.2).
 *
 * status: 'draft' | 'published'; gỡ công bố đưa về 'draft' (lịch sử ở course_status_histories).
 * published_at: thời điểm công bố gần nhất. Soft delete chỉ khi chưa có enrollment (backend kiểm tra).
 * CHECK chỉ tạo trên MySQL/MariaDB; SQLite (test) kiểm tra quy tắc tương đương ở backend.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courses', function (Blueprint $table) {
            $table->id();
            // Admin tạo khóa học; restrict: không xóa tài khoản khi còn khóa học
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();

            $table->string('title');
            $table->text('description')->nullable();
            $table->string('subject');
            $table->string('level', 100)->nullable();
            // Đường dẫn nội bộ trên disk private, không trả thô về API
            $table->string('cover_image_path')->nullable();

            $table->enum('status', ['draft', 'published'])->default('draft');
            $table->timestamp('published_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'published_at']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE `courses` ADD CONSTRAINT `chk_courses_published_at` '
                ."CHECK (`status` <> 'published' OR `published_at` IS NOT NULL)"
            );
        }
    }

    public function down(): void
    {
        // Bị khóa ngoại chặn nếu các migration phụ thuộc (3, 4, 7, 8, 9) chưa rollback – đúng thứ tự ngược
        Schema::dropIfExists('courses');
    }
};
