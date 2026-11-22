<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 7/9: quiz của khóa học (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.2, 4.2.1, 4.4 – F10, C2).
 *
 * - UNIQUE(quiz_id): một quiz khóa học chỉ thuộc đúng một khóa học.
 * - is_required = true chỉ khi quiz đã 'approved' và đủ ≥ 5 câu (backend kiểm tra – hai bảng).
 * - Sau enrollment đầu tiên: không đổi is_required, không xóa/sửa dòng liên kết của quiz bắt buộc
 *   (backend, 422 course_structure_locked).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_quizzes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('quiz_id')->unique()->constrained('quizzes')->restrictOnDelete();
            $table->boolean('is_required')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['course_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_quizzes');
    }
};
