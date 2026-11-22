<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 3/9: học liệu trong khóa học (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.3.1 – D1 đã duyệt).
 *
 * - Chỉ gắn documents.scope = 'course' (backend kiểm tra – MySQL không ràng buộc được giữa hai bảng).
 * - Ngừng sử dụng (retire) một chiều: retired_at, retired_by, retired_reason cùng có giá trị; không xóa liên kết.
 *   Enrollment xem được học liệu khi retired_at IS NULL OR enrollments.enrolled_at < retired_at.
 * - created_at = thời điểm gắn học liệu vào khóa học.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();
            $table->foreignId('document_id')->constrained('documents')->restrictOnDelete();
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamp('retired_at')->nullable();
            // Không khai báo ON DELETE: MySQL cấm referential action trên cột dùng trong CHECK; mặc định
            // NO ACTION của InnoDB có hiệu lực như RESTRICT (không xóa được admin khi còn tham chiếu)
            $table->foreignId('retired_by')->nullable()->constrained('users');
            $table->text('retired_reason')->nullable();

            $table->timestamps();

            $table->unique(['course_id', 'document_id']);
            $table->index(['course_id', 'retired_at', 'sort_order']);
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            // Ba cột ngừng sử dụng cùng NULL hoặc cùng có giá trị (vế so sánh không bao giờ NULL)
            DB::statement(
                'ALTER TABLE `course_documents` ADD CONSTRAINT `chk_course_documents_retired` CHECK ('
                .'(`retired_at` IS NULL) = (`retired_by` IS NULL) '
                .'AND (`retired_at` IS NULL) = (`retired_reason` IS NULL))'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_documents');
    }
};
