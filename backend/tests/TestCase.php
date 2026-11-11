<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Chặn test chạy trên database thật.
     *
     * RefreshDatabase xóa toàn bộ bảng của kết nối hiện tại. phpunit.xml cấu hình SQLite in-memory,
     * nhưng nếu PHPUnit chạy không kèm file cấu hình đó (vd: từ IDE) thì Laravel sẽ đọc .env và kết
     * nối MySQL eduai_lms. Kiểm tra này chạy trước khi các trait (RefreshDatabase...) được khởi tạo.
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if ($connection !== 'sqlite' || $database !== ':memory:') {
            throw new RuntimeException(
                "Từ chối chạy test trên database [{$connection}:{$database}]. "
                .'Hãy chạy bằng "php artisan test" để dùng SQLite in-memory theo phpunit.xml.'
            );
        }

        return parent::setUpTraits();
    }
}
