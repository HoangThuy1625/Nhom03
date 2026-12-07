<?php

use App\Http\Controllers\Api\Admin\AdminAccessController;
use App\Http\Controllers\Api\Admin\AdminCourseAiQuizController;
use App\Http\Controllers\Api\Admin\AdminCourseController;
use App\Http\Controllers\Api\Admin\AdminCourseMaterialController;
use App\Http\Controllers\Api\Admin\AdminCourseQuizController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentExtractionController;
use App\Http\Controllers\Api\PasswordResetController;
use App\Http\Controllers\Api\Student\StudentAnalyticsController;
use App\Http\Controllers\Api\Student\StudentCertificateController;
use App\Http\Controllers\Api\Student\StudentChatController;
use App\Http\Controllers\Api\Student\StudentCourseController;
use App\Http\Controllers\Api\Student\StudentCourseMaterialController;
use App\Http\Controllers\Api\Student\StudentLearningAlertController;
use App\Http\Controllers\Api\Student\StudentLearningGoalController;
use App\Http\Controllers\Api\Student\StudentMaterialCompletionController;
use App\Http\Controllers\Api\Student\StudentPersonalQuizController;
use App\Http\Controllers\Api\Student\StudentQuizController;
use App\Http\Controllers\Api\Student\StudentQuizSubmissionController;
use App\Http\Controllers\Api\Student\StudentStudyPlanController;
use App\Http\Controllers\Api\Student\StudentVideoWatchController;
use Illuminate\Support\Facades\Route;

// Xác thực sinh viên và quản trị viên (Sanctum SPA cookie). Tiền tố /api do bootstrap/app.php cấu hình.
Route::prefix('auth')->name('auth.')->group(function () {
    // Khách: giới hạn tần suất theo IP; đăng nhập sai còn bị khóa theo email + IP trong LoginRequest
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');
    });

    // Quên / đặt lại mật khẩu: giới hạn chặt hơn; Password Broker còn chặn gửi lại cho cùng email trong 60 giây
    Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])
        ->middleware('throttle:5,1')->name('password.email');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:10,1')->name('password.update');

    // Yêu cầu đã đăng nhập
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    });
});

// Tài liệu học tập cá nhân của sinh viên đang đăng nhập (quyền sở hữu kiểm tra trong DocumentController).
// Chỉ vai trò student: học liệu khóa học của quản trị viên sẽ có API quản trị riêng.
Route::middleware(['auth:sanctum', 'role:student'])->prefix('documents')->name('documents.')->group(function () {
    Route::get('/', [DocumentController::class, 'index'])->name('index');
    Route::post('/', [DocumentController::class, 'store'])->middleware('throttle:20,1')->name('store');
    Route::get('/{document}', [DocumentController::class, 'show'])->whereNumber('document')->name('show');
    Route::delete('/{document}', [DocumentController::class, 'destroy'])->whereNumber('document')->name('destroy');

    // Sprint 3 – trích xuất và xem nội dung văn bản
    Route::post('/{document}/extract', [DocumentExtractionController::class, 'store'])
        ->whereNumber('document')->middleware('throttle:10,1')->name('extract');
    Route::get('/{document}/content', [DocumentExtractionController::class, 'show'])
        ->whereNumber('document')->middleware('throttle:60,1')->name('content');
});

// P0.2b-5 – khóa học, đăng ký và học liệu dành cho sinh viên. {course}, {document} được tìm trong controller (sau
// middleware role); quyền theo CoursePolicy / CourseDocumentPolicy. Không có API tải file gốc (F7 của P0.2b).
Route::middleware(['auth:sanctum', 'role:student'])->prefix('student')->name('student.')->group(function () {
    Route::get('/my-courses', [StudentCourseController::class, 'myCourses'])->name('my-courses');

    // LEARNING-ALERTS-2 – cảnh báo học tập của chính sinh viên (chỉ đọc, tính theo quy tắc mỗi lần gọi; không có API admin)
    Route::get('/learning-alerts', StudentLearningAlertController::class)->middleware('throttle:60,1')->name('learning-alerts');

    // ANALYTICS-GOALS-A – thống kê tiến độ cá nhân (chỉ đọc) và mục tiêu học tập của chính sinh viên (không có API admin)
    Route::get('/analytics', StudentAnalyticsController::class)->middleware('throttle:60,1')->name('analytics');
    Route::prefix('learning-goals')->name('learning-goals.')->controller(StudentLearningGoalController::class)
        ->whereNumber('goal')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
            Route::patch('/{goal}', 'update')->middleware('throttle:60,1')->name('update');
            Route::delete('/{goal}', 'destroy')->middleware('throttle:30,1')->name('destroy');
        });

    // ROADMAP-B – lộ trình học cá nhân hóa do AI tạo (dữ liệu riêng của sinh viên; không có API admin)
    Route::prefix('study-plans')->name('study-plans.')->controller(StudentStudyPlanController::class)
        ->whereNumber('plan')->where(['task' => 's[0-9]{1,2}t[0-9]{1,2}'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:5,1')->name('store');
            Route::get('/{plan}', 'show')->name('show');
            Route::patch('/{plan}/tasks/{task}', 'updateTask')->middleware('throttle:120,1')->name('tasks.update');
            Route::delete('/{plan}', 'destroy')->middleware('throttle:30,1')->name('destroy');
        });

    // QUIZ-CÁ-NHÂN C2 – quiz cá nhân do AI tạo, chỉ người tạo truy cập (bài làm practice, không gắn enrollment)
    Route::prefix('personal-quizzes')->name('personal-quizzes.')->controller(StudentPersonalQuizController::class)
        ->where(['quiz' => '[0-9]+', 'submission' => '[0-9]+'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/sources', 'sources')->name('sources');
            Route::post('/', 'store')->middleware('throttle:5,1')->name('store');
            Route::get('/{quiz}', 'show')->name('show');
            Route::delete('/{quiz}', 'destroy')->middleware('throttle:30,1')->name('destroy');
            Route::post('/{quiz}/submissions', 'submit')->middleware('throttle:30,1')->name('submissions.store');
            Route::get('/{quiz}/submissions', 'history')->name('submissions.index');
            Route::get('/{quiz}/submissions/{submission}', 'showSubmission')->name('submissions.show');
        });

    // P0.3-3C – chứng chỉ của chính sinh viên (chỉ đọc; CertificatePolicy, không phải của mình → 404)
    Route::get('/certificates', [StudentCertificateController::class, 'index'])->name('certificates.index');
    Route::get('/certificates/{certificate}', [StudentCertificateController::class, 'show'])
        ->whereNumber('certificate')->name('certificates.show');

    Route::prefix('courses')->name('courses.')->whereNumber(['course', 'document', 'quiz'])->group(function () {
        Route::get('/', [StudentCourseController::class, 'index'])->name('index');
        Route::get('/{course}', [StudentCourseController::class, 'show'])->name('show');
        Route::post('/{course}/enroll', [StudentCourseController::class, 'enroll'])->middleware('throttle:20,1')->name('enroll');
        Route::get('/{course}/quizzes', [StudentCourseController::class, 'quizzes'])->name('quizzes');
        // P0.3-1 – đề quiz để làm bài (QuizAttemptResolver; không có đáp án/giải thích)
        Route::get('/{course}/quizzes/{quiz}', [StudentQuizController::class, 'show'])->name('quizzes.show');
        // P0.3-1 – nộp bài một lần, idempotent theo (user, client_attempt_token) – QuizSubmissionService
        Route::post('/{course}/quizzes/{quiz}/submissions', [StudentQuizSubmissionController::class, 'store'])
            ->middleware('throttle:30,1')->name('quizzes.submissions.store');

        Route::get('/{course}/materials', [StudentCourseMaterialController::class, 'index'])->name('materials.index');
        Route::get('/{course}/materials/{document}', [StudentCourseMaterialController::class, 'show'])->name('materials.show');
        Route::get('/{course}/materials/{document}/content', [StudentCourseMaterialController::class, 'content'])
            ->middleware('throttle:60,1')->name('materials.content');
        // P2-3 – xác nhận hoàn thành học liệu, idempotent theo (enrollment, document) – MaterialCompletionService
        Route::post('/{course}/materials/{document}/completion', [StudentMaterialCompletionController::class, 'store'])
            ->middleware('throttle:30,1')->name('materials.completion.store');

        // P0.5c V-3B-3 – theo dõi thời gian xem video (VideoWatchService). Throttle có tiền tố riêng: bộ đếm độc lập
        // với nhau và với các route throttle không đặt tên (vốn dùng chung một bộ đếm theo người dùng).
        Route::post('/{course}/materials/{document}/watch-sessions', [StudentVideoWatchController::class, 'open'])
            ->middleware('throttle:20,1,video-watch-open')->name('materials.watch-sessions.store');
        Route::post('/{course}/materials/{document}/watch-sessions/{token}/heartbeats', [StudentVideoWatchController::class, 'heartbeat'])
            ->whereUuid('token')->middleware('throttle:60,1,video-watch-beat')->name('materials.watch-sessions.heartbeats.store');
        Route::post('/{course}/materials/{document}/watch-sessions/{token}/close', [StudentVideoWatchController::class, 'close'])
            ->whereUuid('token')->middleware('throttle:60,1,video-watch-beat')->name('materials.watch-sessions.close');
    });

    // CHATBOT-MVP – trợ lý AI hỏi đáp học liệu của khóa học đã ghi danh (CourseChatService). Hội thoại chỉ tìm trong
    // phạm vi người gọi (của người khác → 404); gửi câu hỏi gọi AI nên throttle chặt, bộ đếm riêng.
    Route::prefix('chat/conversations')->name('chat.conversations.')->whereNumber('conversation')
        ->controller(StudentChatController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:20,1,chat-conversation')->name('store');
            Route::get('/{conversation}', 'show')->name('show');
            Route::post('/{conversation}/messages', 'storeMessage')->middleware('throttle:10,1,chat-message')->name('messages.store');
        });
});

// Khu vực quản trị: chỉ vai trò admin (kiểm tra ở backend bằng middleware role, không dựa vào frontend)
Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/access', AdminAccessController::class)->name('access');

    // P0.2b-2 – quản lý khóa học. {course} được tìm trong controller (sau middleware role), không dùng route binding.
    Route::prefix('courses')->name('courses.')->controller(AdminCourseController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{course}', 'show')->whereNumber('course')->name('show');
        Route::patch('/{course}', 'update')->whereNumber('course')->name('update');
        Route::delete('/{course}', 'destroy')->whereNumber('course')->name('destroy');
        Route::put('/{course}/completion-requirements', 'updateCompletionRequirements')
            ->whereNumber('course')->name('completion-requirements');
        Route::post('/{course}/publish', 'publish')->whereNumber('course')->name('publish');
        Route::post('/{course}/unpublish', 'unpublish')->whereNumber('course')->name('unpublish');
        Route::get('/{course}/status-histories', 'statusHistories')->whereNumber('course')->name('status-histories');
    });

    // P0.2b-3 – học liệu của khóa học. {document} là ID tài liệu, luôn tìm trong phạm vi {course} (controller).
    Route::prefix('courses/{course}/materials')->name('courses.materials.')->controller(AdminCourseMaterialController::class)
        ->whereNumber(['course', 'document'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
            Route::post('/attach', 'attach')->name('attach');
            // P0.5 V-2 – thêm học liệu video YouTube (title, youtube_url, duration_seconds, sort_order?)
            Route::post('/videos', 'storeVideo')->middleware('throttle:20,1')->name('store-video');
            Route::get('/{document}', 'show')->name('show');
            Route::patch('/{document}', 'update')->name('update');
            Route::delete('/{document}', 'destroy')->name('destroy');
            Route::post('/{document}/retire', 'retire')->name('retire');
            Route::post('/{document}/extract', 'extract')->middleware('throttle:10,1')->name('extract');
            Route::get('/{document}/content', 'content')->middleware('throttle:60,1')->name('content');
        });

    // P0.2b-4 – quiz của khóa học. {quiz} là ID quiz, luôn tìm trong phạm vi {course} (controller).
    Route::prefix('courses/{course}/quizzes')->name('courses.quizzes.')->controller(AdminCourseQuizController::class)
        ->whereNumber(['course', 'quiz'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::patch('/{quiz}', 'update')->name('update');
            Route::delete('/{quiz}', 'destroy')->name('destroy');
        });

    // AI-MVP – AI tạo quiz từ học liệu đã trích xuất, admin xem trước và duyệt/từ chối (gắn quiz dùng API ở trên).
    Route::prefix('courses/{course}/ai-quizzes')->name('courses.ai-quizzes.')->controller(AdminCourseAiQuizController::class)
        ->whereNumber(['course', 'quiz'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
            Route::get('/{quiz}', 'show')->name('show');
            Route::post('/{quiz}/approve', 'approve')->name('approve');
            Route::post('/{quiz}/reject', 'reject')->name('reject');
        });
});
