// Kiểm thử E2E S7 (P0.3-3C) – chứng chỉ của sinh viên: danh sách, chi tiết, in, liên kết từ khóa học đã hoàn thành,
// chứng chỉ đã thu hồi, của người khác, lỗi API + thử lại, hoàn thành qua quiz / xác nhận học liệu.
// CDP, Chrome headless, không cần package ngoài.
// Backend: mock-student-api.mjs (8003, fixture certificateFixture). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s7-certificate.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s7 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9382
const profile = join(outDir, 'profile-s7')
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
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).textContent.replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const path = () => js('location.pathname')
const text = (selector = 'main') => js(`(document.querySelector(${JSON.stringify(selector)})?.textContent ?? '').replace(/\\s+/g, ' ')`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.textContent ?? '').includes(${JSON.stringify(s)})`
/** Nhãn của nút/liên kết không tính chữ ligature của icon */
const OWN_TEXT = `(e) => { const c = e.cloneNode(true); c.querySelectorAll('.material-symbols-outlined').forEach((i) => i.remove()); return c.textContent.replace(/\\s+/g, ' ').trim() }`
const control$ = (label, scope = 'main') => `[...document.querySelectorAll(${JSON.stringify(`${scope} button, ${scope} a`)})].find((e) => (${OWN_TEXT})(e) === ${JSON.stringify(label)})`
const click = (label, scope) => js(`(() => { const b = ${control$(label, scope)}; if (!b || b.disabled) return false; b.click(); return true })()`)
const exists = (label, scope) => js(`Boolean(${control$(label, scope)})`)
const notice = () => js(`(() => { const n = document.querySelector('main [data-testid="certificate-notice"]'); return n ? { state: n.dataset.state, text: n.textContent.replace(/\\s+/g, ' ').trim(), link: n.querySelector('a') ? new URL(n.querySelector('a').href).pathname : null } : null })()`)
const visibility = (selector) => js(`(() => { const e = document.querySelector(${JSON.stringify(selector)}); return e ? getComputedStyle(e).visibility : null })()`)
const cardOf = (title) => `[...document.querySelectorAll('main ul > li')].find((el) => el.textContent.includes(${JSON.stringify(title)}))`
const dialog = `document.querySelector('[role=dialog]')`
const choose = (key) => js(`(() => { const l = [...document.querySelectorAll('main fieldset label')].find((x) => x.querySelector('input').value === ${JSON.stringify(key)}); l.click(); return true })()`)
const tile = (index) => js(`([...document.querySelectorAll('main ol[aria-label="Danh sách câu hỏi"] button')][${index}].click(), true)`)
const overflow = async (name) => {
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 900, deviceScaleFactor: 1, mobile: true })
  await sleep(500)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s7-${name}-390.png`), Buffer.from(result.data, 'base64'))
  const value = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  await sleep(200)
  return value
}
let tStart

try {
  await resetMock()
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await send('Network.setCookie', { name: 'mock_role', value: 'student', domain: 'localhost', path: '/' })
  tStart = Date.now()

  // 1. Menu + empty state (chưa có chứng chỉ)
  await go('/certificates')
  await waitFor(has('Bạn chưa có chứng chỉ nào'))
  const nav = await js(`[...document.querySelector('nav[aria-label="Điều hướng ứng dụng"]').querySelectorAll('a')].map((a) => ({ path: new URL(a.href).pathname, text: a.textContent.trim(), current: a.getAttribute('aria-current') }))`)
  const iMine = nav.findIndex((l) => l.path === '/my-courses')
  await check('1a. Menu "Chứng chỉ của tôi" (/certificates) ngay sau "Khóa học của tôi", đang active', nav[iMine + 1]?.path === '/certificates' && nav[iMine + 1].text.endsWith('Chứng chỉ của tôi') && nav[iMine + 1].current === 'page', JSON.stringify(nav))
  await check('1b. Empty state rõ ràng + liên kết "Đến khóa học của tôi"', (await text()).includes('Hoàn thành học liệu và đạt điểm quiz bắt buộc') && (await exists('Đến khóa học của tôi')))

  // 2. Lỗi API danh sách → thông báo + Thử lại
  await control({ certificateFixture: true, certificates: { status: 500, body: { message: 'Lỗi máy chủ.' } } })
  await go('/certificates')
  await waitFor(has('Không tải được chứng chỉ của bạn'))
  await check('2a. Lỗi 500 → "Không tải được chứng chỉ của bạn" + nút Thử lại, không có thẻ', (await exists('Thử lại')) && !(await js(`Boolean(document.querySelector('[data-testid="certificate-card"]'))`)))
  await control({ certificates: 'normal' })
  await click('Thử lại')
  await waitFor(`document.querySelectorAll('[data-testid="certificate-card"]').length > 0`)

  // 3. Danh sách: chỉ chứng chỉ đang hiệu lực của chính mình
  const cards = await js(`[...document.querySelectorAll('[data-testid="certificate-card"]')].map((a) => ({ href: new URL(a.href).pathname, text: a.textContent.replace(/\\s+/g, ' ') }))`)
  await check('2b/3a. Sau Thử lại: đúng 1 chứng chỉ (7001) – không có revoked (7002) hay của người khác (7003)', cards.length === 1 && cards[0].href === '/certificates/7001', JSON.stringify(cards))
  await check('3b. Thẻ có tên khóa học (snapshot), mã, ngày cấp, điểm cuối 86,67/100', cards[0]?.text.includes('Khóa học mẫu 10 (tên lúc cấp)') && cards[0].text.includes('EDUAI-2026-AB12CD34') && cards[0].text.includes('Ngày cấp') && cards[0].text.includes('86,67/100'), cards[0]?.text)

  // 4. Chi tiết
  await js(`document.querySelector('[data-testid="certificate-card"]').click()`) // cả thẻ là liên kết
  await waitFor(`Boolean(document.querySelector('[data-testid="certificate-sheet"]'))`)
  const sheet = await text('[data-testid="certificate-sheet"]')
  await check('4a. Chi tiết /certificates/7001: tên sinh viên, tên khóa học, mã, điểm, tỷ lệ học liệu, ngày cấp', (await path()) === '/certificates/7001' && sheet.includes('Sinh viên Thử') && sheet.includes('Khóa học mẫu 10 (tên lúc cấp)') && sheet.includes('EDUAI-2026-AB12CD34') && sheet.includes('86,67/100') && sheet.includes('100%') && sheet.includes('Ngày cấp'), sheet)

  // 5. In: window.print() và bản in chỉ còn chứng chỉ
  await js(`(window.__printCalls = 0, window.print = () => { window.__printCalls++ }, true)`)
  await click('In chứng chỉ')
  await check('5a. Nút "In chứng chỉ" gọi window.print() đúng 1 lần (không tải PDF)', (await js('window.__printCalls')) === 1)
  const downloads = (await apiLog()).filter((l) => l.at >= tStart && /pdf|download/i.test(l.path))
  await check('5b. Không có request tải/tạo PDF', downloads.length === 0, JSON.stringify(downloads))
  await send('Emulation.setEmulatedMedia', { media: 'print' })
  await sleep(200)
  const printView = {
    sidebar: await visibility('nav[aria-label="Điều hướng ứng dụng"]'),
    header: await visibility('header'),
    printButton: await visibility('[data-testid="certificate-print"]'),
    sheet: await visibility('[data-testid="certificate-sheet"]'),
    student: await visibility('[data-testid="certificate-student"]'),
  }
  await send('Emulation.setEmulatedMedia', { media: '' })
  await check('5c. Bản in: ẩn menu, header, nút in; chứng chỉ hiển thị', printView.sidebar === 'hidden' && printView.header === 'hidden' && printView.printButton === 'hidden' && printView.sheet === 'visible' && printView.student === 'visible', JSON.stringify(printView))
  await check('5d. Trang chi tiết 390px không tràn ngang', (await overflow('certificate')) === 0)

  // 6. Rời trang chi tiết → quy tắc in không còn áp dụng cho trang khác
  await go('/my-courses')
  await waitFor(`Boolean(${cardOf('Khóa học mẫu 10')})`)
  await send('Emulation.setEmulatedMedia', { media: 'print' })
  await sleep(200)
  const myCoursesPrint = await visibility('main')
  await send('Emulation.setEmulatedMedia', { media: '' })
  await check('6. Ở trang khác, bản in không bị ẩn nội dung (class in đã gỡ)', myCoursesPrint === 'visible' && !(await js(`document.documentElement.classList.contains('certificate-print-mode')`)), myCoursesPrint)

  // 7. Thẻ khóa học: nhãn chứng chỉ chỉ khi completed + certificate
  const chip = (title) => js(`(() => { const c = ${cardOf(title)}; return c?.querySelector('[data-testid="card-certificate"]')?.textContent.trim() ?? null })()`)
  const chips = { c10: await chip('Khóa học mẫu 10'), c11: await chip('Khóa học mẫu 11'), c14: await chip('Khóa học đủ học liệu, thiếu quiz'), c7: await chip('Khóa học mẫu 07') }
  await check('7. Thẻ: khóa 10 "Đã cấp chứng chỉ", khóa 11 "Chứng chỉ đã thu hồi", khóa 14 (100% nhưng chưa completed) và khóa 7 (completed, không có chứng chỉ) không có nhãn', chips.c10?.endsWith('Đã cấp chứng chỉ') && chips.c11?.endsWith('Chứng chỉ đã thu hồi') && chips.c14 === null && chips.c7 === null, JSON.stringify(chips))

  // 8. Khóa học đã hoàn thành → nút Xem chứng chỉ → trang chứng chỉ
  await go('/courses/10')
  await waitFor(`Boolean(document.querySelector('main [data-testid="certificate-notice"]'))`)
  let n = await notice()
  await check('8a. Chi tiết khóa 10 (completed): "Đã hoàn thành" + thông báo chứng chỉ có nút "Xem chứng chỉ"', n?.state === 'issued' && n.link === '/certificates/7001' && (await text()).includes('Đã hoàn thành'), JSON.stringify(n))
  await click('Xem chứng chỉ')
  await waitFor(`Boolean(document.querySelector('[data-testid="certificate-sheet"]'))`)
  await check('8b. Bấm "Xem chứng chỉ" → /certificates/7001', (await path()) === '/certificates/7001')

  // 9. Chứng chỉ đã thu hồi: không hiển thị như còn hiệu lực
  await go('/courses/11')
  await waitFor(`Boolean(document.querySelector('main [data-testid="certificate-notice"]'))`)
  n = await notice()
  await check('9a. Khóa 11: thông báo đã thu hồi, KHÔNG có nút "Xem chứng chỉ"', n?.state === 'revoked' && n.link === null && !(await exists('Xem chứng chỉ')), JSON.stringify(n))
  await go('/certificates/7002')
  await waitFor(`Boolean(document.querySelector('[data-testid="certificate-revoked"]'))`)
  await check('9b. /certificates/7002: thông báo "Chứng chỉ đã bị thu hồi", không có mẫu chứng chỉ, không có nút in', (await text()).includes('Chứng chỉ đã bị thu hồi') && !(await js(`Boolean(document.querySelector('[data-testid="certificate-sheet"]'))`)) && !(await exists('In chứng chỉ')))

  // 10. Chứng chỉ của người khác → 404 như không tồn tại
  await go('/certificates/7003')
  await waitFor(has('Không tìm thấy chứng chỉ'))
  await check('10. /certificates/7003 (của sinh viên khác) → "Không tìm thấy chứng chỉ", không lộ nội dung', !(await text()).includes('Sinh viên khác') && (await exists('Về danh sách chứng chỉ')))

  // 11. Lỗi chi tiết → Thử lại
  await control({ certificateFailById: { 7001: { status: 500, body: { message: 'Lỗi máy chủ.' } } } })
  await go('/certificates/7001')
  await waitFor(has('Không tải được chứng chỉ'))
  await check('11a. Lỗi 500 chi tiết → thông báo + Thử lại, không hiển thị chứng chỉ', (await exists('Thử lại')) && !(await js(`Boolean(document.querySelector('[data-testid="certificate-sheet"]'))`)))
  await control({ certificateFailById: {} })
  await click('Thử lại')
  await check('11b. Thử lại thành công → hiển thị chứng chỉ', await waitFor(`Boolean(document.querySelector('[data-testid="certificate-sheet"]'))`))

  // 12. Chưa completed: không có chứng chỉ, kể cả khi học liệu 100%
  await go('/courses/14')
  await waitFor(has('Thông tin đăng ký của bạn'))
  await check('12. Khóa 14 (in_progress, học liệu 100%): không có thông báo/nút chứng chỉ, nhãn "Đã đăng ký"', !(await notice()) && !(await exists('Xem chứng chỉ')) && (await text()).includes('Đã đăng ký') && (await text()).includes('1/1 học liệu'))
  await go('/courses/7')
  await waitFor(has('Thông tin đăng ký của bạn'))
  await check('12b. Khóa 7 (completed, không có chứng chỉ): "Đã hoàn thành", không có nút xem chứng chỉ', (await text()).includes('Bạn đã hoàn thành khóa học') && !(await notice()) && !(await exists('Xem chứng chỉ')))

  // 13. Hoàn thành qua quiz bắt buộc: kết quả quiz hiển thị chứng chỉ vừa cấp
  await go('/courses/12/quizzes/60')
  await waitFor(has('Câu 1 / 5'))
  for (const [index, key] of ['A', 'B', 'C', 'D', 'A'].entries()) { await tile(index); await sleep(80); await choose(key); await sleep(80) }
  await click('Nộp bài')
  await waitFor(`Boolean(${dialog})`)
  await click('Xác nhận nộp bài', '[role=dialog]')
  await waitFor(has('Kết quả: Quiz cuối khóa'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="certificate-notice"]'))`)
  n = await notice()
  await check('13a. Kết quả quiz (official, 100 điểm) → thông báo chứng chỉ vừa cấp + nút "Xem chứng chỉ"', n?.state === 'issued' && /^\/certificates\/\d+$/.test(n.link ?? ''), JSON.stringify(n))
  await go('/certificates')
  await waitFor(`document.querySelectorAll('[data-testid="certificate-card"]').length === 2`)
  await check('13b. Danh sách chứng chỉ có thêm chứng chỉ của khóa 12', (await text('[data-testid="certificate-list"]')).includes('Khóa học sắp hoàn thành bằng quiz'))

  // 14. Hoàn thành qua xác nhận học liệu: trình đọc đọc lại trạng thái từ backend
  await go('/courses/13/materials/1301')
  await waitFor(has('Nội dung M1.'))
  await waitFor(`Boolean(document.querySelector('main [data-testid="material-completion"] [data-testid="enrollment-progress"]'))`)
  await check('14a. Trước khi xác nhận: chưa có thông báo chứng chỉ', !(await notice()))
  await js(`(() => { const el = [...document.querySelectorAll('main [data-testid="material-completion"] button')].find((e) => e.textContent.includes('Đánh dấu đã hoàn thành')); el.click(); return true })()`)
  await waitFor(`Boolean(document.querySelector('main [data-testid="certificate-notice"]'))`)
  n = await notice()
  await check('14b. Sau khi xác nhận: enrollment completed theo backend → thông báo chứng chỉ + nút xem, nút xác nhận ẩn', n?.state === 'issued' && !(await exists('Đánh dấu đã hoàn thành')), JSON.stringify(n))

  // 15. Request ghi: chỉ 1 POST nộp bài + 1 POST xác nhận do người dùng bấm
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method)).map((w) => `${w.method} ${w.path}`)
  await check('15. Request ghi chỉ gồm POST nộp quiz 60 và POST xác nhận học liệu 1301', writes.join() === 'POST /api/student/courses/12/quizzes/60/submissions,POST /api/student/courses/13/materials/1301/completion', JSON.stringify(writes))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|422|429|500|504)|CORS|Access-Control/.test(e.text))
  await check('16. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s7-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
