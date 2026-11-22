<?php

namespace Tests\Unit\Courses;

use App\Models\Course;
use App\Services\Courses\CourseStructureGuard;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * Guard từ chối khóa dòng khi không ở trong transaction (khóa FOR UPDATE ngoài transaction vô nghĩa).
 * Không dùng RefreshDatabase để có đúng trạng thái "không có transaction"; guard ném lỗi trước mọi truy vấn.
 */
class CourseStructureGuardTest extends TestCase
{
    public function test_lock_course_refuses_to_run_outside_a_transaction(): void
    {
        $this->assertSame(0, DB::transactionLevel());

        $this->expectException(LogicException::class);
        app(CourseStructureGuard::class)->lockCourse(new Course);
    }
}
