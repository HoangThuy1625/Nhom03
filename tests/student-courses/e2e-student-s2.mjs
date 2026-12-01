// Kiểm thử E2E S2 – Khóa học của tôi (/my-courses) và nút quay lại theo nguồn điều hướng (CDP, Chrome headless,
// không cần package ngoài). Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174
// (VITE_API_BASE_URL=http://localhost:8003/api). Usage: node e2e-student-s2.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s2 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9374
const profile = join(outDir, 'profile-s2')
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
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 500) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
/** Điều hướng trong app (SPA) – không chờ, để request trước vẫn đang chạy */
const push = (path) => js(`(document.querySelector('#app').__vue_app__.config.globalProperties.$router.push(${JSON.stringify(path)}), true)`)
const path = () => js('location.pathname + location.search')
const main = () => js(`document.querySelector('main')?.innerText ?? ''`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.innerText ?? '').includes(${JSON.stringify(s)})`
const clickText = (selector, label) => js(`(() => { const el = [...document.querySelectorAll(${JSON.stringify(selector)})].find((e) => e.innerText.trim().includes(${JSON.stringify(label)}) && !e.disabled); if (!el) return false; el.click(); return true })()`)
const cardTitles = () => js(`[...document.querySelectorAll('main ul > li h2')].map((h) => h.innerText.trim())`)
const cardTexts = () => js(`[...document.querySelectorAll('main ul > li')].map((li) => li.innerText)`)
// P2-3: văn bản thẻ KHÔNG gồm khối tiến độ thật của API (data-testid="enrollment-progress")
const cardTextsWithoutProgress = () => js(`[...document.querySelectorAll('main ul > li')].map((li) => { const c = li.cloneNode(true); c.querySelectorAll('[data-testid="enrollment-progress"]').forEach((n) => n.remove()); return c.textContent })`)
const isMine = (l) => l.method === 'GET' && l.path === '/api/student/my-courses'
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const navLinks = () => js(`[...document.querySelector('nav[aria-label="Điều hướng ứng dụng"]').querySelectorAll('a')].map((a) => ({ path: new URL(a.href).pathname, text: a.innerText.trim(), current: a.getAttribute('aria-current') }))`)
const backLink = () => js(`(() => { const a = document.querySelector('main a'); return a ? { path: new URL(a.href).pathname + new URL(a.href).search, text: a.innerText.trim() } : null })()`)
const overflowAt = async (width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s2-my-courses-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const DATE = /\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/
const MINE = ['Lập trình Web với Laravel', 'Khóa học đã gỡ công bố', 'Khóa học mẫu 07'] // enrolled_at giảm dần

try {
  await resetMock()
  // 1–2. Phân quyền
  await go('/my-courses')
  // Profile Chrome mới tải toàn bộ module Vite lần đầu (1,5–2,5 giây) → chờ chuyển hướng thay vì chỉ ngủ cố định
  await waitFor(`location.pathname === '/login'`)
  await check('1. Khách vào /my-courses → chuyển về đăng nhập', (await js('location.pathname')) === '/login', await path())
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('admin')
  await go('/my-courses')
  await check('2. Admin vào /my-courses → trang 403', (await js('location.pathname')) === '/403')
  const adminNav = await navLinks()
  await check('Menu admin không có "Khóa học của tôi"', !adminNav.some((l) => l.path === '/my-courses'), JSON.stringify(adminNav.map((l) => l.path)))
  await setRole('student')

  // 3–15. Danh sách
  let t0 = Date.now()
  await go('/my-courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await check('3. Sinh viên vào /my-courses thành công', (await path()) === '/my-courses' && (await main()).includes('Khóa học của tôi'))
  const nav = await navLinks()
  const iCourses = nav.findIndex((l) => l.path === '/courses')
  const iMine = nav.findIndex((l) => l.path === '/my-courses')
  await check('4. Menu "Khóa học của tôi" ngay sau "Khóa học", icon bookmark, đang active', iMine === iCourses + 1 && nav[iMine].text.endsWith('Khóa học của tôi') && nav[iMine].text.startsWith('bookmark') && nav[iMine].current === 'page', JSON.stringify(nav[iMine]))
  await check('5. Menu "Khóa học" vẫn còn, không active ở /my-courses', iCourses >= 0 && nav[iCourses].text.endsWith('Khóa học') && nav[iCourses].current !== 'page')
  await check('7–9. Chỉ 3 khóa của sinh viên hiện tại, đúng thứ tự API (enrolled_at giảm dần)', JSON.stringify(await cardTitles()) === JSON.stringify(MINE), JSON.stringify(await cardTitles()))
  await check('8. Không hiển thị enrollment của sinh viên khác (khóa 03)', !(await main()).includes('Khóa học mẫu 03'))
  const texts = await cardTexts()
  await check('10. Mỗi thẻ có trạng thái và ngày đăng ký', texts.every((t) => /Đăng ký \d{2}\/\d{2}\/\d{4}/.test(t)) && texts[0].toLowerCase().includes('đã đăng ký') && texts[2].toLowerCase().includes('đã hoàn thành'))
  await check('11. Ngày hoàn thành chỉ hiện ở enrollment completed', /Hoàn thành \d{2}\/\d{2}\/\d{4}/.test(texts[2]) && !texts[0].includes('Hoàn thành') && !texts[1].includes('Hoàn thành'))
  // StatusChip in hoa bằng CSS (innerText trả chữ in hoa) → so sánh không phân biệt hoa thường
  const stopped = (t) => t.toLowerCase().includes('ngừng nhận đăng ký mới')
  await check('12. Khóa đã gỡ công bố có nhãn "Ngừng nhận đăng ký mới" (chỉ thẻ đó)', stopped(texts[1]) && !stopped(texts[0]) && !stopped(texts[2]))
  await check('Không hiển thị ngày công bố, tiến độ ngoài khối backend, ảnh bìa, giảng viên', (await cardTextsWithoutProgress()).every((t) => !t.includes('Công bố') && !/Tiến độ|Giảng viên|%/.test(t)) && (await js(`document.querySelectorAll('main ul img').length`)) === 0)
  // P2-3: mỗi thẻ có khối tiến độ đúng số liệu API (mock: khóa 2 → 0/4, khóa 20 → 0/1, khóa 7 → 0/1)
  const progressTexts = await js(`[...document.querySelectorAll('main ul > li')].map((li) => li.querySelector('[data-testid="enrollment-progress"]')?.textContent.replace(/\\s+/g, ' ').trim() ?? null)`)
  await check('P2-3. Thẻ hiển thị tiến độ học liệu từ API (0/4, 0/1, 0/1)', progressTexts.length === 3 && ['0/4', '0/1', '0/1'].every((n, i) => progressTexts[i]?.includes(`${n} học liệu đã hoàn thành`)), JSON.stringify(progressTexts))
  const firstCalls = await calls(t0, isMine)
  await check('14–15. Request chỉ gửi page & per_page (không q, subject)', firstCalls.length === 1 && firstCalls[0].query === '?page=1&per_page=12', firstCalls.map((c) => c.query).join(','))
  await check('Không gọi API danh mục hay chi tiết khi tải /my-courses', (await calls(t0, (l) => l.path.startsWith('/api/student/courses'))).length === 0)
  await check('28. 390px không tràn ngang', (await overflowAt(390)) === 0)
  await check('Desktop 1366px không tràn ngang', (await overflowAt(1366)) === 0)

  // 13, 25. Mở khóa đã gỡ công bố từ /my-courses → quay lại /my-courses
  await clickText('main a', 'Khóa học đã gỡ công bố')
  await waitFor(has('Khóa học đã ngừng nhận đăng ký mới'))
  await check('13. Khóa đã gỡ công bố (đã ghi danh) mở được chi tiết, URL /courses/20?from=my-courses', (await path()) === '/courses/20?from=my-courses' && (await main()).includes('Bạn vẫn truy cập được'))
  const backMine = await backLink()
  await check('25a. Nút quay lại là "Khóa học của tôi" → /my-courses', backMine?.path === '/my-courses' && backMine.text.endsWith('Khóa học của tôi'), JSON.stringify(backMine))
  await clickText('main a', 'Khóa học của tôi')
  await waitFor(`location.pathname === '/my-courses'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await check('25b. Bấm quay lại → /my-courses', (await path()) === '/my-courses')

  // 26. Mở từ /courses → quay lại /courses
  await go('/courses')
  await waitFor(has('Lập trình Web với Laravel'))
  await clickText('main a', 'Lập trình Web với Laravel')
  await waitFor(has('Thông tin đăng ký của bạn'))
  const backCat = await backLink()
  await check('26a. Mở từ /courses: URL không có from, nút quay lại "Danh mục khóa học" → /courses', (await path()) === '/courses/2' && backCat?.path === '/courses' && backCat.text.endsWith('Danh mục khóa học'), JSON.stringify(backCat))
  await clickText('main a', 'Danh mục khóa học')
  await waitFor(`location.pathname === '/courses'`)
  await check('26b. Bấm quay lại → /courses', (await js('location.pathname')) === '/courses')
  for (const evil of ['from=https%3A%2F%2Fevil.example', 'from=%2F%2Fevil.example', 'from=admin-courses', 'from=my-courses&from=courses', 'from=__proto__']) {
    await go(`/courses/2?${evil}`)
    await waitFor(has('Thông tin đăng ký của bạn'))
    const b = await backLink()
    await check(`Q4. ?${decodeURIComponent(evil)} → không chuyển hướng tùy ý, quay về /courses`, b?.path === '/courses' && b.text.endsWith('Danh mục khóa học'), JSON.stringify(b))
  }
  await go('/courses/30?from=my-courses')
  await waitFor(has('Không tìm thấy khóa học'))
  await check('Khóa 404 mở từ /my-courses → nút trống "Về khóa học của tôi"', (await main()).includes('Về khóa học của tôi'))

  // 6. /subjects không bị ảnh hưởng
  await go('/subjects')
  await check('6. /subjects vẫn hoạt động như trước (trang Môn học của tôi)', (await js('location.pathname')) === '/subjects' && (await js('document.title')).includes('Môn học của tôi'), await js('document.title'))

  // 16–19. Rỗng, lỗi
  await control({ myCourses: 'empty' })
  await go('/my-courses')
  await waitFor(has('Bạn chưa đăng ký khóa học nào'))
  await check('16a. Rỗng → "Bạn chưa đăng ký khóa học nào"', (await main()).includes('Bạn chưa đăng ký khóa học nào'))
  await clickText('main a', 'Xem danh mục khóa học')
  await waitFor(`location.pathname === '/courses'`)
  await check('16b. Nút trạng thái rỗng → /courses', (await js('location.pathname')) === '/courses')
  await control({ myCourses: 'network' })
  await go('/my-courses')
  await waitFor(has('Không tải được khóa học của bạn'))
  await check('17a. Lỗi mạng → thông báo + nút Thử lại', (await main()).includes('Không thể kết nối tới máy chủ'))
  await control({ myCourses: 'normal' })
  await clickText('main button', 'Thử lại')
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await check('17b. Thử lại sau khi mạng phục hồi → tải được', (await cardTitles()).length === 3)
  await control({ myCourses: { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException', file: 'C:\\laravel\\app\\x.php' } } })
  await go('/my-courses')
  await waitFor(has('Không tải được khóa học của bạn'))
  let body = await main()
  await check('18. HTTP 500 → thông báo chung, không lộ SQL/stack/đường dẫn', body.includes('Máy chủ đang gặp sự cố') && !/SQLSTATE|PDOException|laravel/.test(body))
  await control({ myCourses: 'invalid' })
  await go('/my-courses')
  await waitFor(has('Không tải được khóa học của bạn'))
  await check('19a. Response sai cấu trúc → "dữ liệu không đúng định dạng"', (await main()).includes('Máy chủ trả về dữ liệu không đúng định dạng'))
  await control({ myCourses: { status: 200, body: { data: [{ id: 1, course_id: 2, status: 'in_progress', enrolled_at: null, completed_at: null }], meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 } } } })
  await go('/my-courses')
  await waitFor(has('Không tải được khóa học của bạn'))
  await check('19b. Enrollment thiếu course lồng → lỗi định dạng, không hiển thị thẻ rỗng', (await main()).includes('không đúng định dạng') && (await cardTitles()).length === 0)
  await control({ myCourses: { status: 200, body: { data: [{ id: 1, course_id: 99, status: 'in_progress', enrolled_at: null, completed_at: null, course: { id: 2, title: 'X' } }], meta: { current_page: 1, last_page: 1, per_page: 12, total: 1 } } } })
  await go('/my-courses')
  await waitFor(has('Không tải được khóa học của bạn'))
  await check('19c. course_id không khớp course.id → lỗi định dạng', (await main()).includes('không đúng định dạng'))
  await control({ myCourses: 'normal' })

  // 20–22. Phân trang (13 khóa: 3 sẵn có + 10 seed cùng enrolled_at → phụ theo id giảm dần)
  await control({ seedEnrollments: 10 })
  await go('/my-courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await check('20a. Trang 1: 12 thẻ, phân trang 1/2', (await cardTitles()).length === 12 && (await main()).includes('Trang 1 / 2'))
  t0 = Date.now()
  await clickText('main nav[aria-label="Phân trang"] button', 'Sau')
  await waitFor(`location.search === '?page=2'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await check('20b. Sang trang 2 → ?page=2, 1 thẻ (enrollment seed đầu tiên – id nhỏ nhất xếp cuối)', JSON.stringify(await cardTitles()) === JSON.stringify(['Nhập môn Cơ sở dữ liệu']) && (await calls(t0, isMine)).map((c) => c.query).join() === '?page=2&per_page=12', JSON.stringify(await cardTitles()))
  await send('Page.reload'); await sleep(1500)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await check('21. Tải lại giữ ?page=2', (await path()) === '/my-courses?page=2' && (await main()).includes('Trang 2 / 2'))
  t0 = Date.now()
  await go('/my-courses?page=99')
  await waitFor(`location.search === '?page=2'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  const c99 = await calls(t0, isMine)
  await check('22a. ?page=99 → ?page=2, đúng 2 request, không hiện trạng thái rỗng sai', (await path()) === '/my-courses?page=2' && c99.length === 2 && !(await main()).includes('Bạn chưa đăng ký'), c99.map((c) => c.query).join(' → '))
  t0 = Date.now()
  await go('/my-courses?page=abc')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await check('22b. ?page=abc → tải trang 1 (page=1), 1 request', (await calls(t0, isMine)).map((c) => c.query).join() === '?page=1&per_page=12')

  // 23–24. Race và unmount
  await control({ myCoursesDelayByPage: { 1: 2500 } })
  await go('/my-courses?page=2')
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await push('/my-courses')
  await sleep(200)
  await push('/my-courses?page=2')
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await sleep(2800)
  await check('23. Trang 1 chậm trả về sau trang 2 → không ghi đè (vẫn trang 2)', (await path()) === '/my-courses?page=2' && (await cardTitles()).length === 1 && (await main()).includes('Trang 2 / 2'))
  await push('/my-courses')
  await sleep(200)
  await push('/courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await sleep(2800)
  // Sau khi response trang 1 của /my-courses (chậm) đã về: vẫn là trang danh mục với đúng 12 thẻ danh mục (fixture)
  const h1After = await js(`document.querySelector('main h1')?.innerText.trim() ?? null`)
  await check('24a. Rời /my-courses khi đang tải → URL /courses, h1 "Danh mục khóa học", đúng 12 thẻ danh mục', (await js('location.pathname')) === '/courses' && h1After === 'Danh mục khóa học' && (await cardTitles()).length === 12 && (await cardTitles())[0] === 'Nhập môn Cơ sở dữ liệu', `h1=${h1After}; cards=${(await cardTitles()).length}`)
  await control({ myCoursesDelayByPage: { 99: 2000 } })
  await push('/my-courses?page=99')
  await sleep(200)
  await push('/courses/3')
  await waitFor(has('Khóa học mẫu 03'))
  await sleep(2300)
  await check('24b. Rời /my-courses khi ?page=99 đang tải → không điều hướng lại', (await path()) === '/courses/3')
  await control({ myCoursesDelayByPage: {} })

  // 30. API /my-courses trả 401 giữa phiên (sinh viên đã đăng nhập, danh sách đã hiển thị) → cơ chế hết phiên sẵn có
  await go('/my-courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await control({ myCourses: { status: 401 } })
  t0 = Date.now()
  await push('/my-courses?page=2')
  await waitFor(`location.pathname === '/login'`)
  const search401 = new URLSearchParams(await js('location.search'))
  body = await js('document.body.innerText')
  await check('30a. API /my-courses 401 → chuyển /login?reason=session_expired&redirect=/my-courses?page=2', (await js('location.pathname')) === '/login' && search401.get('reason') === 'session_expired' && search401.get('redirect') === '/my-courses?page=2', await path())
  await check('30b. 401 đến từ chính API /my-courses (không phải route guard)', (await calls(t0, isMine)).map((c) => c.query).join() === '?page=2&per_page=12')
  await check('30c. Sau 401 không còn hiển thị danh sách cũ hay dữ liệu nội bộ', (await js(`document.querySelectorAll('main ul > li h2').length`)) === 0 && !/Lập trình Web với Laravel|Khóa học mẫu|Unauthenticated/.test(body))

  // 31. API /my-courses trả 403 (code forbidden) → trang không có quyền sẵn có
  await control({ myCourses: { status: 403, body: { code: 'forbidden' } } })
  t0 = Date.now()
  await go('/my-courses')
  await waitFor(`location.pathname === '/403'`)
  body = await js('document.body.innerText')
  await check('31a. API /my-courses 403 → trang /403', (await js('location.pathname')) === '/403' && (await calls(t0, isMine)).length === 1)
  await check('31b. 403 không hiển thị danh sách khóa học', (await js(`document.querySelectorAll('main ul > li h2').length`)) === 0 && !/Lập trình Web với Laravel|Khóa học mẫu/.test(body))
  await control({ myCourses: 'normal' })

  // 27. Đăng ký ở S1 → xuất hiện trong /my-courses
  await resetMock()
  await go('/courses/4')
  await waitFor(has('Đăng ký khóa học'))
  await clickText('main button', 'Đăng ký khóa học')
  await waitFor(`document.body.innerText.includes('Xác nhận đăng ký')`)
  await clickText('button', 'Xác nhận đăng ký')
  await waitFor(has('Đăng ký khóa học thành công'))
  await go('/my-courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 4`)
  await check('27. Khóa vừa đăng ký ở S1 xuất hiện đầu /my-courses', (await cardTitles())[0] === 'Khóa học mẫu 04' && (await cardTitles()).length === 4, JSON.stringify(await cardTitles()))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|500)/.test(e.text))
  await check('29. Không có lỗi/exception console ngoài lỗi mạng chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s2-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
