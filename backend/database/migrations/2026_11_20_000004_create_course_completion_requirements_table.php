<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 4/9: điều kiện hoàn thành khóa học (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.8).
 *
 * Mỗi khóa học đúng một bộ (UNIQUE course_id). Hai cột phần trăm có ý nghĩa riêng:
 * - required_learning_material_percent: % học liệu phải hoàn thành (0–100);
 * - video_watch_threshold_percent: % thời lượng MỘT video phải xem để video đó tính là hoàn thành (1–100).
 * Sau enrollment đầu tiên không được sửa/xóa (backend, mục 4.2.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_completion_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained('courses')->restrictOnDelete();

            $table->decimal('min_final_score', 5, 2);
            $table->unsignedTinyInteger('required_learning_material_percent');
            $table->unsignedTinyInteger('video_watch_threshold_percent');

            $table->timestamps();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE `course_completion_requirements` '
                .'ADD CONSTRAINT `chk_course_completion_requirements_min_final_score` '
                .'CHECK (`min_final_score` BETWEEN 0 AND 100), '
                .'ADD CONSTRAINT `chk_course_completion_requirements_material_percent` '
                .'CHECK (`required_learning_material_percent` BETWEEN 0 AND 100), '
                .'ADD CONSTRAINT `chk_course_completion_requirements_video_threshold` '
                .'CHECK (`video_watch_threshold_percent` BETWEEN 1 AND 100)'
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_completion_requirements');
    }
};
