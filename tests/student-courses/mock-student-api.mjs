// BACKEND GIẢ LẬP CHỈ DÙNG CHO KIỂM THỬ GIAO DIỆN S1–S2 – không dùng database, không phải code production.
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

let courses, enrollments, control, log, nextEnrollmentId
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

  return send(res, 404, { message: 'Not found' })
}).listen(PORT, () => console.log(`mock student API on ${PORT}`))
