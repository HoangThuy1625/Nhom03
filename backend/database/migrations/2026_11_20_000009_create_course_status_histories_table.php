<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 9/9: lịch sử trạng thái khóa học, append-only (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.1 – F7, R4).
 *
 * Ghi khi tạo (NULL → draft), công bố (draft → published), gỡ công bố (published → draft, bắt buộc lý do).
 * Không có updated_at và không có API sửa/xóa; FK restrict chặn xóa khóa học/tài khoản còn lịch sử.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();

            $table->enum('from_status', ['draft', 'published'])->nullable();
            $table->enum('to_status', ['draft', 'published']);
            $table->text('reason')->nullable();
            $table->timestamp('performed_at');

            $table->index(['course_id', 'performed_at']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE `course_status_histories` '
                .'ADD CONSTRAINT `chk_course_status_histories_changed` '
                .'CHECK (`from_status` IS NULL OR `from_status` <> `to_status`), '
                .'ADD CONSTRAINT `chk_course_status_histories_reason` '
                ."CHECK (NOT (`from_status` = 'published' AND `to_status` = 'draft') OR `reason` IS NOT NULL)"
            );
        }
    }

    public function down(): void
    {
        // Xóa bảng làm mất lịch sử: chỉ rollback khi chưa dùng thật
        Schema::dropIfExists('course_status_histories');
    }
};
