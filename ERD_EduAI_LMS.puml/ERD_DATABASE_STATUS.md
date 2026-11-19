# ERD v2.1 – Trạng thái database và kế hoạch migration

> Cập nhật: 17/11/2026 · ERD: `plantuml_export.puml` (v2.1) · Bản gốc trước v2: `plantuml_export.v1-before-update.puml`
>
> **Căn cứ đối chiếu:** 14 migration trong `backend/database/migrations` (lần đọc schema MySQL thật gần nhất:
> 14/11/2026 – 14 Ran, 0 Pending; khi đó `users` = 2 dòng, các bảng nghiệp vụ khác = 0 dòng).
> MySQL **tắt** lúc lập tài liệu này nên **chưa** đối chiếu lại schema thật – phải kiểm tra lại (chỉ đọc) trước
> khi viết migration.
>
> **Chưa tạo và chưa chạy migration nào.** Mọi thay đổi bên dưới là THIẾT KẾ. Sơ đồ chưa được render bằng
> PlantUML trên máy này (không có PlantUML/Java); đã kiểm tra cú pháp alias/quan hệ bằng script.

## 1. Quyết định đã phê duyệt (áp dụng trong ERD)

| Nội dung | Quyết định |
|---|---|
| Vai trò | `student` và `admin` (cột `users.role` đã có); không có giảng viên, không đa tenant |
| Khóa học | Admin quản lý khóa học, học liệu khóa học, quiz khóa học, điều kiện hoàn thành |
| Quiz khóa học | Bảng `course_quizzes` (UNIQUE course+quiz, `is_required`) |
| Người tạo quiz | Thêm `quizzes.created_by`; phân biệt `quizzes.scope` = `personal` / `course` |
| Bài làm khóa học | `submissions.enrollment_id` nullable (NULL = luyện tập cá nhân) |
| Điểm chứng chỉ | Trung bình cộng **điểm cao nhất** của từng quiz **bắt buộc**, làm tròn half-up 2 chữ số |
| Quiz bắt buộc | Khóa học muốn cấp chứng chỉ phải có **ít nhất một** quiz bắt buộc |
| Điều kiện hoàn thành | Tách `required_learning_material_percent` và `video_watch_threshold_percent` (không dùng một cột cho hai nghĩa) |
| Hoàn thành PDF/DOCX | Sinh viên **chủ động bấm xác nhận** |
| Hoàn thành video | Theo **thời gian thực sự đã xem**, có bảng phiên xem + nhịp báo riêng |
| Lịch sử chứng chỉ | Bảng `certificate_status_histories`; khôi phục dùng **cùng** bản ghi và mã |
| Bảo toàn dữ liệu | Không xóa chứng chỉ hoặc dữ liệu học tập đã phát sinh |
| Quyền riêng tư | Admin **không** mặc định xem dữ liệu cá nhân của sinh viên (tài liệu riêng, quiz cá nhân, mục tiêu, chat AI, lộ trình) |

## 2. Trạng thái từng bảng (23 bảng)

| # | Bảng | Database hiện tại | Cần migration | Ghi chú |
|---|---|---|---|---|
| 1 | users | Đã có | Không | `role enum('student','admin') default student` đã có; cần policy/middleware phân quyền |
| 2 | courses | Chưa có | **Tạo mới** | soft delete |
| 3 | course_documents | Chưa có | **Tạo mới** | UNIQUE(course_id, document_id) |
| 4 | course_quizzes | Chưa có | **Tạo mới** | UNIQUE(course_id, quiz_id), `is_required` |
| 5 | course_completion_requirements | Chưa có | **Tạo mới** | UNIQUE(course_id); 2 cột phần trăm tách riêng |
| 6 | enrollments | Chưa có | **Tạo mới** | UNIQUE(user_id, course_id), UNIQUE(id, user_id, course_id) |
| 7 | enrollment_document_progress | Chưa có | **Tạo mới** | tổng hợp; UNIQUE(enrollment_id, document_id) |
| 8 | video_watch_sessions | Chưa có | **Tạo mới** | UNIQUE(session_token), UNIQUE(active_key) |
| 9 | video_watch_heartbeats | Chưa có | **Tạo mới** | UNIQUE(session_id, sequence_no) |
| 10 | documents | Đã có | **Sửa** | file metadata → nullable; thêm `material_type`, `video_source`, `video_url`, `duration_seconds`, `thumbnail_path`, `deleted_at`; FK `user_id` cascade → restrict |
| 11 | quizzes | Đã có | **Sửa** | thêm `created_by`, `scope`, `deleted_at`; FK `document_id` cascade → restrict |
| 12 | questions | Đã có | **Sửa** | `choices_json` VARCHAR(255) → JSON; thêm `explanation`; FK `quiz_id` cascade → restrict |
| 13 | submissions | Đã có | **Sửa** | `score` FLOAT → DECIMAL(5,2); thêm `enrollment_id`, timestamps; FK `quiz_id`, `user_id` cascade → restrict |
| 14 | submission_answers | Chưa có | **Tạo mới** | UNIQUE(submission_id, question_id), `correct_answer_snapshot` |
| 15 | study_plans | Đã có | Không | khớp (dữ liệu riêng, giữ cascade theo user) |
| 16 | learning_goals | Đã có | **Sửa** | thêm `course_id` (set null), `weekly_study_minutes`, `weekly_quiz_count` |
| 17 | study_activities | Chưa có | **Tạo mới** | `activity_type` enum('read_document','watch_video','take_quiz','ask_ai') |
| 18 | learning_alerts | Chưa có | **Tạo mới** | |
| 19 | ai_recommendations | Đã có | **Sửa** | `document_id` → nullable, cascade → set null; thêm `submission_id` |
| 20 | ai_conversations | Đã có | **Sửa** | thêm `created_at` |
| 21 | ai_messages | Đã có | **Sửa** | `content` TEXT → LONGTEXT |
| 22 | certificates | Chưa có | **Tạo mới** | UNIQUE(enrollment_id), UNIQUE(certificate_code), snapshot tên |
| 23 | certificate_status_histories | Chưa có | **Tạo mới** | append-only; actor, hành động, thời điểm, lý do |
| – | (framework) sessions, cache, cache_locks, jobs, job_batches, failed_jobs, password_reset_tokens | Đã có | Không | không thuộc ERD nghiệp vụ |

Tổng: 23 bảng nghiệp vụ – 2 khớp (users, study_plans), 8 cần sửa, 13 tạo mới.

## 3. Quy tắc nghiệp vụ

### 3.1 Điều kiện hoàn thành và điểm chứng chỉ
`course_completion_requirements` có hai cột phần trăm với **ý nghĩa riêng**:

| Cột | Ý nghĩa | Miền giá trị |
|---|---|---|
| `required_learning_material_percent` | % số học liệu của khóa học sinh viên phải hoàn thành để đủ điều kiện chứng chỉ | 0–100 |
| `video_watch_threshold_percent` | % thời lượng **một** video phải được xem (độ phủ không trùng) để video đó được tính là hoàn thành | 1–100 |

Điều kiện cấp chứng chỉ (kiểm tra trong transaction):
0. Khóa học có **ít nhất một** `course_quizzes.is_required = true`. Kiểm tra ở hai thời điểm: khi admin **công bố**
   khóa học (không cho `published` nếu thiếu quiz bắt buộc hoặc thiếu `course_completion_requirements`) và khi
   **cấp** chứng chỉ (phòng trường hợp quiz bắt buộc bị gỡ sau khi công bố). Ràng buộc này nằm ở backend, MySQL
   không biểu diễn được bằng khóa ngoại/CHECK.
1. Mọi quiz bắt buộc có ít nhất một bài làm có `submissions.enrollment_id` = enrollment đang xét. Bài luyện tập
   cá nhân (`enrollment_id` NULL) không được tính. Thiếu bài làm của một quiz bắt buộc → **chưa đủ điều kiện**
   (không tính là 0 điểm).
2. `final_score` = trung bình cộng **điểm cao nhất** của từng quiz bắt buộc, tính bằng số thập phân chính xác
   (không dùng float), làm tròn **2 chữ số, half-up**, lưu DECIMAL(5,2); so sánh `final_score >= min_final_score`
   sau khi làm tròn. Ví dụ: A (70, 85, 80 → 85), B (60, 90 → 90), C (80) → (85 + 90 + 80) / 3 = **85.00**.
3. `learning_material_percent` = số học liệu của khóa học có `is_completed = true` / tổng học liệu trong
   `course_documents` × 100 (làm tròn xuống) ≥ `required_learning_material_percent`.

### 3.2 Hoàn thành tài liệu (PDF/DOCX/PPTX/TXT)
`is_completed` chỉ chuyển `true` qua API "xác nhận hoàn thành" do chính chủ enrollment gọi; backend kiểm tra
enrollment thuộc user và học liệu thuộc khóa học; ghi `completion_method = 'student_confirmation'`, `completed_at`.
Không nhận `is_completed` từ client.

### 3.3 Theo dõi xem video
Phân biệt **phiên xem** (`video_watch_sessions`), **nhịp báo** (`video_watch_heartbeats` – dữ liệu gốc, có thể
kiểm tra lại) và **tiến độ tổng hợp** (`enrollment_document_progress` – dẫn xuất, có thể tính lại từ nhịp báo).

Luồng:
1. Sinh viên bấm phát → `POST` bắt đầu phiên: backend kiểm tra enrollment + học liệu thuộc khóa học, tạo
   `session_token` (UUID do máy chủ cấp), đặt `active_key = "{enrollment_id}:{document_id}"`. Phiên active cũ của
   cùng cặp bị đóng (`ended`, `active_key = NULL`). Cột `active_key` UNIQUE (MySQL cho phép nhiều NULL) bảo đảm
   **chỉ một phiên active** ở mức database → mở nhiều tab không làm tăng tốc độ ghi nhận.
2. Client gửi nhịp báo định kỳ (vd 10–15 giây): `session_token`, `sequence_no`, đoạn `[from, to]` vừa phát.
3. Backend **không tin số giây client tự khai**:
   - `server_elapsed_ms` = thời gian máy chủ tự đo giữa nhịp này và nhịp được chấp nhận trước đó;
   - độ dài được ghi nhận ≤ `server_elapsed × tốc độ phát tối đa cho phép` (cấu hình) + dung sai nhỏ; phần vượt
     bị cắt (`clamped`);
   - `from` lệch xa vị trí cuối đã ghi nhận (tua) → chỉ ghi nhận từ vị trí mới, **không** cộng đoạn bị bỏ qua;
   - kẹp vào `[0, duration_seconds]`; `sequence_no` trùng (UNIQUE) hoặc phiên không active → `rejected`;
   - mọi nhịp, kể cả bị từ chối, được lưu kèm `result`, `reject_reason` để kiểm tra lịch sử.
4. Đoạn được ghi nhận gộp vào `watched_segments` (danh sách đoạn không chồng lấn) → `watched_seconds` = tổng độ dài
   các đoạn đã gộp: xem lại một đoạn **không cộng trùng**.
5. Hoàn thành khi `watched_seconds / duration_seconds × 100 ≥ video_watch_threshold_percent` →
   `completion_method = 'watch_time'`.
6. Phiên không có nhịp báo quá thời hạn (cấu hình) → `expired`.

Giới hạn: mọi dữ liệu vẫn xuất phát từ client – một script giả lập nhịp báo **theo thời gian thực** vẫn được ghi
nhận. Cơ chế trên chặn tua, cộng trùng, khai khống số giây và chạy song song nhiều tab, nhưng **không chống gian lận
tuyệt đối**. Với video YouTube, `duration_seconds` do admin nhập (hoặc lấy từ YouTube API nếu được duyệt sau).

### 3.4 Quiz cá nhân và quiz khóa học
| | `scope = 'personal'` | `scope = 'course'` |
|---|---|---|
| Ai tạo | Sinh viên (AI sinh từ học liệu mình được truy cập: tài liệu riêng hoặc học liệu khóa học đã đăng ký) | Admin |
| Ai xem/làm | Chỉ `created_by` | Sinh viên có enrollment của khóa học chứa quiz (qua `course_quizzes`) |
| Ai sửa/xóa | Chỉ `created_by` | Chỉ admin |
| Admin xem | **Không** (dữ liệu riêng) | Có |
| Gắn vào khóa học | Không được (backend chặn) | Qua `course_quizzes` |
| Tính chứng chỉ | Không | Khi `is_required = true` và bài làm có `enrollment_id` |

Quiz đã có bài làm: **không xóa vật lý** (soft delete `deleted_at`; FK `questions.quiz_id`,
`submissions.quiz_id` restrict). Sửa câu hỏi/đáp án không đổi kết quả cũ nhờ `submission_answers.correct_answer_snapshot`.

### 3.5 Chứng chỉ
- Cấp tự động trong **transaction**; `UNIQUE(enrollment_id)` → một enrollment chỉ có **một chứng chỉ logic**, chống
  cấp trùng khi nhiều request đồng thời; ghi lịch sử `action = 'issue'`, `performed_by` NULL (hệ thống).
- `certificate_code`: ngẫu nhiên ≥ 128 bit (vd 26 ký tự base32), duy nhất, khó đoán.
- `student_name_snapshot`, `course_title_snapshot`, `final_score`, `learning_material_percent`: chốt tại thời điểm
  cấp – đổi tên khóa học/sinh viên hoặc gỡ học liệu về sau không làm thay đổi chứng chỉ đã cấp.
- Xem/tải: chỉ chủ sở hữu đã đăng nhập (`certificates.user_id = auth()->id()`), file private, không trả `file_path`;
  `status = 'revoked'` → không cho tải. Không có trang xác minh công khai.
- **Thu hồi/khôi phục** (chỉ admin, bắt buộc lý do): cập nhật **cùng bản ghi** (`status`, `revoked_at`), **không**
  tạo mã mới; ghi `certificate_status_histories` (`performed_by`, `action`, `from_status`, `to_status`, `reason`,
  `performed_at`). Sinh viên không tự khôi phục. `UNIQUE(enrollment_id)` vẫn đúng khi revoke → restore.
- `certificate_status_histories`: **append-only** (không có API sửa/xóa); đề xuất CHECK
  `action = 'issue' OR reason IS NOT NULL`.
- Dư thừa `user_id`, `course_id` trong `certificates`: giữ để truy vấn "chứng chỉ của tôi"; nhất quán bảo đảm bằng
  khóa ngoại ghép `(enrollment_id, user_id, course_id) → enrollments(id, user_id, course_id)`.

### 3.6 Học liệu dạng video
- `material_type = 'document'`: file metadata bắt buộc (như hiện nay), private storage.
- `material_type = 'video'`, `video_source = 'upload'`: file metadata + `duration_seconds` bắt buộc.
- `material_type = 'video'`, `video_source = 'youtube'`: `video_url` + `duration_seconds` bắt buộc; file metadata
  NULL (không tạo giá trị giả).
- Kiểm tra ở backend (Form Request) và đề xuất CHECK constraint (MySQL ≥ 8.0.16).

## 4. Bảo toàn dữ liệu – quy tắc xóa khóa ngoại

Nguyên tắc: dữ liệu làm **căn cứ học tập/chứng chỉ** không bao giờ bị xóa dây chuyền; dữ liệu **riêng tư thuần cá
nhân** (không ảnh hưởng chứng chỉ) có thể xóa theo người dùng.

**Rủi ro hiện tại (migration đang có):**
- Xóa một `documents` → cascade xóa `quizzes` → cascade xóa `questions` và `submissions` (mất bài làm).
- Xóa một `users` → cascade xóa `documents` → (như trên) và `submissions`.
Với các bảng mới (chứng chỉ, tiến độ) chuỗi cascade này sẽ xóa căn cứ của chứng chỉ đã cấp → phải đổi.

| Khóa ngoại | Hiện tại | Thiết kế | Lý do |
|---|---|---|---|
| documents.user_id | cascade | **restrict** | học liệu khóa học/có quiz không bị xóa theo tài khoản |
| quizzes.document_id | cascade | **restrict** | giữ quiz và bài làm |
| questions.quiz_id | cascade | **restrict** | giữ căn cứ của `submission_answers` |
| submissions.quiz_id / user_id | cascade | **restrict** | bài làm là dữ liệu lịch sử |
| ai_recommendations.document_id | cascade, NOT NULL | **set null**, nullable | gợi ý không mất khi học liệu bị gỡ |
| study_plans, learning_goals, ai_conversations, ai_recommendations, study_activities, learning_alerts → users | cascade | **giữ cascade** | dữ liệu riêng, không làm căn cứ chứng chỉ |
| ai_messages.conversation_id | cascade | giữ cascade | thuộc cuộc trò chuyện |
| Mọi FK của courses, course_*, enrollments, enrollment_document_progress, video_watch_*, submission_answers, certificates, certificate_status_histories | – | **restrict** | dữ liệu học tập/chứng chỉ |
| learning_goals.course_id, study_activities.document_id, learning_alerts.learning_goal_id, ai_recommendations.submission_id | – | set null | tham chiếu phụ |

Hệ quả: `courses`, `documents`, `quizzes` dùng **soft delete**; tài khoản đã có bài làm/enrollment/chứng chỉ
không thể xóa vật lý (restrict) – chức năng xóa tài khoản hiện **ngoài phạm vi**, nếu cần sau này phải thiết kế
vô hiệu hóa riêng. Không chuyển đổi hay xóa dữ liệu hiện có trong kế hoạch này.

## 5. Quyền truy cập (backend)
- Học liệu cá nhân: chỉ chủ sở hữu (`documents.user_id`) – như hiện nay.
- Học liệu khóa học: admin **hoặc** sinh viên có enrollment của khóa học chứa học liệu (Policy).
- Quiz: theo bảng mục 3.4. Bài làm có `enrollment_id`: enrollment phải thuộc người làm bài và quiz phải nằm trong
  `course_quizzes` của khóa học.
- Phiên xem video/nhịp báo: chỉ chủ enrollment; `session_token` phải thuộc enrollment của người gọi.
- Chứng chỉ: chủ sở hữu xem/tải; admin thu hồi/khôi phục.
- Admin: quản lý khóa học/học liệu/quiz/điều kiện của khóa học; **không** xem dữ liệu cá nhân của sinh viên.

## 6. Kế hoạch migration đề xuất (thứ tự phụ thuộc) – CHƯA TẠO

| # | Migration | Phụ thuộc | Rủi ro dữ liệu | Rollback |
|---|---|---|---|---|
| 1 | `alter_documents_for_materials`: file metadata nullable; thêm material_type, video_*, duration_seconds, thumbnail_path, deleted_at; FK user_id → restrict | – | Thấp (nới ràng buộc, thêm cột) | Được, **trừ khi** đã có video YouTube (file_* NULL) |
| 2 | `create_courses_table` | users | Không | Được |
| 3 | `create_course_documents_table` | courses, documents | Không | Được |
| 4 | `create_enrollments_table` (+ UNIQUE(id,user_id,course_id)) | users, courses | Không | Được |
| 5 | `create_enrollment_document_progress_table` | enrollments, documents | Không | Được |
| 6 | `create_video_watch_sessions_table`, `create_video_watch_heartbeats_table` | enrollments, documents | Không | Được (mất lịch sử xem nếu đã có dữ liệu) |
| 7 | `create_course_completion_requirements_table` (2 cột phần trăm + CHECK miền giá trị) | courses | Không | Được |
| 8 | `alter_quizzes`: created_by, scope, deleted_at; FK document_id → restrict | users | Thấp nếu bảng rỗng; nếu có dòng cũ cần giá trị `created_by` (lấy từ `documents.user_id`) và `scope = 'personal'` | Được |
| 9 | `create_course_quizzes_table` | courses, quizzes | Không | Được |
| 10 | `alter_questions`: choices_json → JSON, explanation; FK quiz_id → restrict | – | **Trung bình**: dữ liệu VARCHAR không phải JSON hợp lệ làm ALTER thất bại → kiểm tra trước | Được (JSON → VARCHAR(255) có thể cắt) |
| 11 | `alter_submissions`: score → DECIMAL(5,2), enrollment_id (+ FK ghép), timestamps; FK quiz_id/user_id → restrict | enrollments | Thấp–TB: FLOAT → DECIMAL làm tròn giá trị cũ | Được (có thể mất độ chính xác) |
| 12 | `create_submission_answers_table` | submissions, questions | Không | Được |
| 13 | `alter_learning_goals` thêm course_id, weekly_* | courses | Không | Được |
| 14 | `create_study_activities_table` | users, documents | Không | Được |
| 15 | `create_learning_alerts_table` | users, learning_goals | Không | Được |
| 16 | `alter_ai_recommendations`: document_id nullable + set null, thêm submission_id | submissions | Thấp | Được nếu chưa có dòng document_id NULL |
| 17 | `alter_ai_conversations` thêm created_at; `alter_ai_messages` content → LONGTEXT | – | Không | Được (LONGTEXT → TEXT có thể cắt) |
| 18 | `create_certificates_table` (+ FK ghép, snapshot) | enrollments, users, courses | Không | Được |
| 19 | `create_certificate_status_histories_table` (+ CHECK reason) | certificates, users | Không | Được |

Đổi FK cascade → restrict cần `dropForeign` rồi tạo lại khóa ngoại – không đụng dữ liệu, nhưng thất bại nếu đang có
dòng mồ côi (cần kiểm tra trước). Trước khi chạy (khi được duyệt): kiểm tra DB đúng `eduai_lms`, đếm dòng từng bảng
bị sửa, `migrate:status`, sao lưu, `--pretend`, chạy từng migration đã duyệt. Model cần cập nhật tương ứng (8 model
nghiệp vụ hiện còn rỗng; bảng không có `updated_at` phải khai báo `UPDATED_AT = null`).

## 7. Khác biệt còn lại giữa ERD và database thật
1. Toàn bộ 13 bảng mới và các cột/FK `[MỚI]`/`[SỬA]` của 8 bảng cần sửa **chưa tồn tại** – chưa có migration.
2. FK cascade hiện có (mục 4) vẫn đang hoạt động trong database: hiện có thể xóa dây chuyền bài làm.
3. `questions.choices_json` vẫn là VARCHAR(255); `submissions.score` vẫn là FLOAT; `submissions` chưa có timestamps.
4. Schema MySQL thật chưa được đọc lại kể từ 14/11/2026 (MySQL tắt) – mọi đối chiếu dựa trên migration.

## 8. Điểm còn để ngỏ (không chặn thiết kế, cần chốt khi viết migration/API)
1. Giá trị cấu hình video: chu kỳ nhịp báo, dung sai, **tốc độ phát tối đa** được ghi nhận (1.0× hay cho phép
   1.5–2×), thời hạn hết hạn phiên.
2. Cách lấy `duration_seconds` của video YouTube (admin nhập tay hay gọi YouTube API – cần duyệt nếu gọi API).
3. CHECK constraint cho `documents` (MySQL ≥ 8.0.16) hay chỉ kiểm tra ở backend.
