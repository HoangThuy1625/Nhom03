<?php

namespace App\Services\Documents;

use App\Exceptions\DocumentExtractionException;
use Illuminate\Contracts\Cache\Lock;
use Throwable;

/**
 * Lưới an toàn cuối cùng (KHÔNG phải cách xử lý chính) khi tiến trình PHP bị dừng giữa lúc trích xuất,
 * ví dụ lỗi fatal "Allowed memory size exhausted" – loại lỗi không bắt được bằng try/catch.
 * Khi đó trạng thái được ghi "failed" và khóa được nhả ngay, thay vì treo "processing" đến khi hết TTL.
 *
 * Được gọi tối đa hai lần trong một tiến trình đang tắt:
 *  1. callback report(FatalError) trong bootstrap/app.php (chạy trước, khi Laravel report lỗi fatal);
 *  2. shutdown function riêng (dự phòng, chạy sau).
 * Ghi trạng thái và nhả khóa là hai bước độc lập; bước nào thất bại sẽ được thử lại ở lần gọi sau.
 * Thông tin tài liệu chỉ bị xóa khi CẢ HAI bước đã thành công. Mọi lỗi đều bị nuốt để không làm hỏng
 * quá trình xử lý exception của Laravel; cờ $handling chặn gọi lồng nhau.
 *
 * Không dùng ini_set(): giữ sẵn một vùng nhớ dự phòng nhỏ và giải phóng nó trước khi ghi trạng thái.
 */
class ExtractionShutdownGuard
{
    private const RESERVED_BYTES = 1024 * 1024;

    private const FATAL_TYPES = [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

    private ?int $documentId = null;

    private ?Lock $lock = null;

    private ?string $reservedMemory = null;

    private bool $registered = false;

    private bool $handling = false;

    private bool $stateRecorded = false;

    private bool $lockReleased = false;

    public function __construct(private readonly DocumentProcessingState $state) {}

    public function arm(int $documentId, Lock $lock): void
    {
        $this->documentId = $documentId;
        $this->lock = $lock;
        $this->stateRecorded = false;
        $this->lockReleased = false;
        $this->reservedMemory = str_repeat("\0", self::RESERVED_BYTES);

        if (! $this->registered) {
            register_shutdown_function(fn () => $this->handleShutdown(error_get_last()));
            $this->registered = true;
        }
    }

    public function disarm(): void
    {
        $this->documentId = null;
        $this->lock = null;
        $this->reservedMemory = null;
    }

    public function isArmed(): bool
    {
        return $this->documentId !== null;
    }

    /**
     * @param  array{type: int, message: string, file: string, line: int}|null  $lastError
     */
    public function handleShutdown(?array $lastError): void
    {
        if ($this->documentId === null || $this->handling) {
            return; // trích xuất đã kết thúc bình thường, hoặc đang xử lý ở lần gọi khác
        }

        $this->handling = true;
        $this->reservedMemory = null;

        try {
            $isFatal = $lastError !== null && in_array($lastError['type'], self::FATAL_TYPES, true);
            $isResourceLimit = $isFatal && (
                str_contains($lastError['message'], 'Allowed memory size')
                || str_contains($lastError['message'], 'Maximum execution time')
            );

            if (! $this->stateRecorded) {
                try {
                    $this->state->markExtractionFailed(
                        $this->documentId,
                        $isResourceLimit ? DocumentExtractionException::RESOURCE_LIMIT : DocumentExtractionException::UNEXPECTED,
                        $isResourceLimit
                            ? DocumentExtractionException::resourceLimitMessage()
                            : DocumentExtractionException::unexpected()->getMessage(),
                    );
                    $this->stateRecorded = true;
                } catch (Throwable) {
                    // Thử lại ở lần gọi sau (shutdown function dự phòng); nếu vẫn lỗi, trạng thái tự hết hạn theo TTL
                }
            }

            if (! $this->lockReleased) {
                try {
                    // release() chỉ xóa khóa nếu còn thuộc về tiến trình này – không nhả nhầm khóa của request khác
                    $this->lock?->release();
                    $this->lockReleased = true;
                } catch (Throwable) {
                    // Thử lại ở lần gọi sau; nếu vẫn lỗi, khóa tự hết hạn theo TTL
                }
            }

            if ($this->stateRecorded && $this->lockReleased) {
                $this->documentId = null;
                $this->lock = null;
            }
        } catch (Throwable) {
            // Không để lỗi lan vào quá trình xử lý exception của Laravel
        } finally {
            $this->handling = false;
        }
    }
}
