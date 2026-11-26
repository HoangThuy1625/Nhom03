// Kiểm thử E2E cho bản sửa P2-1 (race ở trang chi tiết) và P2-2 (page vượt last_page) của S1.
// Điều hướng trong ứng dụng (không tải lại trang) qua router của app để giữ request đang chạy.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174. Usage: node e2e-student-s1-p2.mjs <outDir>
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9373
const profile = join(outDir, 'profile-p2')
rmSync(profile, { recursive: true, force: true })
mkdirSync(outDir, { recursive: true })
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
})
const send = (method, params = {}) => new Promise((resolve) => { const id = nextId++; pending.set(id, resolve); ws.send(JSON.stringify({ id, method, params })) })
const js = async (expression) => {
  const res = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
  if (res.result?.exceptionDetails) throw new Error(`JS error: ${res.result.exceptionDetails.exception?.description} in ${expression}`)
  return res.result?.result?.value
}
await send('Page.enable'); await send('Runtime.enable')

const results = []
const apiLog = async () => (await (await fetch(`${API}/__log`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 400) })`)))
}
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1200) }
/** Điều hướng trong app (SPA) – không chờ, để request trước vẫn đang chạy */
const push = (path) => js(`(document.querySelector('#app').__vue_app__.config.globalProperties.$router.push(${JSON.stringify(path)}), true)`)
const main = () => js(`document.querySelector('main').innerText`)
const path = () => js('location.pathname + location.search')
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `document.querySelector('main')?.innerText.includes(${JSON.stringify(s)})`
const clickText = (selector, label) => js(`(() => { const el = [...document.querySelectorAll(${JSON.stringify(selector)})].find((e) => e.innerText.trim().includes(${JSON.stringify(label)}) && !e.disabled); if (!el) return false; el.click(); return true })()`)
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isCatalog = (l) => l.method === 'GET' && l.path === '/api/student/courses'
const cards = () => js(`document.querySelectorAll('main ul > li').length`)
const qOf = (search) => new URLSearchParams(search).get('q')

try {
  await resetMock()
  await send('Network.enable')
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await send('Network.setCookie', { name: 'mock_role', value: 'student', domain: 'localhost', path: '/' })

  // ================= P2-1: trang chi tiết =================
  // A. ID 1 chậm (2.5s), ID 2 nhanh → hiển thị ID 2; nút đăng ký gửi cho ID 2
  await control({ detailDelayById: { 1: 2500 } })
  await go('/courses/3')
  await waitFor(has('Khóa học mẫu 03'))
  await push('/courses/1')
  await sleep(300)
  const midA = await main()
  await check('A. Chuyển sang ID 1 (đang tải): không còn hiển thị dữ liệu khóa trước', !midA.includes('Khóa học mẫu 03'), midA.slice(0, 80))
  await push('/courses/2')
  await waitFor(has('Lập trình Web với Laravel'))
  await sleep(2800) // chờ response ID 1 trả về muộn
  let body = await main()
  await check('A. Sau khi cả hai trả về: URL /courses/2 và nội dung là khóa ID 2', (await path()) === '/courses/2' && body.includes('Lập trình Web với Laravel') && !body.includes('Nhập môn Cơ sở dữ liệu'))
  // ID 2 đã đăng ký sẵn → dùng ID 4 (chưa đăng ký) và ID 1 chậm cho kiểm tra nút đăng ký
  await push('/courses/1')
  await sleep(200)
  await push('/courses/4')
  await waitFor(has('Khóa học mẫu 04'))
  await sleep(2800)
  body = await main()
  await check('A. ID 1 chậm rồi ID 4 nhanh → hiển thị khóa 04 sau khi ID 1 trả về muộn', (await path()) === '/courses/4' && body.includes('Khóa học mẫu 04') && !body.includes('Nhập môn Cơ sở dữ liệu'))
  const tEnroll = Date.now()
  await clickText('main button', 'Đăng ký khóa học')
  await waitFor(`document.body.innerText.includes('Xác nhận đăng ký')`)
  await clickText('button', 'Xác nhận đăng ký')
  await waitFor(has('Đăng ký khóa học thành công'))
  const enrollPaths = (await calls(tEnroll, (l) => l.method === 'POST')).map((l) => l.path)
  await check('A. Nút đăng ký gửi đúng POST /courses/4/enroll', enrollPaths.length === 1 && enrollPaths[0] === '/api/student/courses/4/enroll', enrollPaths.join(','))

  // B. ID 2 thất bại nhanh, ID 1 thành công muộn → giữ trạng thái lỗi của ID 2
  await control({ detailDelayById: { 1: 2500 }, detailFailById: { 2: { status: 500, body: { message: 'Server Error' } } } })
  await go('/courses/5')
  await waitFor(has('Khóa học mẫu 05'))
  await push('/courses/1')
  await sleep(200)
  await push('/courses/2')
  await waitFor(has('Không tải được khóa học'))
  await sleep(2800)
  body = await main()
  await check('B. ID 2 lỗi, ID 1 thành công muộn → vẫn là lỗi của ID 2, không hiện khóa 1', (await path()) === '/courses/2' && body.includes('Không tải được khóa học') && !body.includes('Nhập môn Cơ sở dữ liệu'))
  // B2. ID 1 lỗi muộn (404), ID 2 thành công nhanh → catch của request cũ không ghi đè
  await control({ detailDelayById: { 30: 2500 }, detailFailById: {} })
  await push('/courses/30')
  await sleep(200)
  await push('/courses/6')
  await waitFor(has('Khóa học mẫu 06'))
  await sleep(2800)
  body = await main()
  await check('B. ID cũ trả 404 muộn, ID mới thành công → không bị đổi sang "Không tìm thấy"', (await path()) === '/courses/6' && body.includes('Khóa học mẫu 06') && !body.includes('Không tìm thấy khóa học'))

  // C. Unmount khi request đang chạy → rời trang, response muộn không ảnh hưởng
  await control({ detailDelayById: { 1: 2500 } })
  await push('/courses/1')
  await sleep(200)
  await push('/courses')
  await waitFor(`document.querySelectorAll('main ul > li').length === 12`)
  await sleep(2800)
  await check('C. Rời trang chi tiết khi đang tải → danh mục giữ nguyên, URL /courses', (await path()) === '/courses' && (await cards()) === 12 && !(await main()).includes('Giới thiệu khóa học'))
  await control({ detailDelayById: {} })

  // ================= P2-2: page vượt last_page =================
  let t0 = Date.now()
  await go('/courses?page=99')
  await waitFor(`location.search === '?page=2'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  let cat = await calls(t0, isCatalog)
  body = await main()
  await check('?page=99 (last_page=2) → URL ?page=2, hiển thị 3 khóa của trang 2', (await path()) === '/courses?page=2' && (await cards()) === 3 && body.includes('Trang 2 / 2') && !body.includes('Chưa có khóa học nào'), cat.map((c) => c.query).join(' → '))
  await check('?page=99 → đúng 2 request (99 rồi 2), không lặp', cat.length === 2 && cat[0].query.includes('page=99') && cat[1].query.includes('page=2'))
  t0 = Date.now()
  await go('/courses?page=3')
  await waitFor(`location.search === '?page=2'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await check('?page=3 (last_page=2) → URL ?page=2', (await path()) === '/courses?page=2' && (await cards()) === 3, (await calls(t0, isCatalog)).map((c) => c.query).join(' → '))
  t0 = Date.now()
  await go('/courses?page=2')
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await sleep(500)
  await check('?page=2 (last_page=2) → không điều hướng, 1 request', (await path()) === '/courses?page=2' && (await calls(t0, isCatalog)).length === 1)
  t0 = Date.now()
  await go('/courses?q=Nh%E1%BA%ADp&page=1')
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await sleep(500)
  await check('?page=1 (last_page=1) → không điều hướng lặp, 1 request', (await calls(t0, isCatalog)).length === 1 && qOf(await js('location.search')) === 'Nhập', await path())
  t0 = Date.now()
  await go('/courses?q=Nh%E1%BA%ADp&page=5')
  await waitFor(`!location.search.includes('page=')`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 1`)
  await sleep(500)
  const searchNow = await js('location.search')
  await check('Có q, page vượt last_page=1 → giữ q, bỏ page (trang 1), hiển thị kết quả', qOf(searchNow) === 'Nhập' && !searchNow.includes('page=') && (await cards()) === 1 && (await main()).includes('Nhập môn Cơ sở dữ liệu'), `${searchNow}; calls=${(await calls(t0, isCatalog)).length}`)
  await check('Có q → đúng 2 request, input vẫn giữ từ khóa', (await calls(t0, isCatalog)).length === 2 && (await js(`document.querySelector('main input[type=search]').value`)) === 'Nhập')

  // Request cũ (trang 1, chậm) trả về sau khi URL đã được điều chỉnh từ ?page=99 → ?page=2
  await control({ catalogDelayByPage: { 1: 2500 } })
  await go('/courses?page=2')
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await push('/courses')
  await sleep(200)
  await push('/courses?page=99')
  await waitFor(`location.search === '?page=2'`)
  await waitFor(`document.querySelectorAll('main ul > li').length === 3`)
  await sleep(2800)
  body = await main()
  await check('Request trang 1 chậm trả về sau khi URL đã chỉnh về ?page=2 → không ghi đè (vẫn 3 khóa trang 2)', (await path()) === '/courses?page=2' && (await cards()) === 3 && body.includes('Trang 2 / 2'))
  // Rời danh mục khi request ?page=99 đang chạy → không bị điều hướng ngược về danh mục
  await control({ catalogDelayByPage: { 99: 2000 } })
  await push('/courses?page=99')
  await sleep(200)
  await push('/courses/3')
  await waitFor(has('Khóa học mẫu 03'))
  await sleep(2300)
  await check('Rời danh mục khi ?page=99 đang tải → không điều hướng lại (URL /courses/3)', (await path()) === '/courses/3' && (await main()).includes('Khóa học mẫu 03'))
  await control({ catalogDelayByPage: {} })

  // Danh mục thực sự rỗng
  t0 = Date.now()
  await control({ catalog: 'empty' })
  await go('/courses')
  await waitFor(has('Chưa có khóa học nào'))
  await check('Danh mục thực sự rỗng → empty state "Chưa có khóa học nào"', (await main()).includes('Chưa có khóa học nào') && (await calls(t0, isCatalog)).length === 1)
  t0 = Date.now()
  await go('/courses?page=3')
  await waitFor(has('Chưa có khóa học nào'))
  await sleep(500)
  await check('Danh mục rỗng + ?page=3 → về trang 1 rồi empty state, 2 request, không lặp', (await path()) === '/courses' && (await main()).includes('Chưa có khóa học nào') && (await calls(t0, isCatalog)).length === 2, (await calls(t0, isCatalog)).map((c) => c.query).join(' → '))
  await control({ catalog: 'normal' })

  await check('Không có lỗi/exception console', consoleEntries.filter((e) => !/Failed to load resource|status of 500/.test(e.text)).length === 0, JSON.stringify(consoleEntries.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-p2-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
