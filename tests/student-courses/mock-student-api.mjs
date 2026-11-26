// BACKEND GIẢ LẬP CHỈ DÙNG CHO KIỂM THỬ GIAO DIỆN S1–S3 – không dùng database, không phải code production.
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

let courses, enrollments, control, log, nextEnrollmentId, materials, quizzes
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
  log = []
}
reset()

function send(res, status, body, cookies = []) {
  res.writeHead(status, {
    'Access-Control-Allow-Origin': ORIGIN,
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Headers': 'Content-Type, Accept, X-XSRF-TOKEN, X-Requested-With',
    'Access-Control-Allow-Methods': 'GET, POST, OPTIONS',
    ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    ...(cookies.length ? { 'Set-Cookie': cookies } : {}),
  })
  res.end(body !== undefined ? JSON.stringify(body) : undefined)
}
const cookiesOf = (h = '') => Object.fromEntries(h.split(';').filter(Boolean).map((c) => { const i = c.indexOf('='); return [c.slice(0, i).trim(), decodeURIComponent(c.slice(i + 1))] }))
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const own = (courseId) => enrollments.find((e) => e.user_id === student.id && e.course_id === courseId) ?? null
const requirementResource = (r) => r && { min_final_score: r.min_final_score, required_learning_material_percent: r.required_learning_material_percent, video_watch_threshold_percent: r.video_watch_threshold_percent, updated_at: r.updated_at }
const enrollmentResource = (e, withCourse = false) => ({ id: e.id, course_id: e.course_id, status: e.status, enrolled_at: e.enrolled_at, completed_at: e.completed_at, ...(withCourse ? { course: courseResource(courses.get(e.course_id), false) } : {}) })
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
  if (url.pathname === '/__control') {
    const patch = raw ? JSON.parse(raw) : {}
    if (patch.preEnroll) enrollments.push({ id: nextEnrollmentId++, user_id: student.id, course_id: patch.preEnroll, status: 'in_progress', enrolled_at: iso(1), completed_at: null })
    if (patch.unpublish) courses.get(patch.unpublish).published = false
    // S2: đăng ký thêm cho sinh viên thử vào n khóa học đã công bố chưa đăng ký; cùng enrolled_at (cũ hơn dữ liệu sẵn có)
    // để kiểm tra phân trang và thứ tự phụ theo id giảm dần
    if (patch.seedEnrollments) {
      const seedAt = iso(20000)
      const targets = [...courses.values()].filter((c) => c.published && !own(c.id)).slice(0, patch.seedEnrollments)
      for (const c of targets) enrollments.push({ id: nextEnrollmentId++, user_id: student.id, course_id: c.id, status: 'in_progress', enrolled_at: seedAt, completed_at: null })
    }
    delete patch.preEnroll; delete patch.unpublish; delete patch.seedEnrollments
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
    const created = { id: nextEnrollmentId++, user_id: student.id, course_id: course.id, status: 'in_progress', enrolled_at: new Date().toISOString(), completed_at: null }
    enrollments.push(created)
    return send(res, 201, { data: enrollmentResource(created, true) })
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
    const canSee = (m) => m.course_id === course.id && (m.retired_at === null || enrollment.enrolled_at < m.retired_at)
    const resource = (m) => ({ id: m.id, course_id: m.course_id, title: m.title, material_type: 'document', original_name: `${m.title}.${m.file_type}`, mime_type: 'application/octet-stream', file_type: m.file_type, file_size: m.file_size, sort_order: m.sort_order, is_retired: m.retired_at !== null, has_content: m.content !== null, ...(control.injectFilePath ? { file_path: `course-materials/${m.course_id}/secret-${m.id}.${m.file_type}` } : {}) })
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
