<?php

namespace Tests\Unit\Documents;

use App\Services\Documents\DocumentProcessingState;
use App\Services\Documents\ExtractionShutdownGuard;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Tests\TestCase;

class ExtractionShutdownGuardTest extends TestCase
{
    private DocumentProcessingState $state;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = app(DocumentProcessingState::class);
    }

    public function test_out_of_memory_marks_extraction_failed_and_releases_lock(): void
    {
        $lock = $this->state->extractionLock(5);
        $this->assertTrue($lock->get());
        $this->state->markExtractionProcessing(5);

        $guard = new ExtractionShutdownGuard($this->state);
        $guard->arm(5, $lock);
        $guard->handleShutdown([
            'type' => E_ERROR,
            'message' => 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 20480 bytes)',
            'file' => 'Parser.php',
            'line' => 1,
        ]);

        $state = $this->state->extraction(5);
        $this->assertSame('failed', $state['status']);
        $this->assertSame('resource_limit', $state['code']);
        $this->assertSame('Tệp quá lớn hoặc quá phức tạp để trích xuất nội dung.', $state['message']);
        $this->assertFalse($guard->isArmed());

        $relock = $this->state->extractionLock(5);
        $this->assertTrue($relock->get(), 'Khóa phải được nhả để sinh viên thử lại');
        $relock->release();
    }

    public function test_other_fatal_errors_are_recorded_as_generic_failure(): void
    {
        $guard = new ExtractionShutdownGuard($this->state);
        $guard->arm(6, $this->state->extractionLock(6));
        $guard->handleShutdown(['type' => E_ERROR, 'message' => 'Call to undefined function', 'file' => 'x', 'line' => 1]);

        $this->assertSame('extraction_error', $this->state->extraction(6)['code']);
    }

    public function test_fatal_error_reported_by_framework_marks_extraction_failed(): void
    {
        // Mô phỏng đường đi thật: shutdown handler của Laravel report FatalError → callback ở bootstrap/app.php
        $guard = app(ExtractionShutdownGuard::class);
        $guard->arm(8, $this->state->extractionLock(8));
        $this->state->markExtractionProcessing(8);

        $message = 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 32768 bytes)';
        app(ExceptionHandler::class)->report(new FatalError($message, 0, [
            'type' => E_ERROR, 'message' => $message, 'file' => 'FilterHelper.php', 'line' => 1,
        ]));

        $this->assertFalse($guard->isArmed());
        $this->assertSame('resource_limit', $this->state->extraction(8)['code']);
    }

    public function test_works_with_database_cache_store(): void
    {
        // Cùng driver "database" như môi trường chạy thật, nhưng trên SQLite in-memory của PHPUnit
        $this->artisan('migrate', ['--database' => 'sqlite', '--force' => true]);
        config(['cache.default' => 'database']);
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $state = app(DocumentProcessingState::class);
        $lock = $state->extractionLock(9);
        $this->assertTrue($lock->get());
        $state->markExtractionProcessing(9);
        $this->assertSame(1, DB::table('cache_locks')->count());

        $guard = app(ExtractionShutdownGuard::class);
        $guard->arm(9, $lock);
        $message = 'Allowed memory size of 268435456 bytes exhausted (tried to allocate 32768 bytes)';
        app(ExceptionHandler::class)->report(new FatalError($message, 0, [
            'type' => E_ERROR, 'message' => $message, 'file' => 'Parser.php', 'line' => 1,
        ]));

        $this->assertSame('resource_limit', $state->extraction(9)['code']);
        $this->assertSame(0, DB::table('cache_locks')->count(), 'Khóa trong bảng cache_locks phải được xóa');
        $this->assertTrue(
            DB::table('cache')->where('key', 'like', '%documents:9:extraction')->exists(),
            'Trạng thái thất bại phải nằm trong bảng cache',
        );
    }

    public function test_failed_cache_write_keeps_document_and_is_retried_by_fallback_call(): void
    {
        $state = $this->stateFailingTimes(1);
        $lock = $state->extractionLock(11);
        $this->assertTrue($lock->get());
        $guard = new ExtractionShutdownGuard($state);
        $guard->arm(11, $lock);
        $oom = ['type' => E_ERROR, 'message' => 'Allowed memory size of 1 bytes exhausted', 'file' => 'x', 'line' => 1];

        // Lần 1 (callback report): ghi trạng thái lỗi → vẫn giữ thông tin tài liệu, khóa vẫn được nhả
        $guard->handleShutdown($oom);
        $this->assertTrue($guard->isArmed(), 'Không được xóa document ID khi chưa ghi được trạng thái');
        $this->assertNull($state->extraction(11));
        $relock = $state->extractionLock(11);
        $this->assertTrue($relock->get(), 'Khóa vẫn phải được nhả dù ghi trạng thái lỗi');
        $relock->release();

        // Lần 2 (shutdown function dự phòng): ghi lại thành công → kết thúc
        $guard->handleShutdown($oom);
        $this->assertFalse($guard->isArmed());
        $this->assertSame('resource_limit', $state->extraction(11)['code']);
    }

    public function test_cache_write_that_always_fails_never_breaks_laravel_exception_handling(): void
    {
        $state = $this->stateFailingTimes(PHP_INT_MAX);
        $this->app->instance(DocumentProcessingState::class, $state);
        $this->app->forgetInstance(ExtractionShutdownGuard::class);
        $guard = app(ExtractionShutdownGuard::class);
        $guard->arm(12, $state->extractionLock(12));

        $message = 'Allowed memory size of 268435456 bytes exhausted';
        // Không ném lỗi ra ngoài, không đệ quy
        app(ExceptionHandler::class)->report(new FatalError($message, 0, [
            'type' => E_ERROR, 'message' => $message, 'file' => 'x', 'line' => 1,
        ]));
        $guard->handleShutdown(['type' => E_ERROR, 'message' => $message, 'file' => 'x', 'line' => 1]);

        $this->assertTrue($guard->isArmed(), 'Vẫn giữ thông tin để lần gọi sau (nếu có) thử lại');
        $this->assertSame(2, $state->failures);
    }

    public function test_never_releases_a_lock_now_owned_by_another_request(): void
    {
        $mine = $this->state->extractionLock(13);
        $this->assertTrue($mine->get());
        // Khóa của request này hết hạn và request khác đã lấy
        $mine->forceRelease();
        $other = $this->state->extractionLock(13);
        $this->assertTrue($other->get());

        $guard = new ExtractionShutdownGuard($this->state);
        $guard->arm(13, $mine);
        $guard->handleShutdown(['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => 'x', 'line' => 1]);

        $this->assertTrue($other->isOwnedByCurrentProcess(), 'Khóa của request khác phải còn nguyên');
        $other->release();
    }

    /**
     * Trạng thái giả: ghi trạng thái lỗi thất bại $times lần đầu (mô phỏng database cache lỗi), sau đó ghi thật.
     */
    private function stateFailingTimes(int $times): DocumentProcessingState
    {
        return new class($times) extends DocumentProcessingState
        {
            public int $failures = 0;

            public function __construct(private readonly int $times) {}

            public function markExtractionFailed(int $documentId, string $code, string $message): void
            {
                if ($this->failures < $this->times) {
                    $this->failures++;
                    throw new \RuntimeException('Cache database không ghi được');
                }
                parent::markExtractionFailed($documentId, $code, $message);
            }
        };
    }

    public function test_does_nothing_when_extraction_finished_normally(): void
    {
        $guard = new ExtractionShutdownGuard($this->state);
        $guard->arm(7, $this->state->extractionLock(7));
        $guard->disarm();

        $guard->handleShutdown(['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => 'x', 'line' => 1]);

        $this->assertNull($this->state->extraction(7));
    }
}
