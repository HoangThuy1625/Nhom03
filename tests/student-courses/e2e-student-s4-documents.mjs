// Kiểm thử E2E S4 (phần 1) – trích xuất và xem nội dung tài liệu cá nhân ngay trong /documents/:id.
// CDP, Chrome headless, không cần package ngoài. Có một kịch bản chờ timeout thật 120 giây (~2 phút).
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s4-documents.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s4 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9376
const profile = join(outDir, 'profile-s4')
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
// Request do TRANG phát ra (CDP). Khác với log của mock: khi kết nối keep-alive bị cắt giữa chừng, tầng mạng của
// Chrome có thể tự gửi lại một lần – đó không phải ứng dụng retry, nên kiểm tra "không tự gửi lại" dựa trên số này.
const pageRequests = []
ws.addEventListener('message', ({ data }) => {
  const msg = JSON.parse(data)
  if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); return }
  if (msg.method === 'Network.requestWillBeSent') pageRequests.push({ url: msg.params.request.url, method: msg.params.request.method, at: Date.now() })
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
const main = () => js(`document.querySelector('main')?.innerText ?? ''`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.innerText ?? '').includes(${JSON.stringify(s)})`
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const posts = (id) => (l) => l.method === 'POST' && l.path === `/api/documents/${id}/extract`
const gets = (id) => (l) => l.method === 'GET' && l.path === `/api/documents/${id}`
const contents = (id) => (l) => l.method === 'GET' && l.path === `/api/documents/${id}/content`
const lower = (s) => (s ?? '').toLowerCase()
/** Số POST /extract mà trang (ứng dụng) đã phát ra kể từ `since` */
const appPosts = (id, since) => pageRequests.filter((r) => r.at >= since && r.method === 'POST' && r.url.endsWith(`/api/documents/${id}/extract`)).length
/** Nút trích xuất trong khối "Nội dung văn bản" */
const extractButton = () => js(`(() => { const b = [...document.querySelectorAll('main section button, main button')].find((e) => /Trích xuất nội dung|Thử trích xuất lại|Đang trích xuất/.test(e.innerText)); return b ? { text: b.innerText.trim(), disabled: b.disabled } : null })()`)
const clickExtract = () => js(`(() => { const b = [...document.querySelectorAll('main button')].find((e) => /Trích xuất nội dung|Thử trích xuất lại/.test(e.innerText) && !e.disabled); if (!b) return false; b.click(); return true })()`)
const article = () => js(`(() => { const a = document.querySelector('main article[aria-label="Nội dung tài liệu"]'); return a ? { text: a.textContent, white: getComputedStyle(a).whiteSpace, scripts: a.querySelectorAll('script').length } : null })()`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(400)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s4-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
let tStart

try {
  await resetMock()
  tStart = Date.now()
  // Phân quyền
  await go('/documents/501')
  await check('Khách vào /documents/501 → chuyển về đăng nhập', (await js('location.pathname')) === '/login')
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('admin')
  await go('/documents/501')
  await check('Admin vào /documents/501 → trang 403', (await js('location.pathname')) === '/403')
  await setRole('student')

  // 1–2. Chi tiết, chưa trích xuất
  let t0 = Date.now()
  await go('/documents/501')
  await waitFor(has('Nội dung văn bản'))
  let body = await main()
  await check('1. Xem chi tiết tài liệu (thông tin + khối Nội dung văn bản + Tóm tắt AI giữ nguyên)', body.includes('Giáo trình CSDL chương 1') && lower(body).includes('môn học') && body.includes('Tóm tắt AI'))
  await check('2a. Chưa trích xuất → nhãn trạng thái + nút "Trích xuất nội dung", chưa có văn bản', lower(body).includes('chưa trích xuất') && (await extractButton())?.text.endsWith('Trích xuất nội dung') && (await article()) === null)
  await check('2b. Chưa có nội dung → không gọi API nội dung', (await calls(t0, contents(501))).length === 0)

  // 3, 8, 9. Trích xuất thành công, chống gửi lặp, không cập nhật trước khi có phản hồi
  await control({ extractDelayMs: 1500 })
  t0 = Date.now()
  await js(`(() => { const b = [...document.querySelectorAll('main button')].find((e) => e.innerText.includes('Trích xuất nội dung')); for (let i = 0; i < 5; i++) b.click() })()`)
  await sleep(300)
  for (let i = 0; i < 3; i++) await clickExtract()
  await sleep(300)
  body = await main()
  const busy = await extractButton()
  await check('8a. Đang gửi: nút khóa "Đang trích xuất...", chưa hiện trạng thái/nội dung mới', busy?.text.includes('Đang trích xuất') && busy.disabled && !lower(body).includes('đã trích xuất') && (await article()) === null, JSON.stringify(busy))
  await waitFor(`document.querySelector('main article[aria-label="Nội dung tài liệu"]') !== null`)
  const posts501 = await calls(t0, posts(501))
  await check('8b. Bấm 8 lần → đúng 1 POST /extract, không có body', posts501.length === 1 && !posts501[0].body && posts501[0].xsrf, JSON.stringify(posts501.map((p) => p.body)))
  body = await main()
  await check('3. Thành công → nhãn "Đã trích xuất", nút trích xuất biến mất', lower(body).includes('đã trích xuất') && (await extractButton()) === null)
  const art501 = await article()
  await check('9. Nội dung tải sau khi thành công (đúng 1 GET content), giữ xuống dòng, không chạy HTML', (await calls(t0, contents(501))).length === 1 && art501.white === 'pre-wrap' && art501.text.includes('Chương 1\nKhái niệm cơ sở dữ liệu\n\n    Mô hình quan hệ') && art501.text.includes('<script>alert(1)</script>') && art501.scripts === 0)
  await control({ extractDelayMs: 0 })

  // 10. Nội dung dài + cảnh báo bị cắt
  t0 = Date.now()
  await go('/documents/502')
  await waitFor(`document.querySelector('main article[aria-label="Nội dung tài liệu"]') !== null`)
  body = await main()
  const art502 = await article()
  await check('10. Nội dung dài: pre-wrap, 60 dòng, cảnh báo hiển thị (250.000) và lưu trữ', art502.white === 'pre-wrap' && art502.text.split('\n').filter((l) => l.startsWith('Mục ')).length === 60 && body.includes('chỉ hiển thị') && body.includes('250.000') && body.includes('bị giới hạn khi lưu'))
  await check('Đã trích xuất → không có nút trích xuất, tải nội dung một lần', (await extractButton()) === null && (await calls(t0, contents(502))).length === 1)
  await check('14. Trang tài liệu 390px không tràn ngang', (await overflowAt('document', 390)) === 0)
  await overflowAt('document', 1366)

  // 12. Không hiển thị file_path
  await control({ injectFilePath: true })
  await go('/documents/502')
  await waitFor(`document.querySelector('main article') !== null`)
  await check('12. Response có file_path (giả lập rò rỉ) → giao diện không hiển thị', !/file_path|documents\/2\/secret|secret-502/.test(await js('document.body.innerHTML')))
  await control({ injectFilePath: false })

  // 4. Trích xuất thất bại (422) + không tự gửi lại + đọc lại trạng thái
  t0 = Date.now()
  await go('/documents/507')
  await waitFor(has('Nội dung văn bản'))
  await clickExtract()
  await waitFor(has('Trích xuất chưa thành công'))
  await sleep(500)
  body = await main()
  await check('4a. 422 file_corrupted → thông báo backend dành cho sinh viên', body.includes('Không đọc được nội dung tệp. Tệp có thể bị hỏng hoặc không đúng định dạng.'))
  await check('4b. Sau lỗi: đọc lại trạng thái (GET), không tự gửi lại POST, cho phép thử lại', (await calls(t0, posts(507))).length === 1 && (await calls(t0, gets(507))).length === 2 && lower(body).includes('trích xuất lỗi') && (await extractButton())?.text.endsWith('Thử trích xuất lại'))
  await clickExtract()
  await waitFor(has('Trích xuất chưa thành công'))
  await check('4c. Người dùng chủ động thử lại → gửi đúng 1 POST mới', (await calls(t0, posts(507))).length === 2)

  // Trạng thái lỗi đã lưu
  await go('/documents/503')
  await waitFor(has('Lần trích xuất trước không thành công'))
  await check('Trạng thái failed đã lưu (pdf_encrypted) → thông báo backend + "Thử trích xuất lại"', (await main()).includes('Tệp PDF được bảo vệ bằng mật khẩu') && (await extractButton())?.text.endsWith('Thử trích xuất lại'))
  await go('/documents/509')
  await waitFor(has('Lần trích xuất trước không thành công'))
  body = await main()
  await check('Trạng thái failed do lỗi máy chủ (file_missing) → thông báo chung, không lộ chi tiết', body.includes('Máy chủ đang gặp sự cố') && !body.includes('Không tìm thấy tệp'))

  // Không có văn bản
  t0 = Date.now()
  await go('/documents/504')
  await waitFor(has('Nội dung văn bản'))
  await check('Tệp không có văn bản (empty) → cảnh báo, không có nút, không gọi API nội dung', (await main()).includes('Tệp không chứa văn bản') && (await extractButton()) === null && (await calls(t0, contents(504))).length === 0)

  // 5. Đang xử lý
  t0 = Date.now()
  await go('/documents/505')
  await waitFor(has('Nội dung văn bản'))
  body = await main()
  await check('5a. Đang xử lý → thông báo, không có nút trích xuất', body.includes('đang được trích xuất') && lower(body).includes('đang xử lý') && (await extractButton()) === null)
  await js(`[...document.querySelectorAll('main button')].find((e) => e.innerText.includes('Làm mới trạng thái')).click()`)
  await sleep(800)
  await check('5b. "Làm mới trạng thái" → chỉ GET lại tài liệu, không POST', (await calls(t0, gets(505))).length === 2 && (await calls(t0, posts(505))).length === 0)

  // 11. Lỗi khi trích xuất: 429, 500, mạng, 409, sai cấu trúc
  const errorCases = [
    ['429', { status: 429, body: { message: 'Too Many Attempts.' } }, 'Bạn thao tác quá nhiều lần', /Too Many/],
    ['500 file_missing', { status: 500, body: { message: 'Không tìm thấy tệp của tài liệu trên máy chủ.', code: 'file_missing' } }, 'Máy chủ đang gặp sự cố', /Không tìm thấy tệp/],
    ['500 không mã', { status: 500, body: { message: 'SQLSTATE[HY000] secret stack', exception: 'PDOException' } }, 'Máy chủ đang gặp sự cố', /SQLSTATE|PDOException/],
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ', /x^/],
    ['409 already_extracted', { status: 409, body: { message: 'Tài liệu đã được trích xuất nội dung.', code: 'already_extracted' } }, 'Tài liệu đã được trích xuất nội dung.', /x^/],
    ['sai cấu trúc', 'invalid', 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
  ]
  for (const [label, mode, expected, forbidden] of errorCases) {
    await control({ extract: mode })
    t0 = Date.now()
    await go('/documents/510')
    await waitFor(has('Nội dung văn bản'))
    await clickExtract()
    await waitFor(has('Trích xuất chưa thành công'))
    await sleep(400)
    body = await main()
    const serverPosts = (await calls(t0, posts(510))).length
    await check(`11. Trích xuất ${label} → "${expected}", không báo thành công, ứng dụng gửi đúng 1 POST, còn thử lại được`, body.includes(expected) && !forbidden.test(body) && !lower(body).includes('đã trích xuất') && appPosts(510, t0) === 1 && (await extractButton()) !== null, `POST trang phát ra=${appPosts(510, t0)}, server nhận=${serverPosts}`)
  }
  await control({ extract: { status: 401, body: { message: 'Unauthenticated.' } } })
  await go('/documents/510')
  await waitFor(has('Nội dung văn bản'))
  await clickExtract()
  await waitFor(`location.pathname === '/login'`)
  await check('11. Trích xuất 401 → cơ chế hết phiên sẵn có (về đăng nhập)', (await js('location.pathname')) === '/login' && (await js('location.search')).includes('session_expired'))
  await control({ extract: 'normal' })

  // 11. Lỗi tải nội dung + thử lại
  await control({ documentContent: { status: 500, body: { message: 'SQLSTATE secret' } } })
  await go('/documents/502')
  await waitFor(has('Không tải được nội dung'))
  body = await main()
  await check('11. Nội dung 500 → thông báo chung + Thử lại, không lộ chi tiết', body.includes('Máy chủ đang gặp sự cố') && !body.includes('SQLSTATE'))
  await control({ documentContent: 'normal' })
  await js(`[...document.querySelectorAll('main button')].find((e) => e.innerText.includes('Thử lại')).click()`)
  await waitFor(`document.querySelector('main article[aria-label="Nội dung tài liệu"]') !== null`)
  await check('11. Thử lại tải nội dung → thành công', (await article())?.text.includes('Mục 1:'))
  await control({ documentContent: { status: 409, body: { message: 'Tài liệu chưa có nội dung văn bản. Hãy trích xuất nội dung trước.', code: 'content_not_ready' } } })
  await go('/documents/502')
  await waitFor(has('Không tải được nội dung'))
  await check('11. Nội dung 409 content_not_ready → thông báo backend (sinh viên tự trích xuất được tài liệu của mình)', (await main()).includes('Hãy trích xuất nội dung trước'))
  await control({ documentContent: 'normal' })

  // 11. 404 (tài liệu người khác / không tồn tại)
  await go('/documents/506')
  await waitFor(has('Không tìm thấy tài liệu'))
  await check('11. Tài liệu của sinh viên khác → 404 "Không tìm thấy tài liệu", không lộ nội dung', !(await main()).includes('BÍ MẬT') && (await main()).includes('không thuộc tài khoản của bạn'))
  await go('/documents/99999')
  await waitFor(has('Không tìm thấy tài liệu'))
  await check('11. Tài liệu không tồn tại → 404', (await main()).includes('Không tìm thấy tài liệu'))

  // 6–7. Timeout 120 giây, không tự gửi lại
  await control({ extractHang: true })
  t0 = Date.now()
  await go('/documents/508')
  await waitFor(has('Nội dung văn bản'))
  await clickExtract()
  const tClick = Date.now()
  console.log('   … đang chờ timeout 120 giây')
  await waitFor(has('mất quá nhiều thời gian'), 135_000)
  const elapsed = Date.now() - tClick
  await sleep(1500)
  body = await main()
  await check('6. Timeout ≈120 giây → thông báo "mất quá nhiều thời gian", không báo thành công', body.includes('mất quá nhiều thời gian') && elapsed >= 119_000 && elapsed < 130_000 && !lower(body).includes('đã trích xuất'), `${Math.round(elapsed / 1000)}s`)
  await sleep(5000)
  body = await main()
  await check('7a. Không tự gửi lại sau timeout (trang phát ra 1 POST, server nhận 1 POST)', appPosts(508, t0) === 1 && (await calls(t0, posts(508))).length === 1, `trang=${appPosts(508, t0)}, server=${(await calls(t0, posts(508))).length}`)
  await check('7b. Sau timeout đọc lại trạng thái: server vẫn xử lý → không có nút gửi lại, có "Làm mới trạng thái"', (await calls(t0, gets(508))).length === 2 && lower(body).includes('đang xử lý') && (await extractButton()) === null && body.includes('Làm mới trạng thái'))
  await control({ extractHang: false })

  // Không có request ngoài phạm vi; không có request ghi khác POST /extract
  const all = (await apiLog()).filter((l) => l.at >= tStart)
  const outside = all.filter((l) => !/^\/api\/documents\/\d+(\/extract|\/content)?$|^\/api\/auth\/me$|^\/sanctum\/csrf-cookie$/.test(l.path))
  const writes = all.filter((l) => l.method !== 'GET' && l.method !== 'OPTIONS' && !/^\/api\/documents\/\d+\/extract$/.test(l.path))
  await check('Không có request ngoài phạm vi (chỉ /documents/{id}, /extract, /content, /auth/me)', outside.length === 0 && writes.length === 0, JSON.stringify(outside.concat(writes).map((l) => `${l.method} ${l.path}`)))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|422|429|500)/.test(e.text))
  await check('Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s4-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
