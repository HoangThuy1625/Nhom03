// Kiểm thử E2E S5.4d – làm quiz khóa học (/courses/:id/quizzes/:quizId): tải đề, xác nhận, nộp bài (POST), gửi lại
// an toàn bằng ĐÚNG payload đã đóng băng, kết quả và cảnh báo rời trang. CDP, Chrome headless, không cần package ngoài.
// Có một kịch bản chờ timeout thật của axios (30 giây).
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s5-quiz.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s5 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9378
const profile = join(outDir, 'profile-s5')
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
  // Hộp thoại beforeunload (nếu trình duyệt hiện) luôn được chấp nhận để điều hướng tiếp
  if (msg.method === 'Page.javascriptDialogOpening') ws.send(JSON.stringify({ id: nextId++, method: 'Page.handleJavaScriptDialog', params: { accept: true } }))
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
const storedSubmissions = async () => (await (await fetch(`${API}/__submissions`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 500) })`)))
}
const setCookie = (name, value) => send('Network.setCookie', { name, value, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
const path = () => js('location.pathname + location.search')
const main = () => js(`document.querySelector('main')?.innerText ?? ''`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.innerText ?? '').includes(${JSON.stringify(s)})`
const bodyHas = (s) => `document.body.innerText.includes(${JSON.stringify(s)})`
/** Nhãn của nút/liên kết không tính chữ ligature của icon */
const OWN_TEXT = `(e) => { const c = e.cloneNode(true); c.querySelectorAll('.material-symbols-outlined').forEach((i) => i.remove()); return c.textContent.replace(/\\s+/g, ' ').trim() }`
const control$ = (label, scope = 'main') => `[...document.querySelectorAll(${JSON.stringify(`${scope} button, ${scope} a`)})].find((e) => (${OWN_TEXT})(e) === ${JSON.stringify(label)})`
const btn = (label, scope) => js(`(() => { const b = ${control$(label, scope)}; return b ? { disabled: Boolean(b.disabled), tag: b.tagName, href: b.href ? new URL(b.href).pathname + new URL(b.href).search : null } : null })()`)
const click = (label, scope) => js(`(() => { const b = ${control$(label, scope)}; if (!b || b.disabled) return false; b.click(); return true })()`)
const dialog = `document.querySelector('[role=dialog]')`
const choose = (key) => js(`(() => { const l = [...document.querySelectorAll('main fieldset label')].find((x) => x.querySelector('input').value === ${JSON.stringify(key)}); l.click(); return true })()`)
const checked = () => js(`document.querySelector('main fieldset input:checked')?.value ?? null`)
const tile = (index) => js(`([...document.querySelectorAll('main ol[aria-label="Danh sách câu hỏi"] button')][${index}].click(), true)`)
const posts = async (since) => (await apiLog()).filter((l) => l.at >= since && l.method === 'POST' && /\/quizzes\/\d+\/submissions$/.test(l.path))
const beforeUnloadPrevented = () => js(`(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented })()`)
const storageClean = () => js(`(() => { const all = JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage }); return !/quiz|answer|attempt|token|[0-9a-f]{8}-[0-9a-f]{4}-4/i.test(all) })()`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(500)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s5-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  await sleep(200)
  return overflow
}
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

/** Mở quiz 51 (5 câu), trả lời câu 1 = A (đúng), câu 2 = C (sai), câu 4 = D (đúng); câu 3 và 5 bỏ trống */
async function openAndAnswer(query = '') {
  await go(`/courses/2/quizzes/51${query}`)
  await waitFor(has('Câu 1 / 5'))
  await choose('A')
  await click('Câu tiếp theo'); await sleep(100)
  await choose('C')
  await tile(3); await sleep(100)
  await choose('D')
  await sleep(100)
}
/** Mở hộp xác nhận và xác nhận nộp */
async function confirmSubmit() {
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  await click('Xác nhận nộp bài', '[role=dialog]')
}
const parse = (entry) => JSON.parse(entry.body)

try {
  await resetMock()
  const tStart = Date.now()
  await setCookie('XSRF-TOKEN', 'x')
  await setCookie('mock_role', 'student')

  // ---- 1. Mở quiz từ danh sách, không lộ đáp án trước khi nộp ----
  await go('/courses/2?tab=quizzes&from=my-courses')
  await waitFor(`document.querySelectorAll('main ol > li a').length === 2`)
  await click('Làm bài')
  await waitFor(has('Câu 1 / 5'))
  await check('1a. Mở quiz từ danh sách giữ ?from', (await path()) === '/courses/2/quizzes/51?from=my-courses', await path())
  await check('1b. Nội dung dạng HTML hiển thị nguyên văn (không render thẻ)', (await main()).includes('Thẻ <b>WHERE</b> lọc dữ liệu khi nào?') && (await js(`document.querySelectorAll('main h2 b').length`)) === 0)
  await check('17. Trước khi nộp: không có đáp án đúng/giải thích trên trang', !(await main()).includes('Giải thích') && !(await main()).includes('Đáp án đúng'))
  await check('13a. Chưa trả lời câu nào → không cảnh báo rời trang', (await beforeUnloadPrevented()) === false)
  await choose('A')
  await sleep(100)
  await check('13b. Đã trả lời → beforeunload bị chặn (cảnh báo rời trang)', (await beforeUnloadPrevented()) === true)

  // ---- 12. Hủy hộp xác nhận không gửi request ----
  let t0 = Date.now()
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  const dialogText = await js(`${dialog}.innerText`)
  await check('12a. Hộp xác nhận hiển thị số câu đã/chưa trả lời', dialogText.includes('1/5') && dialogText.includes('Còn 4 câu chưa trả lời'), dialogText.replace(/\s+/g, ' ').slice(0, 160))
  await click('Làm tiếp', '[role=dialog]')
  await sleep(400)
  await check('12b. "Làm tiếp" đóng hộp thoại, không gửi POST, vẫn sửa được đáp án', !(await js(`Boolean(${dialog})`)) && (await posts(t0)).length === 0 && (await choose('B'), await sleep(100), (await checked()) === 'B'))
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  await js(`document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))`)
  await sleep(400)
  await check('12c. Escape đóng hộp thoại, không gửi POST', !(await js(`Boolean(${dialog})`)) && (await posts(t0)).length === 0)

  // ---- 1–5, 11, 14–16. Nộp bài thành công (201) ----
  await openAndAnswer('?from=my-courses')
  await control({ submissionDelayMs: 1500 })
  t0 = Date.now()
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  // Bấm "Xác nhận" 3 lần liên tiếp trong cùng một tick + bấm "Nộp bài" thêm lần nữa
  await js(`(() => { const b = ${control$('Xác nhận nộp bài', '[role=dialog]')}; b.click(); b.click(); b.click(); return true })()`)
  await sleep(150)
  await click('Nộp bài'); await click('Gửi lại')
  await check('11a. Đang gửi: hiện "Đang nộp bài", nút nộp bị vô hiệu', (await js(has('Đang nộp bài'))) && (await js(`[...document.querySelectorAll('main aside button')].some((b) => b.disabled && b.innerText.includes('Đang nộp bài'))`)))
  await choose('B'); await sleep(100)
  await check('11b. Đang gửi: không đổi được đáp án (radio bị khóa, vẫn là D)', (await checked()) === 'D' && (await js(`[...document.querySelectorAll('main fieldset input')].every((i) => i.disabled)`)))
  await check('13c. Đang gửi → vẫn cảnh báo rời trang', (await beforeUnloadPrevented()) === true)
  await waitFor(has('Xem lại từng câu'), 8000)
  let p = await posts(t0)
  await check('4. Nhấn liên tục chỉ tạo đúng 1 request POST', p.length === 1, `POST: ${p.length}`)
  const body = parse(p[0])
  await check('2. Payload đủ 5 câu theo thứ tự đề, câu bỏ trống gửi null, mỗi phần tử đúng 2 khóa', JSON.stringify(body.answers) === JSON.stringify([{ question_id: 5101, selected_answer: 'A' }, { question_id: 5102, selected_answer: 'C' }, { question_id: 5103, selected_answer: null }, { question_id: 5104, selected_answer: 'D' }, { question_id: 5105, selected_answer: null }]), JSON.stringify(body.answers))
  await check('3. Payload: UUID v4 hợp lệ, time_spent_seconds nguyên 0–86400, chỉ 3 trường', UUID_V4.test(body.client_attempt_token) && Number.isInteger(body.time_spent_seconds) && body.time_spent_seconds >= 0 && body.time_spent_seconds < 120 && Object.keys(body).sort().join() === 'answers,client_attempt_token,time_spent_seconds', `time=${body.time_spent_seconds}`)
  await check('3b. POST có header X-XSRF-TOKEN', p[0].xsrf === true)
  let text = await main()
  // Đúng: câu 1 (A), câu 4 (D) → 2/5 → intdiv(20000·2 + 5, 10) = 4000 → 40,00 điểm
  await check('5a. Kết quả 201: điểm 40, 2/5 câu đúng, sai 1 / bỏ trống 2, loại "Chính thức"', text.includes('40') && text.includes('/ 100 điểm') && text.includes('2/5') && text.includes('1 / 2') && text.toLowerCase().includes('chính thức') && !text.includes('ghi nhận trước đó'))
  const states = await js(`[...document.querySelectorAll('main [data-answer-state]')].map((li) => li.dataset.answerState)`)
  await check('5b. Phân biệt từng câu: Đúng, Sai, Bỏ trống, Đúng, Bỏ trống', JSON.stringify(states) === JSON.stringify(['Đúng', 'Sai', 'Bỏ trống', 'Đúng', 'Bỏ trống']), JSON.stringify(states))
  await check('5c. Hiển thị lựa chọn, đáp án đúng và giải thích từ snapshot', text.includes('Bạn chọn') && text.includes('Đáp án đúng') && text.includes('Giải thích câu 2: đáp án đúng là B.') && text.includes('Bạn chưa chọn đáp án cho câu này.'))
  await check('5d. Thời gian làm bài và thời điểm nộp hiển thị', text.includes('Thời gian làm bài') && /\d+ giây|\d+ phút/.test(text) && /\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}/.test(text))
  await check('14. Sau khi có kết quả không còn nút Nộp bài / Gửi lại', (await btn('Nộp bài')) === null && (await btn('Gửi lại')) === null && (await btn('Xác nhận nộp bài', '[role=dialog]')) === null)
  await check('13d. Đã nộp thành công → không còn cảnh báo rời trang', (await beforeUnloadPrevented()) === false)
  await check('16. Không lưu câu trả lời/token vào localStorage/sessionStorage', await storageClean())
  await check('16b. Token không hiển thị trên giao diện', !(await js(`document.body.innerText.includes(${JSON.stringify(body.client_attempt_token)})`)))
  const o390 = await overflowAt('result', 390)
  const o1366 = await overflowAt('result', 1366)
  await check('Kết quả không tràn ngang ở 390px và 1366px', o390 === 0 && o1366 === 0, `390:${o390} 1366:${o1366}`)
  const back = await btn('Về danh sách quiz')
  await check('15a. Nút về danh sách giữ courseId, tab và ?from', back?.href === '/courses/2?tab=quizzes&from=my-courses', back?.href)
  await click('Về danh sách quiz')
  await waitFor(`location.search.includes('tab=quizzes')`)
  await check('15b. Quay lại đúng /courses/2?tab=quizzes&from=my-courses, không hỏi (đã có kết quả)', (await path()) === '/courses/2?tab=quizzes&from=my-courses' && !(await js(`Boolean(document.querySelector('[role=dialog]'))`)), await path())
  await control({ submissionDelayMs: 0 })
  await check('Mock: đúng 1 bài nộp được lưu', (await storedSubmissions()).length === 1)

  // ---- N. Điều hướng trong ứng dụng khi đang làm dở (S5.4d-4) ----
  const sidebarMyCourses = `[...document.querySelectorAll('aside a[href="/my-courses"], nav a[href="/my-courses"]')].find((a) => a.offsetParent !== null)`
  const clickSidebar = () => js(`(() => { const a = ${sidebarMyCourses}; if (!a) return false; a.click(); return true })()`)
  const routerPush = (to) => js(`(document.querySelector('#app').__vue_app__.config.globalProperties.$router.push(${JSON.stringify(to)}).catch(() => {}), true)`)
  const leaveDialog = `[...document.querySelectorAll('[role=dialog]')].find((d) => d.innerText.includes('Rời khỏi bài làm?'))`
  await go('/courses/2/quizzes/51')
  await waitFor(has('Câu 1 / 5'))
  await check('N1. Chưa trả lời: bấm menu "Khóa học của tôi" → đi ngay, không hỏi', (await clickSidebar()) && (await waitFor(`location.pathname === '/my-courses'`)) && !(await js(`Boolean(${leaveDialog})`)))

  await openAndAnswer()
  await clickSidebar()
  await waitFor(`Boolean(${leaveDialog})`)
  await check('N2. Đã trả lời: bấm menu → hộp "Rời khỏi bài làm?" (3/5 câu), URL chưa đổi', (await js(`${leaveDialog}.innerText.includes('3/5')`)) && (await path()) === '/courses/2/quizzes/51')
  await click('Ở lại làm bài', '[role=dialog]')
  await sleep(400)
  await check('N3. "Ở lại làm bài" → giữ trang, đáp án (câu 4 = D, 3/5) và cảnh báo rời trang', !(await js(`Boolean(${leaveDialog})`)) && (await path()) === '/courses/2/quizzes/51' && (await checked()) === 'D' && (await js(has('Đã trả lời 3/5'))) && (await beforeUnloadPrevented()) === true)
  await clickSidebar()
  await waitFor(`Boolean(${leaveDialog})`)
  await js(`document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))`)
  await sleep(400)
  await check('N4. Escape đóng hộp thoại = ở lại', !(await js(`Boolean(${leaveDialog})`)) && (await path()) === '/courses/2/quizzes/51' && (await checked()) === 'D')
  // Back trong ứng dụng: mục lịch sử trước phải thuộc CÙNG tài liệu → mở quiz bằng điều hướng SPA từ danh sách
  // (Page.navigate tạo tài liệu mới; Back khi đó là điều hướng của trình duyệt, chỉ beforeunload áp dụng)
  await go('/courses/2?tab=quizzes')
  await waitFor(`document.querySelectorAll('main ol > li a').length === 2`)
  await click('Làm bài')
  await waitFor(has('Câu 1 / 5'))
  await choose('A')
  await click('Câu tiếp theo'); await sleep(100)
  await choose('C')
  await tile(3); await sleep(100)
  await choose('D')
  await sleep(100)
  await js('history.back()')
  await waitFor(`Boolean(${leaveDialog})`)
  await check('N5a. Nút Back của trình duyệt (trong ứng dụng) → cũng hỏi', await js(`Boolean(${leaveDialog})`))
  await click('Ở lại làm bài', '[role=dialog]')
  await sleep(500)
  await check('N5b. Ở lại sau Back → URL vẫn là trang quiz, đáp án còn', (await path()) === '/courses/2/quizzes/51' && (await checked()) === 'D')
  await routerPush('/courses/2/quizzes/50')
  await waitFor(`Boolean(${leaveDialog})`)
  await check('N6a. Đổi sang quiz khác (cùng trang) → hỏi', await js(`Boolean(${leaveDialog})`))
  await click('Ở lại làm bài', '[role=dialog]')
  await sleep(400)
  await check('N6b. Ở lại → vẫn quiz 51 với đáp án cũ', (await path()) === '/courses/2/quizzes/51' && (await js(has('Đã trả lời 3/5'))))
  await routerPush('/courses/2/quizzes/50')
  await waitFor(`Boolean(${leaveDialog})`)
  await click('Rời trang', '[role=dialog]')
  await waitFor(has('Câu 1 / 10'))
  await check('N6c. "Rời trang" → mở quiz 50, bài mới trống', (await path()) === '/courses/2/quizzes/50' && (await js(has('Đã trả lời 0/10'))))
  await openAndAnswer()
  await clickSidebar()
  await waitFor(`Boolean(${leaveDialog})`)
  await click('Rời trang', '[role=dialog]')
  await waitFor(`location.pathname === '/my-courses'`)
  await sleep(300)
  await check('N7. "Rời trang" → điều hướng tới /my-courses, không vòng lặp, không hộp thoại', (await path()) === '/my-courses' && !(await js(`Boolean(document.querySelector('[role=dialog]'))`)))
  await check('13f. Sau khi unmount trang quiz → không còn cảnh báo beforeunload', (await beforeUnloadPrevented()) === false)
  await check('N8. Không lưu đáp án/token vào storage khi rời trang', await storageClean())

  // ---- 8e. Kết nối bị cắt (socket destroy): Chrome có thể tự gửi lại POST giống hệt trên kết nối mới. Ứng dụng không
  // tự thử lại; dù trình duyệt gửi lại, idempotency theo mã lượt nộp đảm bảo chỉ có MỘT bài nộp và mọi POST cùng body ----
  let beforeCut = (await storedSubmissions()).length
  await openAndAnswer()
  await control({ submissionQueue: ['network'] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(`${has('Xem lại từng câu')} || ${has('Chưa nhận được phản hồi')}`)
  if (await js(has('Chưa nhận được phản hồi'))) { await click('Gửi lại'); await waitFor(has('Xem lại từng câu')) }
  p = await posts(t0)
  await check('8e. Socket bị cắt → cuối cùng có kết quả, mọi POST cùng body, đúng 1 bài nộp mới', (await js(has('Xem lại từng câu'))) && p.length >= 2 && p.every((x) => x.body === p[0].body) && (await storedSubmissions()).length === beforeCut + 1, `POST: ${p.length}`)

  // ---- 7. 503 submission_busy → giữ nguyên payload, gửi lại thủ công ----
  const BUSY = { status: 503, body: { message: 'Hệ thống đang bận xử lý bài nộp, vui lòng gửi lại sau giây lát.', code: 'submission_busy' } }
  await openAndAnswer()
  await control({ submissionQueue: [BUSY] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Hệ thống đang bận'))
  await check('7a. 503 → cảnh báo "Hệ thống đang bận", có nút Gửi lại, chưa có kết quả', (await btn('Gửi lại'))?.disabled === false && !(await js(has('Xem lại từng câu'))))
  await sleep(2500)
  await check('7b. Không tự động gửi lại (sau 2,5 giây vẫn 1 POST)', (await posts(t0)).length === 1)
  await choose('B'); await sleep(100)
  await check('7c. Sau lỗi: đáp án vẫn bị khóa (giữ nguyên D), còn cảnh báo rời trang', (await checked()) === 'D' && (await beforeUnloadPrevented()) === true)
  await clickSidebar()
  await waitFor(`Boolean(${leaveDialog})`)
  await check('N9. Payload đã đóng băng (chờ gửi lại) → điều hướng vẫn hỏi, nêu rõ không gửi lại được', await js(`${leaveDialog}.innerText.includes('đã được xác nhận nộp')`))
  await click('Ở lại làm bài', '[role=dialog]')
  await sleep(400)
  await check('N9b. Ở lại → nút Gửi lại vẫn dùng được', (await btn('Gửi lại'))?.disabled === false)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  p = await posts(t0)
  await check('7d. Gửi lại dùng ĐÚNG payload cũ (cùng token, thời gian, câu trả lời) → 201 kết quả', p.length === 2 && p[0].body === p[1].body && (await js(has('Xem lại từng câu'))), `POST: ${p.length}`)

  // ---- 8. Mất kết nối trước khi server nhận → gửi lại cùng payload → 201 ----
  await openAndAnswer()
  await control({ submissionQueue: ['unreachable'] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Chưa nhận được phản hồi'))
  await check('8a. Mất kết nối → giải thích bài có thể đã được ghi nhận, có Gửi lại', (await js(has('Bài làm có thể đã được ghi nhận'))) && (await btn('Gửi lại')) !== null)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  p = await posts(t0)
  await check('8b. Gửi lại sau mất kết nối: cùng payload, nhận kết quả mới (201)', p.length === 2 && p[0].body === p[1].body && !(await js(has('ghi nhận trước đó'))))

  // ---- 6. Server đã lưu nhưng mất phản hồi → gửi lại → 200 replay, không bài trùng ----
  let before = (await storedSubmissions()).length
  await openAndAnswer()
  await control({ submissionQueue: ['store_then_unreachable'] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Chưa nhận được phản hồi'))
  await check('6a. Server đã lưu nhưng client mất phản hồi → báo lỗi có thể gửi lại', (await btn('Gửi lại')) !== null && (await storedSubmissions()).length === before + 1)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  p = await posts(t0)
  await check('6b. Replay 200 hiển thị kết quả và ghi chú "đã được ghi nhận trước đó"', (await js(has('đã được hệ thống ghi nhận trước đó'))) && p.length === 2 && p[0].body === p[1].body)
  await check('6c. Không tạo bài nộp trùng (vẫn +1 bài)', (await storedSubmissions()).length === before + 1)

  // ---- 8c. Timeout thật của axios (30 giây): server nhận bài sau khi client đã bỏ cuộc → gửi lại → 200 ----
  before = (await storedSubmissions()).length
  await openAndAnswer()
  await control({ submissionDelayMs: 31000 })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Máy chủ phản hồi quá lâu'), 40000)
  await check('8c. Timeout → "Máy chủ phản hồi quá lâu", có Gửi lại', (await btn('Gửi lại')) !== null)
  await control({ submissionDelayMs: 0 })
  await waitFor(`fetch('${API}/__submissions').then((r) => r.json()).then((s) => s.length === ${before + 1})`, 8000)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  p = await posts(t0)
  await check('8d. Sau timeout gửi lại cùng token/payload → kết quả replay, không bài trùng', p.length === 2 && p[0].body === p[1].body && (await js(has('ghi nhận trước đó'))) && (await storedSubmissions()).length === before + 1)

  // ---- 9. 409 → không gửi lại, không tạo token mới ----
  await openAndAnswer()
  await control({ submissionQueue: [{ status: 409, body: { message: 'Mã lượt nộp này đã được dùng cho một bài nộp khác.', code: 'submission_token_conflict' } }] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Mã lượt nộp bị xung đột'))
  await sleep(1500)
  await check('9a. 409 → báo xung đột (message backend), KHÔNG có nút Gửi lại', (await js(has('đã được dùng cho một bài nộp khác'))) && (await btn('Gửi lại')) === null && (await btn('Tải lại đề và làm lượt mới')) !== null)
  await check('9b. 409 → không tự gửi payload khác (chỉ 1 POST)', (await posts(t0)).length === 1)
  await check('9c. 409 → nút Nộp bài bị vô hiệu, đáp án vẫn khóa', (await btn('Nộp bài'))?.disabled === true && (await js(`[...document.querySelectorAll('main fieldset input')].every((i) => i.disabled)`)))
  await click('Tải lại đề và làm lượt mới')
  await waitFor(has('Câu 1 / 5'))
  await check('9d. Tải lại đề (do sinh viên chọn) → lượt mới, đáp án trống, mở khóa', (await js(has('Đã trả lời 0/5'))) && (await btn('Nộp bài'))?.disabled === false)

  // ---- 10. 422 / 429 / 404 / 419 / 401 / phản hồi sai cấu trúc ----
  await openAndAnswer()
  await control({ submissionQueue: [{ status: 422, body: { message: 'Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.', errors: { answers: ['Bài nộp phải trả lời đúng và đủ các câu hỏi của quiz.'] } } }] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Bài nộp không hợp lệ'))
  await check('10a. 422 → hiển thị message backend, không Gửi lại, không đổi payload', (await js(has('trả lời đúng và đủ các câu hỏi'))) && (await btn('Gửi lại')) === null && (await posts(t0)).length === 1)

  await openAndAnswer()
  await control({ submissionQueue: [{ status: 429, body: { message: 'Too Many Attempts.' } }] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Gửi quá nhanh'))
  await check('10b. 429 → "Gửi quá nhanh", có Gửi lại', (await btn('Gửi lại')) !== null)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  p = await posts(t0)
  await check('10c. 429 rồi gửi lại → cùng payload, không token mới → kết quả', p.length === 2 && p[0].body === p[1].body)

  await openAndAnswer('?from=courses')
  await control({ submissionQueue: [{ status: 404, body: { message: 'Không tìm thấy quiz của khóa học.' } }] })
  await confirmSubmit()
  await waitFor(has('Quiz không còn khả dụng'))
  const back404 = await js(`(() => { const a = [...document.querySelectorAll('[role=alert] a')].find((x) => x.innerText.includes('Về danh sách quiz')); return a ? new URL(a.href).pathname + new URL(a.href).search : null })()`)
  await check('10d. 404 → "Quiz không còn khả dụng" + đường quay lại giữ ?from', back404 === '/courses/2?tab=quizzes&from=courses' && (await btn('Gửi lại')) === null, back404)

  await openAndAnswer()
  await control({ submissionQueue: [{ status: 503, body: { message: 'Service Unavailable' } }] })
  await confirmSubmit()
  await waitFor(has('Hệ thống đang bận'))
  await check('10e. 503 không có mã submission_busy → vẫn cho Gửi lại', (await btn('Gửi lại')) !== null)

  await openAndAnswer()
  await control({ submissionQueue: [{ status: 201, body: { data: { id: 1, course_id: 2, quiz_id: 51 } } }] })
  t0 = Date.now()
  await confirmSubmit()
  await waitFor(has('Không đọc được kết quả'))
  await check('10f. 201 sai cấu trúc → không hiển thị kết quả, cho Gửi lại', !(await js(has('Xem lại từng câu'))) && (await btn('Gửi lại')) !== null)
  await click('Gửi lại')
  await waitFor(has('Xem lại từng câu'))
  await check('10g. Gửi lại sau phản hồi sai cấu trúc → kết quả hợp lệ, cùng payload', (await posts(t0)).length === 2 && (await posts(t0))[0].body === (await posts(t0))[1].body)

  await openAndAnswer()
  await control({ submissionQueue: [{ status: 419, body: { message: 'CSRF token mismatch.' } }] })
  await confirmSubmit()
  await waitFor(`location.pathname === '/login'`)
  await check('10h. 419 → cơ chế phiên sẵn có chuyển tới đăng nhập (reason=session_expired, giữ redirect)', (await js(`location.pathname === '/login' && new URLSearchParams(location.search).get('reason') === 'session_expired' && new URLSearchParams(location.search).get('redirect') === '/courses/2/quizzes/51'`)), await path())
  await setCookie('XSRF-TOKEN', 'x')
  await openAndAnswer()
  await control({ submissionQueue: [{ status: 401, body: { message: 'Unauthenticated.' } }] })
  await confirmSubmit()
  await waitFor(`location.pathname === '/login'`)
  await check('10i. 401 → chuyển tới đăng nhập', (await js(`location.pathname`)) === '/login')
  await setCookie('XSRF-TOKEN', 'x')
  // 403 khi đang có payload đóng băng → trang tự chuyển tới forbidden, guard không chặn
  await openAndAnswer()
  await control({ submissionQueue: [{ status: 403, body: { message: 'Bạn không có quyền truy cập chức năng này.', code: 'forbidden' } }] })
  await confirmSubmit()
  await waitFor(`location.pathname === '/403'`)
  await check('N10. 403 khi nộp (đang làm dở) → chuyển thẳng tới /403, không hộp thoại', (await js('location.pathname')) === '/403' && !(await js(`Boolean(document.querySelector('[role=dialog]'))`)))

  // ---- Lượt luyện tập (enrollment đã hoàn thành) ----
  await control({ completeEnrollmentFor: 2 })
  await openAndAnswer()
  await confirmSubmit()
  await waitFor(has('Xem lại từng câu'))
  text = (await main()).toLowerCase()
  await check('Enrollment đã hoàn thành → kết quả loại "Luyện tập" kèm ghi chú', text.includes('luyện tập') && text.includes('không thay đổi kết'))

  // ---- Hộp xác nhận ở 390px ----
  await openAndAnswer()
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  const oModal = await overflowAt('confirm', 390)
  await check('Hộp xác nhận không tràn ngang ở 390px', oModal === 0, `overflow ${oModal}`)
  await click('Làm tiếp', '[role=dialog]')

  // ---- 18. Route liên quan còn hoạt động ----
  await go('/courses/2/quizzes/52')
  await waitFor(has('Không tìm thấy quiz'))
  await check('18a. Quiz chưa duyệt → "Không tìm thấy quiz"', await js(has('Không tìm thấy quiz')))
  await go('/courses/1/quizzes/51')
  await waitFor(has('Không tìm thấy quiz'))
  await check('18b. Khóa chưa đăng ký → "Không tìm thấy quiz"', await js(has('Không tìm thấy quiz')))
  await go('/courses/2/materials/201')
  await check('18c. Trình đọc học liệu vẫn hoạt động', await waitFor(bodyHas('Laravel')))

  await check('16c. Toàn bộ kịch bản không lưu dữ liệu quiz vào storage', await storageClean())
  const otherWrites = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method) && !/\/quizzes\/\d+\/submissions$/.test(l.path))
  await check('Không có request ghi nào ngoài POST nộp bài', otherWrites.length === 0, JSON.stringify(otherWrites.map((w) => `${w.method} ${w.path}`)))
  // Lỗi CORS là chủ đích của chế độ mock "unreachable" (mô phỏng mất phản hồi)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|419|422|429|500|503|504)|blocked by CORS policy/.test(e.text))
  await check('Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s5-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
