// Kiểm thử E2E S10 (LEARNING-ALERTS-3) – khối "Cảnh báo học tập" trên Tổng quan (/dashboard): tải/rỗng/lỗi/thử lại,
// tiêu đề + biểu tượng theo loại, mức độ (không dùng màu lỗi), tên khóa học, thông điệp văn bản thuần (không render HTML),
// liên kết chỉ từ action hợp lệ (open_course / open_quiz cùng khóa học), giữ thứ tự backend, độc lập với hai khối khác.
// CDP, Chrome headless, không cần package ngoài. Cảnh báo là dữ liệu GIẢ LẬP của mock-student-api.mjs.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s10-learning-alerts.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s10 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9387
const profile = join(outDir, 'profile-s10')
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
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, alerts: (${ALERTS}?.innerText ?? '').replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
const push = (path) => js(`(document.querySelector('#app').__vue_app__.config.globalProperties.$router.push(${JSON.stringify(path)}), true)`)
const path = () => js('location.pathname + location.search')
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isAlerts = (l) => l.method === 'GET' && l.path === '/api/student/learning-alerts'
const isMine = (l) => l.method === 'GET' && l.path === '/api/student/my-courses'
const isDocs = (l) => l.method === 'GET' && l.path === '/api/documents'
const section = (id) => `document.querySelector('section[aria-labelledby="${id}"]')`
const ALERTS = section('dashboard-alerts-heading')
const COURSES = section('dashboard-courses-heading')
const DOCS = section('dashboard-documents-heading')
const alertsText = () => js(`${ALERTS}?.innerText ?? ''`)
const items = () => js(`[...${ALERTS}.querySelectorAll('ul > li')].map((li) => ({ type: li.dataset.alertType, severity: li.dataset.severity, title: li.querySelector('h3')?.innerText.trim(), text: li.innerText, links: [...li.querySelectorAll('a')].map((a) => ({ text: a.innerText.trim().split('\\n').pop().trim(), href: new URL(a.href).pathname + new URL(a.href).search })), icon: li.querySelector('.material-symbols-outlined, [class*="material"]')?.textContent.trim() }))`)
const alertsReady = `${ALERTS}?.querySelectorAll('ul > li').length > 0`
const othersReady = `${COURSES}?.querySelectorAll('ul > li').length > 0 && ${DOCS}?.querySelectorAll('ol > li').length > 0`
const clickIn = (sel, label) => js(`(() => { const el = [...${sel}.querySelectorAll('a, button')].find((e) => e.innerText.trim().includes(${JSON.stringify(label)}) && !e.disabled); if (!el) return false; el.click(); return true })()`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s10-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const EXPECTED_ORDER = ['repeated_fail', 'low_score', 'required_quiz_missing', 'materials_incomplete', 'materials_incomplete', 'low_score']
let tStart

try {
  await resetMock()
  tStart = Date.now()
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('student')

  // ---- 1. Loading ----
  await control({ learningAlerts: 'normal', learningAlertsDelayMs: 2000 })
  let t0 = Date.now()
  await go('/dashboard')
  await waitFor(othersReady)
  await check('1. Đang tải: skeleton aria-busy, chưa có cảnh báo; hai khối khác vẫn hiển thị', await js(`${ALERTS}?.querySelector('[aria-busy="true"]') !== null`) && (await js(`${ALERTS}.querySelectorAll('ul > li').length`)) === 0)
  await waitFor(alertsReady, 5000)
  await control({ learningAlertsDelayMs: 0 })

  // ---- 2. Request ----
  const alertCalls = await calls(t0, isAlerts)
  await check('2a. Gọi GET /api/student/learning-alerts đúng 1 lần, không query', alertCalls.length === 1 && alertCalls[0].query === '', JSON.stringify(alertCalls.map((c) => c.query)))
  await check('2b. Tổng quan vẫn gọi my-courses và documents đúng 1 lần mỗi API', (await calls(t0, isMine)).length === 1 && (await calls(t0, isDocs)).length === 1)

  // ---- 3. Danh sách: thứ tự backend, tiêu đề, mức độ, tên khóa học ----
  let list = await items()
  await check('3a. Giữ nguyên thứ tự backend (6 cảnh báo)', JSON.stringify(list.map((i) => i.type)) === JSON.stringify(EXPECTED_ORDER), JSON.stringify(list.map((i) => i.type)))
  const titles = Object.fromEntries(list.map((i) => [i.type, i.title]))
  await check('3b. Tiêu đề theo loại', titles.repeated_fail === 'Chưa đạt quiz bắt buộc nhiều lần' && titles.low_score === 'Điểm tổng kết chưa đạt yêu cầu' && titles.required_quiz_missing === 'Chưa làm quiz bắt buộc' && titles.materials_incomplete === 'Học liệu chưa đạt yêu cầu', JSON.stringify(titles))
  await check('3c. Mức độ: high → "Cần ưu tiên", medium → "Cần chú ý"', list.every((i) => i.text.toLowerCase().includes(i.severity === 'high' ? 'cần ưu tiên' : 'cần chú ý')))
  await check('3d. Có tên khóa học của từng cảnh báo', list[0].text.includes('Lập trình Web với Laravel') && list[2].text.includes('Khóa học đã gỡ công bố'))
  await check('3e. Hiển thị nguyên văn thông điệp backend', list[0].text.includes('Hai lần làm gần nhất của quiz bắt buộc "Quiz chương 1"') && list[3].text.includes('Bạn đã hoàn thành 1/4 học liệu (25%); khóa học yêu cầu tối thiểu 80%.'))
  await check('3f. Chip số lượng "6 cảnh báo"', (await alertsText()).toLowerCase().includes('6 cảnh báo'))
  await check('3g. Không dùng màu lỗi (đỏ) trong danh sách cảnh báo', await js(`![...${ALERTS}.querySelectorAll('*')].some((el) => /(^|\\s)(bg-error|text-error|text-on-error|bg-error-container|border-error)/.test(el.className?.baseVal ?? el.className ?? ''))`))

  // ---- 4. Liên kết ----
  await check('4a. repeated_fail (open_quiz) → /courses/2/quizzes/301?from=dashboard', JSON.stringify(list[0].links) === JSON.stringify([{ text: 'Làm lại quiz', href: '/courses/2/quizzes/301?from=dashboard' }]), JSON.stringify(list[0].links))
  await check('4b. low_score (open_course) → /courses/2?tab=quizzes&from=dashboard', JSON.stringify(list[1].links) === JSON.stringify([{ text: 'Mở khóa học', href: '/courses/2?tab=quizzes&from=dashboard' }]), JSON.stringify(list[1].links))
  await check('4c. required_quiz_missing (open_quiz) → /courses/20/quizzes/302?from=dashboard', JSON.stringify(list[2].links) === JSON.stringify([{ text: 'Làm quiz', href: '/courses/20/quizzes/302?from=dashboard' }]), JSON.stringify(list[2].links))
  await check('4d. materials_incomplete (open_course) → /courses/2?tab=materials&from=dashboard', JSON.stringify(list[3].links) === JSON.stringify([{ text: 'Mở khóa học', href: '/courses/2?tab=materials&from=dashboard' }]), JSON.stringify(list[3].links))
  await check('4e. action khác khóa học của cảnh báo → không có liên kết', list[4].links.length === 0, JSON.stringify(list[4].links))
  await check('4f. action loại lạ (open_url) → không có liên kết, không có URL ngoài', list[5].links.length === 0 && !(await js(`${ALERTS}.innerHTML`)).includes('evil.example'))

  // ---- 5. Văn bản thuần ----
  await check('5. Thông điệp chứa HTML hiển thị dạng chữ, không tạo phần tử, không chạy script', list[4].text.includes('<img src=x onerror="window.__xss=1"><b>Học liệu</b> chưa đủ.') && (await js(`${ALERTS}.querySelectorAll('img, b').length`)) === 0 && (await js('window.__xss')) === undefined)

  // ---- 6. Điều hướng ----
  await clickIn(ALERTS, 'Làm lại quiz')
  await waitFor(`location.pathname === '/courses/2/quizzes/301'`)
  await check('6a. Bấm "Làm lại quiz" → đúng quiz trong đúng khóa học', (await path()) === '/courses/2/quizzes/301?from=dashboard')
  await go('/dashboard')
  await waitFor(alertsReady)
  await js(`${ALERTS}.querySelectorAll('ul > li')[3].querySelector('a').click()`)
  await waitFor(`location.pathname === '/courses/2'`)
  await waitFor(`(document.querySelector('main')?.innerText ?? '').includes('Thông tin đăng ký của bạn')`)
  const backLink = await js(`(() => { const a = document.querySelector('main a'); return { path: new URL(a.href).pathname, text: a.innerText.trim() } })()`)
  await check('6b. Bấm "Mở khóa học" → /courses/2?tab=materials&from=dashboard, nút quay lại "Tổng quan"', (await path()) === '/courses/2?tab=materials&from=dashboard' && backLink.path === '/dashboard' && backLink.text.endsWith('Tổng quan'), JSON.stringify(backLink))

  // ---- 7. Rỗng ----
  await control({ learningAlerts: 'empty' })
  await go('/dashboard')
  await waitFor(`(${ALERTS}?.innerText ?? '').includes('Không có cảnh báo học tập')`)
  let atext = await alertsText()
  await check('7. Không có cảnh báo → trạng thái rỗng, không chip số lượng, không dữ liệu giả', atext.includes('Không có cảnh báo học tập') && !/\d+ cảnh báo/i.test(atext) && (await js(`${ALERTS}.querySelectorAll('ul > li').length`)) === 0)

  // ---- 8. Lỗi + Thử lại, độc lập với hai khối khác ----
  const errorModes = [
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ', /x^/],
    ['500', { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException', file: 'C:\\laravel\\x.php' } }, 'Máy chủ đang gặp sự cố', /SQLSTATE|PDOException|laravel/],
    ['sai cấu trúc', 'invalid', 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
    ['phần tử sai cấu trúc', { status: 200, body: { data: [{ type: 'low_score', severity: 'high', course: { id: 'x' }, message: 'm' }] } }, 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
  ]
  for (const [label, mode, expected, forbidden] of errorModes) {
    await control({ learningAlerts: mode })
    await go('/dashboard')
    await waitFor(`(${ALERTS}?.innerText ?? '').includes('Không tải được cảnh báo học tập')`)
    await waitFor(othersReady)
    atext = await alertsText()
    await check(`8a. ${label} → "${expected}" + Thử lại; khóa học & tài liệu vẫn hiển thị`, atext.includes(expected) && atext.includes('Thử lại') && !forbidden.test(await js('document.body.innerText')) && (await js(othersReady)))
  }
  await control({ learningAlerts: 'network', myCourses: 'network' })
  await go('/dashboard')
  await waitFor(`(${ALERTS}?.innerText ?? '').includes('Không tải được cảnh báo học tập')`)
  await waitFor(`(${COURSES}?.innerText ?? '').includes('Không tải được khóa học đang học')`)
  await check('8b. Khóa học lỗi không ảnh hưởng: tài liệu vẫn hiển thị', await js(`${DOCS}?.querySelectorAll('ol > li').length === 5`))
  await control({ learningAlerts: 'normal', myCourses: 'normal', learningAlertsDelayMs: 1500 })
  t0 = Date.now()
  await clickIn(ALERTS, 'Thử lại')
  await sleep(200)
  const retryAgain = await clickIn(ALERTS, 'Thử lại')
  await waitFor(alertsReady, 5000)
  await check('8c. Thử lại → thành công, đúng 1 request cảnh báo, không tải lại khối khác, không gửi chồng', !retryAgain && (await calls(t0, isAlerts)).length === 1 && (await calls(t0, isMine)).length === 0 && (await calls(t0, isDocs)).length === 0 && (await items()).length === 6)
  await control({ learningAlertsDelayMs: 0 })

  // ---- 9. Race / unmount ----
  await control({ learningAlerts: 'normal', learningAlertsDelayMs: 2500 })
  await push('/courses')
  await waitFor(`location.pathname === '/courses'`)
  await push('/dashboard')
  await sleep(300)
  await push('/courses')
  await sleep(200)
  await control({ learningAlerts: 'empty', learningAlertsDelayMs: 0 })
  await push('/dashboard')
  await waitFor(`(${ALERTS}?.innerText ?? '').includes('Không có cảnh báo học tập')`)
  await sleep(2800)
  await check('9. Response cũ (6 cảnh báo) về sau response mới (rỗng) → không ghi đè', (await alertsText()).includes('Không có cảnh báo học tập') && (await js(`${ALERTS}.querySelectorAll('ul > li').length`)) === 0)

  // ---- 10. Phân quyền, lưu trữ, responsive, console ----
  await control({ learningAlerts: { status: 401, body: { message: 'Unauthenticated.' } } })
  await go('/dashboard')
  await waitFor(`location.pathname === '/login'`)
  await check('10a. 401 → cơ chế hết phiên sẵn có (về đăng nhập)', (await js('location.search')).includes('session_expired'))
  await control({ learningAlerts: 'normal' })
  await setRole('admin')
  t0 = Date.now()
  await go('/dashboard')
  await waitFor(`location.pathname === '/403'`)
  await check('10b. Admin vào /dashboard → 403, không gọi API cảnh báo', (await js('location.pathname')) === '/403' && (await calls(t0, isAlerts)).length === 0)
  await setRole('student')
  await go('/dashboard')
  await waitFor(alertsReady)
  await check('10c. Không lưu cảnh báo vào localStorage/sessionStorage', await js(`![...Object.keys(localStorage), ...Object.keys(sessionStorage)].some((k) => /alert|cảnh báo/i.test(k + (localStorage.getItem(k) ?? sessionStorage.getItem(k) ?? ''))) && !JSON.stringify({ ...localStorage, ...sessionStorage }).includes('Quiz chương 1')`))
  await check('10d. 390px không tràn ngang', (await overflowAt('alerts', 390)) === 0)
  await check('10e. 1366px không tràn ngang', (await overflowAt('alerts', 1366)) === 0)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|422|500)/.test(e.text))
  await check('10f. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method) && l.path.startsWith('/api/') && !l.path.startsWith('/api/auth/'))
  await check('10g. Khối cảnh báo không phát sinh request ghi dữ liệu', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s10-learning-alerts-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
