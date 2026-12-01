// Kiểm thử E2E S6 (P2-3 giai đoạn 2C) – xác nhận hoàn thành học liệu và hiển thị tiến độ học tập.
// CDP, Chrome headless, không cần package ngoài.
// Backend: mock-student-api.mjs (8003, fixture progressFixture). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s6-progress.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s6 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9381
const profile = join(outDir, 'profile-s6')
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
const storedCompletions = async () => (await (await fetch(`${API}/__completions`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).textContent.replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const main = () => js(`document.querySelector('main')?.textContent ?? ''`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.textContent ?? '').includes(${JSON.stringify(s)})`
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isCompletionPost = (l) => l.method === 'POST' && /\/materials\/\d+\/completion$/.test(l.path)
const completionPanel = () => js(`(() => { const s = document.querySelector('main [data-testid="material-completion"]'); if (!s) return null; const b = [...s.querySelectorAll('button')].map((x) => ({ text: x.textContent.trim(), disabled: x.disabled, busy: x.getAttribute('aria-busy') })); return { text: s.textContent.replace(/\\s+/g, ' '), buttons: b } })()`)
/** Khối tiến độ (EnrollmentProgress) trong phạm vi selector: văn bản + thông số thanh (màu, chiều cao, aria-valuenow) */
const progressIn = (scope) => js(`(() => { const root = ${scope}; const p = root?.querySelector('[data-testid="enrollment-progress"]'); if (!p) return null; const bar = p.querySelector('[role=progressbar]'); return { text: p.textContent.replace(/\\s+/g, ' ').trim(), now: bar ? Number(bar.getAttribute('aria-valuenow')) : null, height: bar ? getComputedStyle(bar).height : null, fill: bar ? getComputedStyle(bar.firstElementChild).backgroundColor : null, width: bar ? bar.firstElementChild.style.width : null } })()`)
const cardOf = (title) => `[...document.querySelectorAll('main ul > li, main a')].find((el) => el.textContent.includes(${JSON.stringify(title)}) && el.querySelector('h2'))`
const listItems = () => js(`[...document.querySelectorAll('main ol > li')].map((li) => ({ title: li.querySelector('h3')?.textContent.trim(), text: li.textContent.replace(/\\s+/g, ' ') }))`)
const clickConfirm = () => js(`(() => { const el = [...document.querySelectorAll('main [data-testid="material-completion"] button')].find((e) => e.textContent.includes('Đánh dấu đã hoàn thành') && !e.disabled); if (!el) return false; el.click(); return true })()`)
const COBALT = 'rgb(37, 99, 235)'
let tStart

try {
  await resetMock()
  await control({ progressFixture: true })
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('student')
  tStart = Date.now()

  // 1. Thẻ khóa học (Khóa học của tôi): số liệu backend, thanh cobalt 6px; percent null → không hiển thị 0%/100%
  await go('/my-courses')
  await waitFor(`Boolean(${cardOf('Khóa học mẫu 08')})`)
  let p8 = await progressIn(cardOf('Khóa học mẫu 08'))
  await check('1a. Thẻ khóa 8: "0/3 học liệu", 0%', p8?.text.includes('0/3 học liệu đã hoàn thành') && p8.text.includes('0%') && p8.now === 0, JSON.stringify(p8))
  await check('1b. Thanh tiến độ cobalt #2563EB, cao 6px', p8?.fill === COBALT && p8.height === '6px', JSON.stringify(p8))
  const p9 = await progressIn(cardOf('Khóa học mẫu 09'))
  await check('1c. percent null (khóa 9) → "Chưa có dữ liệu tiến độ", không có thanh/0%/100%', p9?.text.includes('Chưa có dữ liệu tiến độ') && p9.now === null && !/\d+%/.test(p9.text), JSON.stringify(p9))
  const p2 = await progressIn(cardOf('Lập trình Web với Laravel'))
  await check('1d. Khóa 2 (dữ liệu S3): 0/4 – học liệu ngừng sử dụng chưa hoàn thành không vào mẫu số', p2?.text.includes('0/4 học liệu'), JSON.stringify(p2))

  // 2. Trang chi tiết khóa học (Tổng quan)
  await go('/courses/8')
  await waitFor(has('Thông tin đăng ký của bạn'))
  const detail = await progressIn(`document.querySelector('main')`)
  await check('2. Chi tiết khóa 8: khối tiến độ 0/3, 0%', detail?.text.includes('0/3 học liệu') && detail.now === 0 && detail.fill === COBALT, JSON.stringify(detail))

  // 3. Danh sách học liệu: chưa có gì hoàn thành; ngừng sử dụng chưa hoàn thành và ngoài mốc → "Không tính vào tiến độ"
  await go('/courses/8?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  let items = await listItems()
  await check('3a. Danh sách 5 học liệu, chưa có "Đã hoàn thành"', items.length === 5 && items.every((i) => !i.text.includes('Đã hoàn thành')), JSON.stringify(items.map((i) => i.title)))
  await check('3b. "Không tính vào tiến độ" đúng ở P4 (ngừng sử dụng, chưa xong) và P5 (ngoài mốc)', items.filter((i) => i.text.includes('Không tính vào tiến độ')).map((i) => i.title).join() === 'P4 – Bản cũ (đã ngừng sử dụng),P5 – Bổ sung sau khi đăng ký', JSON.stringify(items.map((i) => i.text)))

  // 4. Trình đọc P1: nút xác nhận, loading + chống bấm nhiều lần, cập nhật từ phản hồi backend
  await go('/courses/8/materials/801')
  await waitFor(has('Nội dung P1.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  let panel = await completionPanel()
  let readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('4a. Trình đọc: có nút "Đánh dấu đã hoàn thành" và tiến độ khóa học 0/3', panel?.buttons.some((b) => b.text.includes('Đánh dấu đã hoàn thành') && !b.disabled) && readerProgress?.text.includes('0/3'), JSON.stringify({ panel, readerProgress }))
  await check('4b. Mở trình đọc không gửi request ghi', (await calls(tStart, (l) => !['GET', 'OPTIONS'].includes(l.method))).length === 0)
  await control({ completionDelayMs: 1500 })
  let t0 = Date.now()
  const doubleClick = await js(`(() => { const el = [...document.querySelectorAll('main [data-testid="material-completion"] button')].find((e) => e.textContent.includes('Đánh dấu đã hoàn thành')); el.click(); el.click(); el.click(); return true })()`)
  await sleep(300)
  panel = await completionPanel()
  await check('4c. Đang gửi: nút bị vô hiệu, aria-busy, nhãn "Đang ghi nhận…"; chưa hiện "Đã hoàn thành"', doubleClick && panel?.buttons.length === 1 && panel.buttons[0].disabled && panel.buttons[0].busy === 'true' && panel.buttons[0].text.includes('Đang ghi nhận') && !panel.text.includes('Đã hoàn thành'), JSON.stringify(panel))
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Đã hoàn thành')`)
  await control({ completionDelayMs: 0 })
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  const posts = await calls(t0, isCompletionPost)
  await check('4d. Bấm 3 lần liên tiếp → đúng MỘT POST /completion (có X-XSRF-TOKEN, không body)', posts.length === 1 && posts[0].path === '/api/student/courses/8/materials/801/completion' && posts[0].xsrf && !posts[0].body, JSON.stringify(posts))
  await check('4e. Thành công → "Đã hoàn thành", không còn nút, tiến độ 1/3 – 33% lấy từ phản hồi', panel?.text.includes('Đã hoàn thành') && panel.buttons.length === 0 && readerProgress?.text.includes('1/3') && readerProgress.text.includes('33%') && readerProgress.now === 33 && readerProgress.width === '33%', JSON.stringify({ panel, readerProgress }))
  await check('4f. Server lưu đúng một bản ghi hoàn thành', (await storedCompletions()).length === 1)

  // 5. Tải lại trang: trạng thái lấy từ backend, không gửi lại request
  t0 = Date.now()
  await go('/courses/8/materials/801')
  await waitFor(has('Nội dung P1.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('5a. Tải lại → vẫn "Đã hoàn thành" (từ GET học liệu), không có nút, tiến độ 1/3', panel?.text.includes('Đã hoàn thành') && panel.text.includes('Hoàn thành lúc') && panel.buttons.length === 0 && readerProgress?.text.includes('1/3'), JSON.stringify({ panel, readerProgress }))
  await check('5b. Học liệu đã hoàn thành → không gửi request xác nhận lặp', (await calls(t0, isCompletionPost)).length === 0)

  // 6. Lỗi API → không đánh dấu giả, cho thử lại
  await go('/courses/8/materials/802')
  await waitFor(has('Nội dung P2.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  await control({ completion: { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException' } } })
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Chưa ghi nhận được hoàn thành')`)
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('6a. 500 → thông báo lỗi chung, không lộ chi tiết, KHÔNG "Đã hoàn thành", tiến độ giữ 1/3', panel?.text.includes('Máy chủ đang gặp sự cố') && !/SQLSTATE|PDOException/.test(panel.text) && !panel.text.includes('Đã hoàn thành') && readerProgress?.text.includes('1/3'), JSON.stringify({ panel, readerProgress }))
  await check('6b. Sau lỗi: nút xác nhận vẫn bấm được (thử lại)', panel?.buttons.some((b) => b.text.includes('Đánh dấu đã hoàn thành') && !b.disabled))
  await control({ completion: 'normal', completionQueue: ['unreachable'] })
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Không thể kết nối')`)
  panel = await completionPanel()
  await check('6c. Lỗi mạng → "Không thể kết nối tới máy chủ", không đánh dấu hoàn thành', panel?.text.includes('Không thể kết nối tới máy chủ') && !panel.text.includes('Đã hoàn thành'), JSON.stringify(panel))
  await check('6d. Lỗi không tạo bản ghi ở server', (await storedCompletions()).length === 1)
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Đã hoàn thành')`)
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('6e. Thử lại thành công → lỗi biến mất, 2/3 – 66%', panel?.text.includes('Đã hoàn thành') && !panel.text.includes('Chưa ghi nhận được') && readerProgress?.text.includes('2/3') && readerProgress.now === 66, JSON.stringify({ panel, readerProgress }))

  // 7. Học liệu ngừng sử dụng SAU khi đăng ký (C1): hoàn thành → vào cả tử và mẫu
  await go('/courses/8/materials/804')
  await waitFor(has('Nội dung P4.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Đã hoàn thành')`)
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('7. Ngừng sử dụng sau đăng ký → hoàn thành được, tính vào tiến độ: 3/4 – 75%', panel?.text.includes('Đã hoàn thành') && !panel.text.includes('Không tính vào tiến độ') && readerProgress?.text.includes('3/4') && readerProgress.now === 75, JSON.stringify({ panel, readerProgress }))

  // 8. Ngoài mốc: vẫn hiện đã hoàn thành nhưng không tính, tiến độ không đổi
  await go('/courses/8/materials/805')
  await waitFor(has('Nội dung P5.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Đã hoàn thành')`)
  panel = await completionPanel()
  readerProgress = await progressIn(`document.querySelector('main [data-testid="material-completion"]')`)
  await check('8. Ngoài mốc → "Đã hoàn thành" + "Không tính vào tiến độ"; tiến độ giữ 3/4 – 75%', panel?.text.includes('Đã hoàn thành') && panel.text.includes('Không tính vào tiến độ') && readerProgress?.text.includes('3/4') && readerProgress.now === 75, JSON.stringify({ panel, readerProgress }))

  // 9. Video: không có nút xác nhận
  t0 = Date.now()
  await go('/courses/8/materials/803')
  await waitFor(has('P3 – Video bài giảng'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"]'))`)
  panel = await completionPanel()
  await check('9. Video → không có nút xác nhận, có ghi chú hoàn thành theo thời gian xem; không gửi POST', panel?.buttons.length === 0 && panel.text.includes('Học liệu video được ghi nhận hoàn thành theo thời gian xem') && (await calls(t0, isCompletionPost)).length === 0, JSON.stringify(panel))

  // 10. Sau khi tải lại: danh sách, chi tiết, thẻ khóa học, Tổng quan đều cùng số liệu backend
  await go('/courses/8?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 5`)
  items = await listItems()
  const done = items.filter((i) => i.text.includes('Đã hoàn thành')).map((i) => i.title)
  await check('10a. Danh sách sau tải lại: P1, P2, P4, P5 "Đã hoàn thành"; P3 (video) chưa', done.join() === 'P1 – Giới thiệu,P2 – Bài học chính,P4 – Bản cũ (đã ngừng sử dụng),P5 – Bổ sung sau khi đăng ký', JSON.stringify(done))
  await check('10b. Chỉ P5 (ngoài mốc) còn "Không tính vào tiến độ"', items.filter((i) => i.text.includes('Không tính vào tiến độ')).map((i) => i.title).join() === 'P5 – Bổ sung sau khi đăng ký')
  await go('/courses/8')
  await waitFor(has('Thông tin đăng ký của bạn'))
  const detailAfter = await progressIn(`document.querySelector('main')`)
  await go('/my-courses')
  await waitFor(`Boolean(${cardOf('Khóa học mẫu 08')})`)
  p8 = await progressIn(cardOf('Khóa học mẫu 08'))
  await go('/dashboard')
  await waitFor(`Boolean(${cardOf('Khóa học mẫu 08')})`)
  const dash = await progressIn(cardOf('Khóa học mẫu 08'))
  await check('10c. Chi tiết, Khóa học của tôi, Tổng quan cùng hiển thị 3/4 – 75%', [detailAfter, p8, dash].every((x) => x?.text.includes('3/4 học liệu') && x.now === 75), JSON.stringify([detailAfter, p8, dash]))

  // 11. 409 enrollment_completed: thông báo backend, không đánh dấu giả, ẩn nút
  await go('/courses/2/materials/201')
  await waitFor(has('Dòng thứ nhất'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  await control({ completion: { status: 409, body: { message: 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', code: 'enrollment_completed' } } })
  await clickConfirm()
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Chưa ghi nhận được hoàn thành')`)
  await control({ completion: 'normal' })
  panel = await completionPanel()
  await check('11a. 409 enrollment_completed → hiển thị message backend, không "Đã hoàn thành", ẩn nút', panel?.text.includes('Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.') && !panel.text.includes('Đã hoàn thành') && panel.buttons.length === 0, JSON.stringify(panel))
  await go('/courses/7/materials/701')
  await waitFor(has('Nội dung ôn tập của khóa đã hoàn thành.'))
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Bạn đã hoàn thành khóa học')`)
  panel = await completionPanel()
  await check('11b. Enrollment đã hoàn thành (khóa 7) → không có nút xác nhận', panel?.buttons.length === 0, JSON.stringify(panel))

  // 12. Giao diện hẹp
  await go('/courses/8/materials/802')
  await waitFor(has('Nội dung P2.'))
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 900, deviceScaleFactor: 1, mobile: true })
  await sleep(400)
  const { result: shot } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', 's6-reader-390.png'), Buffer.from(shot.data, 'base64'))
  await check('12. Trình đọc + khối hoàn thành 390px không tràn ngang', (await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')) === 0)
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })

  // 13. Request ghi: chỉ POST /completion do người dùng bấm
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method)).map((w) => `${w.method} ${w.path}`)
  await check('13. Request ghi chỉ là POST /completion (7 lần bấm có gửi)', writes.length === 7 && writes.every((w) => /^POST \/api\/student\/courses\/\d+\/materials\/\d+\/completion$/.test(w)), JSON.stringify(writes))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|422|429|500|504)|CORS|Access-Control/.test(e.text))
  await check('14. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s6-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
