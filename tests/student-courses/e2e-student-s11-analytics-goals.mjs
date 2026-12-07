// Kiểm thử E2E S11 (ANALYTICS-GOALS-A) – trang "Thống kê & Mục tiêu" (/analytics): số liệu tổng quan, biểu đồ điểm và
// thời gian học (tooltip, bảng cho trình đọc màn hình), tiến độ theo khóa học, CRUD mục tiêu (kiểm tra phía giao diện,
// lỗi 422 từ máy chủ, hoàn thành/mở lại/sửa/xóa), trạng thái tải/rỗng/lỗi/thử lại, phân quyền, responsive, console.
// CDP, Chrome headless, không cần package ngoài. Số liệu là dữ liệu GIẢ LẬP của mock-student-api.mjs.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s11-analytics-goals.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s11 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9388
const profile = join(outDir, 'profile-s11')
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
const mockGoals = async () => (await (await fetch(`${API}/__goals`)).json())
const STATS = `document.querySelector('[data-testid="analytics"]')`
const GOALS = `document.querySelector('[data-testid="learning-goals"]')`
const DIALOG = `document.querySelector('[role="dialog"]')`
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname, stats: (${STATS}?.innerText ?? '').replace(/\\s+/g, ' ').slice(0, 400), goals: (${GOALS}?.innerText ?? '').replace(/\\s+/g, ' ').slice(0, 400), dialog: (${DIALOG}?.innerText ?? '').replace(/\\s+/g, ' ').slice(0, 300) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isAnalytics = (l) => l.method === 'GET' && l.path === '/api/student/analytics'
const isGoalList = (l) => l.method === 'GET' && l.path === '/api/student/learning-goals'
const isGoalWrite = (l) => ['POST', 'PATCH', 'DELETE'].includes(l.method) && l.path.startsWith('/api/student/learning-goals')
const statsReady = `${STATS}?.querySelector('[data-testid="analytics-tiles"]') !== null`
const goalsReady = `${GOALS}?.querySelectorAll('ul > li[data-goal-id]').length > 0`
const tile = (key) => js(`${STATS}.querySelector('[data-tile="${key}"] [data-tile-value]')?.innerText.trim()`)
const goalItems = () => js(`[...${GOALS}.querySelectorAll('li[data-goal-id]')].map((li) => ({ id: Number(li.dataset.goalId), status: li.dataset.goalStatus, text: li.textContent.replace(/\\s+/g, ' ') }))`)
const clickIn = (sel, label) => js(`(() => { const el = [...${sel}.querySelectorAll('button, a')].find((e) => e.innerText.trim().split('\\n').pop().trim() === ${JSON.stringify(label)} && !e.disabled); if (!el) return false; el.click(); return true })()`)
const clickInGoal = (id, label) => clickIn(`${GOALS}.querySelector('li[data-goal-id="${id}"]')`, label)
// Gán giá trị cho input (v-model) theo nhãn trong hộp thoại
const fill = (label, value) => js(`(() => { const lab = [...${DIALOG}.querySelectorAll('label')].find((l) => l.innerText.replace('*', '').trim() === ${JSON.stringify(label)}); const input = document.getElementById(lab.htmlFor); const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; setter.call(input, ${JSON.stringify(value)}); input.dispatchEvent(new Event('input', { bubbles: true })); return input.value })()`)
const dialogText = () => js(`${DIALOG}?.innerText ?? ''`)
const hover = async (selector, index) => {
  const box = await js(`(() => { ${selector}[${index}].scrollIntoView({ block: 'center' }); const r = ${selector}[${index}].getBoundingClientRect(); return { x: r.x + r.width / 2, y: r.y + r.height / 2 } })()`)
  await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: box.x, y: box.y })
  await sleep(200)
}
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(500)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s11-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
const vnDate = (offset = 0) => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Ho_Chi_Minh', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date(Date.now() + offset * 86400000))
const vnText = (d) => d.split('-').reverse().join('/')
let tStart

try {
  await resetMock()
  tStart = Date.now()
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('student')

  // ---- 1. Đang tải ----
  await control({ analyticsDelayMs: 1500, goalsDelayMs: 1500 })
  let t0 = Date.now()
  await go('/analytics')
  await check('1. Đang tải: skeleton aria-busy cho thống kê và mục tiêu', (await js(`${STATS}?.querySelector('[aria-busy="true"]') !== null`)) && (await js(`${GOALS}?.querySelector('[aria-busy="true"]') !== null`)))
  await waitFor(statsReady); await waitFor(goalsReady)
  await control({ analyticsDelayMs: 0, goalsDelayMs: 0 })
  await check('2. Gọi analytics và learning-goals đúng 1 lần mỗi API', (await calls(t0, isAnalytics)).length === 1 && (await calls(t0, isGoalList)).length === 1)

  // ---- 3. Ô số liệu ----
  const tiles = { courses: await tile('courses'), materials: await tile('materials'), score: await tile('score'), time: await tile('time'), certificates: await tile('certificates') }
  await check('3a. Ô số liệu: 3 khóa, 7/10 học liệu, điểm TB 64,38, 2 giờ 40 phút, 1 chứng chỉ', tiles.courses === '3' && tiles.materials === '7/10' && tiles.score === '64,38' && tiles.time === '2 giờ 40 phút' && tiles.certificates === '1', JSON.stringify(tiles))
  const statsText = await js(`${STATS}.innerText`)
  await check('3b. Chú thích: 1 hoàn thành · 2 đang học; cao nhất 90 · 5 lượt; Quiz 25 phút · Video 2 giờ 15 phút', statsText.includes('1 hoàn thành · 2 đang học') && statsText.includes('Cao nhất 90 · 5 lượt làm') && statsText.includes('Quiz 25 phút · Video 2 giờ 15 phút'))

  // ---- 4. Biểu đồ điểm ----
  const SCORE = `document.querySelector('[data-testid="score-trend-chart"]')`
  await check('4a. Biểu đồ điểm: 5 điểm, 1 điểm rỗng (ôn tập), chú giải Chính thức/Ôn tập, nhãn trực tiếp điểm cuối', (await js(`${SCORE}.querySelectorAll('svg[role="img"] circle').length`)) === 5 && (await js(`${SCORE}.querySelectorAll('circle.fill-surface-container-lowest').length`)) === 2 && (await js(`${SCORE}.innerText`)).includes('Ôn tập') && (await js(`[...${SCORE}.querySelectorAll('svg[role="img"] text')].some((t) => t.textContent.trim() === '100')`)))
  await hover(`${SCORE}.querySelectorAll('rect[tabindex="0"]')`, 2)
  const scoreTip = await js(`${SCORE}.querySelector('[role="status"]')?.innerText ?? ''`)
  await check('4b. Rê chuột điểm thứ 3 → tooltip 72,5 điểm, tên quiz, khóa học, loại', scoreTip.includes('72,5 điểm') && scoreTip.includes('Quiz chương 1') && scoreTip.includes('Chính thức'), scoreTip.replace(/\s+/g, ' '))
  await check('4c. Bảng dữ liệu cho trình đọc màn hình: 5 dòng', (await js(`${SCORE}.querySelectorAll('.sr-only table tbody tr').length`)) === 5)
  await check('4d. Trục y có mốc 0/25/50/75/100', JSON.stringify(await js(`[...${SCORE}.querySelectorAll('svg text[text-anchor="end"]')].map((t) => t.textContent.trim())`)) === JSON.stringify(['0', '25', '50', '75', '100']))

  // ---- 5. Biểu đồ thời gian học ----
  const ACT = `document.querySelector('[data-testid="study-activity-chart"]')`
  const actText = await js(`${ACT}.innerText`)
  await check('5a. Tổng 7 ngày: 2 giờ 35 phút; nhãn ngày hôm nay', actText.includes('Tổng 7 ngày: 2 giờ 35 phút') && (await js(`${ACT}.querySelector('svg').textContent`)).includes(vnText(vnDate(0)).slice(0, 5)))
  await check('5b. 4 cột có dữ liệu (ngày 0 phút không vẽ cột)', (await js(`[...${ACT}.querySelectorAll('path.fill-secondary')].filter((p) => getComputedStyle(p).display !== 'none').length`)) === 4)
  await hover(`${ACT}.querySelectorAll('rect[tabindex="0"]')`, 6)
  const actTip = await js(`${ACT}.querySelector('[role="status"]')?.innerText ?? ''`)
  await check('5c. Rê chuột cột hôm nay → 1 giờ 10 phút, 1 bài quiz, 2 học liệu', actTip.includes('1 giờ 10 phút') && actTip.includes('1 bài quiz · 2 học liệu hoàn thành'), actTip.replace(/\s+/g, ' '))
  await check('5d. Bảng dữ liệu 7 ngày cho trình đọc màn hình', (await js(`${ACT}.querySelectorAll('.sr-only table tbody tr').length`)) === 7)

  // ---- 6. Tiến độ theo khóa học ----
  const progress = await js(`[...document.querySelectorAll('[data-testid="course-progress-list"] > li')].map((li) => ({ id: Number(li.dataset.courseId), text: li.textContent.replace(/\\s+/g, ' '), href: new URL(li.querySelector('a').href).pathname }))`)
  await check('6a. 3 khóa học, liên kết tới trang khóa học', progress.length === 3 && progress[0].href === '/courses/2', JSON.stringify(progress.map((p) => p.href)))
  await check('6b. Khóa 2: 50%, Học liệu 2/4, điểm cao nhất 90 · 4 lượt; khóa 5: Đã hoàn thành 100%; khóa 7: 0%, điểm —', progress[0].text.includes('50%') && progress[0].text.includes('Học liệu 2/4') && progress[0].text.includes('90 · 4 lượt làm') && progress[1].text.includes('Đã hoàn thành') && progress[1].text.includes('100%') && progress[2].text.includes('0%') && progress[2].text.includes('—'))

  // ---- 7. Danh sách mục tiêu ----
  let list = await goalItems()
  await check('7a. Chỉ mục tiêu của mình; đang thực hiện trước (hạn gần trước), rồi đã xong', JSON.stringify(list.map((g) => g.id)) === JSON.stringify([7002, 7003, 7004]) && !(await js(`${GOALS}.innerText`)).includes('Mục tiêu của người khác'), JSON.stringify(list.map((g) => g.id)))
  await check('7b. Quá hạn: chip "Quá hạn" + "Quá hạn 2 ngày"; còn hạn: "Còn 10 ngày"; đã xong: "Đã hoàn thành", không có hạn', list[0].text.includes('Quá hạn 2 ngày') && list[1].text.includes('Còn 10 ngày') && list[2].text.includes('Đã hoàn thành') && !/Còn \d+ ngày|Quá hạn/.test(list[2].text))
  await check('7c. Chip "2 đang thực hiện"', (await js(`${GOALS}.textContent`)).includes('2 đang thực hiện'))

  // ---- 8. Thêm mục tiêu ----
  await clickIn(GOALS, 'Thêm mục tiêu')
  await waitFor(`${DIALOG} !== null`)
  const defaults = await js(`[...${DIALOG}.querySelectorAll('input[type="date"]')].map((i) => i.value)`)
  await check('8a. Hộp thoại mở, ngày mặc định hôm nay → +30 ngày', (await dialogText()).includes('Thêm mục tiêu học tập') && defaults[0] === vnDate(0) && defaults[1] === vnDate(30), JSON.stringify(defaults))
  t0 = Date.now()
  await fill('Nội dung mục tiêu', 'ab')
  await fill('Ngày kết thúc', vnDate(-1))
  await clickIn(DIALOG, 'Tạo mục tiêu')
  await sleep(300)
  let dtext = await dialogText()
  await check('8b. Kiểm tra phía giao diện: nội dung quá ngắn, ngày kết thúc trước ngày bắt đầu → báo lỗi, không gửi request', dtext.includes('Nội dung mục tiêu cần ít nhất 3 ký tự.') && dtext.includes('Ngày kết thúc phải từ ngày bắt đầu trở đi.') && (await calls(t0, isGoalWrite)).length === 0)
  await control({ goalWriteQueue: [{ status: 422, body: { message: 'Mục tiêu kéo dài tối đa 730 ngày.', errors: { end_date: ['Mục tiêu kéo dài tối đa 730 ngày.'] } } }] })
  await fill('Nội dung mục tiêu', '  Ôn tập SQL mỗi tuần  ')
  await fill('Ngày kết thúc', vnDate(14))
  await clickIn(DIALOG, 'Tạo mục tiêu')
  await waitFor(`(${DIALOG}?.innerText ?? '').includes('730 ngày')`)
  await check('8c. Lỗi 422 của máy chủ hiển thị dưới trường "Ngày kết thúc", hộp thoại vẫn mở', (await dialogText()).includes('Mục tiêu kéo dài tối đa 730 ngày.'))
  t0 = Date.now()
  await clickIn(DIALOG, 'Tạo mục tiêu')
  await waitFor(`${DIALOG} === null`)
  await waitFor(`[...${GOALS}.querySelectorAll('li[data-goal-id]')].some((li) => li.innerText.includes('Ôn tập SQL mỗi tuần'))`)
  const posts = await calls(t0, (l) => l.method === 'POST' && l.path === '/api/student/learning-goals')
  await check('8d. Tạo thành công: đúng 1 POST, nội dung đã cắt khoảng trắng, đúng ngày, có XSRF', posts.length === 1 && JSON.stringify(JSON.parse(posts[0].body)) === JSON.stringify({ goal: 'Ôn tập SQL mỗi tuần', start_date: vnDate(0), end_date: vnDate(14) }) && posts[0].xsrf, posts[0]?.body)
  await sleep(300)
  await check('8e. Sau khi tạo: tải lại thống kê nền (không hiện skeleton), chip "3 đang thực hiện"', (await calls(t0, isAnalytics)).length >= 1 && (await js(`${STATS}.querySelector('[aria-busy="true"]') === null`)) && (await js(`${GOALS}.textContent`)).includes('3 đang thực hiện'))

  // ---- 9. Hoàn thành / mở lại / sửa / hủy ----
  t0 = Date.now()
  await clickInGoal(7003, 'Hoàn thành')
  await waitFor(`${GOALS}.querySelector('li[data-goal-id="7003"]')?.dataset.goalStatus === 'done'`)
  const patches = await calls(t0, (l) => l.method === 'PATCH')
  await check('9a. "Hoàn thành" → PATCH /learning-goals/7003 { status: done }', patches.length === 1 && patches[0].path === '/api/student/learning-goals/7003' && patches[0].body === JSON.stringify({ status: 'done' }))
  await clickInGoal(7003, 'Mở lại')
  await waitFor(`${GOALS}.querySelector('li[data-goal-id="7003"]')?.dataset.goalStatus === 'in_progress'`)
  await check('9b. "Mở lại" → trở về đang thực hiện', (await mockGoals()).find((g) => g.id === 7003).status === 'in_progress')
  await clickInGoal(7002, 'Sửa')
  await waitFor(`${DIALOG} !== null`)
  await check('9c. Sửa: hộp thoại điền sẵn nội dung hiện tại', (await js(`${DIALOG}.querySelector('input:not([type="date"])').value`)) === 'Hoàn thành khóa Cơ sở dữ liệu')
  await fill('Ngày kết thúc', vnDate(5))
  t0 = Date.now()
  await clickIn(DIALOG, 'Lưu thay đổi')
  await waitFor(`${DIALOG} === null`)
  await waitFor(`(${GOALS}.querySelector('li[data-goal-id="7002"]')?.innerText ?? '').includes('Còn 5 ngày')`)
  const edit = (await calls(t0, (l) => l.method === 'PATCH'))[0]
  await check('9d. Lưu → PATCH đủ trường, mục tiêu hết quá hạn ("Còn 5 ngày")', edit?.path === '/api/student/learning-goals/7002' && JSON.parse(edit.body).end_date === vnDate(5) && !(await goalItems()).find((g) => g.id === 7002).text.includes('Quá hạn'))
  await clickInGoal(7003, 'Hủy')
  await waitFor(`${GOALS}.querySelector('li[data-goal-id="7003"]')?.dataset.goalStatus === 'cancelled'`)
  await check('9e. "Hủy" → trạng thái Đã hủy, nội dung gạch ngang', (await goalItems()).find((g) => g.id === 7003).text.includes('Đã hủy') && (await js(`${GOALS}.querySelector('li[data-goal-id="7003"] .line-through') !== null`)))

  // ---- 10. Xóa ----
  await clickInGoal(7004, 'Xóa')
  await waitFor(`${DIALOG} !== null`)
  await check('10a. Xác nhận xóa hiển thị nội dung mục tiêu', (await dialogText()).includes('Đọc xong tài liệu chương 1'))
  await clickIn(DIALOG, 'Giữ lại')
  await waitFor(`${DIALOG} === null`)
  await check('10b. "Giữ lại" → không gửi DELETE, mục tiêu còn', (await mockGoals()).some((g) => g.id === 7004) && (await goalItems()).some((g) => g.id === 7004))
  await clickInGoal(7004, 'Xóa')
  await waitFor(`${DIALOG} !== null`)
  t0 = Date.now()
  await clickIn(DIALOG, 'Xóa mục tiêu')
  await waitFor(`${GOALS}.querySelector('li[data-goal-id="7004"]') === null`)
  const deletes = await calls(t0, (l) => l.method === 'DELETE')
  await check('10c. Xóa → đúng 1 DELETE /learning-goals/7004, mục tiêu biến mất', deletes.length === 1 && deletes[0].path === '/api/student/learning-goals/7004' && !(await mockGoals()).some((g) => g.id === 7004))
  await control({ goalWriteQueue: [{ status: 404, body: { message: 'Không tìm thấy mục tiêu học tập.' } }] })
  await clickInGoal(7003, 'Mở lại')
  await waitFor(`(${GOALS}.innerText).includes('Không thực hiện được thao tác')`)
  await check('10d. Lỗi 404 khi thao tác → thông báo "Mục tiêu không còn tồn tại."', (await js(`${GOALS}.innerText`)).includes('Mục tiêu không còn tồn tại.'))

  // ---- 11. Văn bản thuần ----
  await control({ goalWriteQueue: [] })
  await clickIn(GOALS, 'Thêm mục tiêu')
  await waitFor(`${DIALOG} !== null`)
  await fill('Nội dung mục tiêu', '<img src=x onerror="window.__xss=1"><b>Mục tiêu</b>')
  await clickIn(DIALOG, 'Tạo mục tiêu')
  await waitFor(`${DIALOG} === null`)
  await waitFor(`${GOALS}.innerText.includes('<b>Mục tiêu</b>')`)
  await check('11. Nội dung chứa HTML hiển thị dạng chữ, không tạo phần tử, không chạy script', (await js(`${GOALS}.querySelectorAll('img, b').length`)) === 0 && (await js('window.__xss')) === undefined)

  // ---- 12. Rỗng ----
  await control({ analytics: 'empty', goalsList: { status: 200, body: { data: [] } } })
  await go('/analytics')
  await waitFor(statsReady)
  await waitFor(`(${GOALS}?.innerText ?? '').includes('Chưa có mục tiêu học tập')`)
  const emptyText = await js(`document.querySelector('main').innerText`)
  await check('12. Sinh viên mới: điểm "—", "Chưa có bài quiz nào", "Bạn chưa đăng ký khóa học nào" + Khám phá khóa học, "Chưa có mục tiêu học tập"', (await tile('score')) === '—' && emptyText.includes('Chưa có bài quiz nào') && emptyText.includes('Bạn chưa đăng ký khóa học nào') && emptyText.includes('Khám phá khóa học') && emptyText.includes('Chưa có mục tiêu học tập') && emptyText.includes('Tổng 7 ngày: 0 phút'))

  // ---- 13. Lỗi + Thử lại, hai khối độc lập ----
  const errorModes = [
    ['lỗi mạng', 'network', 'Không thể kết nối tới máy chủ', /x^/],
    ['500', { status: 500, body: { message: 'SQLSTATE[HY000] secret', exception: 'PDOException', file: 'C:\\laravel\\x.php' } }, 'Máy chủ đang gặp sự cố', /SQLSTATE|PDOException|laravel/],
    ['sai cấu trúc', 'invalid', 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
    ['điểm ngoài 0–100', { status: 200, body: { data: { ...{ courses: { enrolled: 0, in_progress: 0, completed: 0 }, materials: { completed: 0, total: 0 }, quizzes: { attempts: 0, official_attempts: 0, practice_attempts: 0, average_score: 120, best_score: null }, certificates: { issued: 0 }, study_time: { quiz_seconds: 0, video_seconds: 0, total_seconds: 0 }, score_history: [], activity: [], course_progress: [], goals: { in_progress: 0, done: 0, cancelled: 0, overdue: 0 } } } } }, 'Máy chủ trả về dữ liệu không đúng định dạng', /x^/],
  ]
  await control({ goalsList: 'normal' })
  for (const [label, mode, expected, forbidden] of errorModes) {
    await control({ analytics: mode })
    await go('/analytics')
    await waitFor(`(${STATS}?.innerText ?? '').includes('Không tải được thống kê')`)
    await waitFor(goalsReady)
    const text = await js(`${STATS}.innerText`)
    await check(`13a. ${label} → "${expected}" + Thử lại; mục tiêu vẫn hiển thị`, text.includes(expected) && text.includes('Thử lại') && !forbidden.test(await js('document.body.innerText')) && (await js(goalsReady)))
  }
  await control({ analytics: 'normal', analyticsDelayMs: 1200 })
  t0 = Date.now()
  await clickIn(STATS, 'Thử lại')
  await sleep(150)
  const again = await clickIn(STATS, 'Thử lại')
  await waitFor(statsReady, 5000)
  await check('13b. Thử lại → thành công, đúng 1 request, không gửi chồng', !again && (await calls(t0, isAnalytics)).length === 1)
  await control({ analyticsDelayMs: 0, goalsList: 'network' })
  await go('/analytics')
  await waitFor(`(${GOALS}?.innerText ?? '').includes('Không tải được mục tiêu học tập')`)
  await check('13c. Mục tiêu lỗi mạng → thông báo + Thử lại; thống kê vẫn hiển thị', (await js(`${GOALS}.innerText`)).includes('Thử lại') && (await js(statsReady)))
  await control({ goalsList: 'normal' })
  await clickIn(GOALS, 'Thử lại')
  await check('13d. Thử lại mục tiêu → hiển thị danh sách', await waitFor(goalsReady))

  // ---- 14. Phân quyền, lưu trữ, responsive, console ----
  await control({ analytics: { status: 401, body: { message: 'Unauthenticated.' } } })
  await go('/analytics')
  await waitFor(`location.pathname === '/login'`)
  await check('14a. 401 → cơ chế hết phiên sẵn có (về đăng nhập)', (await js('location.search')).includes('session_expired'))
  await control({ analytics: 'normal' })
  await setRole('admin')
  t0 = Date.now()
  await go('/analytics')
  await waitFor(`location.pathname === '/403'`)
  await check('14b. Admin vào /analytics → 403, không gọi API thống kê/mục tiêu', (await js('location.pathname')) === '/403' && (await calls(t0, (l) => isAnalytics(l) || isGoalList(l))).length === 0)
  await setRole('student')
  await go('/analytics')
  await waitFor(statsReady); await waitFor(goalsReady)
  await check('14c. Không lưu thống kê/mục tiêu vào localStorage/sessionStorage', await js(`!JSON.stringify({ ...localStorage, ...sessionStorage }).includes('Ôn tập SQL') && !JSON.stringify({ ...localStorage, ...sessionStorage }).includes('64.38')`))
  await check('14d. 390px không tràn ngang', (await overflowAt('analytics', 390)) === 0)
  await check('14e. 1366px không tràn ngang', (await overflowAt('analytics', 1366)) === 0)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|422|500)/.test(e.text))
  await check('14f. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method) && l.path.startsWith('/api/') && !l.path.startsWith('/api/auth/') && !isGoalWrite(l))
  await check('14g. Không có request ghi dữ liệu nào ngoài API mục tiêu', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s11-analytics-goals-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
