# ERD v2.2 – Trạng thái database và kế hoạch migration

> Cập nhật: 28/11/2026 (thiết kế P0.3 trước triển khai – mục 1.5 mới; 2, 4.3.2, 4.6, 4.7, 4.8, 4.8.1, 6, 9, 10, 11, 12:
> `submissions.client_attempt_token`, `enrollments.progress_scope_link_id`, chứng chỉ HTML; phạm vi P0.3-1 → P0.3-4 tạo
> 6 bảng, sửa 2 bảng – **chưa có migration**; chốt chi tiết S5.4b-4: UNIQUE(`user_id`, `client_attempt_token`), chuẩn hóa
> câu trả lời, `certificate_code_suffix` UNIQUE, mốc tiến độ bắt buộc + guard backfill; chốt S5.4b-6: snapshot bài nộp,
> sequence nộp bài/retry, `CertificateIssuer` + `certificates:reconcile`, `progress_scope_link_id` NOT NULL; chốt S5.4b-7:
> UNIQUE(`submission_id`, `question_position`), NOT NULL của snapshot, kiểm tra liên dòng ở backend; chốt S5.4b-9:
> UNIQUE(`id`, `user_id`) trên `enrollments` (M0), `submissions.enrollment_id` NOT NULL, thứ tự idempotency/race, API
> P0.3-1 – mục 4.7.1, thứ tự migration M0–M2) · 23/11/2026 (đồng bộ với implementation P0.2b: 4.2.1, 4.2.2 mới – thứ tự khóa và kiểm thử race
> condition RC1–RC9, 4.3, 4.3.1, 7, 12) · 23/11/2026 (điều kiện 8 mục 4.2, F9, 4.4, 4.5: `5 ≤ question_count ≤ 20`,
> mọi câu hỏi phải hợp lệ) · 22/11/2026 (P0.2a đã chạy trên `eduai_lms`) · Trước đó: 20/11/2026 (review – mục 1.3; chốt D1, D2,
> C1–C3 – mục 1.4) · ERD: `plantuml_export.puml` (v2.2) · Bản v2.1: lịch sử Git, commit `35e81c5`
> · Bản gốc trước v2: `plantuml_export.v1-before-update.puml`
>
> **Trạng thái database chính `eduai_lms` (MySQL 8.4.3, đọc chỉ đọc sau khi chạy P0.2a ngày 22/11/2026):**
> **23 migration** đã chạy (14 cũ ở batch 1–4, **9 migration P0.2a ở batch 5**), 0 chờ; **24 bảng**; **16 CHECK**,
> tất cả `ENFORCED`; schema **24/24 bảng giống hệt** `eduai_lms_test` (hash `SHOW CREATE TABLE`), nơi 9 migration đã
> qua 171/171 phép kiểm chứng. Dữ liệu: `users` = 2 dòng (đều `student`, chưa có admin); 6 bảng mới của P0.2a và mọi
> bảng nghiệp vụ khác = 0 dòng. Chi tiết: mục 3.1.
>
> **P0.2a (schema/migration) đã commit `ac71a08`. P0.2b (model, policy, service, API admin và sinh viên cho khóa học,
> học liệu, quiz khóa học, đăng ký) đã triển khai và kiểm thử** (PHPUnit 588/588; race condition RC1–RC9 trên MySQL
> `eduai_lms_test` – mục 4.2.2), chưa có giao diện khóa học. Các phần ghi `[P0.3]` / `<<… P0.3+>>` vẫn là THIẾT KẾ,
> chưa có migration. Sơ đồ chưa render được bằng PlantUML trên
> máy này (không có Java/PlantUML); cú pháp, alias và quan hệ được kiểm tra bằng script.
>
> Cùng MySQL server còn database của các dự án khác: mọi lệnh migration chỉ được chạy trên `eduai_lms` (hoặc
> `eduai_lms_test` khi được duyệt), sau khi xác nhận tên database.

## 1. Quyết định đã phê duyệt

### 1.1 Từ ERD v2.1 (giữ nguyên)
| Nội dung | Quyết định |
|---|---|
| Vai trò | `student` và `admin` (cột `users.role` đã có); không có giảng viên, không đa tenant |
| Khóa học | Admin quản lý khóa học, học liệu khóa học, quiz khóa học, điều kiện hoàn thành |
| Bài làm khóa học | `submissions.enrollment_id` nullable (NULL = quiz cá nhân) |
| Điểm chứng chỉ | Trung bình cộng **điểm cao nhất** của từng quiz **bắt buộc**, làm tròn half-up 2 chữ số |
| Điều kiện hoàn thành | Tách `required_learning_material_percent` và `video_watch_threshold_percent` |
| Hoàn thành PDF/DOCX | Sinh viên **chủ động bấm xác nhận** |
| Hoàn thành video | Theo **thời gian thực sự đã xem** (phiên xem + nhịp báo) |
| Lịch sử chứng chỉ | `certificate_status_histories`; khôi phục dùng **cùng** bản ghi và mã |
| Bảo toàn dữ liệu | Không xóa dây chuyền dữ liệu học tập/chứng chỉ; soft delete + FK restrict |
| Quyền riêng tư | Admin **không** xem dữ liệu cá nhân của sinh viên (tài liệu riêng, quiz cá nhân, tiến độ, điểm, mục tiêu, chat AI, lộ trình) |

### 1.2 Mới trong v2.2 (F1–F14 và quy tắc ôn tập)
| # | Nội dung | Quyết định | Thể hiện trong thiết kế |
|---|---|---|---|
| F1 | Duyệt quiz AI | Thêm `review_status`, `generated_by_ai`, `ai_model`, `generated_at`, `reviewed_by`, `reviewed_at`, `review_note` | `quizzes` (mục 4.4) |
| F2 | Quyền duyệt | Admin duyệt/từ chối **toàn bộ** quiz (từ chối bắt buộc lý do); không tạo quiz thủ công, không thêm/sửa/xóa câu hỏi; bị từ chối → tạo lại bằng AI; chỉ quiz đã duyệt mới là quiz bắt buộc | Mục 4.4, 7 |
| F3 | Migration P0.2a | 9 migration (mục 3) | Mục 3 |
| F4 | Video | Hoãn cột video của `documents` và các bảng theo dõi video sang P0.3 | Nhãn `[P0.3]` / `<<mới P0.3+>>` |
| F5 | Xóa tài liệu cá nhân | Chưa có quiz/dữ liệu liên quan → xóa bản ghi + file; đã có → soft delete, giữ file | `documents.scope`, mục 4.3 |
| F6 | Vòng đời khóa học | `draft`/`published`; cho phép gỡ công bố; người đã đăng ký vẫn truy cập; không nhận đăng ký mới; soft delete chỉ khi chưa có enrollment; sửa khóa học published không được làm mất điều kiện công bố | Mục 4.1, 4.2 |
| F7 | Lịch sử trạng thái khóa học | Bảng `course_status_histories` append-only | Mục 4.1 |
| F8 | Tích hợp AI | Gọi đồng bộ, timeout 60 giây, rate limit, key/model từ cấu hình, `503 ai_not_configured`, không tạo quiz giả, dùng Laravel HTTP Client | Mục 5 |
| F9 | Quy tắc quiz | 5–20 câu/quiz (`5 ≤ question_count ≤ 20`); 4 lựa chọn A–D; 1 đáp án đúng; có giải thích; quiz bắt buộc: **mọi** câu hỏi đều hợp lệ (`validCount === question_count === actualQuestionCount`, chốt 23/11/2026 – phương án B); `choices_json` JSON; `correct_answer` = key | `quizzes.question_count`, `questions` (mục 4.5) |
| F10 | Quiz ↔ khóa học | Một quiz khóa học chỉ thuộc một khóa học | `course_quizzes` UNIQUE(`quiz_id`) |
| F11 | Ràng buộc | MySQL CHECK + validation backend; SQLite test kiểm tra quy tắc tương đương | Mục 8 |
| F12 | DB kiểm thử MySQL | `eduai_lms_test` – **không tự tạo**, cần duyệt riêng; không chạy integration test trên `eduai_lms` | Mục 8.3 |
| F13 | Quiz của sinh viên trong P0.2 | Chỉ xem danh sách quiz của khóa học; làm bài ở P0.3 | Mục 4.4, 7 |
| F14 | Đăng ký trùng | Idempotent: trả enrollment hiện có, HTTP 200; UNIQUE(`user_id`, `course_id`) | Mục 4.6 |
| – | Học lại để ôn tập | Không tạo enrollment mới; không đổi tiến độ/điểm/chứng chỉ chính thức; bài làm ôn tập tách riêng (`submissions.attempt_type`, P0.3) | Mục 4.7 |

### 1.3 Quyết định sau review ERD v2.2 (20/11/2026)
| # | Nội dung | Quyết định | Thể hiện trong thiết kế |
|---|---|---|---|
| R1 | `documents.scope` | Giữ, hai giá trị `personal` / `course` | Mục 4.3 |
| R2 | `quizzes.question_count` | Giữ; **backend duy trì** và kiểm tra bằng số dòng thực tế trong `questions` (CHECK MySQL chỉ giới hạn 5–20, không đếm được dòng ở bảng khác) | Mục 4.5 |
| R3 | `questions.correct_answer` | CHAR(1), chỉ `A`/`B`/`C`/`D` | Mục 4.5 |
| R4 | Gỡ công bố | Bắt buộc lý do | Mục 4.1 |
| R5 | Admin và enrollment | Chỉ xem **số lượng** enrollment tổng hợp; không xem danh sách, thông tin cá nhân, tiến độ hay điểm của từng sinh viên | Mục 7 |
| R6 | Rate limit tạo quiz | 5 yêu cầu/phút cho mỗi admin | Mục 5 |
| R7 | `attempt_type` | `in_progress` → `official`; `completed` → `practice`; quiz cá nhân → `practice`; backend tự xác định; quiz khóa học bắt buộc có enrollment hợp lệ; chỉ `official` tính tiến độ, điểm, chứng chỉ | Mục 4.7 |
| R8 | Gỡ học liệu khỏi khóa học | Không xóa vật lý học liệu đã dùng; **ngừng sử dụng** (retire) thay cho gỡ: ẩn với người đăng ký mới, người đã đăng ký vẫn truy cập, giữ liên kết và tiến độ. Thêm 3 cột vào `course_documents` (không thêm migration) | Mục 4.3.1 |
| R9 | Thời gian chạy AI | Giữ F8; kiểm tra `max_execution_time` của PHP Web SAPI và timeout web server là **điều kiện trước khi triển khai P0.2c** | Mục 5.1 |

### 1.4 Quyết định chốt ERD v2.2 (20/11/2026)
| # | Nội dung | Quyết định | Thể hiện trong thiết kế |
|---|---|---|---|
| D1 | Migration 3 | **Duyệt** `course_documents.retired_at`, `retired_by`, `retired_reason` + CHECK cùng NULL/cùng có giá trị; thuộc migration tạo `course_documents`, vẫn 9 migration. Ngừng sử dụng một chiều, bắt buộc lý do; đăng ký trước thời điểm ngừng sử dụng vẫn truy cập, đăng ký sau không thấy; không xóa liên kết khi đã có enrollment; không xóa vật lý tài liệu còn liên kết | Mục 3, 4.3.1 |
| D2 | Timeout AI | **Chưa được phép triển khai P0.2c** cho tới khi xác minh 5 hạng mục; không sửa `php.ini`, Laragon, cấu hình hệ thống; không bảo đảm được 60 giây → dừng và trình phương án thay thế | Mục 5.1 |
| C1 | Tỷ lệ hoàn thành khi ngừng sử dụng học liệu | Không tính vào mẫu số; sinh viên cũ vẫn truy cập; không xóa lịch sử tiến độ; không làm giảm tỷ lệ đã ghi nhận hay mất trạng thái hoàn thành | Mục 4.3.2 |
| C2 | Quiz bắt buộc sau enrollment đầu tiên | Không đổi `is_required`; không xóa quiz bắt buộc; không đổi điều kiện cấp chứng chỉ ảnh hưởng enrollment hiện hữu; nhu cầu đổi chương trình → phiên bản khóa học trong tương lai (chưa triển khai) | Mục 4.2.1 |
| C3 | Thu hồi chứng chỉ | Admin xem mã, tên, email sinh viên, tên khóa học, ngày cấp, trạng thái, lý do, người và thời điểm thu hồi; **không** xem `final_score`/điểm cá nhân; bắt buộc lý do, có lịch sử; không xóa chứng chỉ | Mục 4.8.1 |

### 1.5 Quyết định thiết kế P0.3 (28/11/2026 – trước triển khai, chưa có migration)
Mã `P3-Dx` để không trùng D1/D2 ở mục 1.4.

| # | Nội dung | Quyết định | Thể hiện trong thiết kế |
|---|---|---|---|
| P3-D1 | Bảng `submissions` | **Sửa trực tiếp** bảng hiện có; migration có guard "dừng nếu bảng có dữ liệu", không tự xóa/chuyển dữ liệu. Đã kiểm tra chỉ đọc 28/11/2026: `submissions` = 0 dòng trên cả `eduai_lms` và `eduai_lms_test` | Mục 2, 9 |
| P3-D2 | Vòng đời bài làm | **Nộp một lần**, không có trạng thái "đang làm". Thêm `submissions.client_attempt_token` CHAR(36) với **UNIQUE(`user_id`, `client_attempt_token`)** (chốt 28/11/2026 – S5.4b-4; phạm vi token độc lập theo người dùng): cùng user + token + quiz + nội dung (đã chuẩn hóa) → trả bài nộp cũ (200), không tạo dòng mới; cùng user + token nhưng khác quiz hoặc khác nội dung → 409 xung đột idempotency, không lộ dữ liệu bài nộp | Mục 4.7 |
| P3-D3 | Số lần làm | Không giới hạn số lần làm `official`, không thời gian chờ; điểm cao nhất của từng quiz bắt buộc dùng cho điểm cuối khóa | Mục 4.7, 4.8 |
| P3-D4 | Sau khi nộp | Hiển thị câu trả lời đã chọn, đáp án đúng, đúng/sai, giải thích. Chưa xáo trộn câu hỏi/lựa chọn | Mục 4.7 |
| P3-D5 | Xác nhận hoàn thành tài liệu | Không bắt buộc đã mở/đọc nội dung; sinh viên chủ động bấm xác nhận | Mục 4.3.2 |
| P3-D6 | Học liệu thêm sau enrollment | Vẫn hiển thị và xác nhận được với sinh viên cũ nhưng **không** làm tăng mẫu số tiến độ của enrollment có trước; enrollment mới tính bình thường. Schema: **`enrollments.progress_scope_link_id`** (phương án P3 – mốc id). Enrollment mới **bắt buộc** có mốc (server gán trong transaction; không xác định được → không tạo enrollment); NULL không phải trạng thái nghiệp vụ hợp lệ (chốt S5.4b-4) | Mục 4.3.2, 4.6 |
| P3-D7 | Thời điểm xét cấp chứng chỉ | Tự động sau mỗi bài `official` được nộp và mỗi lần xác nhận hoàn thành học liệu; trong transaction, chống cấp trùng | Mục 4.8 |
| P3-D8 | Chứng chỉ | Trang HTML in/lưu PDF từ trình duyệt; **không** cài package PDF; `file_path` NULL; mã `EDUAI-YYYY-XXXXXXXX`: UNIQUE toàn bộ mã **và** phần đuôi 8 ký tự (A–Z, 0–9) UNIQUE toàn bảng kể cả khác năm; trùng → sinh lại, số lần thử có giới hạn, không bỏ qua UNIQUE (chốt S5.4b-4); chứng chỉ `revoked` không được hiển thị như còn hiệu lực | Mục 4.8 |
| P3-D9 | Admin tìm chứng chỉ | Theo mã và lọc theo khóa học | Mục 4.8.1 |
| P3-D10 | Video | Sprint cuối (P0.3-4), sau các chức năng cốt lõi | Mục 4.9, 9 |
| P3-D11 | Thứ tự triển khai | P0.3-1 (bài làm) → P0.3-2 (tiến độ tài liệu) → P0.3-3 (hoàn thành + chứng chỉ) → P0.3-4 (video) | Mục 9 |
| P3-D12 | Snapshot bài nộp (S5.4b-6) | `submission_answers` + `question_content_snapshot`, `choices_snapshot` (JSON A–D `{key, text}`), `explanation_snapshot`, `question_position`; `submissions` + `question_count_snapshot`, `correct_count` – tất cả **NOT NULL**. UNIQUE(`submission_id`, `question_id`) và UNIQUE(`submission_id`, `question_position`); kiểm tra liên dòng (số dòng, số câu đúng, điểm, vị trí liên tục, snapshot đầy đủ) do backend thực hiện trong transaction (chốt S5.4b-7). Xem lại bài cũ không phụ thuộc `questions` hiện tại. Không đổi chính sách: không sửa quiz/câu hỏi sau khi approved | Mục 4.7 |
| P3-D13 | Sequence nộp bài và retry (S5.4b-6) | Kiểm tra định dạng → tra token theo người gọi → nhánh retry dựa **hoàn toàn trên dữ liệu đã lưu** (không kiểm tra lại quiz/enrollment hiện tại, không tính lại `attempt_type`/điểm) → 200 hoặc 409; request đầu tiên: kiểm tra ngữ cảnh, transaction khóa `enrollments`, 201; đồng thời: UNIQUE, rollback, SELECT mới | Mục 4.7 |
| P3-D14 | Cấp chứng chỉ và đối soát (S5.4b-6) | `CertificateIssuer::evaluate(Enrollment)` idempotent, transaction riêng; không outbox/queue/pending; lệnh Artisan `certificates:reconcile`; nhánh retry 200 gọi lại service; nộp bài và xác nhận học liệu khóa `enrollments` trước | Mục 4.8 |
| P3-D15 | `progress_scope_link_id` NOT NULL (S5.4b-6) | Chuyển NOT NULL trong migration P0.3-2 sau backfill; guard chạy trước DDL; sửa `EnrollmentFactory` và test cùng lát cắt; kiểm thử MySQL 8.4 + SQLite | Mục 4.3.2 |
| P3-D16 | FK ghép của `submissions` (S5.4b-9) | Thêm **UNIQUE(`id`, `user_id`)** vào `enrollments` (migration **M0** riêng, chạy trước M1) để FK ghép `submissions(enrollment_id, user_id) → enrollments(id, user_id)` có khóa đích khớp đúng; không thêm `course_id` vào `submissions` | Mục 2, 4.7, 9 |
| P3-D17 | `submissions.enrollment_id` (S5.4b-9) | **NOT NULL** ở P0.3-1 cho cả `official` và `practice`; bỏ CHECK `enrollment_id IS NOT NULL OR attempt_type = 'practice'`; chưa hỗ trợ `practice` không gắn enrollment (quiz cá nhân – P0.2c, quyết định schema riêng) | Mục 4.7 |
| P3-D18 | Thứ tự idempotency (S5.4b-9) | Bước 1 chỉ kiểm tra token và định dạng cơ bản; tra token **trước** mọi kiểm tra quiz/câu hỏi. Replay: không kiểm tra quiz hiện tại, chuẩn hóa theo snapshot; ID trùng/ngoài snapshot/khác đáp án → 409; tương đương → 200, không ghi. Request mới: ID trùng/ngoài quiz → 422 | Mục 4.7 |
| P3-D19 | Race (S5.4b-9) | Trong transaction: khóa `enrollments` → **tra lại token** (đọc có khóa) → đã có thì replay, chưa có thì chấm và INSERT. Giữ UNIQUE và bắt `UniqueConstraintViolationException` bên ngoài transaction → SELECT mới → 200/409; không dựa riêng vào khóa dòng | Mục 4.7 |
| P3-D20 | Các điểm còn lại P0.3-1 (S5.4b-9) | `time_spent_seconds` 0–86.400 (gồm hai giới hạn); thứ tự câu hỏi theo `questions.id` tăng dần; vẫn làm quiz khi khóa học đã gỡ công bố (nếu đã đăng ký); P0.3-1 **chưa** gọi `CertificateIssuer` (tích hợp ở P0.3-3); script race MySQL đặt **ngoài repository** như RC1–RC9; FK `enrollment_id` ghi rõ `ON DELETE NO ACTION` (≡ restrict) | Mục 4.7, 6 |
| P3-D21 | API P0.3-1 (S5.4b-9) | Lấy đề, nộp bài, lịch sử, kết quả/xem lại – contract ở mục 4.7.1 | Mục 4.7.1 |
| P3-UI | Giao diện | Trang làm bài theo Stitch `luy_n_t_p_quiz_ai_ch_m_i_m_t_ng` (biến thể sidebar); **ẩn** thành phần không có dữ liệu thật (đồng hồ đếm ngược, AI Hint, AI Insight, tài liệu tham chiếu tự sinh, gắn cờ, độ khó/chuyên đề); điểm thang 0–100. Trang kết quả, lịch sử, tiến độ, chứng chỉ (sinh viên) và quản trị chứng chỉ chưa có Stitch → dựng theo design tokens/component hiện có, không đổi design system | – |

## 2. Trạng thái từng bảng (24 bảng nghiệp vụ)

| # | Bảng | Database `eduai_lms` (22/11, sau P0.2a) | Giai đoạn | Thay đổi |
|---|---|---|---|---|
| 1 | users | Có, 2 dòng | – | Không đổi |
| 2 | documents | Có, 0 dòng – **đã sửa P0.2a** | **P0.2a đã chạy** (+ **P0.3-4 sửa**) | P0.2a: `scope`, `material_type`, `deleted_at`, FK `user_id` cascade → restrict. P0.3-4: cột video, file metadata → nullable |
| 3 | courses | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** | Soft delete, CHECK `published_at` |
| 4 | course_status_histories | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** | Mới trong v2.2, append-only |
| 5 | course_documents | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** | UNIQUE(`course_id`, `document_id`); `retired_at`, `retired_by`, `retired_reason` (R8) |
| 6 | course_completion_requirements | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** | UNIQUE(`course_id`), 3 CHECK |
| 7 | quizzes | Có, 0 dòng – **đã sửa P0.2a** | **P0.2a đã chạy** | `created_by`, `scope`, `question_count`, cột AI + duyệt, `deleted_at`, FK `document_id` cascade → restrict |
| 8 | questions | Có, 0 dòng – **đã sửa P0.2a** | **P0.2a đã chạy** | `choices_json` VARCHAR(255) → JSON, `correct_answer` VARCHAR(255) → CHAR(1), `explanation`, FK `quiz_id` cascade → restrict |
| 9 | course_quizzes | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** | UNIQUE(`quiz_id`) (v2.1: UNIQUE(course_id, quiz_id)) |
| 10 | enrollments | **Có (P0.2a), 0 dòng** | **P0.2a đã chạy** (+ **P0.3-1 thêm UNIQUE**, **P0.3-2 thêm cột**) | UNIQUE(`user_id`, `course_id`), UNIQUE(`id`, `user_id`, `course_id`) (đích FK ghép 3 cột của `certificates`). P0.3-1 (M0, P3-D16): + **UNIQUE(`id`, `user_id`)** – đích FK ghép của `submissions`. P0.3-2: + `progress_scope_link_id` (FK `course_documents`, restrict – P3-D6, mục 4.3.2): thêm dạng nullable để backfill có guard, chuyển **NOT NULL** ngay sau khi backfill thành công (P3-D15) |
| 11 | submissions | Có, 0 dòng | **P0.3-1 sửa** | `enrollment_id` **NOT NULL** (FK ghép (`enrollment_id`, `user_id`) → `enrollments(id, user_id)`, ON DELETE NO ACTION – P3-D16, P3-D17), `attempt_type`, `client_attempt_token` CHAR(36) + UNIQUE(`user_id`, `client_attempt_token`) (P3-D2), `score` DOUBLE → DECIMAL(5,2), `time_spent_seconds` → unsigned, `question_count_snapshot`, `correct_count` (P3-D12), timestamps, FK cascade → restrict |
| 12 | submission_answers | Không tồn tại | **P0.3-1 tạo** | UNIQUE(`submission_id`, `question_id`), UNIQUE(`submission_id`, `question_position`); snapshot NOT NULL `question_content_snapshot`, `choices_snapshot`, `explanation_snapshot`, `correct_answer_snapshot`, `question_position` (P3-D12) |
| 13 | enrollment_document_progress | Không tồn tại | **P0.3-2 tạo** | UNIQUE(`enrollment_id`, `document_id`) |
| 14 | video_watch_sessions | Không tồn tại | **P0.3-4 tạo** | UNIQUE(`session_token`), UNIQUE(`active_key`) |
| 15 | video_watch_heartbeats | Không tồn tại | **P0.3-4 tạo** | UNIQUE(`session_id`, `sequence_no`) |
| 16 | certificates | Không tồn tại | **P0.3-3 tạo** | UNIQUE(`enrollment_id`), UNIQUE(`certificate_code`), UNIQUE(`certificate_code_suffix`) – mã `EDUAI-YYYY-XXXXXXXX`, `file_path` NULL (P3-D8) |
| 17 | certificate_status_histories | Không tồn tại | **P0.3-3 tạo** | Append-only |
| 18 | study_plans | Có, 0 dòng | – | Khớp |
| 19 | learning_goals | Có, 0 dòng | Cá nhân hóa/AI (sau P0.2, ngoài P0.3-1 → 4) – sửa | `course_id` (set null), `weekly_*` |
| 20 | study_activities | Không tồn tại | Cá nhân hóa/AI (ngoài P0.3-1 → 4) – tạo | |
| 21 | learning_alerts | Không tồn tại | Cá nhân hóa/AI (ngoài P0.3-1 → 4) – tạo | |
| 22 | ai_recommendations | Có, 0 dòng | Cá nhân hóa/AI (ngoài P0.3-1 → 4) – sửa | `document_id` nullable + set null, `submission_id` |
| 23 | ai_conversations | Có, 0 dòng | Cá nhân hóa/AI (ngoài P0.3-1 → 4) – sửa | `created_at` |
| 24 | ai_messages | Có, 0 dòng | Cá nhân hóa/AI (ngoài P0.3-1 → 4) – sửa | `content` TEXT → LONGTEXT |
| – | sessions, cache, cache_locks, jobs, job_batches, failed_jobs, password_reset_tokens, migrations | Có | – | Bảng framework, không thuộc ERD nghiệp vụ |

Tổng: 24 bảng nghiệp vụ trong ERD – 2 không đổi (users, study_plans); P0.2a: 3 sửa + 6 tạo (**đã chạy 22/11/2026**);
sau P0.2 (chưa có migration): 8 tạo + 6 sửa, chia thành hai nhóm:

| Nhóm | Tạo | Sửa |
|---|---|---|
| **P0.3-1 → P0.3-4** (bài làm, tiến độ, chứng chỉ, video – P3-D11) | **6**: `submission_answers`, `enrollment_document_progress`, `certificates`, `certificate_status_histories`, `video_watch_sessions`, `video_watch_heartbeats` | **2**: `submissions`, `documents` (+ thêm 1 cột vào `enrollments`, không tính là "sửa bảng" theo nghĩa của bảng trên) |
| Cá nhân hóa/AI (mục tiêu, cảnh báo, gợi ý, trò chuyện) – giai đoạn chốt riêng | **2**: `study_activities`, `learning_alerts` | **4**: `learning_goals`, `ai_recommendations`, `ai_conversations`, `ai_messages` |

Bản trước của dòng này ghi "P0.3+: 5 sửa + 8 tạo": con số 8 gộp cả 2 bảng cá nhân hóa/AI; con số 5 không tính
`documents` (bảng này đã xếp ở dòng P0.2a với ghi chú "+ P0.3 sửa"). Database `eduai_lms` hiện có 24 bảng = 16 bảng
nghiệp vụ (10 cũ + 6 mới) + 8 bảng framework (dòng "–" ở trên).

## 3. 9 migration P0.2a – ĐÃ TẠO VÀ ĐÃ CHẠY trên `eduai_lms` (22/11/2026, batch 5)

File: `backend/database/migrations/2026_11_20_000001_…` → `2026_11_20_000009_…` (thứ tự đúng như bảng dưới).
Tên ràng buộc CHECK: `chk_<bảng>_<quy_tắc>`. CHECK chỉ được tạo khi driver là `mysql`/`mariadb` (mục 8.1). Các bảng bị
sửa có **0 dòng** tại thời điểm chạy.

| # | Migration | Bảng / cột | FK, UNIQUE, index, CHECK | Ảnh hưởng dữ liệu hiện có | Rollback an toàn |
|---|---|---|---|---|---|
| 1 | `alter_documents_for_course_materials` | `documents`: + `scope` enum('personal','course') NOT NULL default `'personal'`; + `material_type` enum('document','video') NOT NULL default `'document'`; + `deleted_at` | FK `user_id`: drop cascade → tạo lại **restrict**; index (`user_id`, `scope`, `deleted_at`) | 0 dòng. Nếu có dòng: tất cả nhận `scope = 'personal'` (đúng – mọi tài liệu hiện có là tài liệu cá nhân của sinh viên) | Thứ tự bắt buộc: **bỏ FK `user_id` trước**, rồi bỏ index ghép và cột, cuối cùng tạo lại FK cascade. Lý do: MySQL có thể tự xóa index `documents_user_id_foreign` (do MySQL tạo cho FK) khi có index ghép bắt đầu bằng `user_id` và dùng index ghép cho FK → xóa index ghép khi FK còn tồn tại gây lỗi 1553 (đã xác minh trên MySQL 8.4.3). Khi tạo lại FK, MySQL tự tạo lại index cho `user_id`. Chặn rollback nếu đã có dòng `scope = 'course'`, `material_type = 'video'` hoặc `deleted_at` khác NULL (tránh trộn học liệu khóa học vào tài liệu cá nhân) |
| 2 | `create_courses_table` | `courses` (mục ERD) | FK `created_by` → users **restrict**; index (`status`, `published_at`), (`created_by`); CHECK `chk_courses_published_at`: `status <> 'published' OR published_at IS NOT NULL` | Không | Drop bảng (bị chặn bởi FK nếu migration 3/4/7/8/9 chưa rollback – đúng thứ tự ngược) |
| 3 | `create_course_documents_table` | `course_documents`: `course_id`, `document_id`, `sort_order`, `retired_at` NULL, `retired_by` NULL, `retired_reason` text NULL, timestamps | FK `course_id`, `document_id` **restrict**; FK `retired_by` → users **NO ACTION** (InnoDB xử lý như RESTRICT; không khai báo ON DELETE vì cột nằm trong CHECK – đã xác minh trên MySQL 8.4.3); UNIQUE(`course_id`, `document_id`); index (`document_id`), (`course_id`, `retired_at`, `sort_order`), (`retired_by`); CHECK `chk_course_documents_retired`: `(retired_at IS NULL) = (retired_by IS NULL) AND (retired_at IS NULL) = (retired_reason IS NULL)` | Không (bảng mới). R8/D1 (đã duyệt) chỉ thêm cột vào migration 3, **vẫn 9 migration** | Drop bảng |
| 4 | `create_course_completion_requirements_table` | `course_completion_requirements` | FK `course_id` **restrict** + UNIQUE(`course_id`); CHECK `min_final_score BETWEEN 0 AND 100`, `required_learning_material_percent BETWEEN 0 AND 100`, `video_watch_threshold_percent BETWEEN 1 AND 100` | Không | Drop bảng |
| 5 | `alter_quizzes_for_scope_and_ai_review` | `quizzes`: + `created_by` NOT NULL; + `scope` enum('personal','course') NOT NULL default `'personal'`; + `question_count` tinyint unsigned NOT NULL; + `generated_by_ai` boolean NOT NULL default true; + `ai_model` varchar(100) NULL; + `generated_at` NULL; + `review_status` enum('pending','approved','rejected') NULL; + `reviewed_by` NULL; + `reviewed_at` NULL; + `review_note` text NULL; + `deleted_at` | FK `document_id`: cascade → **restrict**; FK `created_by` → users **restrict**; FK `reviewed_by` → users **NO ACTION** (như RESTRICT; cột nằm trong CHECK); index (`scope`, `review_status`), (`created_by`), (`reviewed_by`); CHECK ở mục 4.4 | 0 dòng. **Nếu có dòng: migration dừng lại** (không tự gán `created_by`/`question_count`) – phải có phương án riêng được duyệt | Bỏ CHECK, index, FK mới, cột; `document_id` về cascade |
| 6 | `alter_questions_for_json_choices` | `questions`: `choices_json` VARCHAR(255) → JSON; `correct_answer` VARCHAR(255) → CHAR(1); + `explanation` text NOT NULL | FK `quiz_id`: cascade → **restrict**; CHECK `chk_questions_choices_count`: `JSON_TYPE(choices_json) = 'ARRAY' AND JSON_LENGTH(choices_json) = 4`; CHECK `chk_questions_correct_answer`: `correct_answer COLLATE utf8mb4_bin IN ('A','B','C','D')` (chỉ chữ hoa) | 0 dòng. Nếu có dòng không phải JSON hợp lệ/không phải A–D: ALTER thất bại → migration kiểm tra trước và dừng | Bỏ CHECK, `explanation`; đổi kiểu về VARCHAR(255) (có thể cắt dữ liệu nếu đã có JSON dài – chặn rollback khi bảng có dòng); FK về cascade |
| 7 | `create_course_quizzes_table` | `course_quizzes` | FK `course_id`, `quiz_id` **restrict**; **UNIQUE(`quiz_id`)**; index (`course_id`, `sort_order`) | Không | Drop bảng |
| 8 | `create_enrollments_table` | `enrollments` | FK `user_id`, `course_id` **restrict**; UNIQUE(`user_id`, `course_id`); UNIQUE(`id`, `user_id`, `course_id`); index (`course_id`); CHECK `(status = 'completed') = (completed_at IS NOT NULL)` | Không | Drop bảng |
| 9 | `create_course_status_histories_table` | `course_status_histories` (không có `updated_at`) | FK `course_id`, `performed_by` **restrict**; index (`course_id`, `performed_at`), (`performed_by`); CHECK mục 4.1 | Không | Drop bảng (mất lịch sử nếu đã có dữ liệu – chỉ rollback khi chưa dùng thật) |

**Lý do thứ tự:** sửa bảng cha `documents` trước (1) vì `course_documents` cần `documents.scope`; tạo `courses` (2)
trước mọi bảng tham chiếu nó (3, 4, 7, 8, 9); sửa `quizzes` (5) trước `course_quizzes` (7); `questions` (6) độc
lập nhưng đặt sau `quizzes` để nhóm thay đổi quiz; `enrollments` (8) và lịch sử (9) cuối vì chỉ phụ thuộc
`courses`. Rollback theo thứ tự ngược (9 → 1), từng migration một (`migrate:rollback --step=1`).

**Đổi FK cascade → restrict:** `dropForeign` rồi tạo lại khóa ngoại; không đụng dữ liệu nhưng thất bại nếu có dòng
mồ côi (kiểm tra trước).

**Quy trình chạy (đã áp dụng cho P0.2a):** xác nhận DB đúng tên → đếm dòng các bảng bị sửa → `migrate:status` → sao
lưu → `migrate --pretend` và rà SQL → chạy migration. Không bao giờ dùng `migrate:fresh`, `migrate:refresh`, `db:wipe`.

### 3.1 Nhật ký kiểm chứng và áp dụng P0.2a
| Ngày | Bước | Kết quả |
|---|---|---|
| 20/11/2026 | PHPUnit trên SQLite `:memory:` (chạy cả 23 migration) | 290/290 test, 1.237 assertion; script kiểm chứng migration SQLite 72/72 (FK, UNIQUE, NOT NULL, enum, rollback 9 → 1, guard) |
| 20/11/2026 | Kiểm chứng MySQL trên `eduai_lms_test` (lần 1) | Phát hiện 2 lỗi: rollback migration 1 lỗi 1553 (MySQL tự bỏ index FK khi có index ghép); `chk_quizzes_reviewed` cho lọt một trong hai cột `reviewed_*`. Thêm 2 điểm siết: `correct_answer` nhận chữ thường, `choices_json` nhận object |
| 20/11/2026 | Sửa 4 điểm (đã duyệt) | Migration 1 `down()` bỏ FK trước; thêm `(reviewed_by IS NULL) = (reviewed_at IS NULL)`; `COLLATE utf8mb4_bin`; `JSON_TYPE = 'ARRAY'` |
| 22/11/2026 | Kiểm chứng MySQL lại (reset `eduai_lms_test`) | **171/171**: 23 migration; 16 CHECK (ma trận 16 tổ hợp `reviewed_*`; JSON mảng/object/vô hướng; `correct_answer` A–D chữ hoa); FK, UNIQUE, index; guard; rollback 9 → 1 với `SHOW CREATE TABLE` của `documents`, `quizzes`, `questions` giống hệt trước migration; chạy lại 23 migration |
| 22/11/2026 | Chuẩn bị trên `eduai_lms` | Xác nhận database đích; **sao lưu bằng `mysqldump`** (file nằm ngoài repository, có SHA-256 và kiểm tra header/footer, đủ 18 `CREATE TABLE`); `migrate --pretend`: 62 câu SQL, chỉ 9 migration P0.2a, không có thao tác xóa dữ liệu |
| 22/11/2026 | **Chạy thật trên `eduai_lms`** | 9/9 DONE, batch 5; 23 migration, 24 bảng, 16 CHECK `ENFORCED`; schema 24/24 bảng giống `eduai_lms_test`; số dòng các bảng có sẵn không đổi (chỉ `migrations` 14 → 23); 6 bảng mới rỗng |

Quay lại (chỉ khi được duyệt riêng): `migrate:rollback` gỡ nguyên batch 5 (guard chặn khi đã có dữ liệu), hoặc
khôi phục từ bản sao lưu với database đích chỉ định tường minh (bản dump không chứa `CREATE DATABASE`/`USE`).

## 4. Quy tắc nghiệp vụ

### 4.1 Vòng đời khóa học và lịch sử trạng thái (F6, F7)
| Chuyển trạng thái | Ai | Điều kiện | Ghi `course_status_histories` |
|---|---|---|---|
| Tạo → `draft` | Admin | `title`, `subject` hợp lệ | `NULL → draft` |
| `draft` → `published` | Admin | Đạt toàn bộ điều kiện mục 4.2; đặt `published_at = now()` | `draft → published` |
| `published` → `draft` (gỡ công bố) | Admin | Bắt buộc lý do | `published → draft` + `reason` |
| Soft delete | Admin | **Chưa có enrollment nào**; không phải trạng thái (không ghi lịch sử trạng thái) | – |

- Gỡ công bố: sinh viên đã có enrollment (kể cả `completed`) vẫn truy cập khóa học để học/ôn tập; khóa học không còn
  trong danh mục; không nhận đăng ký mới. Sinh viên chưa đăng ký nhận **404**.
- `course_status_histories` append-only: không có `updated_at`, không có API sửa/xóa, FK restrict chặn xóa khóa học
  vật lý. CHECK: `chk_course_status_histories_changed`: `from_status IS NULL OR from_status <> to_status`;
  `chk_course_status_histories_reason`: `NOT (from_status = 'published' AND to_status = 'draft') OR reason IS NOT NULL`.
- Ghi lịch sử cùng transaction với thay đổi `courses.status`.

### 4.2 Điều kiện công bố khóa học (service backend)
Service kiểm tra trong **một transaction**, khóa bản ghi khóa học bằng `SELECT … FOR UPDATE` (`lockForUpdate`) để hai
request công bố/sửa đồng thời không vượt điều kiện. Không có tham số nào bỏ qua kiểm tra.

1. Khóa học chưa bị soft delete.
2. Đang ở `draft`.
3. `title`, `subject` hợp lệ (không rỗng, đúng giới hạn độ dài).
4. Có `course_completion_requirements` với giá trị hợp lệ (mục 8.1).
5. Có ít nhất **một** học liệu đang dùng: `course_documents.retired_at IS NULL` và `documents` có `scope = 'course'`,
   `deleted_at IS NULL`.
6. Có ít nhất **một** `course_quizzes.is_required = true`, và **mọi** quiz bắt buộc:
7. có `scope = 'course'`, `generated_by_ai = true`, `review_status = 'approved'`, `deleted_at IS NULL`;
8. có `5 ≤ question_count ≤ 20` (backend tự kiểm tra, không dựa vào CHECK MySQL) **và**
   `validCount === question_count === actualQuestionCount`: số câu thực tế bằng `question_count` và **mọi** câu đều
   hợp lệ theo mục 4.5 – chỉ một câu không hợp lệ là quiz không đạt (chốt 23/11/2026 – phương án B);
9. có `quizzes.document_id` thuộc `course_documents` của **chính** khóa học đó, liên kết đang dùng
   (`retired_at IS NULL`) và tài liệu nguồn chưa bị soft delete.

Không đạt → **422** `{ code: "course_not_publishable", failed_conditions: [...] }` (liệt kê mọi điều kiện chưa đạt).

**Khi khóa học đang `published`**, mọi thao tác sau chạy lại kiểm tra trong cùng transaction và bị từ chối (422)
nếu làm khóa học không còn đạt điều kiện: ngừng sử dụng học liệu đang dùng cuối cùng hoặc tài liệu nguồn của quiz
bắt buộc (mục 4.3.1), bỏ `is_required` của quiz bắt buộc cuối cùng, đổi `title`/`subject` thành không hợp lệ, làm
sai `course_completion_requirements`.

### 4.2.1 Khóa điều kiện cấp chứng chỉ sau enrollment đầu tiên (C2 – đã duyệt)
Từ khi khóa học có **enrollment đầu tiên** (bất kể khóa học đang `published` hay đã gỡ công bố), backend từ chối
(422 `course_structure_locked`) mọi thao tác thay đổi điều kiện cấp chứng chỉ của enrollment hiện hữu:

| Bị khóa | Chi tiết |
|---|---|
| `course_quizzes.is_required` | Không đổi giá trị của **bất kỳ** dòng nào (không thêm quiz bắt buộc, không bỏ cờ bắt buộc) |
| Quiz bắt buộc | Không soft delete quiz; không xóa dòng `course_quizzes` của nó; không đổi `quizzes.document_id` của nó; không ngừng sử dụng tài liệu nguồn của nó (4.3.1) |
| Dòng liên kết của quiz bắt buộc | Không đổi `course_quizzes.course_id` (chuyển quiz sang khóa học khác) hay `course_quizzes.quiz_id` (thay quiz bắt buộc bằng quiz khác qua việc sửa dòng liên kết) |
| `course_completion_requirements` | Không đổi `min_final_score`, `required_learning_material_percent`, `video_watch_threshold_percent`; không xóa |
| Dòng liên kết của quiz **không bắt buộc** | Không gỡ (DELETE `course_quizzes`) – chốt sau P0.2b-4 (23/11/2026) |
| Liên kết học liệu | Không **gắn học liệu đã có** (`POST …/materials/attach`); không gỡ hẳn liên kết (DELETE `course_documents`, mục 4.3.1) |

Vẫn được phép (không đổi điều kiện cấp chứng chỉ): sửa `title`, `description`, `level`, ảnh bìa; thêm quiz **không bắt
buộc** đã duyệt; **tải lên** học liệu mới (`POST …/materials`) và **sắp xếp** học liệu/quiz (`sort_order`); ngừng sử dụng
học liệu theo 4.3.1; gỡ công bố/công bố lại.

Chống race condition: tạo enrollment (4.6) và mọi thao tác ở bảng trên đều chạy trong transaction có
`lockForUpdate` trên dòng `courses`, rồi mới kiểm tra `EXISTS enrollments` → không thể vừa đăng ký vừa đổi quiz bắt
buộc cùng lúc. Không thêm cột/bảng: trạng thái "đã khóa" suy ra từ việc có enrollment. Thứ tự khóa đầy đủ và kết quả
kiểm thử trên MySQL: mục 4.2.2.

### 4.2.2 Thứ tự khóa và kiểm thử race condition (P0.2b – RC1–RC9)
Mọi thao tác thay đổi cấu trúc khóa học, đăng ký, công bố/gỡ công bố chạy trong **một transaction** và khóa theo thứ tự:

```
courses (lockForUpdate, CourseStructureGuard) → dòng liên kết của chính khóa học (course_documents / course_quizzes)
  → documents (lockForUpdate) → quizzes
```

- Tạo enrollment khóa dòng `courses` trước, sau đó mới kiểm tra lại `published` và enrollment hiện có; trùng
  UNIQUE(`user_id`, `course_id`) → đọc lại enrollment (200).
- Gắn học liệu đã có: `courses` (khóa học đích) → `documents`. Gắn quiz: `courses` → `quizzes`; UNIQUE(`quiz_id`) là
  lớp chặn cuối (409).
- **Đọc có khóa sau khi chờ khóa bảng khác:** MySQL mặc định REPEATABLE READ – phép đọc thường dùng read view tạo từ
  phép đọc thường đầu tiên của transaction. Phép kiểm tra chạy **sau** khi đã chờ khóa một dòng của bảng khác phải là
  **đọc có khóa** (`sharedLock`/`lockForUpdate` → luôn đọc bản commit mới nhất) nếu kết quả quyết định việc ghi và không
  có ràng buộc UNIQUE thay thế. Áp dụng: gỡ hẳn liên kết học liệu (4.3.1) kiểm tra "tài liệu còn liên kết
  `course_documents` nào / còn quiz tham chiếu (kể cả quiz đã xóa mềm)" bằng `… lock in share mode` sau khi khóa
  `documents`. Phép khóa này chỉ khóa các mục của chính tài liệu trên chỉ mục `document_id` (và các dòng quiz tham chiếu
  nó), chặn thêm liên kết mới tới tài liệu cho tới khi transaction kết thúc, không khóa tài liệu khác.

Kiểm thử race condition trên MySQL `eduai_lms_test` (23/11/2026; hai tiến trình PHP, hai kết nối độc lập, gọi đúng service
của ứng dụng; chờ khóa xác nhận qua `performance_schema.data_lock_waits`; dữ liệu thử có dấu riêng, đã dọn):

| # | Kịch bản | Kết quả |
|---|---|---|
| RC1 | Hai lần đăng ký cùng sinh viên/khóa học | Đúng 1 enrollment; một bên 201, một bên nhận bản ghi cũ |
| RC2 | Đăng ký và gỡ công bố đồng thời (hai thứ tự) | Đăng ký trước → hợp lệ; gỡ công bố trước → đăng ký 404 |
| RC3 | Đăng ký và đổi `is_required` / điều kiện hoàn thành (hai thứ tự) | Không có thay đổi C2 nào commit sau khi đã có enrollment |
| RC4 | Ngừng sử dụng đồng thời hai học liệu đang dùng cuối cùng | Có enrollment → chỉ một thành công; đối chứng không enrollment → cả hai |
| RC5 | Gắn cùng một quiz vào hai khóa học | Đúng 1 liên kết; bên còn lại 409 (do UNIQUE `quiz_id`) |
| RC6 | Gắn cùng một học liệu vào cùng khóa học | Đúng 1 liên kết; bên còn lại 409 |
| RC7 | Một bên lỗi sau khi ghi, bên kia đang chờ | Rollback đầy đủ; bên chờ tạo bản ghi đúng |
| RC8 | Gỡ tài liệu D khỏi khóa học A đồng thời gắn D vào khóa học B | **Phát hiện lỗi** trước khi sửa (D bị soft delete dù còn liên kết đang dùng ở B – do read view cũ); đạt sau khi chuyển sang đọc có khóa; chiều ngược lại: gắn bị từ chối (422) |
| RC9 | Hai lần gỡ cùng tài liệu khỏi hai khóa học | 30/30 lượt không deadlock/timeout; tài liệu soft delete đúng một lần |

SQLite (PHPUnit) không mô phỏng được read view/khóa dòng: lỗi RC8 chỉ tái hiện và kiểm chứng được trên MySQL.

**Ghi nhận cho tương lai (chưa thiết kế, chưa duyệt):** nhu cầu thay đổi chương trình học sau khi đã có người học
cần cơ chế **phiên bản khóa học** (versioning). Không triển khai trong P0.2/P0.3; hiện tại muốn đổi chương trình thì
tạo khóa học mới.

### 4.3 Học liệu cá nhân và học liệu khóa học (F5)
| | `documents.scope = 'personal'` | `documents.scope = 'course'` |
|---|---|---|
| Ai tạo | Sinh viên (API `/api/documents` hiện có) | Admin (API admin, P0.2b) |
| `user_id` | Sinh viên chủ sở hữu | Admin tải lên |
| Ai truy cập | Chỉ chủ sở hữu | Admin; sinh viên có enrollment của khóa học chứa học liệu |
| Gắn vào khóa học | **Không bao giờ** (backend chặn) | Qua `course_documents` |
| Xóa | Chưa có quiz (kể cả quiz đã soft delete) hoặc dữ liệu liên quan → **xóa bản ghi + file vật lý**; đã có → **soft delete**, giữ file và dữ liệu lịch sử, ẩn khỏi danh sách | Không xóa vật lý, không xóa file. Khi gỡ liên kết (4.3.1), soft delete **chỉ khi không còn dòng `course_documents` nào** trỏ tới (kể cả dòng đã ngừng sử dụng) **và không còn quiz nào tham chiếu (kể cả quiz đã soft delete)**; kiểm tra bằng đọc có khóa (4.2.2). Học liệu lỗi trong khóa học → ngừng sử dụng (4.3.1) |

- API tài liệu cá nhân phải lọc **cả** `user_id = người gọi` **và** `scope = 'personal'`, bỏ bản ghi đã soft delete.
- "Dữ liệu liên quan" ở P0.2 là `quizzes`; từ P0.3 gồm thêm `study_activities`, `ai_recommendations`.

### 4.3.1 Ngừng sử dụng học liệu trong khóa học (R8 – **đã duyệt** 20/11/2026, D1)
**ERD v2.2 ban đầu chưa đủ:** `course_documents` chỉ có `course_id`, `document_id`, `sort_order`; muốn ẩn học liệu
thì phải xóa liên kết (mất lịch sử) hoặc soft delete `documents` (ẩn với **mọi** sinh viên, kể cả người đã đăng ký).
**Thay đổi đã duyệt:** thêm vào `course_documents` 3 cột `retired_at`, `retired_by` (FK users, restrict),
`retired_reason`, cùng CHECK "cùng NULL hoặc cùng có giá trị". Không thêm bảng, không thêm migration (cột nằm trong
migration 3 – tạo bảng mới, vẫn đúng kế hoạch 9 migration), không đụng dữ liệu hiện có.

| Thao tác | Điều kiện | Kết quả |
|---|---|---|
| Ngừng sử dụng (retire) | Admin; bắt buộc lý do; liên kết đang dùng; không được ngừng sử dụng **học liệu đang dùng cuối cùng** khi khóa học `published` **hoặc đã có enrollment**; không được ngừng sử dụng **tài liệu nguồn của quiz bắt buộc** khi khóa học `published` hoặc đã có enrollment (mục 4.2, 4.2.1) | Đặt `retired_at = now()`, `retired_by`, `retired_reason`. **Một chiều** (không khôi phục; muốn dùng lại thì gắn học liệu mới) |
| Gỡ hẳn liên kết (DELETE) | Khóa học **chưa có enrollment nào**; không phải tài liệu nguồn của quiz **bắt buộc** (mọi trạng thái); khóa học `published` → không gỡ học liệu đang dùng cuối cùng. Nguồn của quiz **không bắt buộc** vẫn được gỡ (kiểm tra nguồn khi gắn quiz/đặt bắt buộc – 4.4) | Xóa đúng dòng `course_documents` của khóa học này; tài liệu soft delete theo điều kiện 4.3; file giữ nguyên |
| Tải lên học liệu mới (`POST …/materials`) | Admin; khóa học chưa xóa mềm; PDF/DOCX/PPTX/TXT ≤ 20 MB; được phép cả sau enrollment (4.2.1) | File trên disk private `course-materials/{course_id}/{uuid}.{ext}`; tạo `documents` (`scope = 'course'`, `material_type = 'document'`, `subject` theo khóa học) + `course_documents` trong một transaction |
| Gắn học liệu đã có (`POST …/materials/attach`, P0.2b-3) | Admin; khóa học **chưa có enrollment** (4.2.1); `documents.scope = 'course'`, chưa soft delete, file hợp lệ (đúng `course-materials/{id}/`, là file thật trên disk); chưa gắn vào khóa học này | Chỉ tạo dòng `course_documents`; không tạo/sao chép/di chuyển tài liệu hay file, không đổi `user_id`, `scope`, `file_path`, `subject`. Tài liệu cá nhân/đã xóa/không tồn tại → 422 cùng một thông báo; đã gắn → 409 |
| Thay thế học liệu lỗi | – | Tải học liệu mới, gắn vào khóa học, rồi ngừng sử dụng học liệu cũ |

Quyền xem học liệu của một enrollment (backend, mọi API học liệu khóa học):

```
course_documents.retired_at IS NULL
OR enrollments.enrolled_at < course_documents.retired_at
```

- Người đăng ký **sau** thời điểm ngừng sử dụng: không thấy học liệu đó.
- Người đã đăng ký **trước** đó: vẫn thấy và truy cập (kể cả khi khóa học đã gỡ công bố); tiến độ
  (`enrollment_document_progress`, P0.3) không bị xóa hay đổi.
- Admin vẫn thấy mọi liên kết (kèm trạng thái ngừng sử dụng).
- Liên kết, học liệu và file đều được giữ; FK restrict chặn xóa `documents` khi còn liên kết.
- Học liệu ngừng sử dụng không được dùng làm nguồn cho quiz AI mới.

### 4.3.2 Tỷ lệ hoàn thành học liệu khi có học liệu ngừng sử dụng (C1 – đã duyệt, triển khai P0.3)
Quy tắc đã duyệt: học liệu ngừng sử dụng **không tính vào mẫu số**; sinh viên cũ vẫn truy cập; không xóa lịch sử tiến
độ; **không làm giảm** tỷ lệ đã ghi nhận, không làm mất trạng thái hoàn thành.

Áp dụng nguyên văn "bỏ học liệu ngừng sử dụng khỏi cả tử số và mẫu số" sẽ **làm giảm** tỷ lệ khi học liệu bị ngừng
sử dụng là học liệu sinh viên **đã hoàn thành** (ví dụ 1/2 = 50% → ngừng sử dụng học liệu đã xong → 0/1 = 0%). Vì vậy
dùng định nghĩa sau cho một enrollment E (tính ở backend, chỉ trên các liên kết E được xem – mục 4.3.1):

| Tập | Định nghĩa |
|---|---|
| Học liệu đang dùng | `course_documents.retired_at IS NULL` |
| Học liệu ngừng sử dụng E đã hoàn thành | `retired_at IS NOT NULL` và `enrollment_document_progress.is_completed = true` của E (hoàn thành trước hay sau thời điểm ngừng sử dụng đều được, vì E vẫn truy cập được) |
| **Mẫu số** D(E) | Học liệu đang dùng **+** học liệu ngừng sử dụng E đã hoàn thành |
| **Tử số** N(E) | Số học liệu trong D(E) mà E đã hoàn thành |
| Tỷ lệ | `floor(N(E) / D(E) × 100)` |

Hệ quả:
- Học liệu ngừng sử dụng mà E **chưa** hoàn thành: không tính (không bắt học học liệu lỗi) → tỷ lệ chỉ tăng hoặc giữ nguyên.
- Học liệu ngừng sử dụng mà E **đã** hoàn thành: vẫn ở cả tử và mẫu → tỷ lệ không giảm.
- Ví dụ: E hoàn thành A, chưa xong B (1/2 = 50%). Ngừng sử dụng A → D = {B, A}, N = 1 → 50%. Ngừng sử dụng B → D = {A}, N = 1 → 100%.
- `D(E) ≥ 1` luôn đúng: không được ngừng sử dụng học liệu đang dùng cuối cùng khi khóa học đã có enrollment (4.3.1).
- `enrollment_document_progress` không bao giờ bị xóa hay đặt lại `is_completed = false`.

Enrollment đã `completed` và enrollment đang `in_progress` không mâu thuẫn:
| Enrollment | Cách dùng tỷ lệ |
|---|---|
| `in_progress` | Tính trực tiếp theo công thức trên mỗi lần kiểm tra điều kiện (P0.3) |
| `completed` | **Không tính lại** để quyết định trạng thái: `status = 'completed'` không bao giờ quay về `in_progress`; tỷ lệ đã ghi nhận nằm trong snapshot `certificates.learning_material_percent` và không đổi khi học liệu bị ngừng sử dụng, thêm mới hay khóa học bị gỡ công bố. Ôn tập không đổi tiến độ (4.7) |

**Học liệu thêm sau enrollment (P3-D6 – đã chốt 28/11/2026, trước đây là điểm ngỏ mục 11 #2):** học liệu thêm vào
khóa học **sau** thời điểm một enrollment được tạo vẫn hiển thị và vẫn xác nhận hoàn thành được với enrollment đó, nhưng
**không** thuộc mẫu số (và tử số) tiến độ của enrollment đó; enrollment tạo sau tính học liệu này bình thường.

Schema (phương án P3 – mốc id): `enrollments.progress_scope_link_id` BIGINT UNSIGNED, FK → `course_documents(id)`
**restrict**. Migration P0.3-2 thêm cột ở dạng nullable (để backfill có guard), rồi chuyển **NOT NULL** khi backfill
thành công (xem đánh giá bên dưới).
- **Chỉ backend gán**, một lần, khi tạo enrollment: trong cùng transaction tạo enrollment, **sau khi** khóa dòng
  `courses` (4.6), gán `MAX(course_documents.id)` của khóa học (mọi liên kết, kể cả đã ngừng sử dụng). Không nhận từ
  client, không có API sửa, không đổi về sau.
- **Enrollment mới bắt buộc có mốc** (chốt S5.4b-4): NULL **không** phải trạng thái nghiệp vụ hợp lệ. Không xác định
  được mốc (khóa học không có liên kết nào) → **không tạo enrollment** (rollback, lỗi; thực tế không xảy ra với khóa học
  `published` – điều kiện công bố 5).
- Thêm học liệu (`POST …/materials` – tải lên mới; gắn học liệu đã có bị khóa sau enrollment theo 4.2.1) cũng khóa dòng
  `courses` trước khi tạo `course_documents` (đúng thứ tự 4.2.2; `CourseMaterialService::upload` hiện đã làm vậy) → tạo
  enrollment và thêm học liệu chạy tuần tự, `id` liên kết tăng đúng thứ tự commit, không mơ hồ như so sánh thời điểm
  (TIMESTAMP chỉ chính xác tới giây).
- Liên kết trỏ tới phải thuộc **cùng khóa học** với enrollment (backend kiểm tra; không biểu diễn được bằng FK đơn).
- Nếu phát hiện enrollment thiếu mốc (NULL – chỉ có thể là dữ liệu lỗi trước khi cột là NOT NULL): **không** tính tiến
  độ và **không cấp chứng chỉ**; không tự gán mốc ở thời điểm xét.
- Phạm vi tiến độ của E = các liên kết E **được xem** (4.3.1) **và** `course_documents.id ≤ E.progress_scope_link_id`.
  Các tập D(E), N(E) ở bảng trên chỉ lấy trong phạm vi này (C1 giữ nguyên trong phạm vi).
- `D(E) ≥ 1` vẫn đúng: mọi liên kết trong phạm vi tồn tại vĩnh viễn (không gỡ hẳn được sau enrollment – 4.2.1) và không
  được ngừng sử dụng học liệu đang dùng cuối cùng khi đã có enrollment (4.3.1).
- **Backfill enrollment có sẵn (migration P0.3-2, chốt S5.4b-4):** với mỗi enrollment E của khóa học C, xét **mọi**
  liên kết `course_documents` của C (kể cả đã ngừng sử dụng):
  - B = liên kết có `created_at < E.enrolled_at`; A = liên kết có `created_at > E.enrolled_at`;
  - mốc = `MAX(B.id)`;
  - migration **dừng toàn bộ** (không ghi dòng nào, không tự đoán) nếu: B rỗng (không có liên kết phù hợp); có liên kết
    của C với `created_at IS NULL`; có liên kết với `created_at = E.enrolled_at`; hoặc **không chứng minh được** thứ tự
    id khớp thứ tự thời gian (tồn tại liên kết trong A có `id < MAX(B.id)`);
  - **không** dùng `MAX(id)` hiện tại của khóa học thay cho lịch sử.
  Khi dừng: báo danh sách enrollment không xác định được mốc (chỉ id), chờ phương án riêng được duyệt.
- **NOT NULL sau backfill (P3-D15, chốt S5.4b-6):** chuyển `progress_scope_link_id` sang NOT NULL **trong cùng migration
  P0.3-2**, sau khi backfill thành công và xác minh không còn dòng NULL. Thứ tự trong migration:
  1. tính mốc cho mọi enrollment theo guard ở trên – **chỉ đọc, trước mọi DDL** (DDL của MySQL tự commit; guard thất bại
     → dừng khi schema chưa đổi);
  2. thêm cột nullable + FK restrict;
  3. UPDATE mốc đã tính, kiểm tra lại không còn NULL;
  4. đổi cột sang NOT NULL;
  5. `down()`: bỏ NOT NULL, FK, cột.
  - Lợi: database bảo đảm "enrollment luôn có mốc", không phụ thuộc riêng backend.
  - Điều kiện cùng lát cắt P0.3-2: code tạo enrollment gán mốc, **`EnrollmentFactory`** (hiện tạo khóa học không có
    học liệu, không gán mốc) và **các test đang dùng factory này** phải được sửa cùng lúc; migration và code triển khai
    đồng bộ (code P0.2b chưa gán mốc sẽ bị database từ chối).
  - Kiểm thử: MySQL 8.4 (`eduai_lms_test`) và SQLite (PHPUnit) – đổi cột có FK sang NOT NULL, rollback.

Xác nhận hoàn thành tài liệu (P3-D5): không bắt buộc đã mở/đọc nội dung; sinh viên chủ động bấm xác nhận.

### 4.4 Quiz do AI tạo và quy trình duyệt (F1, F2, F13)
`created_by` là **người yêu cầu** tạo quiz (admin với quiz khóa học, sinh viên với quiz cá nhân); `generated_by_ai`
và `ai_model` mô tả AI. Không có endpoint tạo quiz thủ công hay thêm/sửa/xóa câu hỏi.

```
AI tạo xong ──▶ pending ──(admin duyệt)──▶ approved
                   │
                   └────(admin từ chối + lý do)──▶ rejected ──▶ admin yêu cầu AI tạo quiz MỚI
```

- Chuyển trạng thái **một chiều**, chỉ admin, chỉ từ `pending`; dùng UPDATE có điều kiện
  `WHERE review_status = 'pending'` để hai admin không duyệt/từ chối cùng lúc.
- Duyệt: `reviewed_by`, `reviewed_at` bắt buộc; `review_note` tùy chọn. Từ chối: `review_note` bắt buộc (1–1000 ký tự).
- Quiz bị từ chối được **giữ lại** làm lịch sử (không xóa), không hiển thị cho sinh viên, không thể bắt buộc.
- Chỉ quiz `approved` đạt điều kiện 8 của mục 4.2 (`5 ≤ question_count ≤ 20`, mọi câu hợp lệ) mới được đặt `course_quizzes.is_required = true` (backend kiểm tra
  khi đặt cờ – MySQL không ràng buộc được giữa hai bảng). Vì `approved` là trạng thái cuối, quiz đã là bắt buộc
  không thể quay về `pending`/`rejected`; quiz đang bắt buộc không được soft delete.
- Sau enrollment đầu tiên, `is_required` của mọi quiz trong khóa học bị khóa (4.2.1).
- Quiz cá nhân (`scope = 'personal'`): `review_status`, `reviewed_by`, `reviewed_at`, `review_note` đều NULL; chỉ
  `created_by` truy cập; admin không xem; không gắn vào khóa học. (Schema hỗ trợ; API quiz cá nhân ngoài P0.2.)
- Sinh viên (P0.2): chỉ thấy danh sách quiz `approved`, chưa xóa của khóa học đã đăng ký: tiêu đề, số câu,
  bắt buộc hay không. Không thấy câu hỏi, đáp án, giải thích, `ai_model`, dữ liệu duyệt. Làm bài: P0.3.

CHECK trên `quizzes`:
| Tên | Biểu thức |
|---|---|
| `chk_quizzes_question_count` | `question_count BETWEEN 5 AND 20` |
| `chk_quizzes_ai_metadata` | `generated_by_ai = 0 OR (ai_model IS NOT NULL AND generated_at IS NOT NULL)` |
| `chk_quizzes_scope_review` | `(scope = 'course') = (review_status IS NOT NULL)` |
| `chk_quizzes_reviewed` | `(COALESCE(review_status, 'none') IN ('approved','rejected')) = (reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL) AND (reviewed_by IS NULL) = (reviewed_at IS NULL)` – `pending` hoặc NULL ⇒ `reviewed_by`, `reviewed_at` đều NULL; `approved`/`rejected` ⇒ đều có giá trị; hai cột luôn cùng NULL hoặc cùng có giá trị (vế thứ hai bổ sung sau kiểm chứng MySQL 20/11/2026: thiếu nó thì `pending`/NULL kèm chỉ một trong hai cột vẫn lọt) |
| `chk_quizzes_reject_note` | `review_status <> 'rejected' OR review_note IS NOT NULL` |
| `chk_quizzes_course_ai` | `scope <> 'course' OR generated_by_ai = 1` |

### 4.5 Câu hỏi (F9)
- Mỗi quiz 5–20 câu: `5 ≤ question_count ≤ 20`, kiểm tra **ở backend** (SQLite và MySQL cho cùng kết quả; CHECK
  MySQL chỉ là lớp bảo vệ thêm).
- Quiz hợp lệ khi `validCount === question_count === actualQuestionCount` (`actualQuestionCount` = số dòng
  `questions`, `validCount` = số câu đạt mọi tiêu chuẩn bên dưới). Một câu không hợp lệ → cả quiz không hợp lệ;
  không lấy riêng các câu hợp lệ, không bỏ qua câu lỗi.
- Tiêu chuẩn một câu hợp lệ:
  - `content` không rỗng (sau khi bỏ khoảng trắng);
  - `choices_json` là mảng đúng 4 phần tử, key đúng `A`, `B`, `C`, `D` theo thứ tự (chữ hoa, không thiếu, không thừa);
  - `text` của từng lựa chọn không rỗng; 4 `text` không trùng nhau sau khi chuẩn hóa khoảng trắng (gộp khoảng trắng
    liên tiếp, bỏ đầu/cuối) và so sánh không phân biệt hoa thường;
  - `correct_answer` đúng một trong `A`, `B`, `C`, `D` (chữ hoa; chữ thường hoặc giá trị khác bị từ chối);
  - `explanation` không rỗng.
- `quizzes.question_count` là **dữ liệu do backend duy trì** (R2):
  - ghi trong **cùng transaction** với các dòng `questions`, bằng đúng số câu đã lưu;
  - không có API thêm/sửa/xóa câu hỏi, nên sau khi lưu số dòng không đổi;
  - backend kiểm tra lại `question_count = COUNT(questions)` khi duyệt quiz, khi đặt `is_required` và khi công bố
    khóa học; lệch → coi quiz không hợp lệ (không duyệt/không cho bắt buộc/không công bố);
  - CHECK MySQL `chk_quizzes_question_count` chỉ giới hạn giá trị 5–20, **không** đếm được số dòng ở bảng
    `questions`; test backend phải có ca lệch số câu.
- `choices_json`: mảng đúng 4 phần tử theo thứ tự A–D, `text` không rỗng, không trùng nhau:

  ```json
  [{"key":"A","text":"..."},{"key":"B","text":"..."},{"key":"C","text":"..."},{"key":"D","text":"..."}]
  ```
- `correct_answer`: CHAR(1), key của đáp án đúng duy nhất (`A`/`B`/`C`/`D`, R3). Vì `choices_json` luôn đủ 4 key
  A–D theo thứ tự (backend kiểm tra), mọi giá trị hợp lệ của `correct_answer` đều trỏ tới một lựa chọn có thật.
- `explanation`: bắt buộc, không rỗng.
- MySQL kiểm tra: JSON hợp lệ (kiểu cột `JSON`), là **mảng** (`JSON_TYPE = 'ARRAY'` – object 4 khóa hay giá trị
  vô hướng bị từ chối) có đúng 4 phần tử (`JSON_LENGTH = 4`); `correct_answer` so sánh nhị phân
  (`COLLATE utf8mb4_bin`) nên chỉ nhận `A`–`D` chữ hoa (collation cột `utf8mb4_unicode_ci` không phân biệt hoa
  thường). Cấu trúc từng phần tử (`key`, `text`) vẫn do backend kiểm tra.

### 4.6 Đăng ký khóa học (F14)
- Chỉ `student`; chỉ khóa học `published`, chưa soft delete.
- Đã có enrollment → trả enrollment hiện có, **HTTP 200**; lần đầu → tạo mới, HTTP 201.
- Hai request đồng thời: UNIQUE(`user_id`, `course_id`) chặn bản ghi thứ hai; backend bắt lỗi unique, đọc lại và trả
  enrollment hiện có (200).
- Tạo enrollment chạy trong transaction có `lockForUpdate` trên dòng `courses` (kiểm tra lại `published`, chưa xóa)
  để không chạy song song với thao tác công bố/gỡ công bố hay thay đổi bị khóa ở 4.2.1.
- Không có API hủy/xóa enrollment. `status = 'completed'` chỉ được đặt bởi logic hoàn thành ở P0.3.
- P0.3-2 (P3-D6): trong cùng transaction tạo enrollment, sau khi khóa `courses`, backend gán
  `progress_scope_link_id = MAX(course_documents.id)` của khóa học (mục 4.3.2). Không xác định được mốc → không tạo
  enrollment. Đăng ký lại (200) không đổi giá trị này.

### 4.7 Học lại để ôn tập
| Quy tắc | Cách bảo đảm |
|---|---|
| Không tạo enrollment mới | UNIQUE(`user_id`, `course_id`); đăng ký lại trả enrollment cũ (F14) |
| Không reset tiến độ chính thức | P0.3: sau khi enrollment `completed`, không thay đổi `is_completed`, `completed_at`, `completion_method` của `enrollment_document_progress` |
| Không đổi điểm chính thức | Điểm chứng chỉ chỉ tính từ `submissions.attempt_type = 'official'` |
| Không đổi/thu hồi/cấp lại chứng chỉ | UNIQUE(`certificates.enrollment_id`); ôn tập không gọi logic cấp chứng chỉ |
| Được xem lại tài liệu, video, nội dung | Quyền truy cập dựa trên enrollment (mọi trạng thái), kể cả khóa học đã gỡ công bố |
| Được làm lại quiz | P0.3: tạo `submissions` mới với `attempt_type = 'practice'` |
| Phân biệt kết quả ôn tập và chính thức | Cột `submissions.attempt_type` enum('official','practice'), không có giá trị mặc định – backend tự xác định |
| Không dùng kết quả ôn tập cho hoàn thành/chứng chỉ | Truy vấn điều kiện lọc `attempt_type = 'official'` |
| Không ghi đè lịch sử chính thức | Mỗi lượt làm là một dòng mới; không có API sửa/xóa bài làm |

Quy tắc `attempt_type` (đã duyệt, R7) – **backend tự xác định, không nhận từ client**:
| Loại quiz | Điều kiện | `enrollment_id` | `attempt_type` |
|---|---|---|---|
| Quiz khóa học | Enrollment của **chính** người làm, quiz thuộc khóa học của enrollment, enrollment `in_progress` | id enrollment | `official` |
| Quiz khóa học | Như trên, enrollment `completed` | id enrollment | `practice` |
| Quiz khóa học | Không có enrollment hợp lệ | – | **Từ chối** (403/404), không tạo bài làm |
| Quiz cá nhân | Người làm = `quizzes.created_by` | NULL | `practice` – **chưa hỗ trợ ở P0.3-1** (xem dưới) |

Chỉ `official` được tính vào tiến độ, điểm và điều kiện cấp chứng chỉ.

**`enrollment_id` NOT NULL ở P0.3-1 (P3-D17, chốt S5.4b-9):** trong phạm vi P0.3-1 mọi lượt làm đều thuộc một enrollment
(`official` khi enrollment `in_progress`, `practice` khi enrollment `completed`), nên `submissions.enrollment_id` là
**NOT NULL** cho cả hai loại và **bỏ** CHECK `enrollment_id IS NOT NULL OR attempt_type = 'practice'` (không còn cần).
Lượt `practice` của quiz cá nhân (dòng cuối bảng R7, `enrollment_id` NULL) **không** được hỗ trợ ở P0.3-1; quiz cá nhân
phụ thuộc P0.2c và cần quyết định schema riêng khi triển khai (ví dụ cho phép NULL trở lại kèm CHECK theo loại quiz).

Khóa ngoại ghép (`enrollment_id`, `user_id`) → `enrollments(id, user_id)` bảo đảm bài làm thuộc enrollment của chính
người làm. Cột đích cần một khóa UNIQUE **khớp đúng** hai cột (SQLite báo *foreign key mismatch*; MySQL 8.4 với
`restrict_fk_on_non_standard_key = ON` mặc định không cho FK trỏ tới khóa không UNIQUE hoặc chỉ khớp một phần) →
**thêm UNIQUE(`id`, `user_id`) vào `enrollments`** (migration M0, P3-D16). UNIQUE(`id`, `user_id`, `course_id`) sẵn có
vẫn giữ làm đích FK 3 cột của `certificates` (P0.3-3). Không thêm `course_id` vào `submissions` chỉ để khớp chỉ mục.
FK khai báo **không có ON DELETE** (= `NO ACTION`, InnoDB xử lý như RESTRICT – không xóa được enrollment còn bài làm),
cùng cách làm với các FK trên cột nằm trong CHECK của P0.2a (mục 6).
**Phần này là hạng mục P0.3-1** (cột chưa tồn tại; bảng `submissions` hiện chưa có `enrollment_id`).

**Nộp bài một lần và chống nộp trùng (P3-D2, P3-D3, P3-D4 – P0.3-1):**
- Không có trạng thái "đang làm": sinh viên lấy đề (không có đáp án, giải thích), làm trên trình duyệt, nộp **toàn bộ**
  câu trả lời trong **một** request; server chấm trong cùng transaction và ghi `submissions` + `submission_answers`.
- `submissions.client_attempt_token` CHAR(36) NOT NULL (UUID) với **UNIQUE(`user_id`, `client_attempt_token`)** (chốt
  S5.4b-4): client sinh một UUID cho mỗi lần nộp, gửi lại đúng token đó khi retry; phạm vi token **độc lập theo người
  dùng** (hai người dùng trùng token là hai bài nộp khác nhau). **Mọi** truy vấn theo token đều lọc
  `user_id = người đăng nhập` → không bao giờ đọc/trả bài nộp của người khác.
- **Snapshot tại thời điểm nộp (P3-D12, chốt S5.4b-6):** bài nộp tự chứa đủ dữ liệu để xem lại, **không phụ thuộc** nội
  dung hiện tại của `questions`/`quizzes`. Chính sách không đổi: không có chức năng sửa quiz/câu hỏi sau khi approved;
  snapshot là lớp bảo vệ lịch sử cho tương lai.
  - `submissions`: + `question_count_snapshot` TINYINT UNSIGNED NOT NULL (số câu của quiz lúc nộp), + `correct_count`
    TINYINT UNSIGNED NOT NULL.
  - `submission_answers`: + `question_content_snapshot` TEXT NOT NULL, + `choices_snapshot` JSON NOT NULL (mảng 4 phần
    tử `{key, text}` theo thứ tự A–D – cùng cấu trúc `questions.choices_json`), + `explanation_snapshot` TEXT NOT NULL,
    + `question_position` TINYINT UNSIGNED NOT NULL (thứ tự hiển thị lúc làm bài, 1…n); giữ `correct_answer_snapshot`
    CHAR(1) **NOT NULL**, `is_correct` BOOLEAN NOT NULL; `selected_answer` CHAR(1) **nullable** (NULL = câu bỏ qua).
    Tóm tắt NOT NULL (chốt S5.4b-7): `submissions.question_count_snapshot`, `submissions.correct_count`,
    `submission_answers.question_content_snapshot`, `choices_snapshot`, `explanation_snapshot`, `question_position`,
    `correct_answer_snapshot` đều **NOT NULL**; các cột cũ ngoài phạm vi không đổi.
  - **Ràng buộc UNIQUE trong một bài nộp (chốt S5.4b-7)** – đều là UNIQUE **ghép với `submission_id`**, **không** phải
    UNIQUE toàn bảng trên `question_id` hay `question_position`:
    - **UNIQUE(`submission_id`, `question_id`)**: một câu hỏi chỉ xuất hiện một lần trong một bài nộp;
    - **UNIQUE(`submission_id`, `question_position`)**: một vị trí chỉ dùng một lần trong một bài nộp.
  - Mỗi bài nộp có **đúng một dòng `submission_answers` cho mỗi câu hỏi** của quiz lúc nộp (kể cả câu bỏ qua) – tối đa
    20 dòng; câu bỏ qua (`selected_answer` NULL) có `is_correct = false`.
  - **Kiểm tra liên dòng – do backend thực hiện trong transaction nộp bài, trước COMMIT (chốt S5.4b-7)**; không tạo CHECK
    cho các điều kiện này vì CHECK của MySQL chỉ ràng buộc trong **một** dòng (CHECK dự kiến ở mục 8.1 chỉ áp cho từng
    dòng):
    1. số dòng `submission_answers` của bài nộp = `question_count_snapshot`;
    2. số dòng `is_correct = true` = `correct_count`;
    3. `score` = `correct_count / question_count_snapshot × 100`, làm tròn half-up 2 chữ số;
    4. `question_position` liên tục từ 1 đến N (N = `question_count_snapshot`), không trùng, không thiếu;
    5. snapshot từng câu đầy đủ và nhất quán: nội dung, giải thích không rỗng; `choices_snapshot` đúng 4 phần tử
       `{key, text}` theo thứ tự A–D, text không rỗng; `correct_answer_snapshot` là một key A–D; `is_correct` =
       (`selected_answer` = `correct_answer_snapshot`).
    Vi phạm → ném lỗi, rollback toàn bộ (không ghi bài nộp dở dang).
- **Sequence xử lý request nộp bài (P3-D13, chốt S5.4b-6; sửa theo P3-D18, P3-D19 – S5.4b-9)** –
  `POST …/courses/{c}/quizzes/{q}/submissions`:
  1. **Kiểm tra token và định dạng cơ bản** (độc lập với quiz; sai → 422, không ghi gì): `client_attempt_token` là
     UUID hợp lệ; `answers` là mảng; mỗi phần tử có `question_id` là số nguyên dương và `selected_answer` là `'A'`–`'D'`
     (chữ hoa) hoặc `null`; `time_spent_seconds` là số nguyên trong **[0, 86400]** (gồm cả hai giới hạn).
     **Không** kiểm tra `question_id` trùng hay thuộc quiz ở bước này (để không chạy trước nhánh tra token).
  2. **Tra token:** `submissions WHERE user_id = người gọi AND client_attempt_token = ?`.
  3. **Token đã tồn tại → nhánh replay** – **không** kiểm tra quiz, câu hỏi, khóa học, enrollment, quyền làm quiz hay liên
     kết quiz hiện tại; **không** tính lại `attempt_type` hay điểm; **không ghi thêm dữ liệu**:
     - so `course_id` trên route với khóa học của enrollment đã lưu; so `quiz_id` trên route với `submissions.quiz_id`;
     - chuẩn hóa câu trả lời theo **tập `question_id` trong snapshot đã lưu** (`submission_answers` của bài đó): thứ tự
       phần tử không quan trọng; câu không gửi ≡ `selected_answer: null` tường minh;
     - `question_id` **trùng** trong request, `question_id` **ngoài snapshot**, khác khóa học, khác quiz, hoặc đáp án
       khác dữ liệu đã lưu → **409** `submission_token_conflict` (body chỉ `code` + `message`);
     - tương đương → **200**, kết quả dựng **hoàn toàn từ snapshot** (điểm, `attempt_type` ban đầu); `time_spent_seconds`
       và mọi dữ liệu đã lưu giữ nguyên.
  4. **Token chưa tồn tại → request mới:** kiểm tra quyền xem khóa học, enrollment của **chính** người gọi, quiz
     `approved`, chưa xóa, đang liên kết với khóa học (không đạt → 404); `question_id` **trùng** hoặc **ngoài quiz hiện
     tại** → **422**; chuẩn hóa theo tập câu hỏi của quiz hiện tại, sắp theo `questions.id` tăng dần (câu không gửi →
     `null`).
  5. **Transaction (P3-D19):**
     1. khóa dòng `enrollments` (`lockForUpdate`);
     2. **tra lại token** theo (`user_id`, `client_attempt_token`) bằng **đọc có khóa** (quy tắc mục 4.2.2 – đọc sau khi
        đã chờ khóa phải là đọc có khóa để thấy bản đã commit mới nhất);
     3. nếu **đã tồn tại** (một request song song vừa commit) → kết thúc transaction không ghi gì và xử lý **replay**
        như bước 3 (200 hoặc 409);
     4. nếu **chưa tồn tại** → đọc lại `status` để xác định `attempt_type` (4.7) → đọc câu hỏi, chấm điểm → INSERT
        `submissions` (kèm token, `question_count_snapshot`, `correct_count`) và đủ n dòng `submission_answers` (kèm
        snapshot) → kiểm tra liên dòng → COMMIT → **201**.
  6. **UNIQUE vẫn là lớp bảo vệ cuối** – không dựa riêng vào khóa dòng: UNIQUE(`user_id`, `client_attempt_token`) giữ
     nguyên; nếu INSERT vẫn gặp lỗi trùng (ví dụ hai request cùng token nhưng gửi tới route khóa học khác nhau nên khóa
     hai dòng `enrollments` khác nhau), bắt `UniqueConstraintViolationException` **bên ngoài** `DB::transaction` (đã
     rollback toàn bộ) → chạy **câu SELECT mới** đọc bài nộp đã commit → xử lý replay → 200 hoặc 409. Bên thắng rollback
     → request còn lại INSERT thành công (201). Kiểm thử trên MySQL bằng hai tiến trình, script **ngoài repository**
     như RC1–RC9 (P3-D20).
  7. **Chứng chỉ:** P0.3-1 **chưa** gọi `CertificateIssuer` (P3-D20); từ P0.3-3: sau commit của bài `official` (bước 5)
     và ở nhánh replay 200 gọi `CertificateIssuer::evaluate()` trong **transaction riêng** (4.8).
  8. Không ghi token cùng câu trả lời vào log.
- `time_spent_seconds` do client gửi (không có trạng thái "đang làm" để server tự đo) – backend chỉ kiểm tra miền
  **0–86.400 giây** (gồm hai giới hạn); không dùng cho điểm, tiến độ hay chứng chỉ.
- Thứ tự câu hỏi khi làm bài và `question_position`: `questions.id` tăng dần (chưa xáo trộn).
- Sinh viên đã đăng ký vẫn làm được quiz hợp lệ của khóa học đã **gỡ công bố** (đúng quy tắc truy cập theo enrollment,
  mục 4.1, 7).
- Không giới hạn số lần làm `official`, không thời gian chờ; điểm dùng cho chứng chỉ là điểm cao nhất (4.8).
- Sau khi nộp (và khi xem lại): trả câu hỏi, lựa chọn, câu trả lời đã chọn, đáp án đúng, đúng/sai và giải thích của từng
  câu – lấy từ **snapshot** – cho cả `official` và `practice`. Chưa xáo trộn câu hỏi/lựa chọn.

### 4.7.1 API làm quiz khóa học – P0.3-1 (P3-D21, chốt S5.4b-9)
Mọi route: `auth:sanctum` + `role:student`, tiền tố `/api/student/courses/{course}/quizzes/{quiz}`, id chỉ nhận số
(`whereNumber`). Không nhận `user_id`, `enrollment_id`, `attempt_type`, `score`, `is_correct` từ client. Lỗi nghiệp vụ
theo quy ước hiện có `{message, code}`; validation 422 `{message, errors}`; 404 không tiết lộ nguyên nhân.

| API | Request | Response | Lỗi |
|---|---|---|---|
| **Lấy đề** `GET …/{quiz}` | – | 200 `{data: {id, title, question_count, is_required, questions: [{id, position, content, choices: [{key, text}×4]}]}}` – câu hỏi theo `questions.id` tăng dần. **Không** có `correct_answer`, `explanation`, `document_id`, `ai_model`, dữ liệu duyệt | 401; 403 (không phải student); 404 (không xem được khóa học, không có enrollment của chính mình, quiz không `approved`/đã xóa/không liên kết với khóa học) |
| **Nộp bài** `POST …/{quiz}/submissions` (throttle) | `{client_attempt_token: UUID, time_spent_seconds: 0–86400, answers: [{question_id, selected_answer: 'A'–'D' \| null}]}` | **201** (bài mới) hoặc **200** (replay) `{data: SubmissionResult}` | 401; 403; 404 (request mới, như trên); **422** (định dạng – bước 1; `question_id` trùng/ngoài quiz ở request mới); **409** `submission_token_conflict` (replay khác nội dung/tài nguyên); 429 |
| **Lịch sử** `GET …/{quiz}/submissions?page=` | – | 200, phân trang, chỉ bài **của chính người gọi** cho khóa học + quiz này, mới nhất trước: `{id, attempt_type, score, correct_count, question_count, submitted_at}` | 401; 403; 404 (không có enrollment của chính mình trong khóa học) |
| **Kết quả / xem lại** `GET …/{quiz}/submissions/{submission}` | – | 200 `{data: SubmissionResult}` | 401; 403; 404 (không phải bài của mình, hoặc `course_id`/`quiz_id` trên route không khớp bài đã lưu) |

`SubmissionResult` (dựng **hoàn toàn từ dữ liệu đã lưu**, không đọc `questions` hiện tại):
`{id, course_id, quiz_id, attempt_type, score, correct_count, question_count, time_spent_seconds, submitted_at,
answers: [{position, question_id, content, choices, selected_answer, correct_answer, is_correct, explanation}]}`
(`score` dạng chuỗi 2 chữ số thập phân như các trường DECIMAL hiện có; `question_count` = `question_count_snapshot`;
mỗi phần tử `answers` lấy từ snapshot, sắp theo `position`). **Không** trả `user_id`, `enrollment_id`,
`client_attempt_token`. Lịch sử và xem lại tra theo `user_id = người gọi` + `course_id`/`quiz_id` đã lưu – vẫn xem được
bài cũ khi quiz đã bị gỡ liên kết hay khóa học đã gỡ công bố.

### 4.8 Điều kiện hoàn thành và chứng chỉ (P0.3)
`course_completion_requirements` (một bộ cho mỗi khóa học):
| Cột | Ý nghĩa | Miền giá trị |
|---|---|---|
| `min_final_score` | Điểm tối thiểu để cấp chứng chỉ | DECIMAL(5,2), 0.00–100.00 |
| `required_learning_material_percent` | % số học liệu của khóa học phải hoàn thành | 0–100 |
| `video_watch_threshold_percent` | % thời lượng **một** video phải xem để video đó tính là hoàn thành | 1–100 |

Điều kiện cấp chứng chỉ (P0.3, trong transaction, chỉ dùng bài `official`):
0. Khóa học có ≥ 1 quiz bắt buộc (kiểm tra khi công bố và khi cấp).
1. Mọi quiz bắt buộc có ít nhất một bài `official` của enrollment đang xét; thiếu → chưa đủ điều kiện (không tính 0 điểm).
2. `final_score` = trung bình cộng điểm cao nhất (`official`) của từng quiz bắt buộc, số thập phân chính xác, làm
   tròn half-up 2 chữ số, so sánh `≥ min_final_score`. Ví dụ: A (70, 85, 80 → 85), B (60, 90 → 90), C (80) → **85.00**.
3. `learning_material_percent` = `floor(N(E) / D(E) × 100)` theo mục 4.3.2 (học liệu ngừng sử dụng mà E chưa hoàn
   thành không tính; mẫu số ≥ 1) ≥ `required_learning_material_percent`.

Điều kiện cấp chứng chỉ (quiz bắt buộc và `course_completion_requirements`) không đổi sau enrollment đầu tiên (4.2.1).

**Cấp chứng chỉ (P3-D7, P3-D8 – P0.3-3):**
- **Thời điểm xét:** tự động sau mỗi bài `official` được nộp và sau mỗi lần xác nhận hoàn thành học liệu. Không có
  API "yêu cầu cấp" từ client.
- **Service idempotent `CertificateIssuer::evaluate(Enrollment)` (P3-D14, chốt S5.4b-6):** bài nộp và tiến độ là dữ liệu
  gốc; chứng chỉ là **dữ liệu dẫn xuất** (đủ điều kiện hay không tính được hoàn toàn từ dữ liệu đã commit). Gọi nhiều
  lần cho cùng kết quả; đã có chứng chỉ, enrollment đã `completed` hoặc chưa đủ điều kiện → không làm gì. **Không** có
  outbox, queue hay trạng thái pending/retry riêng.
- **Transaction:** việc xét cấp chạy trong **transaction riêng**, độc lập với transaction nộp bài / xác nhận hoàn thành
  học liệu và chỉ chạy sau khi các transaction đó đã commit (lỗi khi cấp không làm mất bài nộp hay tiến độ). Trong
  transaction cấp: (1) khóa dòng `enrollments` (`lockForUpdate`); (2) kiểm tra lại `status = 'in_progress'`; (3) có
  `progress_scope_link_id` hợp lệ; (4) chưa có chứng chỉ; (5) tính điều kiện 0–3; (6) đủ → tạo `certificates` (snapshot
  tên sinh viên, tên khóa học, `final_score`, `learning_material_percent`) và `certificate_status_histories`
  (`action = 'issue'`, `performed_by` NULL); (7) đặt `enrollments.status = 'completed'`, `completed_at`.
  UNIQUE(`enrollment_id`) là lớp chặn cuối chống cấp trùng (bắt lỗi trùng → coi là đã được cấp).
- **Thất bại:** transaction cấp rollback; enrollment vẫn `in_progress`, chưa có dòng `certificates`; ghi log
  (`enrollment_id`, loại lỗi – không có dữ liệu cá nhân). Trạng thái "đủ điều kiện nhưng chưa có chứng chỉ" suy ra được
  bằng truy vấn, không cần cột riêng.
- **Thử lại:** (a) sự kiện học tập tiếp theo (bài `official`, xác nhận hoàn thành học liệu); (b) nhánh retry trả 200 của
  API nộp bài (4.7); (c) **lệnh Artisan nội bộ `certificates:reconcile`**: tìm enrollment `in_progress` chưa có chứng chỉ,
  gọi lại `CertificateIssuer::evaluate()`; không xóa, ghi đè hay cấp lại chứng chỉ đã tồn tại; chạy thủ công hoặc tích
  hợp scheduler của Laravel trong tương lai.
- **Thứ tự khóa:** nộp bài (4.7), xác nhận hoàn thành học liệu (P0.3-2) và cấp chứng chỉ đều **khóa dòng `enrollments`
  trước** khi thay đổi dữ liệu liên quan → các thao tác này chạy tuần tự cho cùng một enrollment. Thao tác cấu trúc khóa
  học khóa `courses` và chỉ **đọc thường** `enrollments` (`CourseStructureGuard::hasEnrollments`) → không tạo vòng chờ.
  Kiểm thử trên MySQL: nộp đồng thời hai quiz bắt buộc cuối cùng; nộp bài đồng thời với xác nhận học liệu → đúng 1
  chứng chỉ.
- **Mã chứng chỉ (chốt S5.4b-4):** `EDUAI-YYYY-XXXXXXXX` – YYYY = năm cấp (theo múi giờ ứng dụng), XXXXXXXX = 8 ký tự
  ngẫu nhiên do server sinh (CSPRNG) từ bộ `A–Z`, `0–9`.
  - Cột `certificates.certificate_code_suffix` CHAR(8) NOT NULL lưu riêng phần đuôi; **UNIQUE(`certificate_code`)** và
    **UNIQUE(`certificate_code_suffix`)** – phần đuôi không trùng trong toàn bảng, kể cả khác năm.
  - CHECK (MySQL, cần kiểm chứng khi viết migration – mục 8.1): `certificate_code_suffix` đúng 8 ký tự `[A-Z0-9]`;
    `certificate_code` đúng mẫu `^EDUAI-[0-9]{4}-[A-Z0-9]{8}$`; 8 ký tự cuối của `certificate_code` bằng
    `certificate_code_suffix` (so sánh nhị phân).
  - Trùng (bắt lỗi UNIQUE) → sinh đuôi mới và thử lại, **tối đa N lần** (đề xuất N = 5; chốt khi triển khai); không bao
    giờ bỏ qua hay nới ràng buộc UNIQUE. Hết số lần thử → không cấp ở lần xét này (rollback phần cấp, ghi log không
    chứa dữ liệu cá nhân); sự kiện xét cấp sau sẽ thử lại.
- **Không cấp** cho enrollment thiếu `progress_scope_link_id` (4.3.2).
- **Hình thức:** trang HTML do ứng dụng hiển thị, sinh viên in/lưu PDF bằng trình duyệt; **không** cài package PDF;
  `certificates.file_path` luôn NULL ở P0.3.
- **Thu hồi:** chứng chỉ `revoked` không được hiển thị như chứng chỉ còn hiệu lực (không hiện trang in được như bình
  thường; chỉ chủ sở hữu thấy trạng thái đã thu hồi).

### 4.8.1 Thu hồi / khôi phục chứng chỉ – phạm vi dữ liệu của admin (C3 – đã duyệt, triển khai P0.3)
- Chỉ admin; **bắt buộc lý do** cho cả thu hồi và khôi phục; ghi `certificate_status_histories` (append-only) trong
  cùng transaction với việc cập nhật **cùng bản ghi** `certificates` (`status`, `revoked_at`); giữ mã chứng chỉ.
- **Không xóa** chứng chỉ (không có API xóa; FK restrict; không soft delete).

| Admin **được** xem | Nguồn dữ liệu |
|---|---|
| Mã chứng chỉ | `certificates.certificate_code` |
| Tên sinh viên | `certificates.student_name_snapshot` (tên lúc cấp) |
| Email sinh viên | `users.email` qua `certificates.user_id` |
| Tên khóa học | `certificates.course_title_snapshot` |
| Ngày cấp | `certificates.issued_at` |
| Trạng thái | `certificates.status` (`issued` / `revoked`) |
| Lý do thu hồi / khôi phục, người thực hiện, thời điểm | `certificate_status_histories.reason`, `performed_by` (tên admin), `performed_at` (và `certificates.revoked_at`) |

| Admin **không** được xem | Lý do |
|---|---|
| `final_score`, `learning_material_percent` | Điểm và tiến độ cá nhân (R5) |
| Bài làm, câu trả lời, điểm từng quiz, tiến độ từng học liệu | Dữ liệu học tập cá nhân |
| `file_path` | Đường dẫn nội bộ |
| Thông tin hồ sơ khác của sinh viên (MSSV, ngày sinh, điện thoại…) | Không cần cho thao tác thu hồi |

Resource admin cho chứng chỉ chỉ chứa các trường "được xem" ở trên (liệt kê tường minh, không trả cả model). Cách admin
tìm chứng chỉ cần thu hồi (P3-D9, đã chốt 28/11/2026): **tra theo mã** và **lọc theo khóa học**; kết quả chỉ gồm các
trường "được xem" ở trên.

### 4.9 Học liệu video và theo dõi xem (P0.3 – F4)
Giữ nguyên thiết kế v2.1 (phiên xem, nhịp báo do máy chủ đo, gộp đoạn không trùng, một phiên active cho mỗi
enrollment–học liệu, không chống gian lận tuyệt đối). Khi triển khai P0.3 cần thêm: cột video của `documents`, file
metadata → nullable, CHECK theo `material_type`/`video_source`, và chốt cấu hình (chu kỳ nhịp báo, dung sai, tốc độ
phát tối đa, thời hạn phiên, cách lấy `duration_seconds` của YouTube). Trong P0.2 backend chỉ nhận
`material_type = 'document'`.

## 5. Tích hợp AI tạo quiz (F8) – thiết kế, chưa triển khai

| Hạng mục | Thiết kế |
|---|---|
| Cách gọi | Đồng bộ trong request admin; Laravel HTTP Client (`Http::timeout(60)`); không cài package |
| Cấu hình | `config/services.php` → `openai.api_key`, `openai.model`, `openai.timeout` (60), `openai.base_url`; giá trị lấy từ biến môi trường (`OPENAI_API_KEY`, `OPENAI_MODEL`) do chủ dự án tự thêm. Không hardcode key/model trong controller |
| Chưa cấu hình key/model | **503** `ai_not_configured`; không tạo quiz giả |
| Đầu vào | `document_id` thuộc `course_documents` của khóa học, `scope = 'course'`, chưa xóa, **đã trích xuất có văn bản**; `question_count` 5–20; nội dung gửi đi cắt theo giới hạn ký tự cấu hình |
| Đầu ra AI | JSON theo schema cố định (tiêu đề, danh sách câu hỏi: `content`, 4 lựa chọn A–D, `correct_answer`, `explanation`) |
| Kiểm tra | Đúng số câu yêu cầu, quy tắc mục 4.5, giới hạn độ dài; sai → **502** `ai_invalid_response`, không lưu gì |
| Lỗi mạng / quá thời gian | Timeout → **504** `ai_timeout`; lỗi từ nhà cung cấp → **502** `ai_unavailable`; không lưu gì |
| Lưu | Một transaction: `quizzes` (`scope = 'course'`, `created_by` = admin, `generated_by_ai = true`, `ai_model`, `generated_at`, `review_status = 'pending'`, `question_count`) + `questions` + `course_quizzes` (`is_required = false`) |
| Rate limit | 5 yêu cầu/phút cho mỗi admin (đã duyệt, R6); vượt → 429 |
| Log | Không ghi API key, nội dung tài liệu, prompt hay phản hồi AI; chỉ ghi loại lỗi và id khóa học/tài liệu |
| Test | Luôn dùng `Http::fake()`; không gọi OpenAI thật trong test |

### 5.1 Điều kiện bắt buộc kiểm tra trước khi triển khai P0.2c (R9, D2)
**P0.2c chưa được phép triển khai.** Request tạo quiz có thể kéo dài tới 60 giây chờ AI. Mọi giới hạn thời gian trên
đường đi của request phải **lớn hơn** 60 giây cộng thời gian xử lý; nếu không, request bị cắt giữa chừng dù AI vẫn trả
kết quả. Chưa sửa gì – chỉ ghi nhận. Không sửa `php.ini`, Laragon hay cấu hình hệ thống.

Danh sách phải xác minh (chỉ đọc) trước P0.2c:
| # | Hạng mục | Trạng thái |
|---|---|---|
| 1 | PHP Web SAPI thực tế và file `php.ini` mà SAPI đó nạp (có thể khác `php.ini` của CLI) | Chưa xác minh |
| 2 | `max_execution_time` hiệu lực của Web SAPI | Chưa xác minh |
| 3 | Cách chạy ứng dụng khi demo (`php artisan serve` hay Apache/Nginx của Laragon) | Chưa xác minh |
| 4 | Timeout web server / reverse proxy (vd `Timeout` của Apache, `fastcgi_read_timeout`/`proxy_read_timeout` của Nginx) | Chưa xác minh |
| 5 | Timeout frontend và khả năng đặt timeout riêng cho API tạo quiz | Đã đọc: mặc định 30 giây; có thể đặt riêng theo request (upload đang làm vậy) |

**Nếu không bảo đảm được 60 giây:** dừng và trình chủ dự án duyệt một phương án thay thế. Các hướng có thể trình (chưa
chọn, chưa thiết kế chi tiết): (a) giới hạn thời gian riêng cho request tạo quiz trong code nếu server cho phép;
(b) giảm timeout AI và số câu mỗi lần tạo; (c) chuyển sang xử lý bất đồng bộ (queue `database` + `queue:work`,
frontend hỏi trạng thái) – thay đổi F8, cần đánh giá dữ liệu nhạy cảm trong payload job.

| Giới hạn | Hiện trạng (đọc ngày 20/11/2026, chỉ đọc) | Cần làm trước P0.2c |
|---|---|---|
| `max_execution_time` của PHP **Web SAPI** | **Chưa xác minh.** `php.ini` đang nạp (bản `herd-lite`) **không đặt** `max_execution_time` → Web SAPI dùng mặc định của PHP (30 giây); CLI = 0 (không giới hạn, không phản ánh Web SAPI). **Trên Windows, giới hạn này tính theo thời gian thực, gồm cả thời gian chờ mạng** → 60 giây chờ AI có thể bị cắt ở giây 30 | Đo giá trị thực tế trên đúng server sẽ chạy (vd endpoint tạm/`phpinfo` trên môi trường dev, không commit); chọn phương án (giới hạn riêng cho request tạo quiz trong code hoặc cấu hình server) và **xin duyệt** – không tự sửa `php.ini` |
| Timeout web server | **Chưa xác minh** (chưa xác định chạy bằng `php artisan serve` hay web server khác, vd Apache/Nginx của Laragon: `Timeout`, `fastcgi_read_timeout`) | Xác định server dùng khi demo, đọc cấu hình timeout |
| Timeout HTTP client frontend | **Đã xác minh:** `frontend/src/services/http.js` đặt `timeout: 30000` (30 giây) mặc định cho mọi request | Request tạo quiz phải đặt timeout riêng lớn hơn (vd 90 giây), giống cách upload tài liệu đang đặt timeout riêng |
| Timeout gọi AI | 60 giây (F8), cấu hình qua `openai.timeout` | Giữ nguyên |

Nếu chưa xác minh được các giới hạn trên, **không triển khai P0.2c**.

## 6. Bảo toàn dữ liệu – quy tắc xóa khóa ngoại

| Khóa ngoại | Hiện tại (MySQL) | v2.2 | Giai đoạn |
|---|---|---|---|
| documents.user_id | cascade | **restrict** | P0.2a |
| quizzes.document_id | cascade | **restrict** | P0.2a |
| quizzes.created_by | – | restrict | P0.2a |
| quizzes.reviewed_by, course_documents.retired_by | – | NO ACTION (InnoDB = RESTRICT; cột nằm trong CHECK nên không khai báo ON DELETE) | P0.2a |
| questions.quiz_id | cascade | **restrict** | P0.2a |
| courses.created_by; course_documents.*; course_completion_requirements.course_id; course_quizzes.*; enrollments.*; course_status_histories.* | – | restrict | P0.2a |
| submissions.quiz_id / user_id | cascade | restrict | P0.3 |
| ai_recommendations.document_id | cascade, NOT NULL | set null, nullable | P0.3 |
| FK của enrollment_document_progress, video_watch_*, submission_answers, certificates, certificate_status_histories | – | restrict | P0.3 |
| enrollments.progress_scope_link_id → course_documents.id | – | restrict (P3-D6) | P0.3-2 |
| submissions(enrollment_id, user_id) → enrollments(id, user_id) | – | **ON DELETE NO ACTION** (không khai báo ON DELETE; InnoDB xử lý như RESTRICT; cùng cách với FK trên cột nằm trong CHECK ở P0.2a) – cần UNIQUE(`id`, `user_id`) trên `enrollments` (M0) | P0.3-1 |
| learning_goals.course_id, study_activities.document_id, learning_alerts.learning_goal_id, ai_recommendations.submission_id | – | set null | P0.3 |
| study_plans, learning_goals, ai_conversations, ai_recommendations, study_activities, learning_alerts → users; ai_messages.conversation_id | cascade | giữ cascade (dữ liệu riêng, không làm căn cứ chứng chỉ) | – |

Sau P0.2a: xóa một tài liệu không còn kéo theo quiz/câu hỏi; tài liệu cá nhân có quiz chỉ soft delete (mục 4.3).
**Còn lại đến P0.3:** `submissions` vẫn cascade theo `quizzes`/`users` – chấp nhận được vì bảng rỗng và P0.2 không có
API nộp bài; phải đổi trước khi mở chức năng làm bài. Tài khoản có dữ liệu học tập không xóa vật lý được (restrict);
chức năng xóa tài khoản ngoài phạm vi.

## 7. Phân quyền và chống IDOR

| Đối tượng | Admin | Student |
|---|---|---|
| Khóa học | CRUD (soft delete khi chưa có enrollment), công bố, gỡ công bố | Danh mục và chi tiết: chỉ `published`, chưa xóa; khóa học đã đăng ký: truy cập ở mọi trạng thái (trừ đã xóa). Draft/đã xóa/không đăng ký → **404** |
| Học liệu khóa học | Tải lên, gắn học liệu đã có, sắp xếp, trích xuất, xem nội dung trích xuất, ngừng sử dụng (4.3.1); gỡ liên kết/soft delete theo điều kiện mục 4.3, 4.3.1 | Chỉ khi có enrollment của khóa học chứa học liệu và học liệu còn dùng hoặc ngừng sử dụng **sau** khi đăng ký: danh sách, thông tin, nội dung đã trích xuất. **P0.2b không có API tải hay xem file gốc** (quyết định F7 của P0.2b); xem file gốc trong trình duyệt (inline, ưu tiên PDF, phục vụ trích dẫn quiz) thuộc P0.3, qua backend + `CourseDocumentPolicy`, không dùng URL công khai hay URL có chữ ký |
| Quiz khóa học | Yêu cầu AI tạo, xem toàn bộ (kể cả đáp án), duyệt/từ chối; gắn quiz vào khóa học, đặt/bỏ bắt buộc, sắp xếp, gỡ liên kết theo 4.2, 4.2.1, 4.4 | P0.2: chỉ danh sách quiz `approved` của khóa học đã đăng ký; không có câu hỏi/đáp án/dữ liệu AI |
| Tài liệu và quiz cá nhân | **Không** truy cập | Chỉ chủ sở hữu |
| Chứng chỉ (P0.3) | Thu hồi/khôi phục kèm lý do; chỉ xem các trường ở mục 4.8.1 (không có `final_score`, `learning_material_percent`, `file_path`) | Chỉ chứng chỉ của chính mình; `revoked` → không tải |
| Enrollment, tiến độ, điểm, bài làm | Chỉ **số lượng** enrollment của từng khóa học (R5). **Không** có API trả danh sách enrollment, thông tin cá nhân, tiến độ, điểm hay bài làm của từng sinh viên | Chỉ của chính mình |

- Mọi kiểm tra ở backend (middleware `role` + Policy); frontend không phải lớp bảo vệ.
- Trường không bao giờ nhận từ client: `user_id`, `role`, `created_by`, `scope` (đặt theo endpoint), `review_status`,
  `reviewed_by`, `reviewed_at`, `generated_by_ai`, `ai_model`, `generated_at`, `question_count`, `published_at`,
  `status` (chỉ đổi qua endpoint công bố/gỡ công bố), `enrolled_at`, `completed_at`, `is_completed`.
- Route lồng nhau tìm trong phạm vi cha: `$course->documents()->findOrFail($id)`, `$course->quizzes()->findOrFail($id)`;
  id chỉ nhận số (`whereNumber`); id của khóa học khác → 404.
- Resource tách riêng admin/student; không bao giờ trả `file_path`, `cover_image_path` thô, nội dung trích xuất đầy
  đủ khi không cần, đáp án hay dữ liệu AI nội bộ cho student.

## 8. Ràng buộc, SQLite và database kiểm thử

### 8.1 Danh sách CHECK (MySQL, F11)
| Bảng | Ràng buộc |
|---|---|
| courses | `status <> 'published' OR published_at IS NOT NULL` |
| course_documents | `(retired_at IS NULL) = (retired_by IS NULL) AND (retired_at IS NULL) = (retired_reason IS NULL)` |
| course_completion_requirements | `chk_course_completion_requirements_min_final_score`: `min_final_score` 0–100; `chk_course_completion_requirements_material_percent`: `required_learning_material_percent` 0–100; `chk_course_completion_requirements_video_threshold`: `video_watch_threshold_percent` 1–100 |
| quizzes | 6 CHECK ở mục 4.4 |
| questions | `JSON_TYPE(choices_json) = 'ARRAY' AND JSON_LENGTH(choices_json) = 4`; `correct_answer COLLATE utf8mb4_bin IN ('A','B','C','D')` |
| enrollments | `chk_enrollments_completed_at`: `(status = 'completed') = (completed_at IS NOT NULL)` |
| course_status_histories | `from_status IS NULL OR from_status <> to_status`; lý do bắt buộc khi gỡ công bố |
| (P0.3) submissions, submission_answers, enrollment_document_progress, documents (video), certificate_status_histories | Như ERD |
| (P0.3-1) submissions, submission_answers | `submissions`: `score BETWEEN 0 AND 100`; `question_count_snapshot BETWEEN 5 AND 20`; `correct_count <= question_count_snapshot`; `time_spent_seconds BETWEEN 0 AND 86400` (CHECK `enrollment_id IS NOT NULL OR attempt_type = 'practice'` đã **bỏ** – `enrollment_id` NOT NULL, P3-D17). `submission_answers`: `JSON_TYPE(choices_snapshot) = 'ARRAY' AND JSON_LENGTH(choices_snapshot) = 4`; `correct_answer_snapshot COLLATE utf8mb4_bin IN ('A','B','C','D')`; `selected_answer IS NULL OR selected_answer COLLATE utf8mb4_bin IN ('A','B','C','D')`; `question_position BETWEEN 1 AND 20` – dự kiến, kiểm chứng trên MySQL 8.4 khi viết migration. Điều kiện liên dòng (số dòng = `question_count_snapshot`, số dòng đúng = `correct_count`, điểm, `question_position` liên tục 1…N, snapshot đầy đủ) **không** dùng CHECK – backend kiểm tra trong transaction (mục 4.7). UNIQUE(`submission_id`, `question_id`), UNIQUE(`submission_id`, `question_position`) là chỉ mục UNIQUE, không phải CHECK |
| (P0.3-3) certificates | `certificate_code_suffix COLLATE utf8mb4_bin REGEXP '^[A-Z0-9]{8}$'`; `certificate_code COLLATE utf8mb4_bin REGEXP '^EDUAI-[0-9]{4}-[A-Z0-9]{8}$'`; `RIGHT(certificate_code, 8) COLLATE utf8mb4_bin = certificate_code_suffix` – dự kiến, phải kiểm chứng trên MySQL 8.4 khi viết migration (REGEXP trong CHECK, collation) |

Enum được ràng buộc bằng kiểu `ENUM` của MySQL. Mọi CHECK đều có kiểm tra tương đương ở backend (Form Request /
service) – CHECK là lớp bảo vệ cuối, không thay validation.

**Lưu ý NULL:** MySQL coi CHECK là đạt khi biểu thức cho kết quả UNKNOWN (có NULL). Các CHECK so sánh hai vế bằng
`=` phải dùng vế không thể NULL (`IS NULL`/`IS NOT NULL`, `COALESCE`) như ở bảng trên; khi viết migration, mỗi CHECK
cần một test MySQL chứng minh giá trị sai bị từ chối (mục 8.3).

### 8.2 SQLite (PHPUnit `:memory:`)
- CHECK viết bằng SQL riêng chỉ chạy khi driver là `mysql`; trên SQLite không tạo.
- Test SQLite kiểm tra **quy tắc tương đương ở backend** cho từng CHECK (giá trị biên 0/100/1, 5/20 câu, A–D, 4 lựa
  chọn, lý do bắt buộc, trạng thái duyệt…), unique constraint, FK restrict (SQLite có bật khóa ngoại trong Laravel)
  và quy tắc nghiệp vụ (công bố, đăng ký idempotent, phân quyền, IDOR).
- Hành vi cần MySQL thật (CHECK, kiểu JSON, đổi FK) chỉ kiểm chứng được trên database kiểm thử MySQL (8.3).
- Cách thêm cột NOT NULL và đổi khóa ngoại trên SQLite phải được kiểm chứng khi viết migration (chưa xác minh).

### 8.3 Database kiểm thử MySQL (F12)
`eduai_lms_test` (utf8mb4 / `utf8mb4_unicode_ci`) – đã tạo 20/11/2026 và tạo lại 22/11/2026 theo phê duyệt; chỉ
chứa dữ liệu thử `@example.com`, không sao chép dữ liệu từ `eduai_lms`. Trạng thái hiện tại: 23 migration, 24 bảng,
16 CHECK, 0 dòng dữ liệu. Script kiểm chứng đặt database đích cho riêng tiến trình (không sửa `.env`) và kiểm tra
`SELECT DATABASE()` trước mỗi lệnh migrate/rollback. Không chạy integration test MySQL trên `eduai_lms`.

## 9. Hoãn sang P0.3 trở đi (không thuộc 9 migration P0.2a)
Thứ tự triển khai đã chốt (P3-D11):

| Sprint | Schema | Chức năng |
|---|---|---|
| **P0.3-1** | Thêm UNIQUE(`id`, `user_id`) vào `enrollments` (M0); sửa `submissions` (M1): `enrollment_id` NOT NULL + FK ghép, `attempt_type`, `client_attempt_token` + UNIQUE(`user_id`, `client_attempt_token`), `score` → DECIMAL(5,2), `time_spent_seconds` → unsigned, `question_count_snapshot`, `correct_count`, timestamps, FK → restrict, CHECK; tạo `submission_answers` (kèm snapshot câu hỏi) | Làm quiz khóa học, nộp một lần (sequence P3-D13), chấm ở server, xem kết quả từ snapshot, lịch sử, ôn tập (`practice`) |
| **P0.3-2** | Tạo `enrollment_document_progress`; thêm `enrollments.progress_scope_link_id` (guard trước DDL, backfill, NOT NULL – P3-D15); sửa `EnrollmentFactory` + test liên quan | Xác nhận hoàn thành tài liệu (khóa `enrollments`), tiến độ khóa học |
| **P0.3-3** | Tạo `certificates` (kèm `certificate_code_suffix` UNIQUE + CHECK mã), `certificate_status_histories` | `CertificateIssuer` idempotent (tự động xét cấp), `certificates:reconcile`, hoàn thành khóa học, chứng chỉ HTML, thu hồi/khôi phục |
| **P0.3-4** | Sửa `documents` (cột video, file metadata → nullable, CHECK); tạo `video_watch_sessions`, `video_watch_heartbeats` | Học liệu video, theo dõi xem |

Ngoài P0.3-1 → P0.3-4 (mảng cá nhân hóa/AI, giai đoạn chốt riêng): `study_activities`, `learning_alerts`; sửa
`learning_goals`, `ai_recommendations`, `ai_conversations`, `ai_messages`. Quiz cá nhân (`practice`, `enrollment_id`
NULL) phụ thuộc P0.2c (AI tạo quiz) và **chưa được hỗ trợ** bởi schema P0.3-1 (`enrollment_id` NOT NULL – P3-D17).

**Thứ tự migration P0.3-1 (chốt S5.4b-9; chưa tạo):**

| # | Migration | Nội dung | Guard / rollback |
|---|---|---|---|
| **M0** | Thêm UNIQUE vào `enrollments` | UNIQUE(`id`, `user_id`) (P3-D16); không đổi dữ liệu | Thêm chỉ mục không đụng dữ liệu; `down()` gỡ chỉ mục – **sau khi** M1 đã rollback (FK của `submissions` phụ thuộc nó) |
| **M1** | Sửa `submissions` | Drop FK cascade `quiz_id`, `user_id` → tạo lại restrict; `score` → DECIMAL(5,2); `time_spent_seconds` → INT UNSIGNED; + `enrollment_id` NOT NULL + FK ghép (`enrollment_id`, `user_id`) → `enrollments(id, user_id)` không khai báo ON DELETE (NO ACTION); + `attempt_type` ENUM NOT NULL không default; + `client_attempt_token` CHAR(36) NOT NULL + UNIQUE(`user_id`, `client_attempt_token`); + `question_count_snapshot`, `correct_count` NOT NULL; + timestamps; chỉ mục truy vấn; CHECK (chỉ MySQL, mục 8.1) | **Dừng nếu bảng có dữ liệu** (giống P0.2a migration 5/6; đã xác minh 0 dòng trên `eduai_lms` và `eduai_lms_test`); không xóa dữ liệu để migration chạy được; `down()` có guard (từ chối khi có dữ liệu), hoàn tác theo thứ tự ngược |
| **M2** | Tạo `submission_answers` | FK `submission_id`, `question_id` restrict; UNIQUE(`submission_id`, `question_id`), UNIQUE(`submission_id`, `question_position`); snapshot NOT NULL; CHECK từng dòng (chỉ MySQL) | `down()`: từ chối khi có dữ liệu, rồi drop bảng |

Rollback theo thứ tự ngược M2 → M1 → M0. Trước khi chạy: xác nhận tên database, `migrate --pretend` và rà SQL; chạy
trên `eduai_lms_test` và kiểm chứng MySQL (CHECK, FK ghép, UNIQUE, rollback) trước; chạy trên `eduai_lms` chỉ khi được
duyệt riêng, sau khi sao lưu.

## 10. Khác biệt hiện tại giữa ERD v2.2 và database thật
Sau P0.2a (22/11/2026), toàn bộ phần `[P0.2a]` / `<<… P0.2a>>` **khớp** database thật (mục 3.1). Khác biệt còn lại
đều thuộc giai đoạn sau:
1. FK cascade `submissions.quiz_id`, `submissions.user_id` vẫn đang hoạt động (bảng rỗng, chưa có API nộp bài) – phải
   đổi sang restrict trước khi mở chức năng làm bài (P0.3).
2. `submissions.score` DOUBLE, `time_spent_seconds` INT có dấu, chưa có `enrollment_id`, `attempt_type`,
   `client_attempt_token`, timestamps (P0.3-1).
3. Cột video của `documents` và file metadata nullable (P0.3-4).
4. Toàn bộ bảng P0.3+ (`submission_answers`, `enrollment_document_progress`, `video_watch_*`, `certificates`,
   `certificate_status_histories`, `study_activities`, `learning_alerts`) và các sửa đổi `learning_goals`, `ai_*`
   chưa tồn tại.
5. Ứng dụng chưa dùng schema mới: chưa có model/policy/API khóa học; model `Document` chưa dùng soft delete và API
   tài liệu cá nhân chưa lọc `scope` (P0.2b).
6. `enrollments.progress_scope_link_id` chưa tồn tại (P0.3-2, P3-D6).

## 11. Điểm còn để ngỏ
Các điểm của các lần review trước đã được chốt (mục 1.3, 1.4). Còn lại:

| # | Nội dung | Khi nào cần chốt |
|---|---|---|
| 1 | Xác minh 5 hạng mục timeout ở mục 5.1; nếu không bảo đảm 60 giây → chọn phương án thay thế | Trước P0.2c |
| 2 | ~~Thêm học liệu mới sau khi khóa học đã có enrollment làm tăng mẫu số~~ – **đã chốt 28/11/2026 (P3-D6)**: không thuộc mẫu số của enrollment có trước; `enrollments.progress_scope_link_id` (mục 4.3.2) | Đã chốt |
| 3 | ~~Cách admin tìm chứng chỉ cần thu hồi~~ – **đã chốt 28/11/2026 (P3-D9)**: theo mã và lọc theo khóa học (mục 4.8.1) | Đã chốt |
| 4 | Phiên bản khóa học (versioning) để đổi chương trình sau khi đã có người học | Tương lai, chưa thuộc kế hoạch |

## 12. Kiểm tra tính nhất quán (20/11/2026)
| Quy tắc | Bảo đảm ở database | Bảo đảm ở backend | Kiểm thử cần có |
|---|---|---|---|
| `question_count` = số dòng `questions` | CHECK 5–20 (không đếm được bảng khác) | Ghi cùng transaction; không có API sửa câu hỏi; kiểm tra lại khi duyệt, đặt bắt buộc, công bố (4.5) | Ca lệch số câu bị từ chối |
| `correct_answer` khớp `choices_json` | CHAR(1) + CHECK A–D chữ hoa (`COLLATE utf8mb4_bin`); JSON mảng (`JSON_TYPE = 'ARRAY'`) + `JSON_LENGTH = 4` | Kiểm tra 4 key A–D đúng thứ tự, text không rỗng/không trùng trước khi lưu | Phản hồi AI sai cấu trúc → 502, không lưu |
| Quiz được duyệt trước khi `is_required = true` | Không biểu diễn được (hai bảng) | Kiểm tra khi đặt cờ và khi công bố; `approved` là trạng thái cuối (4.4) | Đặt bắt buộc cho quiz `pending`/`rejected` → 422 |
| Học liệu không bị xóa khi có dữ liệu lịch sử | FK restrict `course_documents.document_id`, `quizzes.document_id`; CHECK retire | Chỉ gỡ liên kết khi khóa học chưa có enrollment; soft delete học liệu khóa học khi không còn liên kết và không còn quiz tham chiếu (đọc có khóa, 4.2.2); ngừng sử dụng thay cho gỡ (4.3, 4.3.1) | Gỡ liên kết khi đã có enrollment → 422; xóa vật lý bị FK chặn; RC8 (gỡ và gắn đồng thời) trên MySQL |
| Enrollment cũ truy cập khi khóa học gỡ công bố | Enrollment không bị đổi khi gỡ công bố | Quyền truy cập dựa trên enrollment ở mọi trạng thái khóa học (trừ đã xóa – chỉ xóa được khi chưa có enrollment) (4.1, 7) | Gỡ công bố → người đã đăng ký vẫn 200, người chưa đăng ký 404, đăng ký mới bị từ chối |
| Học lại không đổi điểm và chứng chỉ | UNIQUE(`user_id`, `course_id`), UNIQUE(`certificates.enrollment_id`) (P0.3) | Điểm/chứng chỉ chỉ dùng `official`; bài ôn tập là dòng mới (4.7) | P0.3: bài `practice` không đổi `final_score`, không cấp chứng chỉ |
| `attempt_type` do backend xác định | `enrollment_id` NOT NULL + FK ghép (`enrollment_id`, `user_id`) → `enrollments(id, user_id)` (P3-D16, P3-D17) | Không có trong Form Request; xác định trong transaction theo `enrollments.status` (bảng R7, 4.7) | P0.3-1: gửi `attempt_type` từ client bị bỏ qua; enrollment `in_progress` → `official`, `completed` → `practice`; bài làm không thể trỏ tới enrollment của người khác (FK ghép) |
| Admin không truy cập tiến độ/điểm cá nhân | – | Không có endpoint admin trả enrollment/tiến độ/điểm/bài làm từng sinh viên; chỉ số lượng enrollment; middleware `role:student` cho API học tập của sinh viên (7) | Admin gọi API tiến độ/bài làm của sinh viên → 403 |
| Ngừng sử dụng học liệu không làm giảm tỷ lệ hoàn thành (C1) | `enrollment_document_progress` không bị xóa (FK restrict, P0.3) | Công thức D(E)/N(E) mục 4.3.2; không ngừng sử dụng học liệu đang dùng cuối cùng khi đã có enrollment | P0.3: ngừng sử dụng học liệu đã/chưa hoàn thành → tỷ lệ giữ nguyên/tăng; enrollment `completed` không đổi |
| Điều kiện cấp chứng chỉ không đổi sau enrollment đầu tiên (C2) | – (không biểu diễn được bằng ràng buộc) | `lockForUpdate` trên `courses` + kiểm tra `EXISTS enrollments` cho đăng ký và mọi thay đổi bị khóa (4.2.1, 4.2.2) | Đổi `is_required`/điều kiện hoàn thành, gỡ quiz (bắt buộc hoặc không), gắn học liệu đã có, gỡ liên kết học liệu sau enrollment đầu tiên → 422 `course_structure_locked`; RC2–RC4 trên MySQL |
| Admin thu hồi chứng chỉ không thấy điểm (C3) | – | Resource admin liệt kê tường minh các trường mục 4.8.1 | P0.3: response thu hồi/khôi phục không chứa `final_score`, `learning_material_percent`, `file_path`; thiếu lý do → 422 |
| Không tạo bài nộp trùng (P3-D2) | UNIQUE(`user_id`, `client_attempt_token`) | Chuẩn hóa câu trả lời; cùng user + token + quiz + nội dung → trả bài cũ (200); khác quiz/nội dung → 409 không lộ dữ liệu; tra token luôn lọc theo người gọi; bắt lỗi unique khi đồng thời (4.7) | P0.3-1: double-click/retry chỉ tạo 1 dòng; đổi thứ tự câu trả lời vẫn là "cùng nội dung"; bỏ qua bằng `null` hay không gửi là như nhau; token cũ + quiz/câu trả lời khác → 409; `question_id` trùng → 422; `question_id` ngoài quiz ở request đầu tiên → 422, ngoài tập đã lưu khi retry → 409; hai user cùng token → hai bài độc lập; hai request đồng thời cùng user + token trên MySQL |
| Học liệu thêm sau enrollment không tăng mẫu số (P3-D6) | FK `progress_scope_link_id` restrict; NOT NULL sau backfill (đề xuất) | Gán mốc trong transaction tạo enrollment sau khi khóa `courses`; chỉ backend gán, không sửa; không xác định được mốc → không tạo enrollment; enrollment thiếu mốc → không cấp chứng chỉ (4.3.2, 4.6) | P0.3-2: thêm học liệu sau enrollment → tỷ lệ của enrollment cũ không đổi, enrollment mới có mẫu số lớn hơn; đăng ký và tải học liệu đồng thời trên MySQL; backfill dừng đúng ở 4 trường hợp guard |
| Bài nộp nhất quán (P3-D12, S5.4b-7) | UNIQUE(`submission_id`, `question_id`), UNIQUE(`submission_id`, `question_position`); NOT NULL các cột snapshot; CHECK từng dòng (8.1) | Kiểm tra liên dòng trong transaction trước COMMIT: số dòng, số câu đúng, điểm, vị trí 1…N liên tục, snapshot đầy đủ; vi phạm → rollback (4.7) | P0.3-1: ghi trùng câu hoặc trùng vị trí trong một bài → bị UNIQUE chặn; cùng câu/vị trí ở hai bài khác nhau → hợp lệ; dữ liệu liên dòng sai (giả lập) → rollback, không có bài nộp dở dang |
| Retry không phụ thuộc quiz hiện tại (P3-D12, P3-D13) | Snapshot trong `submission_answers` / `submissions` | Nhánh retry chỉ dùng dữ liệu đã lưu: so `course_id`, `quiz_id`, tập câu đã lưu; trả kết quả, điểm, `attempt_type` đã lưu; không ghi gì (4.7) | P0.3-1: retry sau khi enrollment `completed` / khóa học gỡ công bố / quiz gỡ liên kết → vẫn 200 với `attempt_type` ban đầu; retry với `question_id` ngoài tập đã lưu → 409 (không 422); xem lại bài cũ khi `questions` thay đổi giả lập → vẫn đúng nội dung lúc nộp |
| Không cấp chứng chỉ trùng (P3-D7) | UNIQUE(`certificates.enrollment_id`), UNIQUE(`certificate_code`), UNIQUE(`certificate_code_suffix`), CHECK mã | Khóa dòng `enrollments`, kiểm tra lại trước khi cấp; trùng mã → sinh lại có giới hạn (4.8) | P0.3-3: nộp đồng thời hai quiz bắt buộc cuối cùng / nộp quiz và xác nhận học liệu đồng thời → đúng 1 chứng chỉ; đuôi mã trùng (kể cả khác năm) bị từ chối và sinh lại; hết số lần thử → không cấp, không lỗi dữ liệu |
