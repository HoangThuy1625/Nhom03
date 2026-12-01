<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * P0.3-3B – lịch sử trạng thái chứng chỉ, chỉ thêm (append-only) (ERD_DATABASE_STATUS.md mục 2 bảng 17, 4.8, 4.8.1).
 *
 * - action 'issue' do hệ thống ghi khi cấp (performed_by NULL, from_status NULL, to_status 'issued'); 'revoke' /
 *   'restore' do admin ghi kèm lý do bắt buộc (mục 4.8.1 – ngoài phạm vi P0.3-3B).
 * - FK certificate_id → certificates, performed_by → users: RESTRICT; không cascade, không có chức năng sửa/xóa.
 * - CHECK theo dòng chỉ tạo trên MySQL/MariaDB (cùng quy ước course_status_histories; SQLite kiểm tra ở backend).
 */
return new class extends Migration
{
    private const TABLE = 'certificate_status_histories';

    /** @var array<string, string> Tên CHECK => biểu thức (chỉ MySQL/MariaDB) */
    public const CHECKS = [
        'chk_certificate_status_histories_changed' => '`from_status` IS NULL OR `from_status` <> `to_status`',
        // Cấp lần đầu: không có trạng thái trước, kết quả là issued
        'chk_certificate_status_histories_issue' => "`action` <> 'issue' OR (`from_status` IS NULL AND `to_status` = 'issued')",
        // Thu hồi/khôi phục: bắt buộc lý do
        'chk_certificate_status_histories_reason' => "`action` = 'issue' OR (`reason` IS NOT NULL AND CHAR_LENGTH(TRIM(`reason`)) > 0)",
    ];

    public function up(): void
    {
        Schema::getConnection()->withoutPretending(function (): void {
            if (Schema::hasTable(self::TABLE)) {
                throw new RuntimeException('Dừng migration: bảng '.self::TABLE.' đã tồn tại – cần kiểm tra thủ công.');
            }
            if (! Schema::hasTable('certificates')) {
                throw new RuntimeException('Dừng migration: bảng certificates chưa tồn tại – chạy migration certificates trước.');
            }
        });

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained('certificates')->restrictOnDelete();
            $table->foreignId('performed_by')->nullable()->constrained('users')->restrictOnDelete();

            $table->enum('action', ['issue', 'revoke', 'restore']);
            $table->enum('from_status', ['issued', 'revoked'])->nullable();
            $table->enum('to_status', ['issued', 'revoked']);
            $table->text('reason')->nullable();
            $table->timestamp('performed_at');

            $table->index(['certificate_id', 'performed_at']);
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
     * Rollback có kiểm soát: bảng không tồn tại → không làm gì; đã có lịch sử → từ chối; còn lại xóa bảng.
     */
    public function down(): void
    {
        $exists = Schema::getConnection()->withoutPretending(function (): bool {
            if (! Schema::hasTable(self::TABLE)) {
                return false;
            }
            if (DB::table(self::TABLE)->exists()) {
                throw new RuntimeException('Không thể rollback: bảng '.self::TABLE.' đã có lịch sử trạng thái chứng chỉ.');
            }

            return true;
        });

        if ($exists) {
            Schema::drop(self::TABLE);
        }
    }
};
