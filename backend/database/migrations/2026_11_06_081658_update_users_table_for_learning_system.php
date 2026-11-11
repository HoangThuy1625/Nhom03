

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Đổi tên name thành full_name theo ERD
            $table->renameColumn('name', 'full_name');
        });

        Schema::table('users', function (Blueprint $table) {
            // Thông tin tài khoản
            $table->enum('role', ['student', 'admin'])
                ->default('student')
                ->after('id');

            $table->string('mssv')->nullable()->unique();

            // Thông tin cá nhân và học tập
            $table->string('school')->nullable();
            $table->string('faculty')->nullable();
            $table->string('major')->nullable();
            $table->string('cohort')->nullable();

            $table->date('date_of_birth')->nullable();
            $table->string('gender')->nullable();
            $table->string('phone')->nullable();
            $table->string('avatar_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['mssv']);

            $table->dropColumn([
                'role',
                'mssv',
                'school',
                'faculty',
                'major',
                'cohort',
                'date_of_birth',
                'gender',
                'phone',
                'avatar_path',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('full_name', 'name');
        });
    }
};


