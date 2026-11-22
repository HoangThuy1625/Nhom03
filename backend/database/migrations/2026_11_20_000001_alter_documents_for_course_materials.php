<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.2a – migration 1/9 (ERD v2.2, ERD_DATABASE_STATUS.md mục 3, 4.3).
 *
 * - scope: phân biệt tài liệu cá nhân của sinh viên ('personal') và học liệu khóa học do admin tải lên ('course').
 *   Mọi dòng đang có nhận 'personal' – đúng, vì trước P0.2 chỉ có tài liệu cá nhân.
 * - material_type: 'document' | 'video'; P0.2 chỉ dùng 'document' (cột video thuộc P0.3).
 * - deleted_at: soft delete (tài liệu cá nhân đã có quiz, học liệu khóa học hết liên kết).
 * - documents.user_id: cascade → restrict, để xóa tài khoản không kéo theo học liệu/quiz.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Tách bước: bỏ khóa ngoại cũ rồi tạo lại với restrict (SQLite chỉ hỗ trợ dropForeign theo danh sách cột)
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->enum('scope', ['personal', 'course'])->default('personal')->after('user_id');
            $table->enum('material_type', ['document', 'video'])->default('document')->after('scope');
            $table->softDeletes();

            $table->index(['user_id', 'scope', 'deleted_at']);
        });
    }

    /**
     * Rollback có kiểm soát. Từ chối nếu đã có học liệu khóa học, video hoặc tài liệu đã soft delete:
     * bỏ các cột đó sẽ trộn học liệu khóa học vào tài liệu cá nhân hoặc làm "sống lại" tài liệu đã xóa.
     */
    public function down(): void
    {
        $hasNewData = DB::table('documents')
            ->where('scope', 'course')
            ->orWhere('material_type', 'video')
            ->orWhereNotNull('deleted_at')
            ->exists();

        if ($hasNewData) {
            throw new RuntimeException(
                'Không thể rollback: bảng documents đã có học liệu khóa học, video hoặc tài liệu đã soft delete.'
            );
        }

        // Bỏ khóa ngoại TRƯỚC: khi up() tạo index ghép bắt đầu bằng user_id, MySQL có thể tự xóa index
        // documents_user_id_foreign (do chính MySQL tạo cho khóa ngoại) và dùng index ghép cho khóa ngoại.
        // Khi đó không xóa được index ghép lúc khóa ngoại còn tồn tại (lỗi 1553).
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'scope', 'deleted_at']);
            $table->dropSoftDeletes();
            $table->dropColumn(['scope', 'material_type']);
        });

        // Tạo lại khóa ngoại cascade như schema ban đầu; MySQL tự tạo lại index documents_user_id_foreign
        // nếu không còn index nào dùng được cho user_id
        Schema::table('documents', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
