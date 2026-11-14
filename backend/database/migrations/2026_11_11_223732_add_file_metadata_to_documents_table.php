<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 2 – bổ sung thông tin file cho tài liệu học tập (đã được phê duyệt, chỉ thêm 4 cột).
 * Bảng documents rỗng tại thời điểm thêm nên các cột NOT NULL không cần giá trị mặc định.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Đường dẫn tương đối trên disk private "local"; không bao giờ trả về cho client
            $table->string('file_path')->after('subject');
            // Tên file gốc do sinh viên tải lên, chỉ dùng để hiển thị
            $table->string('original_name')->after('file_path');
            $table->string('mime_type', 150)->after('original_name');
            // Dung lượng tính bằng byte
            $table->unsignedBigInteger('file_size')->after('mime_type');
        });
    }

    /**
     * Chỉ dùng khi chủ động rollback có kiểm soát.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['file_path', 'original_name', 'mime_type', 'file_size']);
        });
    }
};
