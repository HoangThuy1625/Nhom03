// Kiểm thử E2E S3 – khu vực học tập (tab Học liệu/Quiz trong /courses/:id) và trình đọc nội dung đã trích xuất
// (/courses/:id/materials/:documentId). CDP, Chrome headless, không cần package ngoài.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s3.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s3 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9375
const profile = join(outDir, 'profile-s3')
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
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isMaterialApi = (l) => /\/api\/student\/courses\/\d+\/(materials|quizzes)/.test(l.path)
const isContent = (l) => /\/materials\/\d+\/content$/.test(l.path)
const listItems = () => js(`[...document.querySelectorAll('main ol > li')].map((li) => ({ title: li.querySelector('h3')?.innerText.trim(), text: li.innerText, link: li.querySelector('a') ? new URL(li.querySelector('a').href).pathname + new URL(li.querySelector('a').href).search : null, buttons: [...li.querySelectorAll('button')].map((b) => ({ text: b.innerText.trim(), disabled: b.disabled })) }))`)
const article = () => js(`(() => { const a = document.querySelector('main article'); return a ? { text: a.textContent, white: getComputedStyle(a).whiteSpace, html: a.innerHTML } : null })()`)
const navButtons = () => js(`[...document.querySelectorAll('main nav[aria-label="Điều hướng học liệu"] a, main nav[aria-label="Điều hướng học liệu"] button')].map((e) => ({ tag: e.tagName, text: e.innerText.trim(), href: e.href ? new URL(e.href).pathname + new URL(e.href).search : null, disabled: Boolean(e.disabled) }))`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s3-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const ORDER = ['Bài 1 – Tổng quan Laravel', 'Bài 2 – Routing', 'Bài 3 – Middleware (bản cũ)', 'Bài 4 – Bài tập chưa trích xuất', 'Bài 5 – Tổng kết']
const lower = (s) => (s ?? '').toLowerCase()
let tStart

try {
  await resetMock()
  tStart = Date.now()
  // 1–2. Phân quyền
  await go('/courses/2/materials/201')
  // Profile Chrome mới tải toàn bộ module Vite lần đầu (1,5–2,5 giây) → chờ chuyển hướng thay vì chỉ ngủ cố định
  await waitFor(`location.pathname === '/login'`)
  await check('1. Khách vào trình đọc → chuyển về đăng nhập', (await js('location.pathname')) === '/login', await path())
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('admin')
  await go('/courses/2/materials/201')
  await check('2. Admin vào trình đọc → trang 403', (await js('location.pathname')) === '/403')
  await go('/courses/2?tab=materials')
  await check('2b. Admin vào /courses/2?tab=materials → trang 403', (await js('location.pathname')) === '/403')
  await setRole('student')

  // 3. Chưa đăng ký: không có khu vực học tập, không gọi API học liệu/quiz
  let t0 = Date.now()
  await go('/courses/1?tab=materials')
  await waitFor(has('Đăng ký khóa học'))
  let body = await main()
  await check('3a. Chưa đăng ký → không có tab học tập, không thấy học liệu/quiz', (await js(`document.querySelectorAll('main [role=tablist]').length`)) === 0 && !body.includes('Học liệu của khóa học') && !body.includes('Quiz của khóa học'))
  await check('3b. Chưa đăng ký → không gọi API học liệu/quiz', (await calls(t0, isMaterialApi)).length === 0)
  await go('/courses/1/materials/101')
  await waitFor(has('Không tìm thấy học liệu'))
  await check('3c. Chưa đăng ký mở thẳng URL trình đọc → "Không tìm thấy học liệu" (backend 404)', (await main()).includes('Học liệu không tồn tại hoặc bạn không có quyền truy cập') && !(await main()).includes('Nội dung khóa 1'))

  // 4–9. Đã đăng ký: tab + danh sách
  await go('/courses/2')
  await waitFor(has('Thông tin đăng ký của bạn'))
  const tabs = await js(`[...document.querySelectorAll('main [role=tab]')].map((t) => t.innerText.trim())`)
  body = await main()
  await check('4a. Đã đăng ký → có tab Tổng quan/Học liệu/Quiz, mặc định Tổng quan', tabs.length === 3 && tabs[0].endsWith('Tổng quan') && tabs[1].endsWith('Học liệu') && tabs[2].endsWith('Quiz') && body.includes('Thông tin đăng ký của bạn') && body.includes('Giới thiệu khóa học'), JSON.stringify(tabs))
  await check('4b. Đã bỏ dòng "phiên bản tiếp theo" ở thẻ đăng ký', !body.includes('Học liệu và quiz của khóa học sẽ có'))
  t0 = Date.now()
  await clickText('main [role=tab]', 'Học liệu')
  await waitFor(`location.search === '?tab=materials'`)
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  let items = await listItems()
  await check('4c. Tab Học liệu → ?tab=materials, gọi đúng GET /materials', (await path()) === '/courses/2?tab=materials' && (await calls(t0, isMaterialApi)).map((c) => `${c.method} ${c.path}`).join() === 'GET /api/student/courses/2/materials')
  await check('5. Danh sách đúng thứ tự sort_order backend, không có học liệu ngừng trước khi đăng ký', JSON.stringify(items.map((i) => i.title)) === JSON.stringify(ORDER), JSON.stringify(items.map((i) => i.title)))
  await check('6. Nhãn "Đã ngừng sử dụng" chỉ ở Bài 3', items.filter((i) => lower(i.text).includes('đã ngừng sử dụng')).map((i) => i.title).join() === 'Bài 3 – Middleware (bản cũ)')
  await check('7. Nhãn "Chưa có nội dung văn bản" ở Bài 4 và Bài 4 không có liên kết đọc', lower(items[3].text).includes('chưa có nội dung văn bản') && items[3].link === null && items.filter((i) => i.link).length === 4)
  await check('Liên kết đọc trỏ đúng route trình đọc', items[1].link === '/courses/2/materials/201', items[1].link)
  await check('Hiển thị loại tệp và dung lượng', items[0].text.includes('PDF') && /2[,.]\d MB|2[,.]4 MB|2 MB/.test(items[0].text) && items[1].text.includes('DOCX'), items[0].text.replace(/\s+/g, ' '))
  await check('8. Không có nút/liên kết tải file gốc', (await js(`document.querySelectorAll('main a[download]').length`)) === 0 && !/Tải xuống|Tải bản gốc|Download/i.test(await main()))
  await control({ injectFilePath: true })
  await go('/courses/2?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  await check('9a. Response có file_path (giả lập rò rỉ) → giao diện vẫn không hiển thị', !/course-materials\/|secret-|file_path/.test(await js('document.body.innerHTML')))
  await control({ injectFilePath: false })
  const rawList = await js(`fetch('${API}/api/student/courses/2/materials', { credentials: 'include', headers: { Accept: 'application/json' } }).then((r) => r.text())`)
  await check('9b. Response mock mặc định không có file_path', !rawList.includes('file_path') && rawList.includes('"has_content"'))
  await check('24a. Danh sách học liệu 390px không tràn ngang', (await overflowAt('materials', 390)) === 0)

  // Lỗi tải danh sách + thử lại
  await control({ materials: 'network' })
  await go('/courses/2?tab=materials')
  await waitFor(has('Không tải được học liệu'))
  await control({ materials: 'normal' })
  await clickText('main button', 'Thử lại')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  await check('14a. Danh sách học liệu lỗi mạng → Thử lại thành công', (await listItems()).length === 5)

  // 10. Quiz chỉ xem
  t0 = Date.now()
  await clickText('main [role=tab]', 'Quiz')
  await waitFor(`location.search === '?tab=quizzes'`)
  await waitFor(`document.querySelectorAll('main ol > li').length === 2`)
  items = await listItems()
  body = await main()
  await check('10a. Quiz: chỉ quiz đã duyệt, đúng thứ tự, có số câu và nhãn bắt buộc', JSON.stringify(items.map((i) => i.title)) === JSON.stringify(['Quiz ôn tập', 'Quiz chương 1']) && items[1].text.includes('10 câu hỏi') && lower(items[1].text).includes('bắt buộc') && lower(items[0].text).includes('không bắt buộc') && !body.includes('Quiz chờ duyệt'))
  // S5.4d-2: "Làm bài" là liên kết tới trang làm quiz (course-quiz); đã bỏ ghi chú "phiên bản tiếp theo"
  await check('10b. "Làm bài" là liên kết tới /courses/2/quizzes/{id}, không còn ghi chú phiên bản tiếp theo', JSON.stringify(items.map((i) => i.link)) === JSON.stringify(['/courses/2/quizzes/51', '/courses/2/quizzes/50']) && items.every((i) => i.buttons.length === 0) && !body.includes('phiên bản tiếp theo'))
  await check('10c. Không gọi API nào ngoài GET /quizzes khi xem quiz', (await calls(t0, isMaterialApi)).map((c) => `${c.method} ${c.path}`).join() === 'GET /api/student/courses/2/quizzes')
  await clickText('main a', 'Làm bài')
  await waitFor(`location.pathname === '/courses/2/quizzes/51'`)
  await waitFor(has('Câu 1 / 5'))
  await check('10d. Bấm "Làm bài" → trang làm quiz, chỉ GET đề (không request ghi)', (await path()) === '/courses/2/quizzes/51' && (await calls(t0, isMaterialApi)).map((c) => `${c.method} ${c.path}`).join() === 'GET /api/student/courses/2/quizzes,GET /api/student/courses/2/quizzes/51')
  await go('/courses/7?tab=quizzes')
  await waitFor(has('Khóa học chưa có quiz'))
  await check('10e. Khóa không có quiz → trạng thái rỗng', (await main()).includes('Khóa học chưa có quiz'))

  // 11, 15–17. Trình đọc + điều hướng
  await go('/courses/2?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  t0 = Date.now()
  // Bấm "Đọc nội dung" của Bài 2 (201) trong danh sách (điều hướng trong app)
  await js(`document.querySelectorAll('main ol > li')[1].querySelector('a').click()`)
  await waitFor(`location.pathname === '/courses/2/materials/201'`)
  await waitFor(`document.querySelector('main article') !== null`)
  const art = await article()
  await check('11a. Trình đọc hiển thị tiêu đề và loại tệp', (await main()).includes('Bài 2 – Routing') && (await main()).includes('DOCX'))
  await check('11b. Nội dung giữ xuống dòng/khoảng trắng (pre-wrap), không diễn giải HTML', art.white === 'pre-wrap' && art.text.includes('Dòng thứ nhất\nDòng thứ hai\n\n    Dòng thụt lề 4 khoảng trắng') && art.text.includes('<b>Không phải HTML</b>') && !art.html.includes('<b>'), JSON.stringify(art?.white))
  const contentCalls = await calls(t0, isContent)
  await check('17. Chỉ tải nội dung của học liệu đang mở (không tải trước bài khác)', contentCalls.length === 1 && contentCalls[0].path === '/api/student/courses/2/materials/201/content', contentCalls.map((c) => c.path).join())
  let nav = await navButtons()
  await check('15a. Bài 2: Bài trước → Bài 1 (204), Bài sau → Bài 3 (202, đã ngừng sử dụng – Q7)', nav[0].href === '/courses/2/materials/204' && nav[1].href === '/courses/2/materials/202', JSON.stringify(nav))
  await check('24b. Trình đọc 390px không tràn ngang', (await overflowAt('reader', 390)) === 0)
  await overflowAt('reader', 1366)
  await clickText('main nav[aria-label="Điều hướng học liệu"] a', 'Bài sau')
  await waitFor(`location.pathname === '/courses/2/materials/202'`)
  await waitFor(has('Nội dung middleware bản cũ.'))
  body = await main()
  nav = await navButtons()
  await check('16. Học liệu đã ngừng sử dụng (được backend trả) đọc được, có nhãn, nằm trong điều hướng', lower(body).includes('đã ngừng sử dụng') && body.includes('Nội dung middleware bản cũ.'))
  await check('15b. Bài 3: Bài sau bỏ qua Bài 4 (chưa có nội dung) → Bài 5 (206)', nav[1].href === '/courses/2/materials/206', JSON.stringify(nav))
  await go('/courses/2/materials/204')
  await waitFor(`document.querySelector('main article') !== null`)
  nav = await navButtons()
  body = await main()
  await check('15c. Bài đầu: nút Bài trước bị vô hiệu', nav[0].tag === 'BUTTON' && nav[0].disabled && nav[1].href === '/courses/2/materials/201')
  await check('12. Nội dung bị cắt → hai cảnh báo (hiển thị & lưu trữ)', body.includes('chỉ hiển thị') && body.includes('250.000') && body.includes('bị giới hạn khi lưu'))
  await go('/courses/2/materials/206')
  await waitFor(`document.querySelector('main article') !== null`)
  nav = await navButtons()
  await check('15d. Bài cuối: nút Bài sau bị vô hiệu', nav[1].tag === 'BUTTON' && nav[1].disabled && nav[0].href === '/courses/2/materials/202')
  await clickText('main a', 'Học liệu của khóa học')
  await waitFor(`location.pathname === '/courses/2'`)
  await check('Nút quay lại → /courses/2?tab=materials', (await path()) === '/courses/2?tab=materials')

  // Giữ ?from qua khu vực học tập và trình đọc
  await go('/courses/2?from=my-courses&tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  items = await listItems()
  await check('?from=my-courses được chuyển tiếp sang liên kết đọc', items[0].link === '/courses/2/materials/204?from=my-courses', items[0].link)
  await go('/courses/2/materials/204?from=my-courses')
  await waitFor(`document.querySelector('main article') !== null`)
  await clickText('main a', 'Học liệu của khóa học')
  await waitFor(`location.pathname === '/courses/2'`)
  await waitFor(has('Học liệu của khóa học'))
  const backDetail = await js(`new URL(document.querySelector('main a').href).pathname`)
  await check('Quay lại từ trình đọc giữ from → nút về "Khóa học của tôi"', new URLSearchParams(await js('location.search')).get('from') === 'my-courses' && backDetail === '/my-courses')
  await go('/courses/2/materials/201?from=https%3A%2F%2Fevil.example')
  await waitFor(`document.querySelector('main article') !== null`)
  const backEvil = await js(`new URL(document.querySelector('main a').href).pathname + new URL(document.querySelector('main a').href).search`)
  await check('?from không hợp lệ bị bỏ khi quay lại (không chuyển tiếp)', backEvil === '/courses/2?tab=materials', backEvil)

  // 13–14. Lỗi trình đọc
  t0 = Date.now()
  await go('/courses/2/materials/203')
  await waitFor(has('Nội dung văn bản chưa sẵn sàng'))
  await check('13a. Học liệu chưa có nội dung → thông báo chưa sẵn sàng, không gọi API nội dung', (await main()).includes('Học liệu này chưa có nội dung văn bản') && (await calls(t0, isContent)).length === 0)
  await control({ contentFailById: { 201: { status: 409, body: { message: 'Tài liệu chưa có nội dung văn bản. Hãy trích xuất nội dung trước.', code: 'content_not_ready' } } } })
  t0 = Date.now()
  await go('/courses/2/materials/201')
  await waitFor(has('Nội dung văn bản chưa sẵn sàng'))
  body = await main()
  await check('13b. 409 content_not_ready → thông báo dành cho sinh viên, không có nội dung/nút thử lại', body.includes('Nội dung tài liệu hiện chưa sẵn sàng. Vui lòng quay lại sau.') && (await js(`document.querySelector('main article')`)) === null && !body.includes('Thử lại'))
  await check('13b2. Không hiển thị message/hướng dẫn dành cho admin (trích xuất)', !/trích xuất|Tài liệu chưa có nội dung văn bản/i.test(body))
  const writes409 = (await calls(t0, (l) => !['GET', 'OPTIONS'].includes(l.method))).map((l) => `${l.method} ${l.path}`)
  await check('13b3. 409 không kéo theo request ghi dữ liệu', writes409.length === 0 && (await calls(t0, isContent)).length === 1, JSON.stringify(writes409))
  await go('/courses/2/materials/999')
  await waitFor(has('Không tìm thấy học liệu'))
  await check('13c. 404 → "Không tìm thấy học liệu", không tiết lộ nguyên nhân', (await main()).includes('Học liệu không tồn tại hoặc bạn không có quyền truy cập'))
  const errorCases = [
    ['429', { status: 429, body: { message: 'Too Many Attempts.' } }, 'Bạn thao tác quá nhiều lần'],
    ['500', { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException' } }, 'Máy chủ đang gặp sự cố'],
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ'],
    ['sai cấu trúc', 'invalid', 'Máy chủ trả về dữ liệu không đúng định dạng'],
  ]
  for (const [label, mode, expected] of errorCases) {
    await control({ contentFailById: { 201: mode } })
    await go('/courses/2/materials/201')
    await waitFor(has('Không tải được học liệu'))
    body = await main()
    await check(`13d. Nội dung ${label} → "${expected}", có Thử lại, không lộ chi tiết`, body.includes(expected) && body.includes('Thử lại') && !/SQLSTATE|PDOException|Too Many/.test(body))
  }
  await control({ contentFailById: {} })
  await clickText('main button', 'Thử lại')
  await waitFor(`document.querySelector('main article') !== null`)
  await check('14b. Thử lại sau lỗi → đọc được nội dung', (await article())?.text.includes('Dòng thứ nhất'))

  // 18. Đoán ID
  await go('/courses/2/materials/101')
  await waitFor(has('Không tìm thấy học liệu'))
  await check('18a. ID học liệu thuộc khóa khác (101 của khóa 1) → 404', (await main()).includes('Học liệu không tồn tại') && !(await main()).includes('Nội dung khóa 1'))
  await go('/courses/2/materials/205')
  await waitFor(has('Không tìm thấy học liệu'))
  await check('18b. Học liệu ngừng sử dụng trước khi đăng ký (205) → 404', !(await main()).includes('KHÔNG ĐƯỢC XEM'))

  // 19–20. Race và unmount
  await control({ contentDelayById: { 204: 2500 } })
  await go('/courses/2/materials/201')
  await waitFor(`document.querySelector('main article') !== null`)
  await push('/courses/2/materials/204')
  await sleep(300)
  await push('/courses/2/materials/206')
  await waitFor(has('Tổng kết khóa học.'))
  await sleep(2800)
  body = await main()
  await check('19. Chuyển nhanh 204 (chậm) → 206: vẫn là nội dung 206, không bị ghi đè', (await path()) === '/courses/2/materials/206' && body.includes('Bài 5 – Tổng kết') && body.includes('Tổng kết khóa học.') && !body.includes('Laravel là framework PHP'))
  await push('/courses/2/materials/204')
  await sleep(300)
  await push('/my-courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await sleep(2800)
  await check('20. Rời trình đọc khi đang tải → /my-courses không bị ảnh hưởng', (await path()) === '/my-courses' && (await js(`document.querySelector('main h1')?.innerText.trim()`)) === 'Khóa học của tôi' && !(await main()).includes('Laravel là framework PHP'))
  await control({ contentDelayById: {} })

  // 21–22. Khóa đã gỡ công bố, enrollment đã hoàn thành
  await go('/courses/20?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 1`)
  await clickText('main a', 'Đọc nội dung')
  await waitFor(has('sinh viên cũ vẫn đọc được'))
  await check('21. Khóa đã gỡ công bố (đã đăng ký) → vẫn xem danh sách và đọc nội dung', (await path()) === '/courses/20/materials/2001')
  await go('/courses/7/materials/701')
  await waitFor(has('Nội dung ôn tập của khóa đã hoàn thành.'))
  await check('22. Enrollment đã hoàn thành → vẫn đọc được (ôn tập)', (await main()).includes('Học liệu ôn tập'))

  // 23. Không có request ghi
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method))
  await check('23. Toàn bộ S3 không có request ghi (POST/PUT/PATCH/DELETE)', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|429|500)/.test(e.text))
  await check('25. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s3-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
