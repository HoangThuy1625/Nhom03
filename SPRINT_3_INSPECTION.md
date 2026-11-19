# SPRINT 3 – GIAI ĐOẠN 1: BÁO CÁO KIỂM TRA HIỆN TRẠNG

> Ngày kiểm tra: 14/11/2026 · Commit gốc: `f35d158` (branch `main`)
> Phạm vi: **chỉ đọc**. Không sửa code, không cài package, không chạy migration, không đổi `.env`,
> không gửi request đến nhà cung cấp AI. Báo cáo không chứa mật khẩu, API key, `APP_KEY` hay giá trị bí mật.

> **Ghi chú 18/11/2026:** đây là ảnh chụp hiện trạng ngày 14/11/2026, giữ nguyên làm hồ sơ. Các quyết định sau đó khác
> với một số phương án nêu ở đây: đã cài `smalot/pdfparser` v2.13.1; `memory_limit` nâng lên 256M trong `php.ini`
> (không dùng `ini_set` như phương án ở R2/mục 10); dự án yêu cầu **PHP ≥ 8.4.1**; phạm vi dự án đã mở rộng thành hai
> vai trò student/admin (xem `PROJECT_SCOPE.md`). Trạng thái triển khai: xem `SPRINT_3_IMPLEMENTATION_PLAN.md` và
> `PROJECT_STATUS.md`.

---

## 1. Hiện trạng backend

### 1.1 Phiên bản
| Thành phần | Phiên bản |
|---|---|
| PHP (CLI, Herd-lite) | 8.5.0 NTS x64 |
| Laravel | 13.40.0 |
| Laravel Sanctum | 4.3.3 |
| Guzzle (đã có sẵn qua framework) | 8.3.1 → dùng được `Illuminate\Support\Facades\Http` |
| PHPUnit | 12.5.43 |

### 1.2 Package Composer
- `require`: `laravel/framework`, `laravel/sanctum`, `laravel/tinker`.
- `require-dev`: `fakerphp/faker`, `laravel/pail`, `laravel/pao`, `laravel/pint`, `mockery/mockery`, `nunomaduro/collision`, `phpunit/phpunit`.
- **Không có** package đọc PDF/DOCX/PPTX (`smalot/pdfparser`, `phpoffice/*`, `spatie/pdf-to-text`… đều không có).
- **Không có** package AI (`openai-php/*`, `laravel/ai`, SDK khác…).

### 1.3 PHP extension và giới hạn
| Mục | Giá trị | Ý nghĩa với Sprint 3 |
|---|---|---|
| `zip`, `xmlreader`, `dom`, `SimpleXML`, `libxml`, `xml` | có | Đọc được DOCX/PPTX (là file ZIP chứa XML) **không cần package** |
| `zlib` | có | Giải nén stream FlateDecode trong PDF |
| `mbstring`, `iconv` | có | Chuẩn hóa/đổi bảng mã văn bản (UTF-8, UTF-16…) |
| `fileinfo`, `curl`, `openssl` | có | MIME, gọi HTTPS tới API AI |
| `intl` | **không có** | `php artisan db:table` và `Number::format()` lỗi; không ảnh hưởng chức năng Sprint 3 |
| `gd`, `imagick` | không có | Không xử lý ảnh/OCR được |
| `memory_limit` | **128M** | Rủi ro khi phân tích PDF 20 MB (xem mục 6) |
| `max_execution_time` (CLI/serve) | 0 | Không giới hạn thời gian ở `php artisan serve` |
| `upload_max_filesize` / `post_max_size` | 20M / 25M | Đã cấu hình ở Sprint 2 |

Chương trình ngoài: `pdftotext` (Poppler), `tesseract` (OCR), `libreoffice/soffice` — **đều không có**.

### 1.4 Cấu trúc liên quan đến Document
```
app/Http/Controllers/Api/DocumentController.php   index / store / show / destroy
app/Http/Requests/Documents/ListDocumentsRequest.php
app/Http/Requests/Documents/StoreDocumentRequest.php
app/Http/Resources/DocumentResource.php
app/Models/Document.php
```
- **Chưa có** thư mục `app/Services`, `app/Jobs`, `app/Exceptions` riêng.
- `Document` model:
  - `#[Fillable]`: `title, subject, file_path, original_name, mime_type, file_size` (chưa gồm `content`, `summary_text`).
  - `#[Hidden]`: `file_path, content`.
  - Hằng số: `STORAGE_DISK='local'`, `MAX_FILE_SIZE_KB=20480`, `ALLOWED_TYPES` (pdf/docx/pptx/txt → MIME chuẩn).
  - Quan hệ: `user()` (belongsTo). Phương thức `storageDirectoryFor()`, `fileType()`.
  - `User::documents()` (hasMany) là điểm vào duy nhất cho mọi truy vấn của controller.

### 1.5 API tài liệu hiện có (`routes/api.php`, tất cả `auth:sanctum`)
| Method | Endpoint | Ghi chú |
|---|---|---|
| GET | `/api/documents` | `q, subject, type, page, per_page(1–50)`; `meta.subjects` |
| POST | `/api/documents` | multipart `file, subject, title?`; `throttle:20,1`; 201 |
| GET | `/api/documents/{id}` | `whereNumber`; 404 nếu không phải của mình |
| DELETE | `/api/documents/{id}` | xóa bản ghi trong transaction rồi xóa file (có kiểm tra thư mục) |

`DocumentResource` trả về: `id, title, subject, original_name, mime_type, file_type, file_size, has_summary, created_at, updated_at`.
Không trả `file_path`, `content`, `summary_text`.

### 1.6 Queue
- `QUEUE_CONNECTION=database` (giá trị không bí mật); `config/queue.php` mặc định `database`, `retry_after=90`, `after_commit=false`.
- Bảng `jobs`, `job_batches`, `failed_jobs` đã tồn tại (đều 0 dòng).
- **Chưa có Job nào** trong dự án và **chưa có tiến trình `queue:work`** trong quy trình chạy dự án
  (hiện chỉ chạy `php artisan serve` + `npm run dev`).
- Nếu dispatch Job mà không chạy worker → Job nằm mãi trong bảng `jobs`, người dùng thấy "đang xử lý" vô hạn.

### 1.7 Storage
- Disk `local` → `storage/app/private`, `serve: true`, `throw: false`.
  Route `storage/{path}` do Laravel tạo **yêu cầu URL có chữ ký**, dự án không sinh URL có chữ ký nào → không truy cập công khai được.
- File tài liệu: `documents/{user_id}/{uuid}.{ext}`; tên vật lý do server sinh; `file_path` không bao giờ trả về client.
- Đọc file để trích xuất: dùng `Storage::disk('local')->path($document->file_path)` (đường dẫn tuyệt đối nội bộ, chỉ dùng phía server).
- Chưa có endpoint xem/tải file gốc.

### 1.8 Ghi chú
- `backend/CLAUDE.md` (của khung Laravel) yêu cầu cài `laravel/boost` → **không làm theo** (đang cấm cài package).

---

## 2. Hiện trạng frontend

| File | Hiện trạng |
|---|---|
| `services/http.js` | Axios, `withCredentials`, `withXSRFToken`, **timeout mặc định 30 giây** |
| `services/documentService.js` | `listDocuments`, `getDocument`, `uploadDocument` (timeout 5 phút), `deleteDocument`; `toDocument()` ánh xạ snake_case → camelCase, có `hasSummary` |
| `stores/documents.js` | Chỉ quản lý danh sách (`items, meta, status, error`), chống race request; trang chi tiết **không** dùng store để tải dữ liệu |
| `pages/documents/DocumentsPage.vue` | Upload + danh sách + lọc; chưa hiển thị trạng thái tóm tắt trong bảng |
| `pages/documents/DocumentDetailPage.vue` | Trạng thái `loading / ready / not_found / error`; thẻ "Tài liệu gốc" (metadata); thẻ "Tóm tắt AI" chỉ có chip `Đã có tóm tắt / Chưa có` và đoạn ghi chú "sẽ bổ sung ở giai đoạn tiếp theo"; nút xóa |
| `components/features/documents/` | `DocumentUploadPanel`, `DocumentList`, `DeleteDocumentDialog`, `DocumentFileIcon` |
| Base components có sẵn dùng được | `BaseCard`, `BaseButton`, `BaseTabs`, `BaseAlert`, `StatusChip` (có `tone="ai"`), `SkeletonBlock`, `EmptyState`, `MaterialIcon` |

- Không có chỗ nào dùng `v-html` → giữ nguyên nguyên tắc này khi hiển thị nội dung trích xuất và bản tóm tắt.

### Thiết kế Stitch liên quan
`design-stitch/.../upload_t_i_li_u_t_m_t_t_ai/screen.png` – khu **"Không gian Đối Soát & Nghiên Cứu Tài Liệu"**:
- Cột trái: thẻ tài liệu gốc (tên file, thông tin, trạng thái phân tích, khung xem trước, nút Tải bản gốc / Sinh Quiz / Tạo Flashcard).
- Cột phải: "Tóm tắt Thông minh" gồm khối **3 điểm cốt lõi** (Key Takeaways) và các **mục đánh số** (tiêu đề + đoạn văn/gạch đầu dòng).
- Có các phần **ngoài phạm vi Sprint 3 / chứa số liệu giả**: chỉ số "99.4% độ chính xác", "98/100 độ tin cậy", "14/20 lượt", tab Ngắn gọn/Chi tiết/Gạch đầu dòng, Mindmap, Flashcard, Nghe audio, Xuất PDF, URL/YouTube, "Gemini 1.5 Pro". → Không đưa vào, hoặc ẩn đi; không hiển thị số liệu không có thật.

### Cách bổ sung mà không phá giao diện hiện tại
- Giữ nguyên `DocumentsPage` và các component hiện có.
- `DocumentDetailPage`: giữ thẻ metadata ở trên; thay thẻ "Tóm tắt AI" bằng bố cục 2 cột ở màn hình `lg` (1 cột trên mobile):
  - Cột trái: **Nội dung trích xuất** (khung cuộn, `whitespace-pre-wrap`, hiện số ký tự, có thể bị cắt kèm thông báo).
  - Cột phải: **Tóm tắt AI** (điểm cốt lõi + các mục), nhãn "Nội dung do AI tạo", nút Tạo/Tạo lại tóm tắt.
- Tách thành component mới `DocumentContentPanel.vue`, `DocumentSummaryPanel.vue` để trang không phình to.

---

## 3. Hiện trạng database (đọc thực tế từ MySQL, chỉ đọc)

Database đang kết nối: `eduai_lms`. 14 migration **Ran** (batch 1–4), **0 Pending**.

### Bảng `documents`
| Cột | Kiểu | Null |
|---|---|---|
| `id` | bigint unsigned | NOT NULL (PK) |
| `user_id` | bigint unsigned | NOT NULL (FK → `users`, cascade) |
| `title` | varchar(255) | NOT NULL |
| `subject` | varchar(255) | NOT NULL (validation giới hạn 100) |
| `file_path` | varchar(255) | NOT NULL |
| `original_name` | varchar(255) | NOT NULL |
| `mime_type` | varchar(150) | NOT NULL |
| `file_size` | bigint unsigned | NOT NULL |
| **`content`** | **longtext** | **NULL** |
| **`summary_text`** | **longtext** | **NULL** |
| `created_at`, `updated_at` | timestamp | NULL |

- Index: `PRIMARY(id)`, `documents_user_id_foreign(user_id)`. Collation `utf8mb4_unicode_ci` (đủ cho tiếng Việt, emoji).
- `max_allowed_packet` = 512 MB → không bị giới hạn khi ghi `longtext` vài MB.
- Bảng tham chiếu đến `documents`: `quizzes.document_id`, `ai_recommendations.document_id` (đều cascade on delete).
- Số dòng hiện tại: `users` = 2, `documents` = 0, `jobs` = 0, `failed_jobs` = 0, `quizzes` = 0, `ai_recommendations` = 0.
  `content` và `summary_text` chưa có dữ liệu.

### Hệ quả quan trọng
`documents` **không có** cột trạng thái (`extraction_status`, `summary_status`), cột lỗi hay thời điểm tạo tóm tắt.
Vì không được sửa ERD, trạng thái phải **suy ra** từ dữ liệu có sẵn (đề xuất ở mục 7.3).

---

## 4. Các thư viện trích xuất tài liệu

### 4.1 Hiện có
Không có thư viện chuyên dụng. Chỉ có extension PHP: `zip`, `xmlreader`, `dom`, `zlib`, `mbstring`, `iconv`.

### 4.2 Đánh giá phương án theo từng loại
| Loại | Phương án | Cần package? | Đánh giá |
|---|---|---|---|
| **TXT** | `file_get_contents` có giới hạn + nhận diện BOM/UTF-16 + `mb_check_encoding`, chuyển về UTF-8 | Không | Đơn giản, chắc chắn |
| **DOCX** | `ZipArchive` + `XMLReader` đọc `word/document.xml` (`w:t`, ngắt dòng ở `w:p`, `w:br`, `w:tab`; bảng nằm sẵn trong luồng) | Không | Tự viết ~80 dòng; đọc dạng stream, ít tốn bộ nhớ; kiểm soát được zip bomb. `phpoffice/phpword` nặng, không cần |
| **PPTX** | `ZipArchive` + `XMLReader` đọc `ppt/slides/slideN.xml` (`a:t`, ngắt ở `a:p`); thứ tự slide lấy từ `ppt/presentation.xml` + `_rels` (hoặc sắp theo số N) | Không | `phpoffice/phppresentation` không hỗ trợ đọc tốt → tự viết là hợp lý |
| **PDF** | **`smalot/pdfparser`** (PHP thuần, giấy phép LGPL-3.0) | **Có** | Phổ biến nhất cho PHP thuần; không cần chương trình ngoài. Nhược điểm: nạp toàn bộ file vào RAM, chậm/tốn RAM với PDF lớn; một số PDF có font mã hóa lạ trả ra ký tự sai |
| PDF (thay thế) | `spatie/pdf-to-text` + Poppler `pdftotext` | Có + cài phần mềm ngoài | Chất lượng/tốc độ tốt hơn nhưng phải cài Poppler trên Windows và máy chấm demo → không khuyến nghị |
| PDF (thay thế) | Tự giải mã stream PDF | Không | Không khả thi một cách đáng tin cậy (font CID, ToUnicode, nén nhiều kiểu) |

**Đề xuất:** chỉ cài **1 package `smalot/pdfparser`** cho PDF (cần bạn duyệt); DOCX/PPTX/TXT tự viết bằng extension sẵn có.
Khi cài sẽ chạy `composer require smalot/pdfparser --dry-run` trước để kiểm tra tương thích PHP 8.5.

### 4.3 PDF dạng ảnh (scan) và OCR
- PDF scan không có lớp văn bản → `smalot/pdfparser` trả về chuỗi rỗng.
- OCR cần `tesseract` (không có) hoặc dịch vụ OCR/vision từ bên thứ ba → **đề xuất ngoài phạm vi Sprint 3**.
- Xử lý: nếu văn bản sau chuẩn hóa quá ngắn (vd. < 50 ký tự có nghĩa) → báo "Không trích xuất được văn bản. Tài liệu có thể là bản scan/ảnh; hệ thống chưa hỗ trợ OCR."

---

## 5. Đánh giá khả năng tích hợp AI

### 5.1 Hiện trạng
- **Chưa có AI Service**, chưa có package AI, chưa có cấu hình AI trong `config/services.php`.
- `.env.example` và `.env` (chỉ đọc **tên biến**) **không có** biến nào liên quan AI (`OPENAI_*`, `AI_*`…).
- Source code không có tham chiếu tới OpenAI/nhà cung cấp AI nào. `PROJECT_SCOPE.md` và `CLAUDE.md` xác định **OpenAI, gọi từ Laravel**.
- Tên model trong thiết kế Stitch ("Gemini 1.5 Pro", "DeepSeek-R1 & GPT-4o", "RAG Semantic V2.4") là chữ trang trí, **không** phản ánh tích hợp thật → không hiển thị.

### 5.2 Phương án tích hợp
| Phương án | Ưu | Nhược |
|---|---|---|
| **A. Laravel HTTP Client (`Http::`) gọi thẳng REST API OpenAI** (khuyến nghị) | Không cần package mới (Guzzle đã có); kiểm thử dễ bằng `Http::fake()` + `Http::preventStrayRequests()`; kiểm soát timeout/retry rõ ràng | Tự viết ~100 dòng client + xử lý lỗi |
| B. `openai-php/laravel` | SDK có kiểu dữ liệu, có fake riêng | Thêm 2–3 package; phải chờ hỗ trợ Laravel 13/PHP 8.5 |
| C. SDK AI đa nhà cung cấp của hệ sinh thái Laravel | Đổi nhà cung cấp dễ | Thêm package, mới, vượt nhu cầu đồ án |

**Thiết kế đề xuất (phương án A):**
- `config/services.php` thêm khối `openai` đọc từ env (không có giá trị mặc định cho key):
  `OPENAI_API_KEY`, `OPENAI_MODEL`, `OPENAI_BASE_URL` (mặc định URL chính thức), `OPENAI_TIMEOUT` (giây).
- `.env.example` thêm các tên biến trên **với giá trị rỗng**. Bạn tự điền key vào `.env` (tôi không đọc, không sửa `.env`).
- `app/Services/Ai/OpenAiClient.php`: gửi request, timeout, retry 1 lần cho lỗi 429/5xx/timeout, ánh xạ lỗi sang `AiServiceException` với thông điệp tiếng Việt an toàn (không chứa key, không chứa response thô).
- `app/Services/Ai/DocumentSummarizer.php`: dựng prompt, cắt nội dung theo giới hạn, yêu cầu **đầu ra JSON có schema** (structured output), kiểm tra lại JSON trước khi lưu.
- Không có key → API trả 503 "Chức năng AI chưa được cấu hình", **không** giả lập kết quả.
- Tên model: đặt qua `OPENAI_MODEL` — **cần bạn chọn** (ưu tiên model rẻ, hỗ trợ JSON schema, hỗ trợ tiếng Việt tốt).

### 5.3 Định dạng `summary_text` đề xuất
Lưu **chuỗi JSON** (cột `longtext` hiện có) theo cấu trúc bám thiết kế Stitch:
```json
{
  "version": 1,
  "model": "<tên model>",
  "generated_at": "2026-11-14T10:15:00+07:00",
  "source_truncated": false,
  "key_points": ["…", "…", "…"],
  "sections": [{ "title": "…", "content": "…", "bullets": ["…"] }]
}
```
- Frontend render bằng nội suy văn bản (không `v-html`) → không có nguy cơ XSS từ đầu ra AI.
- `generated_at` nằm trong JSON → hiển thị "Tạo lúc…" mà không cần thêm cột.
- Phương án thay thế: lưu Markdown thuần → cần thư viện render Markdown + sanitize ở frontend (thêm package) → không khuyến nghị.

---

## 6. Các vấn đề và rủi ro kỹ thuật

| # | Vấn đề / rủi ro | Mức | Biện pháp đề xuất |
|---|---|---|---|
| R1 | **Không có cột trạng thái** trích xuất/tóm tắt | Cao | Quy ước: `content = NULL` chưa trích xuất; `content = ''` đã thử nhưng không có văn bản; có chữ = đã trích xuất. Tóm tắt: `summary_text` NULL/JSON. Trạng thái "đang xử lý" chỉ tồn tại phía client (đồng bộ) hoặc trong Cache (nếu dùng queue) |
| R2 | **`memory_limit = 128M`** + `smalot/pdfparser` nạp cả file → PDF 15–20 MB có thể **Fatal error: Allowed memory exhausted** (không bắt được bằng try/catch) | Cao | Trích xuất **tách khỏi upload** (sau khi bản ghi đã commit) nên lỗi fatal không làm mất tài liệu; nâng `memory_limit` tạm thời cho riêng request trích xuất bằng `ini_set` (vd. 512M, không sửa php.ini); cấu hình pdfparser bỏ nội dung ảnh, giới hạn bộ nhớ giải nén; dừng khi đủ số ký tự tối đa |
| R3 | **`DocumentController@index` hiện `SELECT *`** → nạp cả `content` và `summary_text` (có thể vài MB/dòng) cho mỗi trang danh sách dù không trả về | Trung bình (sẽ thành Cao khi có dữ liệu) | Chọn cột cụ thể; tính `has_content`/`has_summary` bằng biểu thức SQL (`content IS NOT NULL AND content <> ''`) |
| R4 | **`php artisan serve` trên Windows xử lý tuần tự** (`PHP_CLI_SERVER_WORKERS` không hỗ trợ Windows) → request tóm tắt đồng bộ 20–60 giây **chặn mọi request khác** (kể cả `/auth/me` ở tab khác) | Trung bình | Chấp nhận cho demo 1 người dùng (phương án đồng bộ) hoặc dùng queue + worker (phương án B, mục 7.2) |
| R5 | Nội dung quá dài so với giới hạn ngữ cảnh/chi phí của model | Cao | Giới hạn lưu `content` (vd. 500.000 ký tự) và giới hạn gửi AI (vd. 60.000 ký tự ≈ 20–30k token tiếng Việt); vượt quá thì cắt + đánh dấu `source_truncated` và hiển thị cảnh báo. Chia đoạn rồi tóm tắt nhiều lần (map-reduce) để sau |
| R6 | File hỏng / mã hóa mật khẩu / DOCX-PPTX thực chất không hợp lệ | Trung bình | Bắt `Throwable` trong từng extractor → 422 "Không đọc được nội dung tệp"; ghi log `document_id` (không ghi nội dung, không ghi đường dẫn) |
| R7 | **Zip bomb** trong DOCX/PPTX (XML giải nén cực lớn) | Trung bình | Kiểm tra `ZipArchive::statIndex()['size']` trước khi đọc (vd. tổng ≤ 50 MB, ≤ 500 slide); đọc bằng `XMLReader` dạng stream; tắt entity ngoài (mặc định libxml ≥ 2.9 đã tắt) |
| R8 | Ký tự không hợp lệ UTF-8, byte NUL, ký tự điều khiển trong PDF/TXT → lỗi ghi MySQL hoặc JSON | Trung bình | `mb_scrub`, xóa ký tự điều khiển (giữ `\n`, `\t`), gộp khoảng trắng, chuẩn hóa xuống dòng |
| R9 | TXT dạng UTF-16 hoặc Windows-1258/1252 | Thấp | Nhận diện BOM; không phải UTF-8 hợp lệ thì thử chuyển từ Windows-1252 qua `mb_convert_encoding` |
| R10 | Thứ tự slide PPTX khác thứ tự tên file `slideN.xml` khi người dùng đã sắp xếp lại | Thấp | Đọc thứ tự từ `ppt/presentation.xml` (`p:sldIdLst`) + `ppt/_rels/presentation.xml.rels` |
| R11 | **Prompt injection** trong nội dung tài liệu ("bỏ qua hướng dẫn…") | Thấp–TB | System prompt coi tài liệu là dữ liệu; bọc nội dung bằng dấu phân cách; bắt buộc JSON schema; không cấp công cụ cho model; kiểm tra lại JSON trước khi lưu. Tác động giới hạn ở bản tóm tắt của chính sinh viên đó |
| R12 | Chi phí và lạm dụng API AI | Trung bình | `throttle` riêng cho endpoint tóm tắt (vd. 5 lần/phút/người) + không tự tạo lại nếu đã có (phải bấm "Tạo lại"); giới hạn input |
| R13 | Lỗi nhà cung cấp: 401 (key sai), 429 (hết hạn mức), 5xx, timeout, JSON không hợp lệ | Trung bình | Ánh xạ thành 502/503/504 với thông điệp tiếng Việt; **không lưu** `summary_text` khi lỗi; không lộ chi tiết kỹ thuật |
| R14 | Lộ API key | Cao nếu xảy ra | Key chỉ trong `.env` backend; không log header request; `APP_DEBUG=true` hiện tại làm lỗi JSON kèm stack trace → message ngoại lệ không được chứa key; frontend không có bất kỳ biến AI nào |
| R15 | Lộ đường dẫn file riêng tư | Thấp | Giữ `file_path` trong `#[Hidden]`; thông báo lỗi/log chỉ dùng `document_id` |
| R16 | Quyền sở hữu với endpoint mới | Thấp | Mọi endpoint mới dùng lại `findOwnedDocument()` (404 cho tài liệu người khác) |
| R17 | Trả `content` rất lớn về frontend làm trình duyệt chậm | Trung bình | Endpoint nội dung trả tối đa N ký tự (vd. 100.000) + cờ `truncated` + tổng số ký tự |
| R18 | Quyền riêng tư: nội dung tài liệu gửi tới OpenAI | Trung bình | Hiển thị ghi chú ở nút "Tạo tóm tắt" rằng nội dung sẽ được gửi tới dịch vụ AI để xử lý |
| R19 | Fixture DOCX/PPTX trong test Sprint 2 là file tối giản tự tạo | Thấp | Test Sprint 3 tạo fixture bằng `ZipArchive` có cấu trúc XML chuẩn; thêm 1 lần thử thủ công với file xuất từ Word/PowerPoint thật (trên máy dev, không ghi vào MySQL thật nếu bạn không cho phép) |
| R20 | Thiếu extension `intl` | Thấp | Chỉ ảnh hưởng `db:table`/`Number::format`; không dùng trong Sprint 3 |

---

## 7. Đề xuất kiến trúc Sprint 3

### 7.1 Luồng xử lý (phương án A – đồng bộ, khuyến nghị cho đồ án)
```
[Upload]  POST /documents  (giữ nguyên Sprint 2, không trích xuất trong request này)
              │ 201
              ▼
[Trích xuất] POST /documents/{id}/extract      ← frontend tự gọi ngay sau upload thành công
              │  DocumentTextExtractor → Pdf/Docx/Pptx/PlainText extractor
              │  chuẩn hóa văn bản → cắt tối đa CONTENT_MAX_CHARS → lưu documents.content
              ▼
[Xem nội dung] GET /documents/{id}/content     ← trả tối đa N ký tự + truncated + total_chars
              ▼
[Tóm tắt]   POST /documents/{id}/summary       ← sinh viên bấm "Tạo tóm tắt"/"Tạo lại"
              │  content NULL → tự trích xuất trước; content '' → 422 (không có văn bản)
              │  DocumentSummarizer → OpenAiClient (timeout, retry 1 lần)
              │  kiểm tra JSON → lưu documents.summary_text
              ▼
[Hiển thị]  GET /documents/{id}  → thêm has_content, extraction_state, summary (JSON đã parse)
```
- Tách trích xuất khỏi upload → upload vẫn nhanh; nếu trích xuất lỗi (kể cả hết bộ nhớ) tài liệu vẫn còn và có thể thử lại.
- Không thêm cột, không thêm migration; chỉ dùng `content` và `summary_text`.

### 7.2 Phương án B – Queue (để bạn cân nhắc)
- `ExtractDocumentTextJob`, `SummarizeDocumentJob` chạy trên queue `database` (bảng `jobs` đã có).
- Trạng thái "đang xử lý / lỗi" lưu ở Cache (`CACHE_STORE=database`) với khóa `document:{id}:summary`, frontend polling 2–3 giây.
- Ưu: không chặn `php artisan serve`, chịu được timeout dài. Nhược: phải luôn chạy `php artisan queue:work` khi demo; trạng thái trong Cache có thể mất; phức tạp hơn để test và trình bày.

### 7.3 Quy ước trạng thái (không cần cột mới)
| Dữ liệu | `extraction_state` trả về |
|---|---|
| `content IS NULL` | `pending` (chưa trích xuất / trích xuất lỗi) |
| `content = ''` | `empty` (không có lớp văn bản – có thể là PDF scan) |
| `content` có chữ | `ready` |

`has_summary` giữ như cũ. Lỗi trích xuất/tóm tắt trả trực tiếp trong response của request đó.

### 7.4 Thành phần backend
```
app/Services/Documents/DocumentTextExtractor.php          chọn extractor theo file_type, giới hạn, chuẩn hóa
app/Services/Documents/Extractors/TextExtractor.php       interface
app/Services/Documents/Extractors/PlainTextExtractor.php
app/Services/Documents/Extractors/DocxTextExtractor.php   ZipArchive + XMLReader
app/Services/Documents/Extractors/PptxTextExtractor.php   ZipArchive + XMLReader
app/Services/Documents/Extractors/PdfTextExtractor.php    smalot/pdfparser (nếu được duyệt)
app/Services/Documents/TextNormalizer.php
app/Services/Ai/OpenAiClient.php
app/Services/Ai/DocumentSummarizer.php
app/Exceptions/DocumentExtractionException.php
app/Exceptions/AiServiceException.php
app/Http/Controllers/Api/DocumentContentController.php    extract + content
app/Http/Controllers/Api/DocumentSummaryController.php    summary
```
- Giới hạn cấu hình tập trung (vd. `config/documents.php` hoặc hằng số trong `Document`):
  `CONTENT_MAX_CHARS`, `CONTENT_PREVIEW_MAX_CHARS`, `AI_INPUT_MAX_CHARS`, `ZIP_MAX_UNCOMPRESSED_BYTES`.
- Route mới (`auth:sanctum`, `whereNumber`):
  `POST /documents/{id}/extract` (`throttle:10,1`), `GET /documents/{id}/content`, `POST /documents/{id}/summary` (`throttle:5,1`).
- Mã lỗi: 404 (không sở hữu), 422 (không đọc được/không có văn bản), 429 (throttle), 502 (AI trả lỗi/JSON sai), 503 (chưa cấu hình AI), 504 (timeout AI).
- Gán `content`/`summary_text` bằng thuộc tính tường minh (`$document->content = …; save()`), không mở `#[Fillable]` cho hai cột này.

### 7.5 Thành phần frontend
- `documentService.js`: `extractDocument(id)`, `getDocumentContent(id)`, `generateSummary(id)` (timeout ~120 giây); `toDocument()` thêm `hasContent`, `extractionState`, `summary`.
- `DocumentUploadPanel`/`DocumentsPage`: sau upload thành công gọi trích xuất (không chặn giao diện; lỗi trích xuất không làm upload "thất bại").
- `DocumentDetailPage.vue`: bố cục đối soát 2 cột theo Stitch; trạng thái rõ ràng: đang trích xuất / không có văn bản (gợi ý PDF scan) / chưa tóm tắt / đang tạo / lỗi + thử lại / có tóm tắt.
- `DocumentContentPanel.vue`, `DocumentSummaryPanel.vue` (mới).
- Nhãn "Nội dung do AI tạo – hãy đối chiếu với tài liệu gốc"; không hiển thị chỉ số độ chính xác/độ tin cậy giả.

---

## 8. Danh sách file dự kiến tạo hoặc chỉnh sửa

### Backend – tạo mới
- `app/Services/Documents/DocumentTextExtractor.php`
- `app/Services/Documents/TextNormalizer.php`
- `app/Services/Documents/Extractors/{TextExtractor, PlainTextExtractor, DocxTextExtractor, PptxTextExtractor, PdfTextExtractor}.php`
- `app/Services/Ai/{OpenAiClient, DocumentSummarizer}.php`
- `app/Exceptions/{DocumentExtractionException, AiServiceException}.php`
- `app/Http/Controllers/Api/{DocumentContentController, DocumentSummaryController}.php`
- `config/documents.php` (giới hạn ký tự/dung lượng giải nén) – hoặc hằng số trong model
- `tests/Unit/Documents/{PlainText, Docx, Pptx, Pdf}ExtractorTest.php`, `tests/Unit/Documents/TextNormalizerTest.php`
- `tests/Feature/Documents/{DocumentExtractionApiTest, DocumentSummaryApiTest}.php`

### Backend – chỉnh sửa
- `routes/api.php` (3 route mới)
- `app/Http/Controllers/Api/DocumentController.php` (index chọn cột cụ thể – R3)
- `app/Http/Resources/DocumentResource.php` (`has_content`, `extraction_state`; `summary` chỉ ở trang chi tiết)
- `app/Models/Document.php` (hằng số/helper trạng thái; giữ `#[Hidden]`)
- `config/services.php` (khối `openai`)
- `.env.example` (thêm tên biến AI, **giá trị rỗng**)
- `composer.json`, `composer.lock` (chỉ khi duyệt `smalot/pdfparser`)
- `tests/Feature/Documents/DocumentApiTest.php` (bổ sung assert trường mới, nếu cần)

### Frontend – tạo mới
- `src/components/features/documents/DocumentContentPanel.vue`
- `src/components/features/documents/DocumentSummaryPanel.vue`

### Frontend – chỉnh sửa
- `src/services/documentService.js`
- `src/pages/documents/DocumentDetailPage.vue`
- `src/pages/documents/DocumentsPage.vue` và/hoặc `DocumentUploadPanel.vue` (gọi trích xuất sau upload)
- (tùy chọn) `DocumentList.vue` – chip "Đã tóm tắt"

### Không động tới
`.env`, migration, ERD, `php.ini`, Auth, cấu hình Sanctum/CORS.

---

## 9. Kế hoạch kiểm thử

### 9.1 Backend (PHPUnit – SQLite `:memory:`, `Storage::fake()`, `Http::fake()` + `Http::preventStrayRequests()`)
- **Không bao giờ gọi OpenAI thật trong test**; `TestCase` hiện có tiếp tục chặn chạy trên MySQL.
- Extractor (unit, fixture tạo bằng code):
  - TXT: UTF-8, UTF-8 BOM, UTF-16LE BOM, Windows-1252, rỗng, chỉ khoảng trắng, có byte NUL.
  - DOCX: nhiều đoạn, bảng, tiếng Việt có dấu, thiếu `word/document.xml`, ZIP hỏng, XML vượt giới hạn giải nén.
  - PPTX: nhiều slide, thứ tự theo `presentation.xml`, slide rỗng, ZIP hỏng.
  - PDF: PDF văn bản tối giản, PDF không có lớp văn bản (→ `''`), PDF hỏng/mã hóa.
  - Cắt nội dung khi vượt `CONTENT_MAX_CHARS`; chuẩn hóa xuống dòng/ký tự điều khiển.
- API trích xuất: 401 chưa đăng nhập; 404 tài liệu người khác/ID lớn; lưu `content`; `content=''` với file không có chữ; file vật lý bị mất → 422/404 có thông điệp, không 500; không lộ `file_path`.
- API nội dung: cắt theo `CONTENT_PREVIEW_MAX_CHARS`, cờ `truncated`, `total_chars`; 409/422 khi chưa trích xuất.
- API tóm tắt (`Http::fake`): thành công lưu JSON hợp lệ; thiếu key → 503 và không có request đi ra; 401/429/500 từ nhà cung cấp → 502/503; timeout → 504; JSON sai schema → 502 và **không** ghi đè tóm tắt cũ; input bị cắt đúng `AI_INPUT_MAX_CHARS` (kiểm tra body request đã fake); throttle → 429; tài liệu người khác → 404 và không gọi AI.
- `DocumentResource`/index: không có `content`, `file_path`; `has_content`/`extraction_state` đúng 3 trạng thái; index không nạp cột `content` (kiểm tra query log).
- Toàn bộ 70 test cũ vẫn xanh; Pint sạch.

### 9.2 Frontend
- `npm run build`, `npm run lint`, `npm run format:check`.
- E2E bằng backend giả lập trong scratchpad (ngoài repo), như Sprint 2: mọi trạng thái của trang chi tiết (pending/empty/ready; chưa tóm tắt/đang tạo/lỗi 502/503/504/429/có tóm tắt), nội dung bị cắt, mobile 390px và desktop, không có `v-html`, không có biến AI trong bundle (`grep` thư mục `dist`).

### 9.3 Thử nghiệm thật (chỉ khi bạn cho phép)
- Trích xuất với file PDF/DOCX/PPTX thật xuất từ Word/PowerPoint – chạy bằng script đọc file cục bộ, không ghi MySQL.
- Gọi OpenAI thật **1 lần** với nội dung ngắn sau khi bạn tự điền key vào `.env` và xác nhận.

---

## 10. Các thông tin cần bạn xác nhận trước khi triển khai

1. **Package PDF:** đồng ý cài `smalot/pdfparser` (LGPL-3.0, PHP thuần) không? DOCX/PPTX/TXT tự viết, không cần package.
2. **Cách gọi AI:** dùng Laravel HTTP Client gọi thẳng REST API OpenAI (không thêm package) – đồng ý không?
3. **Model AI:** chọn model nào cho `OPENAI_MODEL`? Bạn sẽ tự điền `OPENAI_API_KEY` vào `.env` (tôi không đọc/sửa `.env`).
4. **Được sửa `.env.example`** để thêm tên biến AI với giá trị rỗng không?
5. **Đồng bộ (A) hay queue (B)** cho tóm tắt? (A đơn giản, nhưng chặn `php artisan serve` 20–60 giây; B cần chạy `queue:work`.)
6. **Thời điểm trích xuất:** tự động ngay sau upload (frontend gọi `/extract`) hay chỉ khi bấm "Tạo tóm tắt"/"Xem nội dung"?
7. **Giới hạn:** lưu `content` tối đa ~500.000 ký tự; gửi AI tối đa ~60.000 ký tự (cắt + cảnh báo, chưa làm map-reduce); hiển thị nội dung tối đa ~100.000 ký tự – đồng ý các con số này?
8. **Định dạng `summary_text`:** JSON có cấu trúc (key_points + sections, khuyến nghị) hay văn bản Markdown?
9. **Quy ước `content = ''`** nghĩa là "không có văn bản (có thể là PDF scan)" và **OCR nằm ngoài phạm vi Sprint 3** – đồng ý không?
10. **Tạo lại tóm tắt:** cho phép ghi đè bản cũ (có hộp xác nhận) không? Giới hạn `throttle:5,1` cho tóm tắt, `throttle:10,1` cho trích xuất có phù hợp?
11. **Nâng `memory_limit` tạm thời bằng `ini_set`** (vd. 512M) chỉ trong request trích xuất PDF – đồng ý không? (Không sửa `php.ini`.)
12. **Sửa `DocumentController@index`** để không `SELECT *` (rủi ro R3) – đưa vào Sprint 3 không?
13. **Endpoint xem/tải file gốc** (nút "Tải bản gốc" trong Stitch) – làm trong Sprint 3 hay để sau?
14. **Thông báo quyền riêng tư** "Nội dung tài liệu sẽ được gửi tới dịch vụ AI để tóm tắt" ở nút Tạo tóm tắt – đồng ý nội dung này?
15. Xác nhận **ẩn** các phần Stitch ngoài phạm vi: Mindmap, Flashcard, Nghe audio, Xuất PDF, tab Ngắn gọn/Chi tiết, URL/YouTube, các chỉ số độ chính xác/độ tin cậy.
