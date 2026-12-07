// Kiểm thử E2E S12 (ROADMAP-B) – trang "Lộ trình cá nhân hóa" (/roadmap): danh sách lộ trình đã lưu, timeline giai đoạn /
// nhiệm vụ (trạng thái theo tuần, liên kết học liệu/quiz thật, không render HTML), đánh dấu nhiệm vụ, form tạo lộ trình
// (kiểm tra phía giao diện, lỗi 422/502 từ máy chủ, trạng thái đang tạo, hết lượt), xóa lộ trình, rỗng/lỗi/thử lại,
// phân quyền, responsive, console. CDP, Chrome headless, không cần package ngoài.
// Lộ trình là dữ liệu GIẢ LẬP của mock-student-api.mjs – KHÔNG gọi AI thật.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s12-roadmap.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s12 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9389
const profile = join(outDir, 'profile-s12')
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
const mockPlans = async () => (await (await fetch(`${API}/__plans`)).json())
const ROOT = `document.querySelector('[data-testid="roadmap"]')`
const FORM = `document.querySelector('[data-testid="study-plan-form"]')`
const LIST = `document.querySelector('[data-testid="plan-list"]')`
const DIALOG = `document.querySelector('[role="dialog"]')`
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname, root: (${ROOT}?.innerText ?? '').replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const isList = (l) => l.method === 'GET' && l.path === '/api/student/study-plans'
const isDetail = (l) => l.method === 'GET' && /^\/api\/student\/study-plans\/\d+$/.test(l.path)
const isCreate = (l) => l.method === 'POST' && l.path === '/api/student/study-plans'
const isTaskPatch = (l) => l.method === 'PATCH' && l.path.includes('/tasks/')
const isPlanWrite = (l) => ['POST', 'PATCH', 'DELETE'].includes(l.method) && l.path.startsWith('/api/student/study-plans')
const timelineReady = `document.querySelectorAll('[data-stage-id]').length > 0`
const stages = () => js(`[...document.querySelectorAll('li[data-stage-id]')].map((li) => ({ id: li.dataset.stageId, state: li.dataset.stageState, chip: li.querySelector('[data-testid="stage-state"]').textContent.replace(/^\\s*[a-z_]+/, '').trim(), count: li.querySelector('[data-testid="stage-count"]').textContent.trim(), text: li.textContent.replace(/\\s+/g, ' ') }))`)
const task = (id) => js(`(() => { const li = document.querySelector('li[data-task-id="${id}"]'); if (!li) return null; const a = li.querySelector('[data-testid="task-ref"]'); return { done: li.dataset.taskDone === 'true', checked: li.querySelector('[data-testid="task-toggle"]').getAttribute('aria-checked'), href: a ? new URL(a.href).pathname : null, text: li.textContent.replace(/\\s+/g, ' ') } })()`)
const toggle = (id) => js(`document.querySelector('li[data-task-id="${id}"] [data-testid="task-toggle"]').click()`)
const listItems = () => js(`[...${LIST}.querySelectorAll('li[data-plan-id]')].map((li) => ({ id: Number(li.dataset.planId), current: li.querySelector('[aria-current="true"]') !== null, text: li.textContent.replace(/\\s+/g, ' ') }))`)
const setField = (testid, value, kind = 'input') => js(`(() => { const el = ${FORM}.querySelector('[data-testid="${testid}"]'); const proto = el instanceof HTMLSelectElement ? HTMLSelectElement.prototype : el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype; Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, ${JSON.stringify(String(value))}); el.dispatchEvent(new Event('${kind}', { bubbles: true })); return el.value })()`)
const fieldValue = (testid) => js(`${FORM}.querySelector('[data-testid="${testid}"]').value`)
const submit = () => js(`${FORM}.querySelector('[data-testid="plan-submit"]').click()`)
const formText = () => js(`${FORM}.innerText`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(500)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s12-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  return overflow
}
let tStart

try {
  await resetMock()
  tStart = Date.now()
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('student')

  // ---- 1. Đang tải ----
  await control({ studyPlansDelayMs: 1500 })
  let t0 = Date.now()
  await go('/roadmap')
  await check('1a. Đang tải: skeleton aria-busy, form cấu hình đã hiển thị', (await js(`${ROOT}?.querySelector('[aria-busy="true"]') !== null`)) && (await js(`${FORM} !== null`)))
  await waitFor(timelineReady)
  await control({ studyPlansDelayMs: 0 })
  await check('1b. Gọi danh sách 1 lần, chi tiết lộ trình mới nhất 1 lần, my-courses 1 lần', (await calls(t0, isList)).length === 1 && (await calls(t0, isDetail)).map((l) => l.path).join() === '/api/student/study-plans/8002' && (await calls(t0, (l) => l.path === '/api/student/my-courses')).length === 1)

  // ---- 2. Danh sách, hero, hạn mức ----
  let list = await listItems()
  await check('2a. Chỉ lộ trình của mình (8002), đang được chọn', list.length === 1 && list[0].id === 8002 && list[0].current && !(await js(`${ROOT}.innerText`)).includes('Lộ trình của người khác'), JSON.stringify(list))
  await check('2b. Hero: "1/4 nhiệm vụ"; hạn mức "Còn 10/10 lượt tạo trong 24 giờ"', (await js(`document.querySelector('[data-testid="hero-progress"]').textContent`)).includes('1/4 nhiệm vụ') && (await js(`document.querySelector('[data-testid="plan-quota"]').textContent`)).includes('Còn 10/10 lượt tạo trong 24 giờ'))

  // ---- 3. Timeline ----
  let st = await stages()
  await check('3a. 2 giai đoạn; tuần hiện tại 3/4', st.length === 2 && (await js(`document.querySelector('[data-testid="plan-current-week"]').textContent`)).includes('Đang ở tuần 3/4'))
  await check('3b. Giai đoạn 1 (tuần 1–2) đã qua còn nhiệm vụ: "Còn nhiệm vụ chưa xong", 1/2; giai đoạn 2: "Đang diễn ra", 0/2', st[0].state === 'past' && st[0].chip === 'Còn nhiệm vụ chưa xong' && st[0].count === '1/2 nhiệm vụ' && st[0].text.includes('Tuần 1 – Tuần 2') && st[1].state === 'current' && st[1].chip === 'Đang diễn ra' && st[1].count === '0/2 nhiệm vụ', JSON.stringify(st.map((s) => [s.state, s.chip, s.count])))
  const t11 = await task('s1t1'), t21 = await task('s2t1'), t12 = await task('s1t2')
  await check('3c. Nhiệm vụ gắn học liệu → /courses/2/materials/201; gắn quiz → /courses/2/quizzes/50; không gắn → không có liên kết', t11.href === '/courses/2/materials/201' && t21.href === '/courses/2/quizzes/50' && t12.href === null && t11.done && t11.checked === 'true', JSON.stringify([t11.href, t21.href, t12.href]))
  await check('3d. Hiển thị thời lượng nhiệm vụ: 1 giờ 30 phút; loại "Bài tập bổ sung"', t11.text.includes('1 giờ 30 phút') && t12.text.includes('Bài tập bổ sung'))
  await check('3e. Nội dung có thẻ HTML hiển thị dạng chữ, không render', (await js(`document.querySelector('li[data-task-id="s2t2"] img') === null && window.__xss === undefined`)) && (await task('s2t2')).text.includes('<b>middleware</b>'))

  // ---- 4. Cột tổng quan ----
  const summary = await js(`document.querySelector('[data-testid="plan-summary"]').innerText`)
  const basis = await js(`document.querySelector('[data-testid="plan-basis"]').innerText`)
  await check('4a. Tổng quan: 4 tuần, 5 giờ / tuần, trình độ, 1/4 (25%), overview', summary.includes('4 tuần') && summary.includes('5 giờ / tuần') && summary.includes('Đã có kiến thức cơ bản') && summary.includes('1/4 (25%)') && summary.includes('củng cố routing'), summary.replace(/\s+/g, ' ').slice(0, 200))
  await check('4b. Dựa trên: học liệu 1/4, quiz 55/100 và "Chưa làm", 3 câu trả lời sai', basis.includes('1/4') && basis.includes('55/100') && basis.includes('Chưa làm') && basis.includes('3 câu hỏi bạn từng trả lời sai'))
  await check('4c. 2 lời khuyên + ghi chú nội dung do AI tạo', (await js(`document.querySelectorAll('[data-testid="plan-tips"] li').length`)) === 2 && (await js(`document.querySelector('[data-testid="plan-tips"]').innerText`)).includes('Nội dung do AI tạo'))

  // ---- 5. Đánh dấu nhiệm vụ ----
  t0 = Date.now()
  await toggle('s1t2')
  await waitFor(`document.querySelector('li[data-task-id="s1t2"]').dataset.taskDone === 'true'`)
  const patch = (await calls(t0, isTaskPatch))[0]
  st = await stages()
  await check('5a. PATCH /study-plans/8002/tasks/s1t2 {done:true} kèm XSRF', patch?.path === '/api/student/study-plans/8002/tasks/s1t2' && JSON.parse(patch.body).done === true && patch.xsrf)
  await check('5b. Giai đoạn 1 → "Đã hoàn thành" 2/2; hero 2/4; danh sách cập nhật', st[0].state === 'done' && st[0].count === '2/2 nhiệm vụ' && (await js(`document.querySelector('[data-testid="hero-progress"]').textContent`)).includes('2/4 nhiệm vụ') && (await js(`${LIST}.querySelector('[role="progressbar"]').getAttribute('aria-valuenow')`)) === '50')
  await toggle('s1t2')
  await waitFor(`document.querySelector('li[data-task-id="s1t2"]').dataset.taskDone === 'false'`)
  await check('5c. Bỏ đánh dấu → giai đoạn 1 trở lại 1/2, mock lưu done=false', (await stages())[0].count === '1/2 nhiệm vụ' && (await mockPlans()).find((p) => p.id === 8002).stages[0].tasks[1].done === false)
  await control({ planTaskQueue: [{ status: 404, body: { message: 'Không tìm thấy nhiệm vụ trong lộ trình.' } }] })
  await toggle('s2t1')
  await waitFor(`document.querySelector('[data-testid="task-error"]') !== null`)
  await check('5d. Lỗi 404 khi đánh dấu → thông báo, trạng thái nhiệm vụ không đổi', (await js(`document.querySelector('[data-testid="task-error"]').textContent`)).includes('không còn tồn tại') && !(await task('s2t1')).done)

  // ---- 6. Form: khóa học, kiểm tra phía giao diện ----
  const options = await js(`[...${FORM}.querySelectorAll('[data-testid="plan-course"] option')].map((o) => o.textContent.trim())`)
  await check('6a. Chọn khóa học: "Môn tự chọn" + 3 khóa đã ghi danh (my-courses)', options.length === 4 && options[0].startsWith('Môn tự chọn'), JSON.stringify(options))
  await setField('plan-course', '2', 'change')
  await sleep(150)
  const course2Title = options[1]
  await check('6b. Chọn khóa 2 → môn học tự điền tên khóa; mô tả nguồn cá nhân hóa', (await fieldValue('plan-subject')) === course2Title && (await formText()).includes('tiến độ học liệu, điểm quiz'))
  t0 = Date.now()
  await setField('plan-subject', ' ')
  await setField('plan-hours', '0')
  await submit()
  await sleep(300)
  let ft = await formText()
  await check('6c. Môn học trống + 0 giờ → lỗi tại field, không gửi POST', ft.includes('Vui lòng nhập môn học') && ft.includes('Nhập số giờ nguyên từ 1 đến 40') && (await calls(t0, isCreate)).length === 0)
  await setField('plan-subject', course2Title)
  await setField('plan-hours', '7')
  await check('6d. Gợi ý giờ mỗi ngày: 7 giờ/tuần → "Khoảng 1 giờ mỗi ngày"', (await formText()).includes('Khoảng 1 giờ mỗi ngày'))
  await setField('plan-duration', '6')
  await sleep(100)
  await check('6e. Thanh trượt thời lượng → "6 tuần"', (await js(`${FORM}.querySelector('[data-testid="plan-duration-value"]').textContent`)).trim() === '6 tuần')

  // ---- 7. Lỗi từ máy chủ ----
  await control({ planGenerateQueue: [{ status: 422, body: { message: 'Tối đa 40 giờ mỗi tuần.', errors: { hours_per_week: ['Tối đa 40 giờ mỗi tuần.'] } } }] })
  await submit()
  await waitFor(`${FORM}.innerText.includes('Tối đa 40 giờ mỗi tuần.')`)
  await check('7a. 422 từ máy chủ → lỗi tại field giờ/tuần', (await formText()).includes('Tối đa 40 giờ mỗi tuần.') && (await js(`document.querySelector('[data-testid="plan-form-error"]') === null`)))
  await control({ planGenerateQueue: [{ status: 502, body: { message: 'AI trả về lộ trình không hợp lệ nên chưa được lưu. Vui lòng tạo lại.', code: 'ai_invalid_output' } }] })
  await submit()
  await waitFor(`document.querySelector('[data-testid="plan-form-error"]') !== null`)
  await sleep(300)
  await check('7b. 502 ai_invalid_output → thông báo của máy chủ; không thêm lộ trình; hạn mức tải lại (8/10)', (await js(`document.querySelector('[data-testid="plan-form-error"]').textContent`)).includes('AI trả về lộ trình không hợp lệ') && (await listItems()).length === 1 && (await js(`document.querySelector('[data-testid="plan-quota"]').textContent`)).includes('Còn 8/10'))

  // ---- 8. Tạo thành công ----
  await setField('plan-focus', 'Chuẩn bị thi cuối kỳ', 'input')
  await control({ planGenerateDelayMs: 1500 })
  t0 = Date.now()
  await submit()
  await sleep(300)
  await check('8a. Đang tạo: nút "AI đang tạo lộ trình…", form aria-busy, thông báo chờ', (await js(`${FORM}.querySelector('[data-testid="plan-submit"]').textContent`)).includes('AI đang tạo lộ trình') && (await js(`${FORM}.querySelector('form').getAttribute('aria-busy')`)) === 'true' && (await formText()).includes('có thể mất đến 1 phút'))
  await waitFor(`document.querySelector('[data-testid="roadmap-notice"]') !== null`, 8000)
  await control({ planGenerateDelayMs: 0 })
  const created = (await calls(t0, isCreate))
  const body = created[0] ? JSON.parse(created[0].body) : {}
  await check('8b. Đúng 1 POST với course_id 2, 6 tuần, 7 giờ, focus, kèm XSRF', created.length === 1 && body.course_id === 2 && body.duration_weeks === 6 && body.hours_per_week === 7 && body.level === 'beginner' && body.focus === 'Chuẩn bị thi cuối kỳ' && body.subject === course2Title && created[0].xsrf, JSON.stringify(body))
  list = await listItems()
  await check('8c. Lộ trình mới (8100) đứng đầu danh sách và được chọn; thông báo thành công', list.length === 2 && list[0].id === 8100 && list[0].current && (await js(`document.querySelector('[data-testid="roadmap-notice"]').textContent`)).includes('AI đã tạo lộ trình mới'))
  st = await stages()
  await check('8d. Timeline mới: tuần 1–3 và 4–6, nhiệm vụ gắn học liệu 204 của khóa 2; ghi chú hiển thị', st.length === 2 && st[0].text.includes('Tuần 1 – Tuần 3') && st[1].text.includes('Tuần 4 – Tuần 6') && (await task('s1t1')).href === '/courses/2/materials/204' && (await js(`document.querySelector('[data-testid="plan-summary"]').innerText`)).includes('Chuẩn bị thi cuối kỳ'))
  await waitFor(`document.querySelector('[data-testid="plan-quota"]').textContent.includes('Còn 7/10')`)
  await check('8e. Ô ghi chú được xóa sau khi tạo; hạn mức còn 7/10', (await fieldValue('plan-focus')) === '' && (await js(`document.querySelector('[data-testid="plan-quota"]').textContent`)).includes('Còn 7/10'))

  // ---- 9. Chuyển lộ trình ----
  t0 = Date.now()
  await js(`${LIST}.querySelector('li[data-plan-id="8002"] [data-testid="plan-select"]').click()`)
  await waitFor(`document.querySelector('li[data-task-id="s2t2"]') !== null`)
  await check('9. Chọn lộ trình 8002 → tải chi tiết 1 lần, hiển thị lại timeline cũ', (await calls(t0, isDetail)).length === 1 && (await listItems()).find((i) => i.id === 8002).current)

  // ---- 10. Xóa lộ trình ----
  await js(`${LIST}.querySelector('li[data-plan-id="8100"] [data-testid="plan-delete"]').click()`)
  await waitFor(`${DIALOG} !== null`)
  await check('10a. Hộp xác nhận xóa nêu tên lộ trình, không trả lại lượt tạo', (await js(`${DIALOG}.innerText`)).includes(course2Title) && (await js(`${DIALOG}.innerText`)).includes('không trả lại lượt tạo'))
  t0 = Date.now()
  await js(`document.querySelector('[data-testid="plan-delete-confirm"]').click()`)
  await waitFor(`${DIALOG} === null`)
  await sleep(300)
  await check('10b. DELETE /study-plans/8100; còn 1 lộ trình, 8002 vẫn được chọn', (await calls(t0, (l) => l.method === 'DELETE')).map((l) => l.path).join() === '/api/student/study-plans/8100' && (await listItems()).length === 1 && (await mockPlans()).every((p) => p.id !== 8100))

  // ---- 11. Hết lượt ----
  await control({ remainingGenerations: 0 })
  await go('/roadmap')
  await waitFor(timelineReady)
  await check('11. Hết lượt: "Còn 0/10", nút tạo bị vô hiệu, cảnh báo "Đã hết lượt tạo"', (await js(`document.querySelector('[data-testid="plan-quota"]').textContent`)).includes('Còn 0/10') && (await js(`${FORM}.querySelector('[data-testid="plan-submit"]').disabled`)) && (await formText()).includes('Đã hết lượt tạo'))
  await control({ remainingGenerations: 10 })

  // ---- 12. Rỗng, lỗi, thử lại ----
  await control({ studyPlansList: 'empty' })
  await go('/roadmap')
  await waitFor(`document.querySelector('[data-testid="roadmap-empty"]') !== null`)
  await check('12a. Chưa có lộ trình → trạng thái rỗng, form vẫn dùng được', (await js(`document.querySelector('[data-testid="roadmap-empty"]').innerText`)).includes('Bạn chưa có lộ trình nào') && !(await js(`${FORM}.querySelector('[data-testid="plan-submit"]').disabled`)))
  await control({ studyPlansList: { status: 500, body: { message: 'Server Error' } } })
  await go('/roadmap')
  await waitFor(`${ROOT}.innerText.includes('Không tải được lộ trình')`)
  const errText = await js(`${ROOT}.innerText`)
  await check('12b. 500 → "Máy chủ đang gặp sự cố", không lộ thông điệp thô', errText.includes('Máy chủ đang gặp sự cố') && !errText.includes('Server Error'))
  await control({ studyPlansList: 'normal' })
  await js(`[...${ROOT}.querySelectorAll('button')].find((b) => b.innerText.includes('Thử lại')).click()`)
  await check('12c. Thử lại → tải được lộ trình', await waitFor(timelineReady))

  // ---- 13. Phân quyền, lưu trữ, responsive, console ----
  await setRole('admin')
  t0 = Date.now()
  await go('/roadmap')
  await waitFor(`location.pathname === '/403'`)
  await check('13a. Admin vào /roadmap → 403, không gọi API lộ trình', (await js('location.pathname')) === '/403' && (await calls(t0, (l) => l.path.startsWith('/api/student/study-plans'))).length === 0)
  await setRole('student')
  await go('/roadmap')
  await waitFor(timelineReady)
  await check('13b. Không lưu lộ trình vào localStorage/sessionStorage', await js(`!JSON.stringify({ ...localStorage, ...sessionStorage }).includes('routing')`))
  await check('13c. 390px không tràn ngang', (await overflowAt('roadmap', 390)) === 0)
  await check('13d. 1366px không tràn ngang', (await overflowAt('roadmap', 1366)) === 0)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|422|500|502)/.test(e.text))
  await check('13e. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method) && l.path.startsWith('/api/') && !l.path.startsWith('/api/auth/') && !isPlanWrite(l))
  await check('13f. Không có request ghi dữ liệu nào ngoài API lộ trình', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s12-roadmap-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
