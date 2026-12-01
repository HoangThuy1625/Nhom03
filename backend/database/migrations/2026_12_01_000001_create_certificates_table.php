<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-3B – chứng chỉ hoàn thành khóa học (ERD_DATABASE_STATUS.md mục 2 bảng 16, 4.8, 8.1; plantuml_export.puml).
 *
 * Một chứng chỉ cho mỗi lượt đăng ký; là dữ liệu dẫn xuất do CertificateIssuer tạo trong CÙNG transaction với lịch sử
 * 'issue' và việc chuyển enrollment sang completed. Không bao giờ xóa (FK RESTRICT, không soft delete); thu hồi/khôi
 * phục cập nhật CÙNG bản ghi và giữ mã (mục 4.8.1 – ngoài phạm vi P0.3-3B).
 *
 * - UNIQUE(enrollment_id): lớp chặn cuối chống cấp trùng.
 * - UNIQUE(certificate_code), UNIQUE(certificate_code_suffix): phần đuôi 8 ký tự không trùng toàn bảng, kể cả khác năm.
 * - FK ghép (enrollment_id, user_id, course_id) → enrollments(id, user_id, course_id) (UNIQUE sẵn có từ P0.2a): chứng
 *   chỉ thuộc đúng enrollment của đúng sinh viên và khóa học. Thêm FK đơn user_id → users, course_id → courses. RESTRICT.
 * - file_path luôn NULL ở P0.3 (chứng chỉ là trang HTML in được – P3-D8).
 * - CHECK mẫu mã chỉ tạo trên MySQL/MariaDB (mục 8.2: SQLite kiểm tra tương đương ở backend – CertificateCodeGenerator).
 */
return new class extends Migration
{
    private const TABLE = 'certificates';

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB; so khớp nhị phân, phân biệt hoa thường) */
    public const CHECKS = [
        'chk_certificates_code_suffix_format' => "`certificate_code_suffix` COLLATE utf8mb4_bin REGEXP '^[A-Z0-9]{8}$'",
        'chk_certificates_code_format' => "`certificate_code` COLLATE utf8mb4_bin REGEXP '^EDUAI-[0-9]{4}-[A-Z0-9]{8}$'",
        'chk_certificates_code_suffix_match' => 'RIGHT(`certificate_code`, 8) COLLATE utf8mb4_bin = `certificate_code_suffix`',
    ];

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration: bảng '.self::TABLE.' đã tồn tại – cần kiểm tra thủ công.');
            }
        });

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enrollment_id');
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('course_id')->constrained('courses')->restrictOnDelete();

            $table->string('certificate_code', 64);
            $table->char('certificate_code_suffix', 8);
            $table->string('student_name_snapshot');
            $table->string('course_title_snapshot');
            $table->decimal('final_score', 5, 2);
            $table->unsignedTinyInteger('learning_material_percent');
            $table->timestamp('issued_at');
            $table->string('file_path')->nullable();
            $table->enum('status', ['issued', 'revoked'])->default('issued');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique('enrollment_id');
            $table->unique('certificate_code');
            $table->unique('certificate_code_suffix');
            $table->foreign(['enrollment_id', 'user_id', 'course_id'], 'certificates_enrollment_owner_foreign')
                ->references(['id', 'user_id', 'course_id'])->on('enrollments')->restrictOnDelete();
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $clauses = [];
            foreach (self::CHECKS as $name => $expression) {
                $clauses[] = "ADD CONSTRAINT `{$name}` CHECK ({$expression})";
            }
            DB::statement('ALTER TABLE `'.self::TABLE.'` '.implode(', ', $clauses));
        }
    }

    /**
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; đã có chứng chỉ → từ chối (không xóa chứng chỉ đã cấp);
     * còn lại xóa bảng (CHECK, chỉ mục, FK đi theo bảng). Phải rollback certificate_status_histories trước (FK).
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            if (DB::table(self::TABLE)->exists()) {
                throw new RuntimeException('Không thể rollback: bảng '.self::TABLE.' đã có chứng chỉ được cấp.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop(self::TABLE);
        }
    }
};
