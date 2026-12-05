<?php

namespace App\Services\Courses;

use App\Enums\DocumentScope;
use App\Enums\MaterialType;
use App\Exceptions\CourseRuleException;
use App\Models\Course;
use App\Models\CourseDocument;
use App\Models\Document;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Học liệu khóa học do admin quản lý (ERD_DATABASE_STATUS.md mục 4.3, 4.3.1; quyết định F1, F2, D1).
 *
 * Thứ tự khóa dòng (thống nhất với CourseStructureGuard và P0.2c): courses → course_documents → documents → quizzes
 * (chỉ đọc). Mọi kiểm tra và thao tác ghi nằm trong CÙNG transaction đang giữ khóa `courses`.
 * Không có chức năng nào ở đây xóa file vật lý của học liệu đã lưu thành công (retire/gỡ liên kết đều giữ file).
 */
class CourseMaterialService
{
    /**
     * Một thông báo chung cho tài liệu không tồn tại, đã xóa mềm hoặc là tài liệu cá nhân (không tiết lộ loại nào).
     */
    public const ATTACH_NOT_FOUND = 'Không tìm thấy học liệu khóa học có thể gắn.';

    public function __construct(
        private readonly CourseStructureGuard $guard,
        private readonly CoursePublicationChecker $checker,
    ) {}

    /**
     * Tải học liệu lên (F1): file lưu trên disk private tại course-materials/{course_id}/{uuid}.{ext}; tạo documents
     * (scope = course, material_type = document) và course_documents trong một transaction. Được phép cả sau
     * enrollment đầu tiên (mục 4.2.1 – thêm học liệu không đổi điều kiện cấp chứng chỉ).
     * Lưu database thất bại → xóa file vừa ghi (không để file mồ côi), rồi ném lại lỗi.
     *
     * @param  array{title?: ?string, sort_order?: ?int}  $data
     */
    public function upload(Course $course, User $admin, UploadedFile $file, array $data): CourseDocument
    {
        $extension = strtolower($file->getClientOriginalExtension());

        // Tên vật lý do server sinh ngẫu nhiên; không dùng tên file của người dùng
        $path = $file->storeAs(
            Document::courseMaterialDirectoryFor($course->id),
            Str::uuid().'.'.$extension,
            Document::STORAGE_DISK,
        );
        if ($path === false) {
            throw new RuntimeException('Không ghi được file học liệu lên disk private.');
        }

        try {
            return DB::transaction(function () use ($course, $admin, $file, $data, $extension, $path): CourseDocument {
                $locked = $this->guard->lockCourse($course);

                $document = new Document([
                    'title' => filled($data['title'] ?? null) ? $data['title'] : pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                    'subject' => $locked->subject,
                    'file_path' => $path,
                    'original_name' => $file->getClientOriginalName(),
                    'mime_type' => Document::ALLOWED_TYPES[$extension],
                    'file_size' => $file->getSize(),
                ]);
                // Trường hệ thống: không bao giờ lấy từ dữ liệu client. P0.2 chỉ nhận material_type = document (mục 4.9)
                $document->forceFill([
                    'user_id' => $admin->id,
                    'scope' => DocumentScope::Course,
                    'material_type' => MaterialType::Document,
                ])->save();

                $link = new CourseDocument(['sort_order' => $data['sort_order'] ?? $this->nextSortOrder($locked)]);
                $link->forceFill(['course_id' => $locked->id, 'document_id' => $document->id])->save();

                return $link;
            });
        } catch (Throwable $exception) {
            Storage::disk(Document::STORAGE_DISK)->delete($path);

            throw $exception;
        }
    }

    /**
     * Thêm học liệu video YouTube (P0.5 V-2; D1, D2, D11): tạo documents (scope = course, material_type = video,
     * video_source = youtube, video_url dạng chuẩn, cột file NULL) và course_documents trong một transaction đang giữ khóa
     * `courses` – cùng quy tắc với upload(): được phép cả sau enrollment đầu tiên (thêm học liệu không đổi điều kiện cấp
     * chứng chỉ; học liệu thêm sau khi đăng ký nằm ngoài mốc tiến độ của enrollment cũ – P3-D6). Không gọi YouTube.
     *
     * @param  array{title: string, video_id: string, duration_seconds: int, sort_order?: ?int}  $data
     */
    public function addVideo(Course $course, User $admin, array $data): CourseDocument
    {
        $videoUrl = YouTubeVideoId::canonicalUrl($data['video_id']);

        return DB::transaction(function () use ($course, $admin, $data, $videoUrl): CourseDocument {
            $locked = $this->guard->lockCourse($course);

            $document = new Document(['title' => $data['title'], 'subject' => $locked->subject]);
            // Trường hệ thống: không bao giờ lấy từ dữ liệu client (khớp CHECK chk_documents_material_shape)
            $document->forceFill([
                'user_id' => $admin->id,
                'scope' => DocumentScope::Course,
                'material_type' => MaterialType::Video,
                'file_path' => null,
                'original_name' => null,
                'mime_type' => null,
                'file_size' => null,
                'video_source' => 'youtube',
                'video_url' => $videoUrl,
                'duration_seconds' => $data['duration_seconds'],
            ])->save();

            $link = new CourseDocument(['sort_order' => $data['sort_order'] ?? $this->nextSortOrder($locked)]);
            $link->forceFill(['course_id' => $locked->id, 'document_id' => $document->id])->save();

            return $link;
        });
    }

    /**
     * Gắn một học liệu ĐÃ CÓ (documents.scope = course, chưa xóa mềm, file hợp lệ) vào khóa học này.
     * Chỉ tạo dòng course_documents: không tạo/sao chép/di chuyển tài liệu hay file, không đổi user_id, scope,
     * material_type, file_path, subject; không đụng liên kết của khóa học khác hay liên kết quiz.
     *
     * Thứ tự khóa: courses (đích) → documents. Hai request gắn cùng tài liệu vào cùng khóa học bị tuần tự hóa bởi
     * khóa dòng courses; UNIQUE(course_id, document_id) là lớp chặn cuối → 409.
     *
     *  - khóa học đã có enrollment → 422 course_structure_locked;
     *  - tài liệu không tồn tại / đã xóa mềm / là tài liệu cá nhân → 422 (lỗi validation chung, không tiết lộ);
     *  - học liệu video → 422 course_material_video_attach_not_supported (D9);
     *  - file không hợp lệ (ngoài course-materials/{id} hoặc không còn trên disk) → 422;
     *  - đã gắn vào khóa học này → 409 course_material_already_attached.
     */
    public function attach(Course $course, int $documentId, ?int $sortOrder): CourseDocument
    {
        try {
            return DB::transaction(function () use ($course, $documentId, $sortOrder): CourseDocument {
                $lockedCourse = $this->guard->lockCourse($course);
                $this->guard->assertStructureUnlocked($lockedCourse);

                $document = Document::query()->courseMaterial()->whereKey($documentId)->lockForUpdate()->first();
                if ($document === null) {
                    throw ValidationException::withMessages(['document_id' => self::ATTACH_NOT_FOUND]);
                }
                // Video không có tệp: gắn học liệu có sẵn chỉ dành cho tài liệu (D9)
                if ($document->isVideo()) {
                    throw CourseRuleException::videoAttachNotSupported();
                }
                // fileExists (không phải exists): exists() trả true cả với THƯ MỤC
                if (! $document->isStoredInOwnDirectory() || ! Storage::disk(Document::STORAGE_DISK)->fileExists($document->file_path)) {
                    throw CourseRuleException::materialFileInvalid();
                }
                if ($lockedCourse->courseDocuments()->where('document_id', $document->id)->exists()) {
                    throw CourseRuleException::materialAlreadyAttached();
                }

                $link = new CourseDocument(['sort_order' => $sortOrder ?? $this->nextSortOrder($lockedCourse)]);
                $link->forceFill(['course_id' => $lockedCourse->id, 'document_id' => $document->id])->save();

                return $link;
            });
        } catch (UniqueConstraintViolationException) {
            throw CourseRuleException::materialAlreadyAttached();
        }
    }

    /**
     * Sắp xếp học liệu – được phép ở mọi trạng thái (mục 4.2.1).
     */
    public function updateSortOrder(Course $course, CourseDocument $link, int $sortOrder): CourseDocument
    {
        return DB::transaction(function () use ($course, $link, $sortOrder): CourseDocument {
            $this->guard->lockCourse($course);
            $locked = $this->lockLink($course, $link);
            $locked->forceFill(['sort_order' => $sortOrder])->save();

            return $locked;
        });
    }

    /**
     * Ngừng sử dụng (D1, mục 4.3.1) – một chiều, bắt buộc lý do; giữ liên kết, học liệu và file.
     *  - đã ngừng sử dụng → 409;
     *  - khóa học published HOẶC đã có enrollment (mục 4.3.1, 4.2.1):
     *      tài liệu nguồn của quiz bắt buộc → 422; học liệu đang dùng cuối cùng → 422.
     *    Khóa học draft chưa có enrollment: được ngừng sử dụng cả nguồn của quiz bắt buộc (điều kiện công bố
     *    sẽ chặn khi công bố).
     */
    public function retire(Course $course, CourseDocument $link, User $admin, string $reason): CourseDocument
    {
        return DB::transaction(function () use ($course, $link, $admin, $reason): CourseDocument {
            $lockedCourse = $this->guard->lockCourse($course);
            $locked = $this->lockLink($lockedCourse, $link);

            if ($locked->isRetired()) {
                throw CourseRuleException::materialAlreadyRetired();
            }
            if ($lockedCourse->isPublished() || $this->guard->hasEnrollments($lockedCourse)) {
                $this->assertNotRequiredQuizSource($lockedCourse, $locked);
                $this->assertNotLastActiveMaterial($lockedCourse, $locked);
            }

            $locked->forceFill([
                'retired_at' => now(),
                'retired_by' => $admin->id,
                'retired_reason' => $reason,
            ])->save();

            return $locked;
        });
    }

    /**
     * Gỡ hẳn liên kết (F2, mục 4.3, 4.3.1):
     *  - khóa học đã có enrollment → 422 course_structure_locked (đã phát sinh lịch sử, dùng retire);
     *  - tài liệu nguồn của quiz BẮT BUỘC → 422 (mọi trạng thái); nguồn của quiz KHÔNG bắt buộc vẫn được gỡ – việc kiểm tra
     *    nguồn khi gắn quiz/đặt bắt buộc thuộc P0.2b-4;
     *  - khóa học published mà là học liệu đang dùng cuối cùng → 422;
     *  - xóa đúng dòng course_documents của khóa học này;
     *  - tài liệu không còn liên kết nào VÀ không có quiz tham chiếu (kể cả quiz đã xóa mềm) → soft delete;
     *    còn liên kết khác hoặc có quiz → giữ nguyên tài liệu. File vật lý luôn được giữ.
     *
     * @return bool tài liệu có bị soft delete hay không
     */
    public function detach(Course $course, CourseDocument $link): bool
    {
        return DB::transaction(function () use ($course, $link): bool {
            $lockedCourse = $this->guard->lockCourse($course);
            $this->guard->assertStructureUnlocked($lockedCourse);
            $locked = $this->lockLink($lockedCourse, $link);

            $this->assertNotRequiredQuizSource($lockedCourse, $locked);
            if ($lockedCourse->isPublished()) {
                $this->assertNotLastActiveMaterial($lockedCourse, $locked);
            }

            $document = Document::withTrashed()->whereKey($locked->document_id)->lockForUpdate()->first();
            $locked->delete();

            if ($document === null || $document->trashed() || $this->documentStillReferenced($document)) {
                return false;
            }

            $document->delete(); // SoftDeletes: chỉ đặt deleted_at, không xóa file

            return true;
        });
    }

    /**
     * Tài liệu còn liên kết course_documents nào (của bất kỳ khóa học) hoặc còn quiz tham chiếu (KỂ CẢ quiz đã xóa mềm)?
     *
     * Gọi SAU khi đã khóa dòng documents và dùng PHÉP ĐỌC CÓ KHÓA (LOCK IN SHARE MODE), vì với REPEATABLE READ phép đọc
     * thường dùng read view tạo từ đầu transaction – trước lúc chờ khóa tài liệu – nên không thấy liên kết/quiz do transaction
     * khác vừa commit (F8.8 trên MySQL: attach tài liệu vào khóa học B commit trong lúc detach ở khóa học A chờ khóa tài liệu
     * → tài liệu bị soft delete dù còn liên kết đang dùng ở B). Phép đọc có khóa luôn đọc bản commit mới nhất.
     * Thứ tự khóa giữ nguyên: courses → course_documents (liên kết bị gỡ) → documents → course_documents/quizzes của tài liệu.
     */
    private function documentStillReferenced(Document $document): bool
    {
        $links = CourseDocument::query()->where('document_id', $document->id)->sharedLock()->count();
        $quizzes = Quiz::withTrashed()->where('document_id', $document->id)->sharedLock()->count();

        return $links > 0 || $quizzes > 0;
    }

    /**
     * Khóa lại dòng liên kết và xác nhận vẫn thuộc khóa học này (không còn → 404).
     */
    private function lockLink(Course $course, CourseDocument $link): CourseDocument
    {
        return CourseDocument::query()
            ->whereKey($link->getKey())
            ->where('course_id', $course->id)
            ->lockForUpdate()
            ->first() ?? abort(404, 'Không tìm thấy học liệu.');
    }

    private function assertNotRequiredQuizSource(Course $course, CourseDocument $link): void
    {
        $isSource = $course->courseQuizzes()
            ->where('is_required', true)
            ->whereHas('quiz', fn ($q) => $q->withTrashed()->where('document_id', $link->document_id))
            ->exists();

        if ($isSource) {
            throw CourseRuleException::materialIsRequiredQuizSource();
        }
    }

    /**
     * Sau thao tác, khóa học vẫn phải còn ít nhất một học liệu đang dùng khác (định nghĩa của điều kiện công bố 5).
     */
    private function assertNotLastActiveMaterial(Course $course, CourseDocument $link): void
    {
        $hasOtherActive = $this->checker->activeMaterials($course)
            ->where('course_documents.id', '!=', $link->id)
            ->exists();

        if (! $hasOtherActive) {
            throw CourseRuleException::lastActiveMaterial();
        }
    }

    private function nextSortOrder(Course $course): int
    {
        return (int) $course->courseDocuments()->max('sort_order') + 1;
    }
}
