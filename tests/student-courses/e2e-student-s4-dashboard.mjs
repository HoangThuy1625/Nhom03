// Kiểm thử E2E S4 (phần 2) – Tổng quan sinh viên (/dashboard): "Khóa học đang học" + "Tài liệu gần đây", điều hướng
// from=dashboard. CDP, Chrome headless, không cần package ngoài.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s4-dashboard.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s4d trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9377
const profile = join(outDir, 'profile-s4d')
rmSync(profile, { recursive: true, force: true })
mkdirSync(join(outDir, 'shots'), { recursive: true })
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless=new', '--disable-gpu', '--no-first-run', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, 'about:blank'])
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let wsUrl
for (let i = 0; i < 50 && !wsUrl; i++) { try { wsUrl = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((t) => t.type === 'page')?.webSocketDebuggerUrl } catch { /* Chrome chưa sẵn sàng */ } if (!wsUrl) await sleep(200) }
const ws = new WebSocket(wsUrl)
await new Promise((r) => ws.addEventListener('open', r))
let nextId = 1
const pending = new Map()
const consoleEntries = []
ws.addEventListener('message', ({ data }) => {
  const msg = JSON.parse(data)
  if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); return }
  if (msg.method === 'Runtime.exceptionThrown') consoleEntries.push({ level: 'exception', text: msg.params.exceptionDetails.exception?.description ?? msg.params.exceptionDetails.text })
  else if (msg.method === 'Runtime.consoleAPICalled' && ['error', 'warning', 'assert'].includes(msg.params.type)) consoleEntries.push({ level: msg.params.type, text: msg.params.args.map((a) => a.value ?? a.description).join(' ') })
})
const send = (method, params = {}) => new Promise((resolve) => { const id = nextId++; pending.set(id, resolve); ws.send(JSON.stringify({ id, method, params })) })
const js = async (expression) => {
  const res = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
  if (res.result?.exceptionDetails) throw new Error(`JS error: ${res.result.exceptionDetails.exception?.description} in ${expression}`)
  return res.result?.result?.value
}
await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable')

const results = []
const apiLog = async () => (await (await fetch(`${API}/__log`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
/** Điều hướng trong app (SPA) – không chờ, để request trước vẫn đang chạy */
const push = (path) => js(`(document.querySelector('#app').__vue_app__.config.globalProperties.$router.push(${JSON.stringify(path)}), true)`)
const path = () => js('location.pathname + location.search')
const main = () => js(`document.querySelector('main')?.innerText ?? ''`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.innerText ?? '').includes(${JSON.stringify(s)})`
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isMine = (l) => l.method === 'GET' && l.path === '/api/student/my-courses'
const isDocs = (l) => l.method === 'GET' && l.path === '/api/documents'
// LEARNING-ALERTS-3: khối "Cảnh báo học tập" (kiểm thử chi tiết ở S10) – request hợp lệ của Tổng quan
const isAlerts = (l) => l.method === 'GET' && l.path === '/api/student/learning-alerts'
const section = (id) => `document.querySelector('section[aria-labelledby="${id}"]')`
const COURSES = section('dashboard-courses-heading')
const DOCS = section('dashboard-documents-heading')
const sectionText = (sel) => js(`${sel}?.innerText ?? ''`)
const courseTitles = () => js(`[...${COURSES}.querySelectorAll('ul > li h2')].map((h) => h.innerText.trim())`)
const docItems = () => js(`[...${DOCS}.querySelectorAll('ol > li')].map((li) => ({ title: li.querySelector('h3')?.innerText.trim(), text: li.innerText, href: new URL(li.querySelector('a').href).pathname + new URL(li.querySelector('a').href).search }))`)
const ready = `${COURSES}?.querySelectorAll('ul > li').length > 0 && ${DOCS}?.querySelectorAll('ol > li').length > 0`
const clickIn = (sel, label) => js(`(() => { const el = [...${sel}.querySelectorAll('a, button')].find((e) => e.innerText.trim().includes(${JSON.stringify(label)}) && !e.disabled); if (!el) return false; el.click(); return true })()`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s4-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const RECENT = ['Bài giảng dài đã trích xuất', 'Tệp bị hỏng', 'Ảnh chụp bảng biểu', 'Giáo trình CSDL chương 1', 'Tài liệu rất lớn']
let tStart

try {
  await resetMock()
  tStart = Date.now()
  // ---- A. Quyền truy cập ----
  await go('/dashboard')
  // Profile Chrome mới tải toàn bộ module Vite lần đầu (1,5–2,5 giây) → chờ chuyển hướng thay vì chỉ ngủ cố định
  await waitFor(`location.pathname === '/login'`)
  await check('A1. Khách vào /dashboard → chuyển về đăng nhập', (await js('location.pathname')) === '/login')
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('admin')
  await go('/dashboard')
  await check('A2. Admin vào /dashboard → trang 403', (await js('location.pathname')) === '/403')
  await setRole('student')
  let t0 = Date.now()
  await go('/dashboard')
  await waitFor(ready)
  let body = await main()
  await check('A3. Sinh viên vào /dashboard → tiêu đề "Tổng quan", lời chào theo tên, 2 khu vực', body.includes('Tổng quan') && body.includes('Xin chào, Sinh viên Thử.') && body.includes('Khóa học đang học') && body.includes('Tài liệu gần đây'))
  await check('A4. Không còn trang giữ chỗ cũ', !/đang được xây dựng|Sprint \d|mục tiêu, tiến độ và gợi ý/i.test(body))

  // ---- B. Request ----
  const mine = await calls(t0, isMine)
  const docs = await calls(t0, isDocs)
  await check('B1. my-courses gọi đúng 1 lần với page=1&per_page=50', mine.length === 1 && mine[0].query === '?page=1&per_page=50', mine.map((c) => c.query).join())
  await check('B2. documents gọi đúng 1 lần với page=1&per_page=5', docs.length === 1 && docs[0].query === '?page=1&per_page=5', docs.map((c) => c.query).join())
  await check('B3. Hai request được gửi độc lập, gần như đồng thời (<400ms)', mine[0] && docs[0] && Math.abs(mine[0].at - docs[0].at) < 400, `${Math.abs(mine[0]?.at - docs[0]?.at)}ms`)
  const others = (await calls(t0, (l) => l.path.startsWith('/api/') && !isMine(l) && !isDocs(l) && !isAlerts(l) && l.path !== '/api/auth/me'))
  await check('B4. Không gọi API chi tiết/nội dung tài liệu, chi tiết khóa học hay API khác', others.length === 0, JSON.stringify(others.map((l) => l.path)))

  // ---- C. Khóa học đang học ----
  let titles = await courseTitles()
  let ctext = await sectionText(COURSES)
  await check('C1. Chỉ khóa in_progress (khóa 2, 20), không có khóa completed (07), đúng thứ tự API', JSON.stringify(titles) === JSON.stringify(['Lập trình Web với Laravel', 'Khóa học đã gỡ công bố']), JSON.stringify(titles))
  await check('C2. Thẻ có ngày đăng ký và nhãn "Ngừng nhận đăng ký mới" cho khóa đã gỡ công bố', /Đăng ký \d{2}\/\d{2}\/\d{4}/.test(ctext) && ctext.toLowerCase().includes('ngừng nhận đăng ký mới'))
  await check('C3. "Xem tất cả" → /my-courses', await js(`[...${COURSES}.querySelectorAll('a')].some((a) => a.innerText.includes('Xem tất cả') && new URL(a.href).pathname === '/my-courses')`))
  await control({ seedEnrollments: 10 })
  await go('/dashboard')
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 3`)
  titles = await courseTitles()
  await check('C4. Nhiều khóa đang học → tối đa 3 thẻ, đúng thứ tự (2, 20, khóa seed id lớn nhất)', titles.length === 3 && titles[0] === 'Lập trình Web với Laravel' && titles[1] === 'Khóa học đã gỡ công bố', JSON.stringify(titles))
  await control({ completeEnrollmentFor: 2 })
  await go('/dashboard')
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 3`)
  titles = await courseTitles()
  await check('C5. Khóa mới nhất chuyển sang completed → không còn hiển thị là đang học', !titles.includes('Lập trình Web với Laravel') && titles[0] === 'Khóa học đã gỡ công bố', JSON.stringify(titles))
  await resetMock()
  await go('/dashboard')
  await waitFor(ready)
  await js(`[...${COURSES}.querySelectorAll('ul > li a')].find((a) => a.innerText.includes('Lập trình Web với Laravel')).click()`)
  await waitFor(`location.pathname === '/courses/2'`)
  await waitFor(has('Thông tin đăng ký của bạn'))
  const backCourse = await js(`(() => { const a = document.querySelector('main a'); return { path: new URL(a.href).pathname, text: a.innerText.trim() } })()`)
  await check('C6. Mở khóa học từ Tổng quan → /courses/2?from=dashboard, nút quay lại "Tổng quan"', (await path()) === '/courses/2?from=dashboard' && backCourse.path === '/dashboard' && backCourse.text.endsWith('Tổng quan'), JSON.stringify(backCourse))
  await js(`[...document.querySelectorAll('main [role=tab]')].find((t) => t.innerText.includes('Học liệu')).click()`)
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  await js(`document.querySelectorAll('main ol > li')[0].querySelector('a').click()`)
  await waitFor(`document.querySelector('main article') !== null`)
  await check('C7. from=dashboard được chuyển tiếp sang trình đọc S3', (await path()) === '/courses/2/materials/204?from=dashboard')
  await js(`document.querySelector('main a').click()`)
  await waitFor(`location.pathname === '/courses/2'`)
  await check('C8. Trình đọc → quay lại khóa học giữ from=dashboard', new URLSearchParams(await js('location.search')).get('from') === 'dashboard')
  await waitFor(has('Học liệu của khóa học'))
  await js(`document.querySelector('main a').click()`)
  await waitFor(`location.pathname === '/dashboard'`)
  await check('C9. Quay lại từ khóa học → URL /dashboard', (await path()) === '/dashboard')

  // ---- D. Tài liệu gần đây ----
  await waitFor(ready)
  let items = await docItems()
  await check('D1. 5 tài liệu mới tải lên gần nhất, đúng thứ tự created_at (507/504 cùng mốc → id giảm dần)', JSON.stringify(items.map((i) => i.title)) === JSON.stringify(RECENT), JSON.stringify(items.map((i) => i.title)))
  await check('D2. Không có tài liệu của sinh viên khác (506)', !(await sectionText(DOCS)).includes('Tài liệu của sinh viên khác'))
  await check('D3. Mỗi dòng có môn học, "Tải lên <ngày>" và trạng thái từ has_content', items.every((i) => i.text.includes('Cơ sở dữ liệu') && /Tải lên \d{2}\/\d{2}\/\d{4}/.test(i.text)) && items[0].text.toLowerCase().includes('đã có nội dung') && items[1].text.toLowerCase().includes('chưa có nội dung') && items[2].text.toLowerCase().includes('chưa có nội dung'))
  // has_content=false gồm cả chưa trích xuất (507) lẫn đã trích xuất nhưng rỗng (504 – extraction_status=empty)
  await check('D3b. has_content=false → "Chưa có nội dung", không dùng nhãn "Chưa trích xuất"', !(await sectionText(DOCS)).toLowerCase().includes('chưa trích xuất') && items.filter((i) => i.text.toLowerCase().includes('chưa có nội dung')).length === 4 && items.filter((i) => i.text.toLowerCase().includes('đã có nội dung')).length === 1)
  await check('D4. Không suy đoán processing/failed từ has_content=false', !/đang xử lý|thất bại|trích xuất lỗi/i.test(await sectionText(DOCS)))
  await check('D5. Liên kết mở /documents/:id?from=dashboard', items[0].href === '/documents/502?from=dashboard', items[0].href)
  await check('D6. "Xem tất cả tài liệu" → /documents', await js(`[...${DOCS}.querySelectorAll('a')].some((a) => a.innerText.includes('Xem tất cả tài liệu') && new URL(a.href).pathname === '/documents')`))
  await js(`${DOCS}.querySelectorAll('ol > li a')[0].click()`)
  await waitFor(`location.pathname === '/documents/502'`)
  await waitFor(has('Nội dung văn bản'))
  await check('D7. Chi tiết tài liệu từ Tổng quan: nút quay lại "Quay lại Tổng quan"', (await main()).includes('Quay lại Tổng quan'))
  await js(`[...document.querySelectorAll('main a')].find((a) => a.innerText.includes('Quay lại Tổng quan')).click()`)
  await waitFor(`location.pathname === '/dashboard'`)
  await check('D8. Quay lại từ tài liệu → URL /dashboard', (await path()) === '/dashboard')
  await go('/documents/502')
  await waitFor(has('Nội dung văn bản'))
  await check('D9. Không có from → nút quay lại danh sách tài liệu như cũ', await js(`new URL(document.querySelector('main a').href).pathname === '/documents'`) && (await main()).includes('Quay lại danh sách tài liệu'))
  for (const evil of ['https%3A%2F%2Fevil.example', '%2F%2Fevil.example', 'courses', '__proto__']) {
    await go(`/documents/502?from=${evil}`)
    await waitFor(has('Nội dung văn bản'))
    await check(`D10. /documents ?from=${decodeURIComponent(evil)} → không chuyển hướng tùy ý, về /documents`, await js(`new URL(document.querySelector('main a').href).pathname === '/documents'`))
  }
  await go('/courses/2?from=https%3A%2F%2Fevil.example')
  await waitFor(has('Thông tin đăng ký của bạn'))
  await check('D11. /courses ?from không hợp lệ → về /courses như cũ', await js(`new URL(document.querySelector('main a').href).pathname === '/courses'`))
  await go('/courses/2?from=my-courses')
  await waitFor(has('Thông tin đăng ký của bạn'))
  await check('D12. from=my-courses cũ vẫn về /my-courses', await js(`new URL(document.querySelector('main a').href).pathname === '/my-courses'`))
  await go('/documents/9999?from=dashboard')
  await waitFor(has('Không tìm thấy tài liệu'))
  await check('D13. Tài liệu không tồn tại mở từ Tổng quan → nút "Về trang tổng quan"', await js(`[...document.querySelectorAll('main a')].some((a) => a.innerText.includes('Về trang tổng quan') && new URL(a.href).pathname === '/dashboard')`))
  await control({ injectFilePath: true })
  await go('/dashboard')
  await waitFor(ready)
  await check('D14. Response có file_path (giả lập) → Tổng quan không hiển thị', !/file_path|documents\/2\/secret|secret-50/.test(await js('document.body.innerHTML')))
  await control({ injectFilePath: false })

  // ---- Empty ----
  await control({ myCourses: 'empty', documents: 'empty' })
  await go('/dashboard')
  await waitFor(has('Bạn chưa tải lên tài liệu nào'))
  body = await main()
  await check('E1. Không có khóa học đang học → thông báo + "Khám phá khóa học" (/courses)', body.includes('Bạn chưa có khóa học đang học') && await js(`[...${COURSES}.querySelectorAll('a')].some((a) => a.innerText.includes('Khám phá khóa học') && new URL(a.href).pathname === '/courses')`))
  await check('E2. Không có tài liệu → thông báo + nút sang /documents', body.includes('Bạn chưa tải lên tài liệu nào') && await js(`[...${DOCS}.querySelectorAll('a')].some((a) => a.innerText.includes('Đến trang tài liệu') && new URL(a.href).pathname === '/documents')`))
  await resetMock()
  await control({ completeEnrollmentFor: 2 })
  await control({ completeEnrollmentFor: 20 })
  await go('/dashboard')
  await waitFor(has('Bạn chưa có khóa học đang học'))
  await check('E3. Chỉ có enrollment completed → trạng thái rỗng (không coi completed là đang học)', (await main()).includes('Bạn chưa có khóa học đang học') && (await docItems()).length === 5)
  await resetMock()

  // ---- E. Lỗi từng khu vực + độc lập ----
  const errorModes = [
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ', /x^/],
    ['500', { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException', file: 'C:\\laravel\\x.php' } }, 'Máy chủ đang gặp sự cố', /SQLSTATE|PDOException|laravel/],
    ['sai cấu trúc', 'invalid', 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
    ['422', { status: 422, body: { message: 'Mỗi trang hiển thị tối đa 50 khóa học.', errors: { per_page: ['Mỗi trang hiển thị tối đa 50 khóa học.'] } } }, 'Mỗi trang hiển thị tối đa 50 khóa học.', /x^/],
  ]
  for (const [label, mode, expected, forbidden] of errorModes) {
    await control({ myCourses: mode, documents: 'normal' })
    await go('/dashboard')
    await waitFor(has('Không tải được khóa học đang học'))
    await waitFor(`${DOCS}?.querySelectorAll('ol > li').length === 5`)
    ctext = await sectionText(COURSES)
    await check(`E4. Khóa học ${label} → "${expected}" + Thử lại; Tài liệu vẫn hiển thị`, ctext.includes(expected) && ctext.includes('Thử lại') && !forbidden.test(await main()) && (await docItems()).length === 5)
    await control({ myCourses: 'normal', documents: mode })
    await go('/dashboard')
    await waitFor(has('Không tải được tài liệu gần đây'))
    await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 2`)
    const dtext = await sectionText(DOCS)
    await check(`E5. Tài liệu ${label} → thông báo + Thử lại; Khóa học vẫn hiển thị`, (label === '422' ? dtext.includes('Mỗi trang hiển thị tối đa 50 khóa học.') : dtext.includes(expected)) && dtext.includes('Thử lại') && !forbidden.test(await main()) && (await courseTitles()).length === 2)
  }
  // Thử lại từng khu vực không tải lại khu vực kia
  await control({ myCourses: 'network', documents: 'normal' })
  await go('/dashboard')
  await waitFor(has('Không tải được khóa học đang học'))
  await control({ myCourses: 'normal' })
  t0 = Date.now()
  await clickIn(COURSES, 'Thử lại')
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 2`)
  await check('E6. Thử lại khóa học → thành công, chỉ gọi lại my-courses (không tải lại tài liệu)', (await calls(t0, isMine)).length === 1 && (await calls(t0, isDocs)).length === 0 && (await docItems()).length === 5)
  await control({ documents: 'network' })
  await go('/dashboard')
  await waitFor(has('Không tải được tài liệu gần đây'))
  await control({ documents: 'normal' })
  t0 = Date.now()
  await clickIn(DOCS, 'Thử lại')
  await waitFor(`${DOCS}?.querySelectorAll('ol > li').length === 5`)
  await check('E7. Thử lại tài liệu → thành công, chỉ gọi lại documents', (await calls(t0, isDocs)).length === 1 && (await calls(t0, isMine)).length === 0)
  // Một khu vực chậm không chặn khu vực kia; loading riêng
  await control({ myCoursesDelayByPage: { 1: 2500 }, documentsDelayMs: 0 })
  await go('/dashboard')
  await waitFor(`${DOCS}?.querySelectorAll('ol > li').length === 5`)
  const busyCourses = await js(`${COURSES}?.querySelector('[aria-busy="true"]') !== null`)
  await check('E8. Khóa học chậm: tài liệu đã hiển thị trong khi khóa học vẫn đang tải (skeleton, không dữ liệu giả)', busyCourses && (await courseTitles()).length === 0)
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 2`, 5000)
  await check('E9. Khóa học chậm hiển thị sau đó', (await courseTitles()).length === 2)
  await control({ myCoursesDelayByPage: {}, documentsDelayMs: 2500 })
  await go('/dashboard')
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 2`)
  await check('E10. Tài liệu chậm: khóa học đã hiển thị, tài liệu đang tải', await js(`${DOCS}?.querySelector('[aria-busy="true"]') !== null`) && (await docItems()).length === 0)
  await waitFor(`${DOCS}?.querySelectorAll('ol > li').length === 5`, 5000)
  await control({ documentsDelayMs: 0 })
  // Thử lại khi request đang chạy: nút Thử lại biến mất (không thể gửi chồng)
  await control({ myCourses: 'network' })
  await go('/dashboard')
  await waitFor(has('Không tải được khóa học đang học'))
  await control({ myCourses: 'normal', myCoursesDelayByPage: { 1: 1500 } })
  t0 = Date.now()
  await clickIn(COURSES, 'Thử lại')
  await sleep(200)
  const retryAgain = await clickIn(COURSES, 'Thử lại')
  await waitFor(`${COURSES}?.querySelectorAll('ul > li').length === 2`, 5000)
  await check('F1. Thử lại liên tiếp: khi đang tải không còn nút Thử lại → đúng 1 request', !retryAgain && (await calls(t0, isMine)).length === 1)
  await control({ myCoursesDelayByPage: {} })

  // ---- F. Race / unmount ----
  await control({ myCoursesDelayByPage: { 1: 2500 }, documentsDelayMs: 2500 })
  await go('/courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await push('/dashboard')
  await sleep(300)
  await push('/courses')
  await waitFor(`location.pathname === '/courses'`)
  await sleep(3000)
  await check('F2. Rời Tổng quan khi 2 request đang chạy → /courses không bị ảnh hưởng, không lỗi', (await path()) === '/courses' && (await js(`document.querySelector('main h1')?.innerText.trim()`)) === 'Danh mục khóa học' && (await js(`document.querySelectorAll('main ul > li').length`)) === 12)
  // Request cũ (instance trước, chậm) về sau request mới (instance sau, nhanh)
  await control({ myCoursesDelayByPage: { 1: 2500 }, documentsDelayMs: 0, myCourses: 'normal' })
  await push('/dashboard')
  await sleep(300)
  await push('/courses')
  await sleep(200)
  await control({ myCoursesDelayByPage: {}, myCourses: 'empty' })
  await push('/dashboard')
  await waitFor(has('Bạn chưa có khóa học đang học'))
  await sleep(2800)
  await check('F3. Response cũ (có 2 khóa) về sau response mới (rỗng) → không ghi đè', (await main()).includes('Bạn chưa có khóa học đang học') && (await courseTitles()).length === 0)
  await control({ myCourses: 'normal' })

  // ---- 401 giữa phiên ----
  await control({ documents: { status: 401, body: { message: 'Unauthenticated.' } } })
  await go('/dashboard')
  await waitFor(`location.pathname === '/login'`)
  await check('Documents 401 → cơ chế hết phiên sẵn có (về đăng nhập)', (await js('location.search')).includes('session_expired'))
  await control({ documents: 'normal' })

  // ---- G. Không có dữ liệu giả ----
  await go('/dashboard')
  await waitFor(ready)
  // P2-3: tiến độ học liệu là dữ liệu THẬT của API (khối data-testid="enrollment-progress") → loại khỏi phép kiểm tra
  body = await js(`(() => { const c = document.querySelector('main').cloneNode(true); c.querySelectorAll('[data-testid="enrollment-progress"]').forEach((n) => n.remove()); return c.textContent })()`)
  await check('G1. Không có tiến độ %, số bài, chuỗi ngày, mục tiêu, điểm, giờ học, gợi ý AI', !/\d+\s*%|tiến độ|bài học|chuỗi|streak|mục tiêu|điểm|giờ học|gợi ý|\bAI\b/i.test(body), body.match(/\d+\s*%|tiến độ|bài học|chuỗi|streak|mục tiêu|điểm|giờ học|gợi ý|\bAI\b/i)?.[0])

  // ---- H. Responsive, console ----
  await check('H1. 390px không tràn ngang', (await overflowAt('dashboard', 390)) === 0)
  await check('H2. 1366px không tràn ngang', (await overflowAt('dashboard', 1366)) === 0)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|422|500)/.test(e.text))
  await check('H3. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method))
  await check('H4. Tổng quan không phát sinh request ghi dữ liệu', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s4-dashboard-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
