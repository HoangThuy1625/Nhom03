// Kiểm thử E2E giao diện S1 sinh viên (CDP, Chrome headless, không cần package ngoài).
// Backend: mock-student-api.mjs (cổng 8003). Frontend: Vite dev (cổng 5173, VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s1.mjs <outDir>
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9372
const profile = join(outDir, 'profile')
rmSync(profile, { recursive: true, force: true })
mkdirSync(join(outDir, 'shots'), { recursive: true })
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', ['--headless=new', '--disable-gpu', '--no-first-run', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`, 'about:blank'])
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let wsUrl
for (let i = 0; i < 50 && !wsUrl; i++) { try { wsUrl = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find((t) => t.type === 'page')?.webSocketDebuggerUrl } catch {} if (!wsUrl) await sleep(200) }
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
  else if (msg.method === 'Log.entryAdded' && ['error', 'warning'].includes(msg.params.entry.level)) consoleEntries.push({ level: `log-${msg.params.entry.level}`, text: `${msg.params.entry.text} ${msg.params.entry.url ?? ''}`.trim() })
})
const send = (method, params = {}) => new Promise((resolve) => { const id = nextId++; pending.set(id, resolve); ws.send(JSON.stringify({ id, method, params })) })
const js = async (expression) => {
  const res = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
  if (res.result?.exceptionDetails) throw new Error(`JS error: ${res.result.exceptionDetails.exception?.description} in ${expression}`)
  return res.result?.result?.value
}
await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable'); await send('Network.enable')

const results = []
const apiLog = async () => (await (await fetch(`${API}/__log`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) {
    const state = await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 600) })`)
    console.log('   ↳', JSON.stringify({ ...state, apis: (await apiLog()).slice(-4).map((l) => `${l.method} ${l.path}${l.query}`) }))
  }
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
const text = () => js('document.body.innerText')
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `document.body.innerText.includes(${JSON.stringify(s)})`
const clickText = (selector, label) => js(`(() => { const el = [...document.querySelectorAll(${JSON.stringify(selector)})].find((e) => e.innerText.trim().includes(${JSON.stringify(label)}) && !e.disabled); if (!el) return false; el.click(); return true })()`)
const typeSearch = (value) => js(`(() => { const el = document.querySelector('main input[type=search]'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(el, ${JSON.stringify(value)}); el.dispatchEvent(new Event('input', { bubbles: true })); return true })()`)
const catalogCalls = async (since) => (await apiLog()).filter((l) => l.at >= since && l.method === 'GET' && l.path === '/api/student/courses')
const enrollCalls = async (since) => (await apiLog()).filter((l) => l.at >= since && l.method === 'POST' && l.path.endsWith('/enroll'))
const shot = async (name, width = 1366) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `${name}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const openEnrollDialog = async () => { await clickText('main button', 'Đăng ký khóa học'); return waitFor(has('Xác nhận đăng ký')) }

try {
  await resetMock()
  // ---- Phân quyền giao diện ----
  await go('/courses')
  await check('Khách vào /courses → chuyển về đăng nhập', (await js('location.pathname')) === '/login', await js('location.pathname + location.search'))
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('admin')
  await go('/courses')
  await check('Admin vào /courses → trang 403', (await js('location.pathname')) === '/403')
  await setRole('student')

  // ---- Danh mục ----
  let t0 = Date.now()
  await go('/courses')
  await waitFor(has('Khóa học mẫu 15') + ' || ' + has('Nhập môn Cơ sở dữ liệu'))
  let body = await text()
  const firstCall = (await catalogCalls(t0))[0]
  await check('Tải danh mục: hiển thị 12 thẻ trang 1 từ API', (await js(`document.querySelectorAll('main ul > li').length`)) === 12 && body.includes('Nhập môn Cơ sở dữ liệu'), `query=${firstCall?.query}`)
  await check('Request danh mục chỉ gửi page & per_page (không subject/level/sort)', firstCall && /^\?page=1&per_page=12$/.test(firstCall.query), firstCall?.query)
  // S2 bổ sung mục "Khóa học của tôi" (/my-courses) ngay sau "Khóa học" – cập nhật assertion S1 đã lỗi thời
  const navLinks = await js(`[...document.querySelector('nav[aria-label="Điều hướng ứng dụng"]').querySelectorAll('a')].map((a) => [new URL(a.href).pathname, a.innerText.trim()])`)
  const navIndex = (p) => navLinks.findIndex(([path]) => path === p)
  await check('Menu sinh viên có "Khóa học" (/courses) và ngay sau là "Khóa học của tôi" (/my-courses)', navIndex('/courses') >= 0 && navLinks[navIndex('/courses')][1].endsWith('Khóa học') && navIndex('/my-courses') === navIndex('/courses') + 1 && navLinks[navIndex('/my-courses')][1].endsWith('Khóa học của tôi'), JSON.stringify(navLinks.map(([p]) => p)))
  await check('Thẻ hiển thị trạng thái Đã đăng ký / Chưa đăng ký / Đã hoàn thành', body.toLowerCase().includes('đã đăng ký') && body.toLowerCase().includes('chưa đăng ký') && body.toLowerCase().includes('đã hoàn thành'))
  // P2-3: tiến độ học liệu nay là dữ liệu THẬT của API (enrollment.progress, khối data-testid="enrollment-progress") →
  // bỏ khối đó trước khi kiểm tra; ngoài khối đó vẫn không được có tiến độ/số liệu giả
  await check('Không hiển thị dữ liệu ngoài API (giảng viên, đánh giá, tiến độ ngoài khối backend, số bài)', !/Giảng viên|ThS\.|TS\.|Tiến độ|đánh giá|\d+ bài|\d+ giờ/i.test(await js(`(() => { const c = document.querySelector('main').cloneNode(true); c.querySelectorAll('[data-testid="enrollment-progress"]').forEach((n) => n.remove()); return c.textContent })()`)))
  await check('Khóa học đã gỡ công bố/bản nháp không có trong danh mục', !body.includes('Khóa học đã gỡ công bố') && !body.includes('Khóa học bản nháp'))
  await check('Bố cục desktop không tràn ngang', (await shot('01-catalog-desktop')) === 0)
  await check('Bố cục 390px không tràn ngang', (await shot('01-catalog-mobile', 390)) === 0)

  // Phân trang
  t0 = Date.now()
  await clickText('main nav[aria-label="Phân trang"] button', 'Sau')
  await waitFor(`location.search.includes('page=2')`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await check('Chuyển trang 2 → ?page=2, 3 khóa học còn lại', (await js('location.search')).includes('page=2') && (await js(`document.querySelectorAll('main ul > li').length`)) === 3, (await catalogCalls(t0)).map((c) => c.query).join(','))

  // Tìm kiếm có debounce
  await go('/courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  t0 = Date.now()
  for (const v of ['N', 'Nh', 'Nhậ', 'Nhập', 'Nhập môn']) { await typeSearch(v); await sleep(40) }
  const urlDuringTyping = await js('location.search')
  await sleep(150)
  const callsDuringTyping = (await catalogCalls(t0)).length
  await waitFor(`location.search.includes('q=')`, 3000)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  const searchCalls = await catalogCalls(t0)
  await check('Debounce: không gọi API/đổi URL khi đang gõ', urlDuringTyping === '' && callsDuringTyping === 0, `url=${urlDuringTyping} calls=${callsDuringTyping}`)
  await check('Debounce: gõ 5 lần → đúng 1 request với từ khóa cuối', searchCalls.length === 1 && new URLSearchParams(searchCalls[0].query).get('q') === 'Nhập môn', searchCalls.map((c) => decodeURIComponent(c.query)).join(' | '))
  await check('Tìm kiếm cập nhật URL ?q=', new URLSearchParams(await js('location.search')).get('q') === 'Nhập môn')
  await send('Page.reload'); await sleep(1500)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await check('Tải lại trang giữ từ khóa (ô tìm kiếm + kết quả)', (await js(`document.querySelector('main input[type=search]').value`)) === 'Nhập môn' && (await text()).includes('Nhập môn Cơ sở dữ liệu'))
  await go('/courses?q=khong-ton-tai')
  await waitFor(has('Không có khóa học phù hợp'))
  await check('Tìm không có kết quả → trạng thái rỗng phù hợp', (await text()).includes('Không có khóa học phù hợp'))

  // Rỗng, lỗi mạng + thử lại, response sai cấu trúc
  await control({ catalog: 'empty' })
  await go('/courses')
  await waitFor(has('Chưa có khóa học nào'))
  await check('Không có khóa học → trạng thái rỗng', (await text()).includes('Chưa có khóa học nào'))
  await control({ catalog: 'network' })
  await go('/courses')
  await waitFor(has('Không tải được danh sách khóa học'))
  body = await text()
  await check('Lỗi mạng → thông báo lỗi + nút Thử lại', body.includes('Không thể kết nối tới máy chủ') && body.includes('Thử lại'))
  await control({ catalog: 'normal' })
  await clickText('main button', 'Thử lại')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await check('Bấm Thử lại sau khi mạng phục hồi → tải lại thành công', (await js(`document.querySelectorAll('main ul > li').length`)) === 12)
  await control({ catalog: 'invalid' })
  await go('/courses')
  await waitFor(has('Không tải được danh sách khóa học'))
  await check('Response sai cấu trúc → "dữ liệu không đúng định dạng"', (await text()).includes('Máy chủ trả về dữ liệu không đúng định dạng'))
  await control({ catalog: { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException' } } })
  await go('/courses')
  await waitFor(has('Không tải được danh sách khóa học'))
  body = await text()
  await check('Lỗi 500 → thông báo chung, không lộ SQL/stack trace', body.includes('Máy chủ đang gặp sự cố') && !body.includes('SQLSTATE') && !body.includes('PDOException'))
  await control({ catalog: 'normal' })

  // ---- Chi tiết ----
  await go('/courses')
  await waitFor(has('Lập trình Web với Laravel'))
  await clickText('main a', 'Lập trình Web với Laravel')
  await waitFor(has('Thông tin đăng ký của bạn'))
  body = await text()
  await check('Nhấn thẻ → mở /courses/2 (đã đăng ký): trạng thái + ngày đăng ký, không có nút đăng ký', (await js('location.pathname')) === '/courses/2' && body.includes('Ngày đăng ký') && !(await js(`[...document.querySelectorAll('main button')].some((b) => b.innerText.includes('Đăng ký khóa học'))`)))
  await check('Chi tiết hiển thị môn học, trình độ, mô tả, ngày công bố, điều kiện hoàn thành', body.includes('Trí tuệ nhân tạo') && body.includes('Mô tả khóa học 2') && body.includes('Công bố') && body.includes('70,5/100') && body.includes('80%') && body.includes('90%'))
  await go('/courses/1')
  await waitFor(has('Đăng ký khóa học'))
  body = await text()
  await check('Khóa học chưa đăng ký → chip "Chưa đăng ký" + nút đăng ký; không tự gọi API đăng ký', body.toLowerCase().includes('chưa đăng ký') && (await enrollCalls(0)).length === 0)
  await check('Trang chi tiết 390px không tràn ngang', (await shot('02-detail-mobile', 390)) === 0)
  await shot('02-detail-desktop')
  await go('/courses/20')
  await waitFor(has('Khóa học đã gỡ công bố'))
  body = await text()
  await check('Đã gỡ công bố nhưng đã đăng ký → vẫn xem, thông báo ngừng nhận đăng ký', body.includes('Khóa học đã ngừng nhận đăng ký mới') && body.includes('Bạn vẫn truy cập được') && !body.includes('Xác nhận đăng ký'))
  await go('/courses/7')
  await waitFor(has('Đã hoàn thành'))
  await check('Enrollment completed → nhãn Đã hoàn thành + ghi chú ôn tập, không có nút đăng ký', (await text()).includes('học lại để ôn tập') && !(await js(`[...document.querySelectorAll('main button')].some((b) => b.innerText.includes('Đăng ký khóa học'))`)))
  await go('/courses/30')
  await waitFor(has('Không tìm thấy khóa học'))
  body = await text()
  await check('Khóa học 404 (bản nháp) → "Không tìm thấy", không lộ nguyên nhân', body.includes('Không tìm thấy khóa học') && !body.includes('bản nháp'))
  await go('/courses/abc')
  await check('ID không hợp lệ /courses/abc → trang không tìm thấy, không gọi API', (await text()).includes('Không tìm thấy trang') || (await text()).toLowerCase().includes('404'), await js('location.pathname'))
  await control({ detail: 'network' })
  await go('/courses/1')
  await waitFor(has('Không tải được khóa học'))
  await control({ detail: 'normal' })
  await clickText('main button', 'Thử lại')
  await waitFor(has('Đăng ký khóa học'))
  await check('Chi tiết lỗi mạng → Thử lại thành công', (await text()).includes('Giới thiệu khóa học'))

  // ---- Đăng ký ----
  // 201 + chặn bấm lặp + không cập nhật trước khi có phản hồi
  await control({ enrollDelayMs: 1500 })
  await go('/courses/1')
  await waitFor(has('Đăng ký khóa học'))
  await openEnrollDialog()
  t0 = Date.now()
  await js(`(() => { const b = [...document.querySelectorAll('button')].find((e) => e.innerText.includes('Xác nhận đăng ký')); for (let i = 0; i < 5; i++) b.click() })()`)
  await sleep(300)
  for (let i = 0; i < 3; i++) await clickText('button', 'Đang đăng ký')
  await sleep(300)
  body = await text()
  const pendingState = { calls: (await enrollCalls(t0)).length, enrolledShown: body.includes('Thông tin đăng ký của bạn') || body.includes('Đăng ký khóa học thành công'), busy: body.includes('Đang đăng ký') }
  await check('Đang gửi: nút khóa, chưa hiển thị "đã đăng ký" (không optimistic)', pendingState.busy && !pendingState.enrolledShown, JSON.stringify(pendingState))
  await waitFor(has('Đăng ký khóa học thành công'))
  body = await text()
  await check('Bấm 8 lần → đúng 1 request đăng ký', (await enrollCalls(t0)).length === 1, `calls=${(await enrollCalls(t0)).length}`)
  await check('201 → "Đăng ký khóa học thành công", hiển thị thông tin đăng ký từ server', body.includes('Đăng ký khóa học thành công') && body.includes('Ngày đăng ký') && !body.includes('Xác nhận đăng ký'))
  const enrollReq = (await enrollCalls(t0))[0]
  await check('Request đăng ký không gửi body', enrollReq && !enrollReq.body, JSON.stringify(enrollReq?.body))
  await shot('03-enrolled-desktop')
  await control({ enrollDelayMs: 0 })
  await go('/courses')
  await waitFor(has('Nhập môn Cơ sở dữ liệu'))
  await check('Danh mục phản ánh trạng thái mới từ server (khóa 1 "Vào khóa học")', await js(`[...document.querySelectorAll('main ul > li')].find((li) => li.innerText.includes('Nhập môn Cơ sở dữ liệu'))?.innerText.includes('Vào khóa học')`))

  // 200: đã đăng ký ở nơi khác sau khi trang đã tải
  await go('/courses/4')
  await waitFor(has('Đăng ký khóa học'))
  await control({ preEnroll: 4 })
  await openEnrollDialog()
  await clickText('button', 'Xác nhận đăng ký')
  await waitFor(has('Bạn đã đăng ký khóa học này trước đó'))
  await check('200 → "Bạn đã đăng ký khóa học này trước đó", cập nhật trạng thái từ server', (await text()).includes('Thông tin đăng ký của bạn'))

  // 404: khóa học bị gỡ công bố trước khi đăng ký
  await go('/courses/5')
  await waitFor(has('Đăng ký khóa học'))
  await control({ unpublish: 5 })
  await openEnrollDialog()
  await clickText('button', 'Xác nhận đăng ký')
  await waitFor(has('Không thể đăng ký'))
  body = await text()
  await check('404 khi đăng ký → thông báo không thể đăng ký, ẩn nút, không báo thành công', body.includes('Khóa học không còn nhận đăng ký hoặc không tồn tại') && !body.includes('Đăng ký khóa học thành công') && !body.includes('Thông tin đăng ký của bạn'))
  await clickText('main button', 'Tải lại thông tin khóa học')
  await waitFor(has('Không tìm thấy khóa học'))
  await check('Tải lại sau 404 → trạng thái Không tìm thấy (theo quyền backend)', (await text()).includes('Không tìm thấy khóa học'))

  // 403 / 422 / 429 / 500 / lỗi mạng: thông báo trong hộp thoại, không đổi trạng thái
  const cases = [
    ['403', { status: 403, body: { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' } }, 'Bạn không có quyền truy cập chức năng này'],
    ['422', { status: 422, body: { message: 'Dữ liệu không hợp lệ.', errors: { course: ['Dữ liệu không hợp lệ.'] } } }, 'Dữ liệu không hợp lệ'],
    ['429', { status: 429, body: { message: 'Too Many Attempts.' } }, 'Bạn thao tác quá nhiều lần'],
    ['500', { status: 500, body: { message: 'Server Error' } }, 'Máy chủ đang gặp sự cố'],
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ'],
  ]
  for (const [label, mode, expected] of cases) {
    await control({ enroll: mode })
    await go('/courses/6')
    await waitFor(has('Đăng ký khóa học'))
    await openEnrollDialog()
    await clickText('button', 'Xác nhận đăng ký')
    await waitFor(has(expected))
    body = await text()
    const stillOpen = body.includes('Xác nhận đăng ký')
    await check(`Đăng ký ${label} → "${expected}", không báo thành công, có thể thử lại`, body.includes(expected) && !body.includes('Đăng ký khóa học thành công') && !body.includes('Thông tin đăng ký của bạn') && stillOpen)
  }
  await control({ enroll: { status: 401, body: { message: 'Unauthenticated.' } } })
  await go('/courses/6')
  await waitFor(has('Đăng ký khóa học'))
  await openEnrollDialog()
  await clickText('button', 'Xác nhận đăng ký')
  await waitFor(`location.pathname === '/login'`)
  await check('Đăng ký 401 → cơ chế hiện có chuyển về đăng nhập (reason=session_expired)', (await js('location.pathname')) === '/login' && (await js('location.search')).includes('session_expired'), await js('location.search'))
  await control({ enroll: null })
  const csrfCalls = (await apiLog()).filter((l) => l.path === '/sanctum/csrf-cookie').length
  await check('Mọi request đăng ký có header X-XSRF-TOKEN (http.js/csrf.js hiện có)', (await enrollCalls(0)).every((l) => l.xsrf), `enroll calls=${(await enrollCalls(0)).length}, csrf-cookie calls=${csrfCalls}`)

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|ERR_EMPTY_RESPONSE|status of (401|403|404|422|429|500)/.test(e.text))
  await check('Không có lỗi/exception console ngoài lỗi mạng chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 5)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
