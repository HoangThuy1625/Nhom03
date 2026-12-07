// BACKEND GIẢ LẬP CHỈ DÙNG CHO KIỂM THỬ GIAO DIỆN S1–S4, S11 (Thống kê & Mục tiêu), S12 (Lộ trình AI), S13 (Quiz AI cá nhân) (kể cả Tổng quan) và S5.4d (làm/nộp quiz) – không dùng database,
// không phải code production. S5.4d mô phỏng StudentQuizController, StudentQuizSubmissionController, SubmitQuizRequest,
// QuizSubmissionService (tra token → replay 200 / 409 → 404 / 422 → 201) và QuizGrader.
// P2-3 (S6) mô phỏng EnrollmentProgressCalculator (công thức C1 + mốc progress_scope_link_id), khối `progress` của
// StudentEnrollmentResource, trạng thái hoàn thành trong StudentCourseMaterialResource và
// StudentMaterialCompletionController (404 → 422 video → 409 enrollment completed → 200 đã xong / 201).
// P0.3-3C (S7) mô phỏng StudentCertificateController (index: chỉ issued của người gọi; show: của người khác → 404),
// StudentCertificateResource, tóm tắt `certificate` trong StudentEnrollmentResource và – chỉ với khóa học của fixture
// S7 (autoIssue) – CertificateIssuer chạy sau bài official / xác nhận học liệu.
// Mô phỏng hợp đồng P0.2b-5 đọc từ backend: StudentCourseController (index/show/enroll/myCourses), StudentCourseResource,
// StudentEnrollmentResource, ListStudentCoursesRequest, EnsureUserHasRole, CoursePolicy (404 khi không được xem).
// Vai trò lấy từ cookie mock_role (student | admin); không có cookie → 401.
// Điều khiển kịch bản: POST /__control (JSON), POST /__reset, GET /__log.
// Usage: node mock-student-api.mjs [port=8003]
import { randomBytes } from 'node:crypto'
import { createServer } from 'node:http'

const PORT = Number(process.argv[2] ?? 8003)
const ORIGIN = 'http://localhost:5174'
const student = { id: 2, full_name: 'Sinh viên Thử', email: 'sv@example.com', role: 'student' }
const admin = { id: 1, full_name: 'Quản trị viên Thử', email: 'admin@example.com', role: 'admin' }

let courses, enrollments, control, log, nextEnrollmentId, materials, quizzes, documents
let quizQuestions, submissions, nextSubmissionId, completions, certificates, nextCertificateId
let watchSessions, watchProgress, watchLog, watchStats
let chatConversations, nextChatConversationId, nextChatMessageId, chatStats
let goals, nextGoalId
let studyPlans, nextStudyPlanId
let personalSources, personalQuizzes, nextPersonalQuizId
const iso = (minutesAgo) => new Date(Date.now() - minutesAgo * 60000).toISOString()

function reset() {
  courses = new Map()
  const subjects = ['Cơ sở dữ liệu', 'Lập trình web', 'Trí tuệ nhân tạo', 'Toán rời rạc']
  for (let i = 1; i <= 15; i++) {
    courses.set(i, {
      id: i,
      title: `Khóa học mẫu ${String(i).padStart(2, '0')}`,
      description: i % 3 === 0 ? null : `Mô tả khóa học ${i}.\nDòng thứ hai của mô tả.`,
      subject: subjects[i % subjects.length],
      level: i % 2 ? 'Cơ bản' : null,
      published: true,
      published_at: iso(i * 60),
      deleted: false,
      requirement: i % 4 === 0 ? null : { min_final_score: '70.50', required_learning_material_percent: 80, video_watch_threshold_percent: 90, updated_at: iso(i * 70) },
    })
  }
  courses.get(1).title = 'Nhập môn Cơ sở dữ liệu'
  courses.get(2).title = 'Lập trình Web với Laravel'
  // Đã gỡ công bố nhưng sinh viên đã đăng ký → vẫn xem được; không có trong danh mục
  courses.set(20, { id: 20, title: 'Khóa học đã gỡ công bố', description: 'Mô tả.', subject: 'Tin học', level: 'Nâng cao', published: false, published_at: null, deleted: false, requirement: null })
  // Bản nháp, chưa đăng ký → 404
  courses.set(30, { id: 30, title: 'Khóa học bản nháp', description: null, subject: 'Tin học', level: null, published: false, published_at: null, deleted: false, requirement: null })
  enrollments = [
    { id: 900, user_id: student.id, course_id: 2, status: 'in_progress', enrolled_at: iso(300), completed_at: null },
    { id: 901, user_id: student.id, course_id: 20, status: 'in_progress', enrolled_at: iso(5000), completed_at: null },
    { id: 902, user_id: student.id, course_id: 7, status: 'completed', enrolled_at: iso(9000), completed_at: iso(100) },
    { id: 903, user_id: 99, course_id: 3, status: 'in_progress', enrolled_at: iso(10), completed_at: null }, // của sinh viên khác
  ]
  nextEnrollmentId = 1000
  // catalogDelayByPage / detailDelayById: trễ riêng theo trang / theo id; detailFailById: lỗi riêng theo id (tái hiện race)
  control = { delayMs: 120, catalog: 'normal', detail: 'normal', enroll: null, enrollDelayMs: 0, catalogDelayByPage: {}, detailDelayById: {}, detailFailById: {} }
  // S2 – my-courses: chế độ phản hồi (normal | empty | network | invalid | {status, body}) và trễ riêng theo trang
  Object.assign(control, { myCourses: 'normal', myCoursesDelayByPage: {} })
  // S3 – khu vực học tập: chế độ phản hồi + trễ/lỗi riêng theo id học liệu; injectFilePath thêm file_path vào resource
  // để kiểm chứng giao diện KHÔNG hiển thị trường này (backend thật không bao giờ trả file_path)
  Object.assign(control, { materials: 'normal', materialsDelayMs: 0, materialDelayById: {}, materialFailById: {}, content: 'normal', contentDelayById: {}, contentFailById: {}, quizzes: 'normal', injectFilePath: false })

  // S3 – học liệu (course_documents + documents). Khóa 2: sinh viên đăng ký lúc iso(300).
  //   205 ngừng sử dụng TRƯỚC khi đăng ký → không được xem; 202 ngừng sử dụng SAU khi đăng ký → vẫn xem (nhãn).
  //   203 chưa có nội dung; 204 nội dung bị cắt. Thứ tự sort_order khác thứ tự id.
  const longText = Array.from({ length: 40 }, (_, i) => `Đoạn ${i + 1}: Laravel là framework PHP.`).join('\n')
  materials = [
    { id: 205, course_id: 2, title: 'Tài liệu đã ngừng trước khi đăng ký', file_type: 'pdf', file_size: 1024, sort_order: 0, retired_at: iso(400), content: 'KHÔNG ĐƯỢC XEM' },
    { id: 204, course_id: 2, title: 'Bài 1 – Tổng quan Laravel', file_type: 'pdf', file_size: 2_500_000, sort_order: 1, retired_at: null, content: longText, truncated: true },
    { id: 201, course_id: 2, title: 'Bài 2 – Routing', file_type: 'docx', file_size: 52_000, sort_order: 2, retired_at: null, content: 'Dòng thứ nhất\nDòng thứ hai\n\n    Dòng thụt lề 4 khoảng trắng\n<b>Không phải HTML</b>' },
    { id: 202, course_id: 2, title: 'Bài 3 – Middleware (bản cũ)', file_type: 'pptx', file_size: 800_000, sort_order: 3, retired_at: iso(100), content: 'Nội dung middleware bản cũ.' },
    { id: 203, course_id: 2, title: 'Bài 4 – Bài tập chưa trích xuất', file_type: 'txt', file_size: 900, sort_order: 4, retired_at: null, content: null },
    { id: 206, course_id: 2, title: 'Bài 5 – Tổng kết', file_type: 'pdf', file_size: 300_000, sort_order: 5, retired_at: null, content: 'Tổng kết khóa học.' },
    { id: 101, course_id: 1, title: 'Học liệu của khóa 1', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung khóa 1' },
    { id: 2001, course_id: 20, title: 'Học liệu khóa đã gỡ công bố', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: null, content: 'Khóa đã gỡ công bố – sinh viên cũ vẫn đọc được.' },
    { id: 701, course_id: 7, title: 'Học liệu ôn tập', file_type: 'txt', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung ôn tập của khóa đã hoàn thành.' },
  ]
  quizzes = [
    { id: 50, course_id: 2, title: 'Quiz chương 1', question_count: 10, is_required: true, sort_order: 2, review_status: 'approved' },
    { id: 51, course_id: 2, title: 'Quiz ôn tập', question_count: 5, is_required: false, sort_order: 1, review_status: 'approved' },
    { id: 52, course_id: 2, title: 'Quiz chờ duyệt', question_count: 8, is_required: false, sort_order: 3, review_status: 'pending' },
  ]
  // P2-3 – mã liên kết course_documents (link_id) theo thứ tự thêm vào khóa học; mốc của enrollment = link_id lớn nhất
  // của khóa học lúc đăng ký (StudentEnrollmentService). Dữ liệu S1–S5 giữ nguyên: mốc bao trùm mọi học liệu sẵn có.
  materials.forEach((m, index) => { m.link_id = index + 1; m.material_type = 'document' })
  for (const e of enrollments) e.progress_scope_link_id = maxLinkId(e.course_id)
  completions = new Map() // `${enrollmentId}:${documentId}` → { completed_at }
  // completion: chế độ mặc định của POST xác nhận; completionQueue: chế độ dùng lần lượt; completionDelayMs: trễ TRƯỚC
  // khi xử lý (normal | network | unreachable | {status, body})
  Object.assign(control, { completion: 'normal', completionQueue: [], completionDelayMs: 0 })
  // S5.4d – đề quiz (questions theo id tăng dần) và bài nộp (submissions + snapshot câu trả lời) trong bộ nhớ.
  //   Đáp án đúng xoay vòng A, B, C, D; câu 1 của quiz 51 có nội dung dạng HTML để kiểm tra hiển thị an toàn.
  const KEYS = ['A', 'B', 'C', 'D']
  const makeQuestions = (quizId, n) => Array.from({ length: n }, (_, i) => ({
    id: quizId * 100 + i + 1,
    content: quizId === 51 && i === 0 ? 'Câu 1: Thẻ <b>WHERE</b> lọc dữ liệu khi nào?' : `Câu hỏi ${i + 1} của quiz ${quizId}?`,
    choices: KEYS.map((key) => ({ key, text: `Phương án ${key} – câu ${i + 1}` })),
    correct: KEYS[i % 4],
    explanation: `Giải thích câu ${i + 1}: đáp án đúng là ${KEYS[i % 4]}.`,
  }))
  quizQuestions = { 50: makeQuestions(50, 10), 51: makeQuestions(51, 5) }
  submissions = []
  nextSubmissionId = 5000
  // quizAttempt: chế độ phản hồi GET đề; submission: chế độ mặc định của POST nộp bài; submissionQueue: danh sách chế
  // độ dùng lần lượt cho từng POST (normal | network | unreachable | store_then_unreachable | {status, body}); submissionDelayMs: trễ
  // TRƯỚC khi xử lý (bài vẫn được lưu sau khi trễ – mô phỏng server nhận bài dù client đã timeout)
  Object.assign(control, { quizAttempt: 'normal', quizAttemptDelayMs: 0, submission: 'normal', submissionQueue: [], submissionDelayMs: 0 })
  // S4 – tài liệu cá nhân (DocumentController::show, DocumentExtractionController, DocumentStatusResolver).
  //   status: not_started | processing | completed | empty | failed; outcome: kết quả khi được yêu cầu trích xuất.
  const doc = (id, title, file_type, extra = {}) => ({ id, user_id: student.id, title, subject: 'Cơ sở dữ liệu', file_type, file_size: 120_000, status: 'not_started', content: null, error: null, truncated: false, outcome: null, created_at: iso(600), pendingContent: 'Chương 1\nKhái niệm cơ sở dữ liệu\n\n    Mô hình quan hệ\n<script>alert(1)</script>', ...extra })
  const longDoc = Array.from({ length: 60 }, (_, i) => `Mục ${i + 1}: Chuẩn hóa dữ liệu và khóa chính.`).join('\n')
  documents = new Map([
    doc(501, 'Giáo trình CSDL chương 1', 'pdf', { created_at: iso(50) }),
    doc(502, 'Bài giảng dài đã trích xuất', 'docx', { created_at: iso(10), status: 'completed', content: longDoc, truncated: true }),
    doc(503, 'Đề cương được mã hóa', 'pdf', { created_at: iso(300), status: 'failed', error: { code: 'pdf_encrypted', message: 'Tệp PDF được bảo vệ bằng mật khẩu hoặc mã hóa nên không thể trích xuất nội dung.' } }),
    doc(504, 'Ảnh chụp bảng biểu', 'pdf', { created_at: iso(20), status: 'empty', content: '' }),
    doc(505, 'Slide đang xử lý', 'pptx', { created_at: iso(200), status: 'processing' }),
    doc(506, 'Tài liệu của sinh viên khác', 'pdf', { created_at: iso(1), user_id: 99, status: 'completed', content: 'BÍ MẬT' }),
    doc(507, 'Tệp bị hỏng', 'docx', { created_at: iso(20), outcome: { status: 422, code: 'file_corrupted', message: 'Không đọc được nội dung tệp. Tệp có thể bị hỏng hoặc không đúng định dạng.' } }),
    doc(508, 'Tài liệu rất lớn', 'pdf', { created_at: iso(100) }),
    doc(509, 'Tệp mất trên máy chủ', 'pdf', { created_at: iso(400), status: 'failed', error: { code: 'file_missing', message: 'Không tìm thấy tệp của tài liệu trên máy chủ.' } }),
    doc(510, 'Tài liệu kiểm thử lỗi', 'txt', { created_at: iso(400) }),
  ].map((d) => [d.id, d]))
  Object.assign(control, { documentDetail: 'normal', extract: 'normal', extractDelayMs: 0, extractHang: false, documentContent: 'normal' })
  // S4 phần 2 – GET /api/documents (Dashboard): chế độ phản hồi + trễ
  Object.assign(control, { documents: 'normal', documentsDelayMs: 0 })
  // P0.3-3C – chứng chỉ (rỗng cho tới khi kịch bản bật certificateFixture); chế độ phản hồi danh sách / chi tiết
  certificates = []
  nextCertificateId = 7100
  Object.assign(control, { certificates: 'normal', certificatesDelayMs: 0, certificateDetail: 'normal', certificateFailById: {} })
  // P0.5c V-4B (S8) – phiên xem video (StudentVideoWatchController/VideoWatchService rút gọn). Hàng đợi chế độ cho từng
  // endpoint (dùng lần lượt): 'normal' | 'network' (cắt kết nối) | 'server' (500) | { status, body, headers };
  // watchBeatDelayMs: trễ trước khi xử lý nhịp báo (để phát hiện request song song – watchStats.maxConcurrent)
  watchSessions = new Map() // token → { token, enrollmentId, docId, status, lastSeq }
  watchProgress = new Map() // `${enrollmentId}:${docId}` → { segments: [[s, e)], lastPos }
  watchLog = []
  watchStats = { inFlight: 0, maxConcurrent: 0 }
  Object.assign(control, { watchOpenQueue: [], watchBeatQueue: [], watchCloseQueue: [], watchBeatDelayMs: 0 })
  // CHATBOT-MVP (S9) – trợ lý AI rút gọn (StudentChatController). Câu trả lời là MOCK cố định, KHÔNG gọi AI.
  // chatSendQueue: chế độ cho từng lần gửi (dùng lần lượt): 'normal' | 'network' | { status, body };
  // chatSendDelayMs: trễ trước khi trả lời (để kiểm tra chặn gửi trùng – chatStats.maxConcurrent)
  chatConversations = [
    // Của sinh viên khác → 404 với sinh viên thử
    { id: 8801, user_id: 99, course_id: 3, title: 'Hội thoại của người khác', started_at: iso(50), updated_at: iso(50), messages: [] },
  ]
  nextChatConversationId = 8900
  nextChatMessageId = 50000
  chatStats = { inFlight: 0, maxConcurrent: 0, sends: 0 }
  Object.assign(control, { chatSendQueue: [], chatSendDelayMs: 0, chatList: 'normal' })
  // LEARNING-ALERTS-3 (S10) – GET /api/student/learning-alerts (StudentLearningAlertController). Mặc định 'empty' ([])
  // để không ảnh hưởng các kịch bản khác mở /dashboard; 'normal' trả learningAlertsFixture() (dữ liệu GIẢ LẬP).
  Object.assign(control, { learningAlerts: 'empty', learningAlertsDelayMs: 0 })
  // ANALYTICS-GOALS-A (S11) – GET /api/student/analytics (StudentAnalyticsService) và CRUD /api/student/learning-goals
  // (StudentLearningGoalController). Số liệu là dữ liệu GIẢ LẬP. analytics: 'normal' | 'empty' (sinh viên mới) | override.
  // goals: mục tiêu của sinh viên thử + một mục tiêu của người khác (→ 404). goalWriteQueue: chế độ cho từng lần ghi.
  goals = [
    { id: 7001, user_id: 99, goal: 'Mục tiêu của người khác', start_date: vnDate(-10), end_date: vnDate(10), status: 'in_progress' },
    { id: 7002, user_id: student.id, goal: 'Hoàn thành khóa Cơ sở dữ liệu', start_date: vnDate(-20), end_date: vnDate(-2), status: 'in_progress' },
    { id: 7003, user_id: student.id, goal: 'Đạt điểm quiz từ 80 trở lên', start_date: vnDate(-5), end_date: vnDate(10), status: 'in_progress' },
    { id: 7004, user_id: student.id, goal: 'Đọc xong tài liệu chương 1', start_date: vnDate(-30), end_date: vnDate(-15), status: 'done' },
  ]
  nextGoalId = 7100
  Object.assign(control, { analytics: 'normal', analyticsDelayMs: 0, goalsList: 'normal', goalsDelayMs: 0, goalWriteQueue: [], goalWriteDelayMs: 0 })
  // ROADMAP-B (S12) – /api/student/study-plans (StudentStudyPlanController). Lộ trình là dữ liệu GIẢ LẬP, KHÔNG gọi AI:
  // POST trả lộ trình mẫu dựng từ input (simulatedPlan). Một lộ trình của người khác (→ 404) và một lộ trình của sinh
  // viên thử tạo 15 ngày trước (đang ở tuần 3). planGenerateQueue: chế độ cho từng lần tạo; remainingGenerations: lượt còn.
  studyPlans = [
    seedPlan(8001, 99, 'Lộ trình của người khác', iso(60)),
    seedPlan(8002, student.id, 'Lập trình web cơ bản', iso(15 * 1440)),
  ]
  nextStudyPlanId = 8100
  Object.assign(control, { studyPlansList: 'normal', studyPlansDelayMs: 0, studyPlanDetail: 'normal', planGenerateQueue: [], planGenerateDelayMs: 0, planTaskQueue: [], remainingGenerations: 10, maxPlans: 20 })
  // QUIZ-CÁ-NHÂN (S13) – /api/student/personal-quizzes (StudentPersonalQuizController). Đề là dữ liệu GIẢ LẬP, KHÔNG gọi
  // AI: POST dựng đề mẫu (simulatedPersonalQuiz). Bài làm lưu chung mảng `submissions` với course_id null, attempt_type
  // practice (như enrollment_id NULL ở backend) nên mã lượt nộp là duy nhất theo người dùng trên cả hai loại quiz.
  //   Nguồn: 1 tài liệu cá nhân + 1 học liệu của khóa học 2 (đã ghi danh). Quiz 9001 của người khác (→ 404); 9002 của
  //   sinh viên thử (nguồn còn); 9003 của sinh viên thử có tài liệu nguồn đã bị xóa (available false).
  personalSources = [
    { document_id: 4101, title: 'Ghi chú SQL của tôi', kind: 'personal', course: null },
    { document_id: 4201, title: 'Chương 1 – Mô hình quan hệ', kind: 'course', course: { id: 2, title: courses.get(2).title } },
  ]
  personalQuizzes = [
    simulatedPersonalQuiz(9001, 99, { document_id: 4101, title: 'Quiz của người khác', question_count: 5 }, iso(30)),
    simulatedPersonalQuiz(9002, student.id, { document_id: 4101, title: 'Ôn tập: Ghi chú SQL của tôi', question_count: 5 }, iso(240)),
    simulatedPersonalQuiz(9003, student.id, { document_id: 4999, title: 'Quiz từ tài liệu đã xóa', question_count: 6, source_title: 'Tài liệu cũ', available: false }, iso(3000)),
  ]
  nextPersonalQuizId = 9100
  Object.assign(control, { personalQuizList: 'normal', personalQuizListDelayMs: 0, personalQuizSources: 'normal', personalQuizDetail: 'normal', personalQuizGenerateQueue: [], personalQuizGenerateDelayMs: 0, personalQuizRemaining: 10, maxPersonalQuizzes: 30, personalSubmitQueue: [], personalHistory: 'normal' })
  log = []
}

/**
 * Cảnh báo GIẢ LẬP theo hợp đồng LearningAlertService::forStudent (đã sắp xếp mức độ → loại như backend). Hai mục cuối
 * cố ý có action không hợp lệ (khác khóa học / loại lạ) và thông điệp chứa HTML để kiểm tra giao diện không tạo liên
 * kết sai và không render HTML.
 */
function learningAlertsFixture() {
  const course = (id) => ({ id, title: courses.get(id).title })
  return [
    { type: 'repeated_fail', severity: 'high', course: course(2), message: 'Hai lần làm gần nhất của quiz bắt buộc "Quiz chương 1" đều dưới mức điểm tối thiểu 70.5 của khóa học. Hãy ôn lại học liệu trước khi làm lại.', data: { min_final_score: '70.5', attempts_considered: 2, quizzes: [{ id: 301, title: 'Quiz chương 1', recent_scores: ['40.00', '55.00'] }] }, action: { type: 'open_quiz', course_id: 2, quiz_id: 301 } },
    { type: 'low_score', severity: 'high', course: course(2), message: 'Điểm tổng kết hiện tại của bạn là 47.50, thấp hơn mức tối thiểu 70.5 để hoàn thành khóa học.', data: { final_score: '47.50', min_final_score: '70.5' }, action: { type: 'open_course', course_id: 2 } },
    { type: 'required_quiz_missing', severity: 'medium', course: course(20), message: 'Bạn chưa làm quiz bắt buộc "Quiz tổng hợp". Cần có kết quả của mọi quiz bắt buộc để hoàn thành khóa học.', data: { quizzes: [{ id: 302, title: 'Quiz tổng hợp' }] }, action: { type: 'open_quiz', course_id: 20, quiz_id: 302 } },
    { type: 'materials_incomplete', severity: 'medium', course: course(2), message: 'Bạn đã hoàn thành 1/4 học liệu (25%); khóa học yêu cầu tối thiểu 80%.', data: { completed_count: 1, total_count: 4, percent: 25, required_percent: 80 }, action: { type: 'open_course', course_id: 2 } },
    { type: 'materials_incomplete', severity: 'medium', course: course(20), message: '<img src=x onerror="window.__xss=1"><b>Học liệu</b> chưa đủ.', data: {}, action: { type: 'open_course', course_id: 2 } },
    { type: 'low_score', severity: 'high', course: course(20), message: 'Hành động không hỗ trợ.', data: {}, action: { type: 'open_url', course_id: 20, url: 'https://evil.example' } },
  ]
}
/** Quiz cá nhân GIẢ LẬP (không gọi AI): đáp án đúng xoay vòng A–D; câu 1 có HTML để kiểm tra hiển thị an toàn */
function simulatedPersonalQuiz(id, userId, input, createdAt) {
  const KEYS = ['A', 'B', 'C', 'D']
  const source = personalSources.find((s) => s.document_id === input.document_id)
  return {
    id, user_id: userId, deleted: false, created_at: createdAt,
    title: input.title ?? `Ôn tập: ${source?.title ?? 'Tài liệu'}`,
    document_id: input.document_id,
    source_title: input.source_title ?? source?.title ?? null,
    available: input.available ?? true,
    questions: Array.from({ length: input.question_count }, (_, i) => ({
      id: id * 100 + i + 1,
      content: i === 0 ? 'Câu 1: Mệnh đề <b>WHERE</b> dùng để làm gì?' : `Câu hỏi ${i + 1} (giả lập) của quiz ${id}?`,
      choices: KEYS.map((key) => ({ key, text: `Phương án ${key} – câu ${i + 1}` })),
      correct: KEYS[i % 4],
      explanation: `Giải thích câu ${i + 1}: đáp án đúng là ${KEYS[i % 4]}.`,
    })),
  }
}
/** Ngày theo giờ Việt Nam (YYYY-MM-DD), lệch offset ngày so với hôm nay – như LocalCalendar của backend */
function vnDate(offset = 0) {
  return new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit' })
    .format(new Date(Date.now() + offset * 86400000))
}
const dayDiff = (from, to) => Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86400000)

/** LearningGoalResource */
function goalResource(g) {
  const inProgress = g.status === 'in_progress'
  const left = dayDiff(vnDate(0), g.end_date)
  return { id: g.id, goal: g.goal, start_date: g.start_date, end_date: g.end_date, status: g.status, is_overdue: inProgress && left < 0, days_left: inProgress ? left : null, created_at: iso(100), updated_at: iso(10) }
}

/** Kiểm tra như StoreLearningGoalRequest / UpdateLearningGoalRequest (+ so với giá trị hiện có khi sửa) */
function goalErrors(body, existing) {
  const errors = {}
  const has = (k) => Object.prototype.hasOwnProperty.call(body, k)
  const date = (v) => typeof v === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(v)
  if (!existing || has('goal')) {
    const text = typeof body.goal === 'string' ? body.goal.trim() : ''
    if (!text) errors.goal = ['Vui lòng nhập nội dung mục tiêu.']
    else if (text.length < 3) errors.goal = ['Nội dung mục tiêu cần ít nhất 3 ký tự.']
    else if (text.length > 255) errors.goal = ['Nội dung mục tiêu tối đa 255 ký tự.']
  }
  if ((!existing || has('start_date')) && !date(body.start_date)) errors.start_date = ['Ngày bắt đầu không hợp lệ.']
  if ((!existing || has('end_date')) && !date(body.end_date)) errors.end_date = ['Ngày kết thúc không hợp lệ.']
  if (has('status') && !['in_progress', 'done', 'cancelled'].includes(body.status)) errors.status = ['Trạng thái mục tiêu không hợp lệ.']
  if (!errors.start_date && !errors.end_date) {
    const start = body.start_date ?? existing?.start_date
    const end = body.end_date ?? existing?.end_date
    if (end < start) errors.end_date = ['Ngày kết thúc phải từ ngày bắt đầu trở đi.']
  }
  return errors
}

/** Lộ trình mẫu (GIẢ LẬP) – 2 giai đoạn, 1 nhiệm vụ đã xong */
function seedPlan(id, userId, subject, createdAt) {
  return {
    id, user_id: userId, subject, level: 'intermediate', duration_weeks: 4, created_at: createdAt,
    inputs: { course_id: 2, course_title: courses.get(2).title, hours_per_week: 5, focus: null },
    basis: { mode: 'course', course_title: courses.get(2).title, material_percent: 25, materials_completed: 1, materials_total: 4, quizzes: [{ title: 'Quiz ôn tập', best_score: null, attempts: 0 }, { title: 'Quiz chương 1', best_score: 55, attempts: 2 }], weak_question_count: 3 },
    overview: 'Lộ trình mẫu giả lập: củng cố routing trước, sau đó ôn tập và làm lại quiz chương 1.',
    stages: [
      { id: 's1', title: 'Nền tảng routing', week_start: 1, week_end: 2, objective: 'Hiểu cách khai báo route.', tasks: [
        { id: 's1t1', title: 'Đọc Bài 2 – Routing', description: 'Đọc và ghi chú các loại route.', type: 'study', minutes: 90, ref: { kind: 'material', id: 201, course_id: 2, title: 'Bài 2 – Routing' }, done: true, done_at: iso(10 * 1440) },
        { id: 's1t2', title: 'Bài tập route có tham số', description: '', type: 'practice', minutes: 60, ref: null, done: false, done_at: null },
      ] },
      { id: 's2', title: 'Ôn tập và kiểm tra', week_start: 3, week_end: 4, objective: 'Làm lại quiz chương 1 đạt từ 70.', tasks: [
        { id: 's2t1', title: 'Làm lại Quiz chương 1', description: 'Tập trung các câu đã sai.', type: 'quiz', minutes: 30, ref: { kind: 'quiz', id: 50, course_id: 2, title: 'Quiz chương 1' }, done: false, done_at: null },
        { id: 's2t2', title: 'Ôn tập <b>middleware</b>', description: '<img src=x onerror="window.__xss=1">', type: 'review', minutes: 45, ref: null, done: false, done_at: null },
      ] },
    ],
    tips: ['Học đều mỗi ngày 45 phút.', 'Ghi lại lỗi sai sau mỗi lần làm quiz.'],
    model: 'mock-simulated',
  }
}

/** StudyPlanResource (summary = true → không có stages/tips/basis) */
function planResource(p, summary = false) {
  let done = 0, total = 0
  for (const st of p.stages) for (const t of st.tasks) { total++; if (t.done) done++ }
  const base = { id: p.id, subject: p.subject, level: p.level, duration_weeks: p.duration_weeks, hours_per_week: p.inputs.hours_per_week, focus: p.inputs.focus, course: p.inputs.course_id ? { id: p.inputs.course_id, title: p.inputs.course_title } : null, overview: p.overview, progress: { done, total, percent: total ? Math.floor(done * 100 / total) : 0 }, created_at: p.created_at, updated_at: p.updated_at ?? p.created_at }
  return summary ? base : { ...base, basis: p.basis, stages: p.stages, tips: p.tips, model: p.model, generated_at: p.created_at }
}

/** Kiểm tra như StoreStudyPlanRequest (+ khóa học đã ghi danh như StudyPlanService) */
function planErrors(body) {
  const errors = {}
  const subject = typeof body.subject === 'string' ? body.subject.trim() : ''
  if (subject.length < 2) errors.subject = [subject ? 'Môn học cần ít nhất 2 ký tự.' : 'Vui lòng nhập môn học hoặc chủ đề.']
  else if (subject.length > 150) errors.subject = ['Môn học tối đa 150 ký tự.']
  if (!['beginner', 'intermediate', 'advanced'].includes(body.level)) errors.level = ['Trình độ không hợp lệ.']
  if (!Number.isInteger(body.duration_weeks) || body.duration_weeks < 1 || body.duration_weeks > 16) errors.duration_weeks = ['Thời lượng từ 1 đến 16 tuần.']
  if (!Number.isInteger(body.hours_per_week) || body.hours_per_week < 1 || body.hours_per_week > 40) errors.hours_per_week = ['Tối đa 40 giờ mỗi tuần.']
  if (body.focus != null && (typeof body.focus !== 'string' || body.focus.length > 500)) errors.focus = ['Ghi chú tối đa 500 ký tự.']
  if (body.course_id != null && !errors.course_id && !own(body.course_id)) errors.course_id = ['Bạn chỉ có thể tạo lộ trình cho khóa học đã ghi danh.']
  return errors
}

/** Đầu ra "AI" GIẢ LẬP dựng từ input – chia đều tuần cho 2 giai đoạn, gắn học liệu/quiz thật của khóa học nếu có */
function simulatedPlan(body) {
  const weeks = body.duration_weeks
  const half = Math.max(1, Math.ceil(weeks / 2))
  const course = body.course_id ? courses.get(body.course_id) : null
  const mats = course ? materials.filter((m) => m.course_id === course.id && m.retired_at === null) : []
  const quiz = course ? quizzes.find((q) => q.course_id === course.id && q.review_status === 'approved') : null
  const ref = (m) => (m ? { kind: 'material', id: m.id, course_id: m.course_id, title: m.title } : null)
  return {
    id: nextStudyPlanId++, user_id: student.id, subject: body.subject.trim(), level: body.level, duration_weeks: weeks, created_at: new Date().toISOString(),
    inputs: { course_id: course?.id ?? null, course_title: course?.title ?? null, hours_per_week: body.hours_per_week, focus: body.focus?.trim() || null },
    basis: course ? { mode: 'course', course_title: course.title, material_percent: 0, materials_completed: 0, materials_total: mats.length, quizzes: quiz ? [{ title: quiz.title, best_score: null, attempts: 0 }] : [], weak_question_count: 0 } : { mode: 'subject', courses_considered: enrollments.filter((e) => e.user_id === student.id).length },
    overview: `Lộ trình ${weeks} tuần (GIẢ LẬP) cho ${body.subject.trim()}.`,
    stages: [
      { id: 's1', title: 'Nắm nền tảng', week_start: 1, week_end: half, objective: 'Học các khái niệm chính.', tasks: [
        { id: 's1t1', title: mats[0] ? `Học ${mats[0].title}` : 'Đọc giáo trình chương 1', description: 'Đọc và tóm tắt ý chính.', type: 'study', minutes: 60, ref: ref(mats[0]), done: false, done_at: null },
        { id: 's1t2', title: 'Bài tập bổ sung', description: 'Luyện các dạng bài cơ bản.', type: 'practice', minutes: 45, ref: null, done: false, done_at: null },
      ] },
      { id: 's2', title: 'Ôn tập và kiểm tra', week_start: Math.min(weeks, half + 1), week_end: weeks, objective: 'Củng cố và tự đánh giá.', tasks: [
        { id: 's2t1', title: quiz ? `Làm ${quiz.title}` : 'Tự kiểm tra', description: '', type: 'quiz', minutes: 30, ref: quiz ? { kind: 'quiz', id: quiz.id, course_id: quiz.course_id, title: quiz.title } : null, done: false, done_at: null },
      ] },
    ],
    tips: ['Học đều mỗi ngày.'],
    model: 'mock-simulated',
  }
}

/** Thống kê GIẢ LẬP theo hợp đồng StudentAnalyticsService::forStudent; khối goals tính từ kho mục tiêu của mock */
function analyticsFixture(empty) {
  const mine = goals.filter((g) => g.user_id === student.id)
  const goalCounts = {
    in_progress: mine.filter((g) => g.status === 'in_progress').length,
    done: mine.filter((g) => g.status === 'done').length,
    cancelled: mine.filter((g) => g.status === 'cancelled').length,
    overdue: mine.filter((g) => goalResource(g).is_overdue).length,
  }
  const activity = Array.from({ length: 7 }, (_, i) => ({ date: vnDate(i - 6), quiz_attempts: 0, materials_completed: 0, study_seconds: 0 }))
  if (empty) {
    return { courses: { enrolled: 0, in_progress: 0, completed: 0 }, materials: { completed: 0, total: 0 }, quizzes: { attempts: 0, official_attempts: 0, practice_attempts: 0, average_score: null, best_score: null }, certificates: { issued: 0 }, study_time: { quiz_seconds: 0, video_seconds: 0, total_seconds: 0 }, score_history: [], activity, course_progress: [], goals: goalCounts, generated_at: iso(0) }
  }
  const seconds = [0, 1800, 0, 2700, 600, 0, 4200]
  const quizCounts = [0, 1, 0, 2, 1, 0, 1]
  activity.forEach((d, i) => Object.assign(d, { study_seconds: seconds[i], quiz_attempts: quizCounts[i], materials_completed: i === 6 ? 2 : i === 3 ? 1 : 0 }))
  const scores = [[40, 'official'], [55, 'official'], [72.5, 'official'], [90, 'official'], [100, 'practice']]
  const score_history = scores.map(([score, attempt_type], i) => ({ id: 900 + i, submitted_at: iso((scores.length - i) * 1440), score, attempt_type, quiz: { id: 301, title: 'Quiz chương 1' }, course: { id: 2, title: courses.get(2).title } }))
  return {
    courses: { enrolled: 3, in_progress: 2, completed: 1 },
    materials: { completed: 7, total: 10 },
    quizzes: { attempts: 5, official_attempts: 4, practice_attempts: 1, average_score: 64.38, best_score: 90 },
    certificates: { issued: 1 },
    study_time: { quiz_seconds: 1500, video_seconds: 8100, total_seconds: 9600 },
    score_history,
    activity,
    course_progress: [
      { course: { id: 2, title: courses.get(2).title }, status: 'in_progress', material_percent: 50, materials_completed: 2, materials_total: 4, best_score: 90, official_attempts: 4, enrolled_at: iso(9000), completed_at: null },
      { course: { id: 5, title: courses.get(5).title }, status: 'completed', material_percent: 100, materials_completed: 3, materials_total: 3, best_score: null, official_attempts: 0, enrolled_at: iso(20000), completed_at: iso(5000) },
      { course: { id: 7, title: courses.get(7).title }, status: 'in_progress', material_percent: null, materials_completed: 0, materials_total: 0, best_score: null, official_attempts: 0, enrolled_at: iso(100), completed_at: null },
    ],
    goals: goalCounts,
    generated_at: iso(0),
  }
}
function maxLinkId(courseId) {
  return materials.filter((m) => m.course_id === courseId).reduce((max, m) => Math.max(max, m.link_id ?? 0), 0)
}

/**
 * Fixture S6 (P2-3) – chỉ tạo khi kịch bản yêu cầu (không ảnh hưởng S1–S5):
 *   khóa 8, enrollment 950 (đăng ký iso(1000)), mốc = link 23:
 *     801 (link 20) đang dùng · 802 (21) đang dùng · 803 (22) VIDEO · 804 (23) ngừng sử dụng SAU khi đăng ký
 *     805 (30) thêm SAU khi đăng ký (ngoài mốc)
 *   khóa 9, enrollment 951: học liệu duy nhất ngừng sử dụng TRƯỚC khi đăng ký → không có học liệu tính tiến độ (percent null)
 */
function seedProgressFixture() {
  const enrolledAt = iso(1000)
  materials.push(
    { id: 801, link_id: 20, course_id: 8, title: 'P1 – Giới thiệu', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung P1.', material_type: 'document' },
    { id: 802, link_id: 21, course_id: 8, title: 'P2 – Bài học chính', file_type: 'docx', file_size: 2000, sort_order: 2, retired_at: null, content: 'Nội dung P2.', material_type: 'document' },
    { id: 803, link_id: 22, course_id: 8, title: 'P3 – Video bài giảng', file_type: 'mp4', file_size: 9000, sort_order: 3, retired_at: null, content: null, material_type: 'video' },
    { id: 804, link_id: 23, course_id: 8, title: 'P4 – Bản cũ (đã ngừng sử dụng)', file_type: 'pdf', file_size: 1000, sort_order: 4, retired_at: iso(10), content: 'Nội dung P4.', material_type: 'document' },
    { id: 805, link_id: 30, course_id: 8, title: 'P5 – Bổ sung sau khi đăng ký', file_type: 'txt', file_size: 500, sort_order: 5, retired_at: null, content: 'Nội dung P5.', material_type: 'document' },
    { id: 901, link_id: 40, course_id: 9, title: 'Học liệu đã ngừng trước khi đăng ký', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: iso(2000), content: 'KHÔNG ĐƯỢC XEM', material_type: 'document' },
  )
  enrollments.push(
    { id: 950, user_id: student.id, course_id: 8, status: 'in_progress', enrolled_at: enrolledAt, completed_at: null, progress_scope_link_id: 23 },
    { id: 951, user_id: student.id, course_id: 9, status: 'in_progress', enrolled_at: enrolledAt, completed_at: null, progress_scope_link_id: 40 },
  )
}

/**
 * Fixture S7 (P0.3-3C) – chỉ tạo khi kịch bản yêu cầu (không ảnh hưởng S1–S6):
 *   khóa 10, enrollment 960 completed + chứng chỉ 7001 issued (tên khóa học snapshot khác tên hiện tại)
 *   khóa 11, enrollment 961 completed + chứng chỉ 7002 revoked
 *   khóa 3,  enrollment 903 của sinh viên khác + chứng chỉ 7003 (sinh viên thử mở → 404)
 *   khóa 12, enrollment 962 in_progress: học liệu 1201 đã hoàn thành, quiz bắt buộc 60 chưa làm → nộp đạt ≥ 70 thì cấp
 *   khóa 13, enrollment 963 in_progress: quiz bắt buộc 61 đã đạt 90, học liệu 1301 chưa xác nhận → xác nhận thì cấp
 *   khóa 14, enrollment 964 in_progress: học liệu 100% nhưng thiếu quiz bắt buộc → KHÔNG hoàn thành (không suy từ 100%)
 */
function seedCertificateFixture() {
  const enrolledAt = iso(3000)
  for (const [courseId, title] of [[12, 'Khóa học sắp hoàn thành bằng quiz'], [13, 'Khóa học sắp hoàn thành bằng học liệu'], [14, 'Khóa học đủ học liệu, thiếu quiz']]) {
    courses.get(courseId).title = title
    courses.get(courseId).autoIssue = true
  }
  materials.push(
    { id: 1001, link_id: 50, course_id: 10, title: 'Học liệu khóa đã hoàn thành', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: null, content: 'Ôn tập.', material_type: 'document' },
    { id: 1201, link_id: 51, course_id: 12, title: 'Học liệu Q1', file_type: 'pdf', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung Q1.', material_type: 'document' },
    { id: 1301, link_id: 52, course_id: 13, title: 'Học liệu M1', file_type: 'txt', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung M1.', material_type: 'document' },
    { id: 1401, link_id: 53, course_id: 14, title: 'Học liệu duy nhất', file_type: 'txt', file_size: 1000, sort_order: 1, retired_at: null, content: 'Nội dung.', material_type: 'document' },
  )
  const enrollment = (id, courseId, status) => ({ id, user_id: student.id, course_id: courseId, status, enrolled_at: enrolledAt, completed_at: status === 'completed' ? iso(500) : null, progress_scope_link_id: maxLinkId(courseId) })
  enrollments.push(enrollment(960, 10, 'completed'), enrollment(961, 11, 'completed'), enrollment(962, 12, 'in_progress'), enrollment(963, 13, 'in_progress'), enrollment(964, 14, 'in_progress'))
  completions.set('962:1201', { completed_at: iso(60) })
  completions.set('964:1401', { completed_at: iso(60) })
  quizzes.push(
    { id: 60, course_id: 12, title: 'Quiz cuối khóa', question_count: 5, is_required: true, sort_order: 1, review_status: 'approved' },
    { id: 61, course_id: 13, title: 'Quiz đã đạt', question_count: 5, is_required: true, sort_order: 1, review_status: 'approved' },
    { id: 62, course_id: 14, title: 'Quiz chưa làm', question_count: 5, is_required: true, sort_order: 1, review_status: 'approved' },
  )
  const KEYS = ['A', 'B', 'C', 'D']
  for (const quizId of [60, 61, 62]) {
    quizQuestions[quizId] = Array.from({ length: 5 }, (_, i) => ({ id: quizId * 100 + i + 1, content: `Câu ${i + 1} của quiz ${quizId}?`, choices: KEYS.map((key) => ({ key, text: `Phương án ${key}` })), correct: KEYS[i % 4], explanation: `Đáp án đúng là ${KEYS[i % 4]}.` }))
  }
  submissions.push({ id: nextSubmissionId++, user_id: student.id, course_id: 13, quiz_id: 61, token: '00000000-0000-4000-8000-000000000061', attempt_type: 'official', score: '90.00', correct_count: 4, question_count: 5, time_spent_seconds: 60, submitted_at: iso(30), answers: [] })
  const certificate = (id, userId, enrollmentId, courseId, status, extra = {}) => ({ id, user_id: userId, enrollment_id: enrollmentId, course_id: courseId, certificate_code: `EDUAI-2026-${String(id).padStart(8, 'C')}`, status, course_title: `Khóa học mẫu ${courseId} (tên lúc cấp)`, student_name: student.full_name, final_score: '86.67', learning_material_percent: 100, issued_at: iso(500), revoked_at: status === 'revoked' ? iso(100) : null, ...extra })
  certificates.push(
    certificate(7001, student.id, 960, 10, 'issued', { certificate_code: 'EDUAI-2026-AB12CD34' }),
    certificate(7002, student.id, 961, 11, 'revoked'),
    certificate(7003, 99, 903, 3, 'issued', { student_name: 'Sinh viên khác' }),
  )
}

/**
 * Fixture S8 (P0.5c V-4B) – chỉ tạo khi kịch bản yêu cầu (không ảnh hưởng S1–S7):
 *   khóa 15 (ngưỡng video 80%, autoIssue), enrollment 970 in_progress, mốc = link 71:
 *     1501 (link 70) VIDEO 120 giây – điều kiện cuối cùng để được cấp chứng chỉ
 *     1502 (link 71) tài liệu đã xác nhận hoàn thành
 *     1503 (link 80) VIDEO thêm sau khi đăng ký (ngoài mốc) – kịch bản lỗi player 101/150
 *   quiz bắt buộc 70 đã có bài official 90 điểm.
 */
function seedVideoFixture() {
  const course = courses.get(15)
  course.title = 'Khóa học có video'
  course.autoIssue = true
  course.requirement = { ...course.requirement, video_watch_threshold_percent: 80 }
  materials.push(
    { id: 1501, link_id: 70, course_id: 15, title: 'V1 – Video bài giảng', file_type: null, file_size: null, sort_order: 1, retired_at: null, content: null, material_type: 'video', video_id: 'dQw4w9WgXcQ', duration_seconds: 120 },
    { id: 1502, link_id: 71, course_id: 15, title: 'V2 – Tài liệu đọc thêm', file_type: 'pdf', file_size: 1000, sort_order: 2, retired_at: null, content: 'Nội dung V2.', material_type: 'document' },
    { id: 1503, link_id: 80, course_id: 15, title: 'V3 – Video không cho nhúng', file_type: null, file_size: null, sort_order: 3, retired_at: null, content: null, material_type: 'video', video_id: 'NoEmbed_v01', duration_seconds: 60 },
  )
  enrollments.push({ id: 970, user_id: student.id, course_id: 15, status: 'in_progress', enrolled_at: iso(2000), completed_at: null, progress_scope_link_id: 71 })
  completions.set('970:1502', { completed_at: iso(100) })
  quizzes.push({ id: 70, course_id: 15, title: 'Quiz video', question_count: 5, is_required: true, sort_order: 1, review_status: 'approved' })
  submissions.push({ id: nextSubmissionId++, user_id: student.id, course_id: 15, quiz_id: 70, token: '00000000-0000-4000-8000-000000000070', attempt_type: 'official', score: '90.00', correct_count: 5, question_count: 5, time_spent_seconds: 60, submitted_at: iso(50), answers: [] })
}

/** Gộp đoạn giây nguyên [s, e) (VideoSegments::merge rút gọn) */
function mergeSegments(list) {
  const sorted = list.filter(([s, e]) => e > s).sort((a, b) => a[0] - b[0])
  const out = []
  for (const [s, e] of sorted) {
    if (out.length && s <= out[out.length - 1][1]) out[out.length - 1][1] = Math.max(out[out.length - 1][1], e)
    else out.push([s, e])
  }
  return out
}
const totalOf = (segments) => segments.reduce((sum, [s, e]) => sum + e - s, 0)
const watchStateOf = (e, m) => watchProgress.get(`${e.id}:${m.id}`) ?? { segments: [], lastPos: null }
/** Khối progress của API theo dõi / video_progress của API học liệu */
function watchNumbers(e, m) {
  const state = watchStateOf(e, m)
  const watched = totalOf(state.segments)
  return { watched_seconds: watched, progress_percent: Math.min(100, Math.floor((watched * 100) / m.duration_seconds)), threshold_percent: courses.get(m.course_id).requirement?.video_watch_threshold_percent ?? null, resume_position_seconds: state.lastPos }
}
const watchProgressResource = (e, m) => ({ ...watchNumbers(e, m), is_completed: completionOf(e, m) !== null, counts_toward_progress: m.link_id <= e.progress_scope_link_id })
/**
 * Ghi một đoạn (đã kiểm tra) – credit = phần mới của [floor(from), floor(to)) kẹp theo thời lượng (mock không áp hạn
 * mức thời gian). Đạt ngưỡng lần đầu → hoàn thành + xét cấp chứng chỉ.
 */
function applyWatch(e, m, from, to) {
  const key = `${e.id}:${m.id}`
  const state = watchStateOf(e, m)
  if (from === null) return { result: 'keepalive', credited: 0, completedNow: false }
  if (to < from) return { result: 'rejected', credited: 0, completedNow: false }
  const s = Math.floor(Math.min(from, m.duration_seconds))
  const end = Math.floor(Math.min(to, m.duration_seconds))
  const before = totalOf(state.segments)
  const segments = mergeSegments([...state.segments.map((x) => [...x]), [s, end]])
  const credited = totalOf(segments) - before
  watchProgress.set(key, { segments, lastPos: end })
  let completedNow = false
  const percent = watchNumbers(e, m).progress_percent
  const threshold = courses.get(m.course_id).requirement?.video_watch_threshold_percent
  if (!completionOf(e, m) && threshold && percent >= threshold) {
    completions.set(key, { completed_at: new Date().toISOString() })
    completedNow = true
    maybeIssue(e)
  }
  return { result: 'accepted', credited, completedNow }
}

const certificateOf = (e) => certificates.find((c) => c.enrollment_id === e.id) ?? null
/** StudentCertificateResource::summary */
const certificateSummary = (c) => c && { id: c.id, status: c.status, issued_at: c.issued_at, revoked_at: c.revoked_at }
/** StudentCertificateResource – chứng chỉ revoked không có nội dung in được */
const certificateResource = (c) => ({ id: c.id, course_id: c.course_id, certificate_code: c.certificate_code, status: c.status, course_title: c.course_title, student_name: c.status === 'issued' ? c.student_name : null, final_score: c.status === 'issued' ? c.final_score : null, learning_material_percent: c.status === 'issued' ? c.learning_material_percent : null, issued_at: c.issued_at, revoked_at: c.revoked_at })
/**
 * CertificateIssuer (rút gọn, chỉ khóa học autoIssue của fixture S7): in_progress, chưa có chứng chỉ, học liệu 100% và
 * mọi quiz bắt buộc có bài official ≥ 70 → tạo chứng chỉ + enrollment completed.
 */
function maybeIssue(e) {
  const course = courses.get(e.course_id)
  if (!course?.autoIssue || e.status !== 'in_progress' || certificateOf(e)) return
  const required = quizzes.filter((q) => q.course_id === e.course_id && q.is_required && q.review_status === 'approved')
  const best = (quizId) => Math.max(-1, ...submissions.filter((s) => s.user_id === e.user_id && s.course_id === e.course_id && s.quiz_id === quizId && s.attempt_type === 'official').map((s) => Number(s.score)))
  const scores = required.map((q) => best(q.id))
  if (progressOf(e).percent !== 100 || required.length === 0 || scores.some((s) => s < 0)) return
  const finalScore = scores.reduce((a, b) => a + b, 0) / scores.length
  if (finalScore < 70) return
  const now = new Date().toISOString()
  const id = nextCertificateId++
  certificates.push({ id, user_id: e.user_id, enrollment_id: e.id, course_id: e.course_id, certificate_code: `EDUAI-2026-NEW${String(id).padStart(5, '0')}`, status: 'issued', course_title: course.title, student_name: student.full_name, final_score: finalScore.toFixed(2), learning_material_percent: 100, issued_at: now, revoked_at: null })
  e.status = 'completed'
  e.completed_at = now
}

/** CourseDocumentPolicy::view cho enrollment e (retired_at IS NULL OR enrolled_at < retired_at) */
const canSeeFor = (e, m) => m.course_id === e.course_id && (m.retired_at === null || e.enrolled_at < m.retired_at)
const completionOf = (e, m) => completions.get(`${e.id}:${m.id}`) ?? null
/** C1: liên kết thuộc mẫu số khi trong mốc VÀ (đang dùng HOẶC đã hoàn thành) – chỉ xét liên kết e được xem */
const countsFor = (e, m) => m.link_id <= e.progress_scope_link_id && (m.retired_at === null || completionOf(e, m) !== null)
/** EnrollmentProgressCalculator */
function progressOf(e) {
  const scoped = materials.filter((m) => canSeeFor(e, m) && countsFor(e, m))
  const total = scoped.length
  const done = scoped.filter((m) => completionOf(e, m) !== null).length
  return { completed_count: done, total_count: total, percent: total === 0 ? null : Math.floor((done * 100) / total) }
}

reset()

function send(res, status, body, cookies = [], headers = {}) {
  res.writeHead(status, {
    'Access-Control-Allow-Origin': ORIGIN,
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, Accept, X-XSRF-TOKEN, X-Requested-With',
    'Access-Control-Allow-Methods': 'GET, POST, PATCH, DELETE, OPTIONS',
    'Access-Control-Expose-Headers': 'Retry-After',
    ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    ...(cookies.length ? { 'Set-Cookie': cookies } : {}),
    ...headers,
  })
  res.end(body !== undefined ? JSON.stringify(body) : undefined)
}
const cookiesOf = (h = '') => Object.fromEntries(h.split(';').filter(Boolean).map((c) => { const i = c.indexOf('='); return [c.slice(0, i).trim(), decodeURIComponent(c.slice(i + 1))] }))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const own = (courseId) => enrollments.find((e) => e.user_id === student.id && e.course_id === courseId) ?? null
const requirementResource = (r) => r && { min_final_score: r.min_final_score, required_learning_material_percent: r.required_learning_material_percent, video_watch_threshold_percent: r.video_watch_threshold_percent, updated_at: r.updated_at }
const enrollmentResource = (e, withCourse = false) => ({ id: e.id, course_id: e.course_id, status: e.status, enrolled_at: e.enrolled_at, completed_at: e.completed_at, ...(withCourse ? { course: courseResource(courses.get(e.course_id), false) } : {}), progress: progressOf(e), certificate: certificateSummary(certificateOf(e)) })
function courseResource(c, withEnrollment = true) {
  const r = { id: c.id, title: c.title, description: c.description, subject: c.subject, level: c.level, is_published: c.published, published_at: c.published_at, completion_requirement: requirementResource(c.requirement) }
  if (withEnrollment) { const e = own(c.id); r.enrollment = e ? enrollmentResource(e) : null }
  return r
}
/** Quy tắc CoursePolicy::view cho sinh viên */
const visible = (c) => c && !c.deleted && (c.published || own(c.id) !== null)
const NOT_FOUND = { message: 'Không tìm thấy khóa học.' }

/** Ghi đè phản hồi theo kịch bản: 'network' cắt kết nối; { status, body } trả nguyên văn */
function override(res, mode) {
  if (!mode || mode === 'normal') return false
  if (mode === 'network') { res.socket.destroy(); return true }
  if (mode === 'empty') return false
  if (mode === 'invalid') { send(res, 200, { items: [] }); return true }
  if (typeof mode === 'object') { send(res, mode.status, mode.body); return true }
  return false
}

createServer(async (req, res) => {
  const chunks = []
  for await (const c of req) chunks.push(c)
  const raw = Buffer.concat(chunks).toString()
  const url = new URL(req.url, `http://localhost:${PORT}`)
  if (req.method === 'OPTIONS') return send(res, 204)

  // ---- Điều khiển kịch bản (chỉ dành cho script kiểm thử) ----
  if (url.pathname === '/__log') return send(res, 200, log)
  if (url.pathname === '/__reset') { reset(); return send(res, 200, { ok: true }) }
  // S5.4d – bài nộp đã lưu (không kèm snapshot) để kiểm thử xác nhận không có bài trùng
  if (url.pathname === '/__submissions') return send(res, 200, submissions.map((s) => ({ id: s.id, token: s.token, course_id: s.course_id, quiz_id: s.quiz_id, attempt_type: s.attempt_type, time_spent_seconds: s.time_spent_seconds })))
  // P2-3 – trạng thái hoàn thành đã lưu, để kiểm thử xác nhận không có bản ghi trùng
  if (url.pathname === '/__completions') return send(res, 200, [...completions.entries()].map(([key, value]) => ({ key, ...value })))
  // P0.5c V-4B – nhật ký request theo dõi xem video, phiên, tiến độ và số request nhịp báo đồng thời tối đa
  if (url.pathname === '/__goals') return send(res, 200, goals)
  if (url.pathname === '/__plans') return send(res, 200, studyPlans)
  if (url.pathname === '/__personal-quizzes') return send(res, 200, personalQuizzes.map((q) => ({ id: q.id, user_id: q.user_id, title: q.title, deleted: q.deleted, document_id: q.document_id, question_count: q.questions.length })))
  if (url.pathname === '/__chat') return send(res, 200, { conversations: chatConversations, stats: chatStats })
  if (url.pathname === '/__watch') return send(res, 200, { log: watchLog, sessions: [...watchSessions.values()], progress: Object.fromEntries(watchProgress), maxConcurrent: watchStats.maxConcurrent })
  if (url.pathname === '/__control') {
    const patch = raw ? JSON.parse(raw) : {}
    if (patch.preEnroll) enrollments.push({ id: nextEnrollmentId++, user_id: student.id, course_id: patch.preEnroll, status: 'in_progress', enrolled_at: iso(1), completed_at: null, progress_scope_link_id: maxLinkId(patch.preEnroll) })
    if (patch.progressFixture) seedProgressFixture()
    if (patch.certificateFixture) seedCertificateFixture()
    if (patch.videoFixture) seedVideoFixture()
    if (patch.unpublish) courses.get(patch.unpublish).published = false
    // S2: đăng ký thêm cho sinh viên thử vào n khóa học đã công bố chưa đăng ký; cùng enrolled_at (cũ hơn dữ liệu sẵn có)
    // để kiểm tra phân trang và thứ tự phụ theo id giảm dần
    if (patch.seedEnrollments) {
      const seedAt = iso(20000)
      const targets = [...courses.values()].filter((c) => c.published && !own(c.id)).slice(0, patch.seedEnrollments)
      for (const c of targets) enrollments.push({ id: nextEnrollmentId++, user_id: student.id, course_id: c.id, status: 'in_progress', enrolled_at: seedAt, completed_at: null, progress_scope_link_id: maxLinkId(c.id) })
    }
    if (patch.completeEnrollmentFor) { const e = own(patch.completeEnrollmentFor); if (e) { e.status = 'completed'; e.completed_at = iso(1) } }
    delete patch.preEnroll; delete patch.unpublish; delete patch.seedEnrollments; delete patch.completeEnrollmentFor; delete patch.progressFixture; delete patch.certificateFixture; delete patch.videoFixture
    Object.assign(control, patch)
    return send(res, 200, control)
  }

  const cookies = cookiesOf(req.headers.cookie)
  log.push({ method: req.method, path: url.pathname, query: url.search, body: raw || null, xsrf: Boolean(req.headers['x-xsrf-token']), at: Date.now() })
  await sleep(control.delayMs)

  if (url.pathname === '/sanctum/csrf-cookie') return send(res, 204, undefined, [`XSRF-TOKEN=${randomBytes(8).toString('hex')}; Path=/; SameSite=Lax`])
  const user = cookies.mock_role === 'student' ? student : cookies.mock_role === 'admin' ? admin : null
  if (!user) return send(res, 401, { message: 'Unauthenticated.' })
  if (url.pathname === '/api/auth/me') return send(res, 200, { data: user })
  if (url.pathname === '/api/admin/access' && user.role === 'admin') return send(res, 200, { data: { role: 'admin' } })

  // ---- S4 phần 2: GET /api/documents (DocumentController::index) – chỉ tài liệu personal của người gọi, created_at
  // giảm dần rồi id giảm dần, phân trang (per_page 1–50, mặc định 10), meta.subjects; resource KHÔNG có trạng thái
  // trích xuất (withProcessing chỉ ở API chi tiết) và không có file_path. ----
  if (url.pathname === '/api/documents' && req.method === 'GET') {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    await sleep(control.documentsDelayMs)
    if (override(res, control.documents)) return
    const per = Number(url.searchParams.get('per_page') ?? 10)
    const page = Number(url.searchParams.get('page') ?? 1)
    if (!Number.isInteger(per) || per < 1 || per > 50) return send(res, 422, { message: 'Số tài liệu mỗi trang không hợp lệ.', errors: { per_page: ['Số tài liệu mỗi trang không hợp lệ.'] } })
    const mine = control.documents === 'empty' ? [] : [...documents.values()].filter((x) => x.user_id === student.id)
      .sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
    const hasText = (x) => typeof x.content === 'string' && x.content !== ''
    const listResource = (x) => ({ id: x.id, title: x.title, subject: x.subject, original_name: `${x.title}.${x.file_type}`, mime_type: 'application/octet-stream', file_type: x.file_type, file_size: x.file_size, has_content: hasText(x), has_summary: false, created_at: x.created_at, updated_at: iso(60), ...(control.injectFilePath ? { file_path: `documents/${x.user_id}/secret-${x.id}.${x.file_type}` } : {}) })
    const last = Math.max(1, Math.ceil(mine.length / per))
    return send(res, 200, { data: mine.slice((page - 1) * per, page * per).map(listResource), links: {}, meta: { current_page: page, last_page: last, per_page: per, total: mine.length, subjects: [...new Set(mine.map((x) => x.subject))].sort() } })
  }

  // ---- S4: tài liệu cá nhân – role:student; chỉ chủ sở hữu, còn lại 404 (ResolvesOwnedDocument) ----
  const docMatch = url.pathname.match(/^\/api\/documents\/(\d+)(\/extract|\/content)?$/)
  if (docMatch) {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const d = documents.get(Number(docMatch[1]))
    const owned = d && d.user_id === student.id ? d : null
    const DOC_NOT_FOUND = { message: 'Không tìm thấy tài liệu.' }
    const hasContent = (x) => typeof x.content === 'string' && x.content !== ''
    const docResource = (x) => ({ id: x.id, title: x.title, subject: x.subject, original_name: `${x.title}.${x.file_type}`, mime_type: 'application/octet-stream', file_type: x.file_type, file_size: x.file_size, has_content: hasContent(x), has_summary: false, extraction_status: x.status, extraction_error: x.status === 'failed' ? x.error : null, created_at: x.created_at, updated_at: iso(60), ...(control.injectFilePath ? { file_path: `documents/${x.user_id}/secret-${x.id}.${x.file_type}` } : {}) })
    const action = docMatch[2]
    if (!action && req.method === 'GET') {
      if (override(res, control.documentDetail)) return
      if (!owned) return send(res, 404, DOC_NOT_FOUND)
      return send(res, 200, { data: docResource(owned) })
    }
    if (action === '/extract' && req.method === 'POST') {
      if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
      if (control.extractHang) { if (owned) owned.status = 'processing'; return } // server vẫn xử lý, không trả lời
      await sleep(control.extractDelayMs)
      if (override(res, control.extract)) return
      if (!owned) return send(res, 404, DOC_NOT_FOUND)
      if (owned.status === 'processing') return send(res, 409, { message: 'Tài liệu đang được trích xuất nội dung. Vui lòng chờ trong giây lát.', code: 'extraction_in_progress' })
      if (owned.status === 'completed' || owned.status === 'empty') return send(res, 409, { message: 'Tài liệu đã được trích xuất nội dung.', code: 'already_extracted' })
      if (owned.outcome) {
        owned.status = 'failed'
        owned.error = { code: owned.outcome.code, message: owned.outcome.message }
        return send(res, owned.outcome.status, { message: owned.outcome.message, code: owned.outcome.code })
      }
      owned.content = owned.pendingContent
      owned.status = owned.content === '' ? 'empty' : 'completed'
      owned.error = null
      return send(res, 200, { data: { document: docResource(owned), extraction: { status: owned.status, stored_chars: owned.content.length, truncated: false } } })
    }
    if (action === '/content' && req.method === 'GET') {
      if (override(res, control.documentContent)) return
      if (!owned) return send(res, 404, DOC_NOT_FOUND)
      if (!hasContent(owned)) return send(res, 409, { message: 'Tài liệu chưa có nội dung văn bản. Hãy trích xuất nội dung trước.', code: 'content_not_ready' })
      const stored = owned.truncated ? 250000 : owned.content.length
      return send(res, 200, { data: { text: owned.content, stored_chars: stored, returned_chars: owned.content.length, display_limit: 100000, storage_limit: 200000, truncated_for_display: owned.truncated, truncated_at_storage: owned.truncated } })
    }
    return send(res, 404, { message: 'Not found' })
  }
  // GET /api/student/my-courses – chỉ enrollment của người gọi, enrolled_at giảm dần rồi id giảm dần, phân trang;
  // course lồng KHÔNG có `enrollment` (quan hệ enrollments không được nạp ở backend). q/subject bị bỏ qua như backend.
  if (url.pathname === '/api/student/my-courses' && req.method === 'GET') {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const per = Number(url.searchParams.get('per_page') ?? 10)
    const page = Number(url.searchParams.get('page') ?? 1)
    await sleep(control.myCoursesDelayByPage[page] ?? 0)
    if (override(res, control.myCourses)) return
    if (!Number.isInteger(per) || per < 1 || per > 50) return send(res, 422, { message: 'Mỗi trang hiển thị tối đa 50 khóa học.', errors: { per_page: ['Mỗi trang hiển thị tối đa 50 khóa học.'] } })
    const mine = control.myCourses === 'empty' ? [] : enrollments
      .filter((e) => e.user_id === student.id)
      .sort((a, b) => b.enrolled_at.localeCompare(a.enrolled_at) || b.id - a.id)
    const last = Math.max(1, Math.ceil(mine.length / per))
    return send(res, 200, { data: mine.slice((page - 1) * per, page * per).map((e) => enrollmentResource(e, true)), links: {}, meta: { current_page: page, last_page: last, per_page: per, total: mine.length } })
  }
  // ---- LEARNING-ALERTS-3 (S10): GET /api/student/learning-alerts – chỉ đọc, role:student ----
  if (url.pathname === '/api/student/learning-alerts' && req.method === 'GET') {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    await sleep(control.learningAlertsDelayMs)
    if (override(res, control.learningAlerts)) return
    return send(res, 200, { data: control.learningAlerts === 'empty' ? [] : learningAlertsFixture() })
  }
  // ---- ANALYTICS-GOALS-A (S11): GET /api/student/analytics – chỉ đọc, role:student ----
  if (url.pathname === '/api/student/analytics' && req.method === 'GET') {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    await sleep(control.analyticsDelayMs)
    if (override(res, control.analytics)) return
    return send(res, 200, { data: analyticsFixture(control.analytics === 'empty') })
  }
  // ---- ANALYTICS-GOALS-A (S11): /api/student/learning-goals[/{id}] – role:student; của người khác → 404 ----
  const goalMatch = url.pathname.match(/^\/api\/student\/learning-goals(?:\/(\d+))?$/)
  if (goalMatch) {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const id = goalMatch[1] ? Number(goalMatch[1]) : null
    const sortGoals = (a, b) => (a.status === 'in_progress' ? 0 : 1) - (b.status === 'in_progress' ? 0 : 1) || a.end_date.localeCompare(b.end_date) || b.id - a.id
    if (id === null && req.method === 'GET') {
      await sleep(control.goalsDelayMs)
      if (override(res, control.goalsList)) return
      return send(res, 200, { data: goals.filter((g) => g.user_id === student.id).sort(sortGoals).map(goalResource) })
    }
    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    await sleep(control.goalWriteDelayMs)
    if (override(res, control.goalWriteQueue.shift())) return
    const body = raw ? JSON.parse(raw) : {}
    if (id === null && req.method === 'POST') {
      const errors = goalErrors(body, null)
      if (Object.keys(errors).length) return send(res, 422, { message: Object.values(errors)[0][0], errors })
      const goal = { id: nextGoalId++, user_id: student.id, goal: body.goal.trim(), start_date: body.start_date, end_date: body.end_date, status: 'in_progress' }
      goals.push(goal)
      return send(res, 201, { data: goalResource(goal) })
    }
    const owned = goals.find((g) => g.id === id && g.user_id === student.id)
    if (id !== null && (req.method === 'PATCH' || req.method === 'DELETE')) {
      if (!owned) return send(res, 404, { message: 'Không tìm thấy mục tiêu học tập.' })
      if (req.method === 'DELETE') { goals = goals.filter((g) => g !== owned); return send(res, 204) }
      const errors = goalErrors(body, owned)
      if (Object.keys(errors).length) return send(res, 422, { message: Object.values(errors)[0][0], errors })
      for (const key of ['goal', 'start_date', 'end_date', 'status']) if (key in body) owned[key] = key === 'goal' ? body.goal.trim() : body[key]
      return send(res, 200, { data: goalResource(owned) })
    }
    return send(res, 405, { message: 'Method not allowed' })
  }
  // ---- QUIZ-CÁ-NHÂN (S13): /api/student/personal-quizzes[/sources | /{quiz}[/submissions[/{submission}]]] – role:student;
  // chỉ người tạo truy cập, còn lại (kể cả đã xóa mềm) → 404 ----
  const pqMatch = url.pathname.match(/^\/api\/student\/personal-quizzes(?:\/(sources|\d+)(?:\/(submissions)(?:\/(\d+))?)?)?$/)
  if (pqMatch) {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const PQ_NOT_FOUND = { message: 'Không tìm thấy quiz cá nhân.' }
    const SOURCE_INVALID = 'Tài liệu nguồn không hợp lệ hoặc bạn không có quyền dùng tài liệu này.'
    const mine = () => personalQuizzes.filter((q) => q.user_id === student.id && !q.deleted)
    const subsOf = (q) => submissions.filter((s) => s.user_id === student.id && s.course_id === null && s.quiz_id === q.id)
    const stats = (q) => {
      const list = subsOf(q).sort((a, b) => b.submitted_at.localeCompare(a.submitted_at) || b.id - a.id)
      return { attempts: list.length, best_score: list.length ? list.map((s) => s.score).sort((a, b) => Number(b) - Number(a))[0] : null, last_score: list[0]?.score ?? null, last_submitted_at: list[0]?.submitted_at ?? null }
    }
    const pqResource = (q, withQuestions = false) => ({
      id: q.id, title: q.title, question_count: q.questions.length,
      source: { document_id: q.document_id, title: q.source_title, available: q.available },
      ai_model: 'gemini-3.5-flash-lite (giả lập)', created_at: q.created_at, stats: stats(q),
      ...(withQuestions ? { questions: q.questions.map((x, i) => ({ id: x.id, position: i + 1, content: x.content, choices: x.choices })) } : {}),
    })
    const subResource = (s, withAnswers = true) => ({ id: s.id, quiz_id: s.quiz_id, attempt_type: s.attempt_type, score: s.score, correct_count: s.correct_count, question_count: s.question_count, time_spent_seconds: s.time_spent_seconds, submitted_at: s.submitted_at, ...(withAnswers ? { answers: s.answers } : {}) })
    const seg = pqMatch[1] ?? null
    const quizKey = seg && seg !== 'sources' ? Number(seg) : null
    const isSubs = pqMatch[2] === 'submissions'
    const subId = pqMatch[3] ? Number(pqMatch[3]) : null
    const owned = quizKey !== null ? mine().find((q) => q.id === quizKey) ?? null : null

    if (seg === null && req.method === 'GET') {
      await sleep(control.personalQuizListDelayMs)
      if (override(res, control.personalQuizList)) return
      const list = control.personalQuizList === 'empty' ? [] : mine().sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
      return send(res, 200, { data: list.map((q) => pqResource(q)), meta: { max_quizzes: control.maxPersonalQuizzes, daily_limit: 10, remaining_generations: control.personalQuizRemaining } })
    }
    if (seg === 'sources' && req.method === 'GET' && !isSubs) {
      if (override(res, control.personalQuizSources)) return
      return send(res, 200, { data: control.personalQuizSources === 'empty' ? [] : personalSources })
    }
    if (quizKey !== null && !isSubs && req.method === 'GET') {
      if (override(res, control.personalQuizDetail)) return
      return owned ? send(res, 200, { data: pqResource(owned, true) }) : send(res, 404, PQ_NOT_FOUND)
    }
    if (quizKey !== null && isSubs && req.method === 'GET') {
      if (override(res, control.personalHistory)) return
      if (!owned) return send(res, 404, PQ_NOT_FOUND)
      if (subId === null) return send(res, 200, { data: subsOf(owned).sort((a, b) => b.submitted_at.localeCompare(a.submitted_at) || b.id - a.id).map((s) => subResource(s, false)) })
      const found = subsOf(owned).find((s) => s.id === subId)
      return found ? send(res, 200, { data: subResource(found) }) : send(res, 404, { message: 'Không tìm thấy bài làm.' })
    }

    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    let body = null
    try { body = raw ? JSON.parse(raw) : {} } catch { /* body không phải JSON */ }
    const fail = (field, message) => send(res, 422, { message, errors: { [field]: [message] } })

    if (seg === null && req.method === 'POST') {
      // StorePersonalQuizRequest → resolveSource → ensureBelowLimit → RateLimiter → AI (giả lập)
      if (!Number.isInteger(body?.document_id) || body.document_id < 1) return fail('document_id', 'Vui lòng chọn tài liệu nguồn.')
      if (body.course_id != null && (!Number.isInteger(body.course_id) || body.course_id < 1)) return fail('course_id', SOURCE_INVALID)
      if (!Number.isInteger(body.question_count) || body.question_count < 5 || body.question_count > 20) return fail('question_count', 'Số câu hỏi phải từ 5 đến 20.')
      const source = personalSources.find((s) => s.document_id === body.document_id && (body.course_id == null ? s.kind === 'personal' : s.course?.id === body.course_id))
      if (!source) return fail('document_id', SOURCE_INVALID)
      if (mine().length >= control.maxPersonalQuizzes) return send(res, 422, { message: `Bạn đã lưu tối đa ${control.maxPersonalQuizzes} quiz cá nhân. Hãy xóa bớt quiz cũ trước khi tạo mới.`, code: 'personal_quiz_limit_reached' })
      if (control.personalQuizRemaining <= 0) return send(res, 429, { message: 'Bạn đã dùng hết 10 lượt tạo quiz bằng AI hôm nay. Vui lòng quay lại vào ngày mai.', code: 'personal_quiz_daily_limit' })
      control.personalQuizRemaining--
      await sleep(control.personalQuizGenerateDelayMs)
      if (override(res, control.personalQuizGenerateQueue.shift())) return
      const quiz = simulatedPersonalQuiz(nextPersonalQuizId++, student.id, { document_id: source.document_id, question_count: body.question_count }, new Date().toISOString())
      personalQuizzes.push(quiz)
      return send(res, 201, { data: pqResource(quiz) })
    }
    if (quizKey !== null && !isSubs && req.method === 'DELETE') {
      if (!owned) return send(res, 404, PQ_NOT_FOUND)
      owned.deleted = true // xóa mềm, bài làm vẫn còn
      return send(res, 204)
    }
    if (quizKey !== null && isSubs && subId === null && req.method === 'POST') {
      const mode = control.personalSubmitQueue.shift()
      const unreachable = () => { res.writeHead(504, { 'Content-Type': 'text/plain' }); res.end('Gateway Timeout') }
      if (mode === 'unreachable') return unreachable()
      if (mode !== 'store_then_unreachable' && override(res, mode)) return
      // SubmitQuizRequest – chỉ định dạng
      const token = typeof body?.client_attempt_token === 'string' ? body.client_attempt_token.trim().toLowerCase() : null
      if (!token || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(token)) return fail('client_attempt_token', 'Mã lượt nộp không hợp lệ.')
      if (!Number.isInteger(body.time_spent_seconds) || body.time_spent_seconds < 0 || body.time_spent_seconds > 86400) return fail('time_spent_seconds', 'Thời gian làm bài không hợp lệ.')
      if (!Array.isArray(body.answers) || body.answers.length < 5 || body.answers.length > 20) return fail('answers', 'Bài nộp phải có từ 5 đến 20 câu trả lời.')
      for (const [index, answer] of body.answers.entries()) {
        if (!answer || !Number.isInteger(answer.question_id) || !('selected_answer' in answer)) return fail(`answers.${index}`, 'Câu trả lời không hợp lệ.')
        if (answer.selected_answer !== null && !['A', 'B', 'C', 'D'].includes(answer.selected_answer)) return fail(`answers.${index}.selected_answer`, 'Lựa chọn phải là A, B, C, D hoặc null.')
      }
      // PersonalQuizSubmissionService: tra token theo người gọi TRƯỚC → replay 200 / khác nội dung 409
      const existing = submissions.find((s) => s.user_id === student.id && s.token === token)
      if (existing) {
        const sent = Object.fromEntries(body.answers.map((a) => [a.question_id, a.selected_answer]))
        const same = existing.course_id === null && existing.quiz_id === quizKey && existing.time_spent_seconds === body.time_spent_seconds
          && existing.answers.length === body.answers.length && existing.answers.every((a) => a.question_id in sent && sent[a.question_id] === a.selected_answer)
        if (!same) return send(res, 409, { message: 'Mã lượt nộp này đã được dùng cho một bài nộp khác.', code: 'submission_token_conflict' })
        return send(res, 200, { data: subResource(existing) })
      }
      if (!owned) return send(res, 404, PQ_NOT_FOUND)
      const ids = body.answers.map((a) => a.question_id)
      if (new Set(ids).size !== ids.length || ids.length !== owned.questions.length || !owned.questions.every((q) => ids.includes(q.id))) return fail('answers', 'Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.')
      const selected = Object.fromEntries(body.answers.map((a) => [a.question_id, a.selected_answer]))
      const rows = owned.questions.map((q, i) => ({ position: i + 1, question_id: q.id, content: q.content, choices: q.choices, selected_answer: selected[q.id], correct_answer: q.correct, is_correct: selected[q.id] === q.correct, explanation: q.explanation }))
      const correct = rows.filter((r) => r.is_correct).length
      const n = rows.length
      const stored = {
        id: nextSubmissionId++, user_id: student.id, course_id: null, quiz_id: quizKey, token, attempt_type: 'practice',
        score: (Math.floor((20000 * correct + n) / (2 * n)) / 100).toFixed(2), correct_count: correct, question_count: n,
        time_spent_seconds: body.time_spent_seconds, submitted_at: new Date().toISOString(), answers: rows,
      }
      submissions.push(stored)
      if (mode === 'store_then_unreachable') return unreachable()
      return send(res, 201, { data: subResource(stored) })
    }
    return send(res, 405, { message: 'Method not allowed' })
  }
  // ---- ROADMAP-B (S12): /api/student/study-plans[/{id}[/tasks/{task}]] – role:student; của người khác → 404 ----
  const planMatch = url.pathname.match(/^\/api\/student\/study-plans(?:\/(\d+)(?:\/tasks\/([^/]+))?)?$/)
  if (planMatch) {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const id = planMatch[1] ? Number(planMatch[1]) : null
    const taskId = planMatch[2] ?? null
    const mine = () => studyPlans.filter((p) => p.user_id === student.id)
    if (id === null && req.method === 'GET') {
      await sleep(control.studyPlansDelayMs)
      if (override(res, control.studyPlansList)) return
      const list = control.studyPlansList === 'empty' ? [] : mine().sort((a, b) => b.created_at.localeCompare(a.created_at) || b.id - a.id)
      return send(res, 200, { data: list.map((p) => planResource(p, true)), meta: { max_plans: control.maxPlans, daily_limit: 10, remaining_generations: control.remainingGenerations } })
    }
    const owned = id !== null ? studyPlans.find((p) => p.id === id && p.user_id === student.id) : null
    if (id !== null && taskId === null && req.method === 'GET') {
      if (override(res, control.studyPlanDetail)) return
      return owned ? send(res, 200, { data: planResource(owned) }) : send(res, 404, { message: 'Không tìm thấy lộ trình học.' })
    }
    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    const body = raw ? JSON.parse(raw) : {}
    if (id === null && req.method === 'POST') {
      const errors = planErrors(body)
      if (Object.keys(errors).length) return send(res, 422, { message: Object.values(errors)[0][0], errors })
      if (mine().length >= control.maxPlans) return send(res, 422, { message: `Bạn đã lưu tối đa ${control.maxPlans} lộ trình. Hãy xóa bớt lộ trình cũ trước khi tạo mới.`, code: 'study_plan_limit_reached' })
      if (control.remainingGenerations <= 0) return send(res, 429, { message: 'Bạn đã dùng hết 10 lượt tạo lộ trình bằng AI trong 24 giờ. Vui lòng quay lại sau.', code: 'study_plan_daily_limit' })
      control.remainingGenerations--
      await sleep(control.planGenerateDelayMs)
      if (override(res, control.planGenerateQueue.shift())) return
      const plan = simulatedPlan(body)
      studyPlans.push(plan)
      return send(res, 201, { data: planResource(plan) })
    }
    if (id !== null && taskId !== null && req.method === 'PATCH') {
      if (override(res, control.planTaskQueue.shift())) return
      if (!owned) return send(res, 404, { message: 'Không tìm thấy lộ trình học.' })
      if (typeof body.done !== 'boolean') return send(res, 422, { message: 'Thiếu trạng thái nhiệm vụ.', errors: { done: ['Thiếu trạng thái nhiệm vụ.'] } })
      const task = owned.stages.flatMap((st) => st.tasks).find((t) => t.id === taskId)
      if (!task) return send(res, 404, { message: 'Không tìm thấy nhiệm vụ trong lộ trình.' })
      task.done = body.done
      task.done_at = body.done ? new Date().toISOString() : null
      return send(res, 200, { data: planResource(owned) })
    }
    if (id !== null && taskId === null && req.method === 'DELETE') {
      if (!owned) return send(res, 404, { message: 'Không tìm thấy lộ trình học.' })
      studyPlans = studyPlans.filter((p) => p !== owned)
      return send(res, 204)
    }
    return send(res, 405, { message: 'Method not allowed' })
  }
  // ---- P0.3-3C (S7): GET /api/student/certificates[/{id}] (StudentCertificateController) ----
  const certificateMatch = url.pathname.match(/^\/api\/student\/certificates(?:\/([^/]+))?$/)
  if (certificateMatch && req.method === 'GET') {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    if (certificateMatch[1] === undefined) {
      await sleep(control.certificatesDelayMs)
      if (override(res, control.certificates)) return
      const mine = control.certificates === 'empty' ? [] : certificates
        .filter((c) => c.user_id === student.id && c.status === 'issued')
        .sort((a, b) => b.issued_at.localeCompare(a.issued_at) || b.id - a.id)
      return send(res, 200, { data: mine.map(certificateResource) })
    }
    const certId = /^\d+$/.test(certificateMatch[1]) ? Number(certificateMatch[1]) : null
    if (override(res, control.certificateDetail) || override(res, control.certificateFailById[certId])) return
    const found = certificates.find((c) => c.id === certId && c.user_id === student.id)
    if (!found) return send(res, 404, { message: 'Không tìm thấy chứng chỉ.' })
    return send(res, 200, { data: certificateResource(found) })
  }

  // ---- CHATBOT-MVP (S9): /api/student/chat/conversations[/{id}[/messages]] ----
  const chatMatch = url.pathname.match(/^\/api\/student\/chat\/conversations(?:\/([^/]+)(\/messages)?)?$/)
  if (chatMatch) {
    if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })
    const chatCourse = (c) => ({ id: c.course_id, title: courses.get(c.course_id)?.title ?? '' })
    const chatMessage = (m) => ({ id: m.id, role: m.role, content: m.content, sources: m.role === 'assistant' ? m.sources : [], created_at: m.created_at })
    const chatResource = (c, withMessages) => ({ id: c.id, title: c.title, course: chatCourse(c), started_at: c.started_at, updated_at: c.updated_at, messages_count: c.messages.length, ...(withMessages ? { messages: c.messages.map(chatMessage) } : {}) })
    const body = raw ? JSON.parse(raw) : {}
    if (chatMatch[1] === undefined && req.method === 'GET') {
      if (override(res, control.chatList)) return
      const mine = chatConversations.filter((c) => c.user_id === student.id).sort((a, b) => b.updated_at.localeCompare(a.updated_at) || b.id - a.id)
      return send(res, 200, { data: mine.map((c) => chatResource(c, false)) })
    }
    if (chatMatch[1] === undefined && req.method === 'POST') {
      const courseId = body.course_id
      if (!Number.isInteger(courseId) || courseId < 1) return send(res, 422, { message: 'Vui lòng chọn khóa học.', errors: { course_id: ['Vui lòng chọn khóa học.'] } })
      if (!visible(courses.get(courseId))) return send(res, 404, NOT_FOUND)
      if (!own(courseId)) return send(res, 403, { message: 'Bạn cần đăng ký khóa học này để hỏi trợ lý AI.', code: 'chat_enrollment_required' })
      const now = new Date().toISOString()
      const created = { id: nextChatConversationId++, user_id: student.id, course_id: courseId, title: (body.title || `Hỏi đáp: ${courses.get(courseId).title}`).slice(0, 120), started_at: now, updated_at: now, messages: [] }
      chatConversations.push(created)
      return send(res, 201, { data: chatResource(created, false) })
    }
    const chatId = /^\d+$/.test(chatMatch[1] ?? '') ? Number(chatMatch[1]) : null
    const found = chatConversations.find((c) => c.id === chatId && c.user_id === student.id)
    if (!found) return send(res, 404, { message: 'Không tìm thấy cuộc trò chuyện.' })
    if (!chatMatch[2] && req.method === 'GET') return send(res, 200, { data: chatResource(found, true) })
    if (chatMatch[2] && req.method === 'POST') {
      chatStats.sends++
      chatStats.inFlight++
      chatStats.maxConcurrent = Math.max(chatStats.maxConcurrent, chatStats.inFlight)
      try {
        await sleep(control.chatSendDelayMs)
        const content = typeof body.content === 'string' ? body.content.trim() : ''
        if (!content || content.length > 2000) return send(res, 422, { message: 'Câu hỏi không hợp lệ.', errors: { content: ['Câu hỏi không hợp lệ.'] } })
        const mode = control.chatSendQueue.shift() ?? 'normal'
        if (override(res, mode)) return
        const askedAt = new Date().toISOString()
        // MOCK: "Dijkstra" → không tìm thấy trong học liệu (không nguồn); câu khác → câu trả lời mẫu có 1 nguồn
        const notFound = /dijkstra/i.test(content)
        const userMessage = { id: nextChatMessageId++, role: 'user', content, sources: null, created_at: askedAt }
        const assistantMessage = {
          id: nextChatMessageId++, role: 'assistant', created_at: askedAt,
          content: notFound ? 'Mình chưa tìm thấy thông tin liên quan đến câu hỏi này trong học liệu của khóa học.' : `[MOCK] Trả lời cho: ${content}
Khóa chính xác định duy nhất mỗi dòng [Tài liệu 1].
<b>không phải HTML</b>`,
          sources: notFound ? [] : [{ document_id: 201, title: 'Chương 1 – Khóa chính' }],
        }
        found.messages.push(userMessage, assistantMessage)
        found.updated_at = askedAt
        return send(res, 201, { data: { user_message: chatMessage(userMessage), assistant_message: chatMessage(assistantMessage), context_found: !notFound } })
      } finally {
        chatStats.inFlight--
      }
    }
    return send(res, 404, { message: 'Not found' })
  }

  if (!url.pathname.startsWith('/api/student/courses')) return send(res, 404, { message: 'Not found' })
  if (user.role !== 'student') return send(res, 403, { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' })

  const parts = url.pathname.replace('/api/student/courses', '').split('/').filter(Boolean)

  // GET /api/student/courses
  if (parts.length === 0 && req.method === 'GET') {
    if (override(res, control.catalog)) return
    const q = url.searchParams.get('q') ?? ''
    const per = Number(url.searchParams.get('per_page') ?? 10)
    const page = Number(url.searchParams.get('page') ?? 1)
    await sleep(control.catalogDelayByPage[page] ?? 0)
    if (q.length > 100) return send(res, 422, { message: 'Từ khóa tìm kiếm không được vượt quá 100 ký tự.', errors: { q: ['Từ khóa tìm kiếm không được vượt quá 100 ký tự.'] } })
    if (!Number.isInteger(per) || per < 1 || per > 50) return send(res, 422, { message: 'Mỗi trang hiển thị tối đa 50 khóa học.', errors: { per_page: ['Mỗi trang hiển thị tối đa 50 khóa học.'] } })
    let items = control.catalog === 'empty' ? [] : [...courses.values()].filter((c) => c.published && !c.deleted)
    if (q) items = items.filter((c) => (c.title + ' ' + c.subject).toLowerCase().includes(q.toLowerCase()))
    items.sort((a, b) => b.published_at.localeCompare(a.published_at) || b.id - a.id)
    const last = Math.max(1, Math.ceil(items.length / per))
    return send(res, 200, { data: items.slice((page - 1) * per, page * per).map((c) => courseResource(c)), links: {}, meta: { current_page: page, last_page: last, per_page: per, total: items.length } })
  }

  const id = /^\d+$/.test(parts[0] ?? '') ? Number(parts[0]) : null
  const course = id === null ? null : courses.get(id)

  // GET /api/student/courses/{id}
  if (parts.length === 1 && req.method === 'GET') {
    if (override(res, control.detail)) return
    await sleep(control.detailDelayById[id] ?? 0)
    if (override(res, control.detailFailById[id])) return
    if (!visible(course)) return send(res, 404, NOT_FOUND)
    return send(res, 200, { data: courseResource(course) })
  }

  // POST /api/student/courses/{id}/enroll
  if (parts.length === 2 && parts[1] === 'enroll' && req.method === 'POST') {
    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    await sleep(control.enrollDelayMs)
    if (override(res, control.enroll)) return
    if (!visible(course)) return send(res, 404, NOT_FOUND)
    const existing = own(course.id)
    if (existing) return send(res, 200, { data: enrollmentResource(existing, true) })
    if (!course.published) return send(res, 404, NOT_FOUND)
    const created = { id: nextEnrollmentId++, user_id: student.id, course_id: course.id, status: 'in_progress', enrolled_at: new Date().toISOString(), completed_at: null, progress_scope_link_id: maxLinkId(course.id) }
    enrollments.push(created)
    return send(res, 201, { data: enrollmentResource(created, true) })
  }

  // ---- S5.4d (P0.3-1): làm quiz – StudentQuizController::show (QuizAttemptResolver) và
  // StudentQuizSubmissionController::store (SubmitQuizRequest → tra token → replay 200/409 → request mới 404/422 → 201).
  // Đặt TRƯỚC khối S3 vì khối đó xử lý mọi GET .../quizzes/... như học liệu. ----
  const quizId = parts[1] === 'quizzes' && /^\d+$/.test(parts[2] ?? '') ? Number(parts[2]) : null
  const isQuizShow = quizId !== null && parts.length === 3 && req.method === 'GET'
  const isQuizSubmit = quizId !== null && parts.length === 4 && parts[3] === 'submissions' && req.method === 'POST'
  if (isQuizShow || isQuizSubmit) {
    const QUIZ_NOT_FOUND = { message: 'Không tìm thấy quiz của khóa học.' }
    const resolveQuiz = () => {
      if (!visible(course)) return null
      const enrollment = own(course.id)
      const quiz = quizzes.find((q) => q.id === quizId && q.course_id === course.id && q.review_status === 'approved')
      const questions = quizQuestions[quizId]
      if (!enrollment || !quiz || !questions || questions.length !== quiz.question_count) return null
      return { enrollment, quiz, questions }
    }
    if (isQuizShow) {
      await sleep(control.quizAttemptDelayMs)
      if (override(res, control.quizAttempt)) return
      const found = resolveQuiz()
      if (!found) return send(res, 404, QUIZ_NOT_FOUND)
      // Không có correct_answer / explanation (StudentQuizAttemptResource)
      return send(res, 200, { data: { id: found.quiz.id, title: found.quiz.title, question_count: found.quiz.question_count, is_required: found.quiz.is_required, questions: found.questions.map((q, i) => ({ id: q.id, position: i + 1, content: q.content, choices: q.choices })) } })
    }

    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    await sleep(control.submissionDelayMs)
    const mode = control.submissionQueue.length ? control.submissionQueue.shift() : control.submission
    // unreachable: phản hồi KHÔNG có header CORS → trình duyệt chặn, trang nhận lỗi mạng một cách xác định ('network'
    // cắt socket thì Chrome có thể tự gửi lại POST trên kết nối mới, trang sẽ không thấy lỗi)
    const unreachable = () => { res.writeHead(504, { 'Content-Type': 'text/plain' }); res.end('Gateway Timeout') }
    if (mode === 'unreachable') return unreachable()
    if (mode !== 'store_then_unreachable' && override(res, mode)) return

    // SubmitQuizRequest – chỉ định dạng
    let body = null
    try { body = JSON.parse(raw) } catch { /* body không phải JSON */ }
    const fail = (field, message) => send(res, 422, { message, errors: { [field]: [message] } })
    const token = typeof body?.client_attempt_token === 'string' ? body.client_attempt_token.trim().toLowerCase() : null
    if (!token || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(token)) return fail('client_attempt_token', 'Mã lượt nộp không hợp lệ.')
    if (!Number.isInteger(body.time_spent_seconds) || body.time_spent_seconds < 0 || body.time_spent_seconds > 86400) return fail('time_spent_seconds', 'Thời gian làm bài không hợp lệ.')
    if (!Array.isArray(body.answers) || body.answers.length < 5 || body.answers.length > 20) return fail('answers', 'Bài nộp phải có từ 5 đến 20 câu trả lời.')
    for (const [index, answer] of body.answers.entries()) {
      const keys = answer && typeof answer === 'object' && !Array.isArray(answer) ? Object.keys(answer) : null
      if (!keys || keys.some((k) => k !== 'question_id' && k !== 'selected_answer')) return fail(`answers.${index}`, 'Mỗi câu trả lời chỉ gồm question_id và selected_answer.')
      if (!Number.isInteger(answer.question_id) || answer.question_id < 1) return fail(`answers.${index}.question_id`, 'Mã câu hỏi không hợp lệ.')
      if (!('selected_answer' in answer)) return fail(`answers.${index}.selected_answer`, 'Thiếu lựa chọn (dùng null nếu bỏ qua câu hỏi).')
      if (answer.selected_answer !== null && !['A', 'B', 'C', 'D'].includes(answer.selected_answer)) return fail(`answers.${index}.selected_answer`, 'Lựa chọn phải là A, B, C, D hoặc null.')
    }

    const resource = (s) => ({ id: s.id, course_id: s.course_id, quiz_id: s.quiz_id, attempt_type: s.attempt_type, score: s.score, correct_count: s.correct_count, question_count: s.question_count, time_spent_seconds: s.time_spent_seconds, submitted_at: s.submitted_at, answers: s.answers })
    // Tra token theo người gọi TRƯỚC mọi kiểm tra khóa học/quiz: replay → 200, khác nội dung → 409
    const existing = submissions.find((s) => s.user_id === student.id && s.token === token)
    if (existing) {
      const sent = Object.fromEntries(body.answers.map((a) => [a.question_id, a.selected_answer]))
      const same = existing.course_id === id && existing.quiz_id === quizId && existing.time_spent_seconds === body.time_spent_seconds
        && Object.keys(sent).length === body.answers.length && existing.answers.length === body.answers.length
        && existing.answers.every((a) => a.question_id in sent && sent[a.question_id] === a.selected_answer)
      if (!same) return send(res, 409, { message: 'Mã lượt nộp này đã được dùng cho một bài nộp khác.', code: 'submission_token_conflict' })
      return send(res, 200, { data: resource(existing) })
    }

    const found = resolveQuiz()
    if (!found) return send(res, 404, QUIZ_NOT_FOUND)
    const ids = body.answers.map((a) => a.question_id)
    if (new Set(ids).size !== ids.length) return fail('answers', 'Mỗi câu hỏi chỉ được trả lời một lần.')
    if (ids.length !== found.questions.length || !found.questions.every((q) => ids.includes(q.id))) return fail('answers', 'Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.')
    const selected = Object.fromEntries(body.answers.map((a) => [a.question_id, a.selected_answer]))
    const rows = found.questions.map((q, i) => ({ position: i + 1, question_id: q.id, content: q.content, choices: q.choices, selected_answer: selected[q.id], correct_answer: q.correct, is_correct: selected[q.id] === q.correct, explanation: q.explanation }))
    const correct = rows.filter((r) => r.is_correct).length
    const n = rows.length
    const hundredths = Math.floor((20000 * correct + n) / (2 * n)) // QuizGrader: intdiv(20000·c + n, 2n)
    const stored = {
      id: nextSubmissionId++, user_id: student.id, course_id: id, quiz_id: quizId, token,
      attempt_type: found.enrollment.status === 'completed' ? 'practice' : 'official',
      score: (hundredths / 100).toFixed(2), correct_count: correct, question_count: n,
      time_spent_seconds: body.time_spent_seconds, submitted_at: new Date().toISOString(), answers: rows,
    }
    submissions.push(stored)
    if (stored.attempt_type === 'official') maybeIssue(found.enrollment) // sau khi bài nộp đã lưu (P0.3-3B)
    // Server đã lưu bài nhưng client không nhận được phản hồi
    if (mode === 'store_then_unreachable') return unreachable()
    return send(res, 201, { data: resource(stored) })
  }

  // ---- P2-3 (S6): POST /api/student/courses/{c}/materials/{d}/completion (StudentMaterialCompletionController) ----
  if (parts.length === 4 && parts[1] === 'materials' && parts[3] === 'completion' && req.method === 'POST') {
    if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
    await sleep(control.completionDelayMs)
    const mode = control.completionQueue.length ? control.completionQueue.shift() : control.completion
    if (mode === 'unreachable') { res.writeHead(504, { 'Content-Type': 'text/plain' }); return res.end('Gateway Timeout') }
    if (override(res, mode)) return
    if (!visible(course)) return send(res, 404, NOT_FOUND)
    const enrollment = own(course.id)
    const docId = /^\d+$/.test(parts[2] ?? '') ? Number(parts[2]) : null
    const material = enrollment ? materials.find((m) => m.id === docId && canSeeFor(enrollment, m)) : null
    if (!material) return send(res, 404, { message: 'Không tìm thấy học liệu.' })
    if (material.material_type === 'video') return send(res, 422, { message: 'Học liệu video được ghi nhận hoàn thành theo thời gian xem, không thể tự xác nhận.', code: 'material_completion_not_supported' })
    if (enrollment.status === 'completed') return send(res, 409, { message: 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', code: 'enrollment_completed' })
    const existing = completionOf(enrollment, material)
    if (!existing) completions.set(`${enrollment.id}:${material.id}`, { completed_at: new Date().toISOString() })
    const saved = completionOf(enrollment, material)
    const progressAfter = progressOf(enrollment)
    maybeIssue(enrollment) // sau khi tiến độ đã lưu (P0.3-3B); phản hồi không đổi contract
    return send(res, existing ? 200 : 201, {
      data: { document_id: material.id, is_completed: true, completed_at: saved.completed_at, completion_method: 'student_confirmation', counts_toward_progress: countsFor(enrollment, material) },
      progress: progressAfter,
    })
  }

  // ---- P0.5c V-4B (S8): POST …/materials/{d}/watch-sessions[/{token}/heartbeats|close] (StudentVideoWatchController) ----
  if (req.method === 'POST' && parts[1] === 'materials' && parts[3] === 'watch-sessions') {
    const action = parts.length === 4 ? 'open' : parts.length === 6 && parts[5] === 'heartbeats' ? 'beat' : parts.length === 6 && parts[5] === 'close' ? 'close' : null
    let body = null
    try { body = raw ? JSON.parse(raw) : null } catch { body = '<invalid json>' }
    const entry = { action, token: parts[4] ?? null, body, at: Date.now(), concurrent: 0 }
    watchLog.push(entry)
    if (action === 'beat') { watchStats.inFlight++; watchStats.maxConcurrent = Math.max(watchStats.maxConcurrent, watchStats.inFlight); entry.concurrent = watchStats.inFlight }
    try {
      if (!action) return send(res, 404, { message: 'Not found' })
      if (!req.headers['x-xsrf-token']) return send(res, 419, { message: 'CSRF token mismatch.' })
      if (action === 'beat') await sleep(control.watchBeatDelayMs)
      const queue = action === 'open' ? control.watchOpenQueue : action === 'beat' ? control.watchBeatQueue : control.watchCloseQueue
      const mode = queue.length ? queue.shift() : 'normal'
      entry.mode = mode
      if (mode === 'network') { res.socket.destroy(); return }
      if (mode === 'server') return send(res, 500, { message: 'Server Error' })
      if (mode && typeof mode === 'object') return send(res, mode.status, mode.body, [], mode.headers ?? {})
      const enrollment = visible(course) ? own(course.id) : null
      const docId = /^\d+$/.test(parts[2] ?? '') ? Number(parts[2]) : null
      const material = enrollment ? materials.find((m) => m.id === docId && canSeeFor(enrollment, m)) : null
      if (!material) return send(res, 404, { message: 'Không tìm thấy học liệu.' })
      if (material.material_type !== 'video' || !material.video_id) return send(res, 422, { message: 'Học liệu này không phải video nên không theo dõi thời gian xem.', code: 'course_material_not_video' })
      const key = `${enrollment.id}:${material.id}`
      if (action === 'open') {
        if (enrollment.status === 'completed') return send(res, 409, { message: 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', code: 'enrollment_completed' })
        for (const s of watchSessions.values()) if (`${s.enrollmentId}:${s.docId}` === key && s.status === 'active') s.status = 'superseded'
        const token = crypto.randomUUID()
        watchSessions.set(token, { token, enrollmentId: enrollment.id, docId: material.id, status: 'active', lastSeq: 0 })
        entry.issued = token
        return send(res, 201, { data: { session_token: token, heartbeat_interval_seconds: 15, expires_after_seconds: 45, max_playback_rate: 2, video: { video_id: material.video_id, duration_seconds: material.duration_seconds }, progress: watchProgressResource(enrollment, material) } })
      }
      const session = watchSessions.get(entry.token)
      if (!session || session.enrollmentId !== enrollment.id || session.docId !== material.id) return send(res, 404, { message: 'Không tìm thấy phiên xem video.' })
      const allowed = ['sequence_no', 'player_state', 'from_seconds', 'to_seconds']
      const segment = body && typeof body === 'object' && Object.keys(body).length ? body : null
      if (segment && Object.keys(segment).some((k) => !allowed.includes(k))) return send(res, 422, { message: 'Trường này do máy chủ tính, không được gửi lên.', errors: {} })
      if (segment && (!Number.isInteger(segment.sequence_no) || !['playing', 'paused', 'buffering', 'ended'].includes(segment.player_state) || (segment.from_seconds === null) !== (segment.to_seconds === null))) return send(res, 422, { message: 'Dữ liệu không hợp lệ.', errors: { sequence_no: ['Dữ liệu không hợp lệ.'] } })
      if (action === 'beat') {
        if (!segment) return send(res, 422, { message: 'Thiếu số thứ tự nhịp báo.', errors: { sequence_no: ['Thiếu số thứ tự nhịp báo.'] } })
        if (enrollment.status === 'completed') return send(res, 409, { message: 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', code: 'enrollment_completed' })
        if (session.status !== 'active') return send(res, 409, { message: 'Phiên xem video không còn hiệu lực.', code: `video_watch_session_${session.status}` })
        if (segment.sequence_no <= session.lastSeq) return send(res, 200, { data: { result: 'duplicate', credited_seconds: 0, completed_now: false, progress: watchProgressResource(enrollment, material) } })
        session.lastSeq = segment.sequence_no
        const outcome = applyWatch(enrollment, material, segment.from_seconds, segment.to_seconds)
        entry.credited = outcome.credited
        return send(res, 200, { data: { result: outcome.result, credited_seconds: outcome.credited, completed_now: outcome.completedNow, progress: watchProgressResource(enrollment, material) } })
      }
      // close – idempotent; đoạn cuối chỉ cộng khi phiên còn active và sequence mới
      let credited = 0
      if (session.status === 'active') {
        if (segment && segment.sequence_no > session.lastSeq && enrollment.status === 'in_progress') {
          session.lastSeq = segment.sequence_no
          credited = applyWatch(enrollment, material, segment.from_seconds, segment.to_seconds).credited
        }
        session.status = 'ended'
      }
      entry.credited = credited
      return send(res, 200, { data: { status: session.status, credited_seconds: credited, progress: watchProgressResource(enrollment, material) } })
    } finally {
      if (action === 'beat') watchStats.inFlight--
    }
  }

  // ---- S3: học liệu và quiz (StudentCourseMaterialController, StudentCourseController::quizzes) ----
  // Khóa học phải xem được (CoursePolicy) và người gọi phải có enrollment của chính mình; học liệu ngừng sử dụng
  // chỉ xem được khi enrolled_at < retired_at (CourseDocumentPolicy); không đủ quyền / sai khóa học → 404.
  if (req.method === 'GET' && (parts[1] === 'materials' || parts[1] === 'quizzes')) {
    if (!visible(course)) return send(res, 404, NOT_FOUND)
    const enrollment = own(course.id)
    if (parts[1] === 'quizzes' && parts.length === 2) {
      if (!enrollment) return send(res, 404, { message: 'Không tìm thấy quiz của khóa học.' })
      if (override(res, control.quizzes)) return
      const list = control.quizzes === 'empty' ? [] : quizzes.filter((q) => q.course_id === course.id && q.review_status === 'approved')
      return send(res, 200, { data: list.sort((a, b) => a.sort_order - b.sort_order || a.id - b.id).map((q) => ({ id: q.id, title: q.title, question_count: q.question_count, is_required: q.is_required, sort_order: q.sort_order })) })
    }
    if (!enrollment) return send(res, 404, { message: 'Không tìm thấy học liệu.' })
    const canSee = (m) => canSeeFor(enrollment, m)
    const resource = (m) => ({ id: m.id, course_id: m.course_id, title: m.title, material_type: m.material_type ?? 'document', original_name: `${m.title}.${m.file_type}`, mime_type: 'application/octet-stream', file_type: m.file_type, file_size: m.file_size, sort_order: m.sort_order, is_retired: m.retired_at !== null, has_content: m.content !== null, ...(control.injectFilePath ? { file_path: `course-materials/${m.course_id}/secret-${m.id}.${m.file_type}` } : {}), is_completed: completionOf(enrollment, m) !== null, completed_at: completionOf(enrollment, m)?.completed_at ?? null, counts_toward_progress: countsFor(enrollment, m), ...(m.video_id ? { video: { provider: 'youtube', video_id: m.video_id, duration_seconds: m.duration_seconds }, video_progress: watchNumbers(enrollment, m) } : {}) })
    if (parts.length === 2) {
      await sleep(control.materialsDelayMs)
      if (override(res, control.materials)) return
      const list = control.materials === 'empty' ? [] : materials.filter(canSee)
      return send(res, 200, { data: list.sort((a, b) => a.sort_order - b.sort_order || a.id - b.id).map(resource) })
    }
    const docId = /^\d+$/.test(parts[2] ?? '') ? Number(parts[2]) : null
    const material = materials.find((m) => m.id === docId && canSee(m))
    if (parts.length === 3) {
      await sleep(control.materialDelayById[docId] ?? 0)
      if (override(res, control.materialFailById[docId])) return
      if (!material) return send(res, 404, { message: 'Không tìm thấy học liệu.' })
      return send(res, 200, { data: resource(material) })
    }
    if (parts.length === 4 && parts[3] === 'content') {
      await sleep(control.contentDelayById[docId] ?? 0)
      if (override(res, control.contentFailById[docId]) || override(res, control.content)) return
      if (!material) return send(res, 404, { message: 'Không tìm thấy học liệu.' })
      if (material.content === null) return send(res, 409, { message: 'Tài liệu chưa có nội dung văn bản. Hãy trích xuất nội dung trước.', code: 'content_not_ready' })
      const stored = material.truncated ? 250000 : material.content.length
      return send(res, 200, { data: { text: material.content, stored_chars: stored, returned_chars: material.content.length, display_limit: 100000, storage_limit: 200000, truncated_for_display: Boolean(material.truncated), truncated_at_storage: Boolean(material.truncated) } })
    }
  }

  return send(res, 404, { message: 'Not found' })
}).listen(PORT, () => console.log(`mock student API on ${PORT}`))
