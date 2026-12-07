// Kiểm thử E2E S13 (QUIZ-CÁ-NHÂN) – "Luyện tập Quiz AI" (/quizzes): danh sách quiz cá nhân + thống kê, nguồn tài liệu,
// tạo quiz (đang tạo, lỗi 422/503, hết lượt, đủ 30 quiz), làm bài (/quizzes/:id – đồng hồ đếm, không render HTML, cảnh
// báo rời trang, nộp/gửi lại cùng payload, kết quả + giải thích, làm lại), lịch sử + xem lại bài làm, xóa quiz, quiz
// của người khác → 404, rỗng/lỗi/thử lại, phân quyền, responsive, console. CDP, Chrome headless, không cần package ngoài.
// Quiz là dữ liệu GIẢ LẬP của mock-student-api.mjs – KHÔNG gọi AI thật.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s13-personal-quiz.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s13 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9390
const profile = join(outDir, 'profile-s13')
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
const mockQuizzes = async () => (await (await fetch(`${API}/__personal-quizzes`)).json())
const storedSubmissions = async () => (await (await fetch(`${API}/__submissions`)).json())
const PAGE = `document.querySelector('[data-testid="quizzes-page"]')`
const FORM = `document.querySelector('[data-testid="personal-quiz-form"]')`
const LIST = `document.querySelector('[data-testid="quiz-list"]')`
const DIALOG = `document.querySelector('[role="dialog"]')`
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname, main: (document.querySelector('main') ?? document.body).innerText.replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const setRole = (role) => send('Network.setCookie', { name: 'mock_role', value: role, domain: 'localhost', path: '/' })
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const path = () => js('location.pathname')
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const calls = async (since, filter) => (await apiLog()).filter((l) => l.at >= since && filter(l))
const has = (s) => `(document.querySelector('main')?.innerText ?? '').includes(${JSON.stringify(s)})`
const testid = (id) => `document.querySelector('[data-testid="${id}"]')`
const text = (id) => js(`${testid(id)}?.textContent.replace(/\\s+/g, ' ').trim() ?? null`)
const isList = (l) => l.method === 'GET' && l.path === '/api/student/personal-quizzes'
const isCreate = (l) => l.method === 'POST' && l.path === '/api/student/personal-quizzes'
const isSubmit = (l) => l.method === 'POST' && /^\/api\/student\/personal-quizzes\/\d+\/submissions$/.test(l.path)
const isPqWrite = (l) => ['POST', 'DELETE'].includes(l.method) && l.path.startsWith('/api/student/personal-quizzes')
const listReady = `${LIST} !== null`
const listItems = () => js(`[...${LIST}.querySelectorAll('li[data-quiz-id]')].map((li) => ({ id: Number(li.dataset.quizId), title: li.querySelector('[data-testid="quiz-title"]').textContent.trim(), stats: li.querySelector('[data-testid="quiz-stats"]')?.innerText.replace(/\\s+/g, ' ') ?? null, text: li.textContent.replace(/\\s+/g, ' ') }))`)
const inCard = (id, tid) => `document.querySelector('li[data-quiz-id="${id}"] [data-testid="${tid}"]')`
const setField = (tid, value, kind = 'input') => js(`(() => { const el = ${FORM}.querySelector('[data-testid="${tid}"]'); const proto = el instanceof HTMLSelectElement ? HTMLSelectElement.prototype : HTMLInputElement.prototype; Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, ${JSON.stringify(String(value))}); el.dispatchEvent(new Event('${kind}', { bubbles: true })); return el.value })()`)
const submitForm = () => js(`${FORM}.querySelector('[data-testid="quiz-submit"]').click()`)
const formText = () => js(`${FORM}.innerText`)
const quota = () => text('quiz-quota')
/** Nhãn của nút/liên kết không tính chữ ligature của icon */
const OWN_TEXT = `(e) => { const c = e.cloneNode(true); c.querySelectorAll('.material-symbols-outlined').forEach((i) => i.remove()); return c.textContent.replace(/\\s+/g, ' ').trim() }`
const control$ = (label, scope = 'main') => `[...document.querySelectorAll(${JSON.stringify(`${scope} button, ${scope} a`)})].find((e) => (${OWN_TEXT})(e) === ${JSON.stringify(label)})`
const btn = (label, scope) => js(`(() => { const b = ${control$(label, scope)}; return b ? { disabled: Boolean(b.disabled), href: b.href ? new URL(b.href).pathname : null } : null })()`)
const click = (label, scope) => js(`(() => { const b = ${control$(label, scope)}; if (!b || b.disabled) return false; b.click(); return true })()`)
const choose = (key) => js(`(() => { const l = [...document.querySelectorAll('main fieldset label')].find((x) => x.querySelector('input').value === ${JSON.stringify(key)}); l.click(); return true })()`)
const tile = (index) => js(`([...document.querySelectorAll('main ol[aria-label="Danh sách câu hỏi"] button')][${index}].click(), true)`)
const beforeUnloadPrevented = () => js(`(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented })()`)
const overflowAt = async (name, width) => {
  await send('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 600 })
  await sleep(500)
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s13-${name}-${width}.png`), Buffer.from(result.data, 'base64'))
  const overflow = await js('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  await sleep(200)
  return overflow
}
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
let tStart

try {
  await resetMock()
  tStart = Date.now()
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await setRole('student')

  // ---- 1. Đang tải, danh sách, hạn mức ----
  await control({ personalQuizListDelayMs: 1500 })
  let t0 = Date.now()
  await go('/quizzes')
  await check('1a. Đang tải: skeleton aria-busy, form đã hiển thị', (await js(`${PAGE}?.querySelector('[aria-busy="true"]') !== null`)) && (await js(`${FORM} !== null`)))
  await waitFor(listReady)
  await control({ personalQuizListDelayMs: 0 })
  await check('1b. Gọi danh sách 1 lần, nguồn 1 lần', (await calls(t0, isList)).length === 1 && (await calls(t0, (l) => l.path === '/api/student/personal-quizzes/sources')).length === 1)
  let list = await listItems()
  await check('1c. Chỉ quiz của mình (9002, 9003), mới nhất trước; không có quiz người khác', list.map((i) => i.id).join() === '9002,9003' && !(await js(`${PAGE}.innerText`)).includes('Quiz của người khác'), JSON.stringify(list.map((i) => i.id)))
  await check('1d. Quiz 9003: "6 câu hỏi", "Chưa làm", ghi chú tài liệu đã bị xóa; nút "Làm bài" → /quizzes/9003', list[1].text.includes('6 câu hỏi') && list[1].text.includes('Chưa làm') && list[1].text.includes('(tài liệu đã bị xóa)') && (await js(`new URL(${inCard(9003, 'quiz-start')}.href).pathname`)) === '/quizzes/9003')
  await check('1e. Hero "2 quiz · 0 lượt làm"; hạn mức "Còn 10/10 lượt tạo hôm nay"', (await text('quiz-hero-stats')).includes('2 quiz · 0 lượt làm') && (await quota()).includes('Còn 10/10 lượt tạo hôm nay'), await text('quiz-hero-stats'))

  // ---- 2. Nguồn tài liệu ----
  const options = await js(`[...${FORM}.querySelectorAll('[data-testid="quiz-source"] option')].filter((o) => o.value !== '').map((o) => ({ value: o.value, label: o.textContent.trim() }))`)
  await check('2a. 2 nguồn: tài liệu cá nhân + học liệu khóa 2 (tên khóa · tên tài liệu)', options.length === 2 && options[0].label === 'Tài liệu của tôi · Ghi chú SQL của tôi' && options[1].label === 'Lập trình Web với Laravel · Chương 1 – Mô hình quan hệ', JSON.stringify(options))
  await check('2b. Mặc định 10 câu', (await text('quiz-count-value')).includes('10'))

  // ---- 3. Lỗi từ máy chủ khi tạo ----
  await control({ personalQuizGenerateQueue: [{ status: 503, body: { message: 'Dịch vụ AI đang quá tải. Vui lòng thử lại sau ít phút.', code: 'ai_provider_busy' } }] })
  await submitForm()
  await waitFor(`${testid('quiz-form-error')} !== null`)
  await waitFor(`${testid('quiz-quota')}.textContent.includes('Còn 9/10')`)
  await check('3a. 503 ai_provider_busy → "Dịch vụ AI đang quá tải"; không thêm quiz; hạn mức tải lại 9/10', (await text('quiz-form-error')).includes('Dịch vụ AI đang quá tải') && (await listItems()).length === 2 && (await quota()).includes('Còn 9/10'))
  await control({ personalQuizGenerateQueue: [{ status: 422, body: { message: 'Tài liệu chưa có nội dung văn bản đã trích xuất. Hãy trích xuất nội dung trước.', errors: { document_id: ['Tài liệu chưa có nội dung văn bản đã trích xuất. Hãy trích xuất nội dung trước.'] } } }] })
  await submitForm()
  await waitFor(`${FORM}.innerText.includes('chưa có nội dung văn bản')`)
  await check('3b. 422 document_id → lỗi tại ô tài liệu nguồn, không có thông báo chung', (await formText()).includes('chưa có nội dung văn bản') && (await js(`${testid('quiz-form-error')} === null`)))

  // ---- 4. Tạo thành công từ học liệu khóa học ----
  await setField('quiz-source', options[1].value, 'change')
  await setField('quiz-count', '7')
  await sleep(150)
  await check('4a. Đổi nguồn xóa lỗi của ô; thanh trượt → 7 câu', !(await formText()).includes('chưa có nội dung văn bản') && (await text('quiz-count-value')).includes('7'))
  await control({ personalQuizGenerateDelayMs: 1500 })
  t0 = Date.now()
  await submitForm()
  await sleep(300)
  await check('4b. Đang tạo: nút "AI đang tạo quiz…" bị vô hiệu, thông báo chờ', (await js(`${FORM}.querySelector('[data-testid="quiz-submit"]').textContent`)).includes('AI đang tạo quiz') && (await js(`${FORM}.querySelector('[data-testid="quiz-submit"]').disabled`)) && (await formText()).includes('AI đang soạn 7 câu hỏi'))
  await waitFor(`${testid('quiz-notice')} !== null`, 8000)
  await control({ personalQuizGenerateDelayMs: 0 })
  const created = await calls(t0, isCreate)
  const body = created[0] ? JSON.parse(created[0].body) : {}
  await check('4c. Đúng 1 POST {document_id 4201, course_id 2, question_count 7} kèm XSRF', created.length === 1 && body.document_id === 4201 && body.course_id === 2 && body.question_count === 7 && created[0].xsrf, JSON.stringify(body))
  await waitFor(`${testid('quiz-quota')}.textContent.includes('Còn 7/10')`)
  list = await listItems()
  await check('4d. Quiz mới 9100 đứng đầu; thông báo "AI đã tạo quiz … 7 câu hỏi"; hero 3 quiz; còn 7/10', list[0]?.id === 9100 && list.length === 3 && (await text('quiz-notice')).includes('với 7 câu hỏi') && (await text('quiz-hero-stats')).includes('3 quiz') && (await quota()).includes('Còn 7/10'), JSON.stringify(list.map((i) => i.id)))

  // ---- 5. Làm bài ----
  await js(`${testid('quiz-start-new')}.click()`)
  await waitFor(has('Câu 1 / 7'))
  await check('5a. "Làm ngay" → /quizzes/9100; đề 7 câu; nguồn hiển thị; chưa lộ đáp án/giải thích', (await path()) === '/quizzes/9100' && (await js(has('Nguồn: Chương 1 – Mô hình quan hệ'))) && (await js(`document.querySelector('main').textContent.replace(/\s+/g, ' ').includes('Quiz AI cá nhân · 7 câu hỏi')`)) && !(await js(has('Giải thích câu'))))
  await check('5b. Nội dung câu hỏi có HTML hiển thị dạng chữ, không render', (await js(has('<b>WHERE</b>'))) && (await js(`document.querySelector('main fieldset b, main legend b') === null`)))
  const clock1 = await text('quiz-clock')
  await sleep(2200)
  const clock2 = await text('quiz-clock')
  await check('5c. Đồng hồ ĐẾM thời gian đã làm (tăng dần, bắt đầu 00:0x)', /Đã làm\s*00:0\d/.test(clock1) && clock1 !== clock2, `${clock1} → ${clock2}`)
  // Đáp án đúng xoay vòng A,B,C,D,A,B,C: chọn câu 1 = A (đúng), câu 2 = B (đúng), câu 3 = D (sai), câu 5 = A (đúng)
  await choose('A')
  await click('Câu tiếp theo'); await sleep(100)
  await choose('B')
  await tile(2); await sleep(100)
  await choose('D')
  await tile(4); await sleep(100)
  await choose('A')
  await sleep(100)
  await check('5d. Đã trả lời 4/7', (await text('quiz-answered')) === '4/7')
  await check('5e. Đang làm dở → beforeunload bị chặn', await beforeUnloadPrevented())

  // ---- 6. Rời trang khi đang làm dở ----
  await click('Về Luyện tập Quiz AI')
  await waitFor(`Boolean(${DIALOG})`)
  await check('6a. Rời trang → hộp xác nhận "Rời khỏi bài làm?" nêu 4/7 câu', (await js(`${DIALOG}.innerText`)).includes('Rời khỏi bài làm?') && (await js(`${DIALOG}.innerText`)).includes('4/7'))
  await click('Ở lại làm bài', '[role=dialog]')
  await sleep(300)
  await check('6b. "Ở lại làm bài" → vẫn ở /quizzes/9100, giữ 4/7', (await path()) === '/quizzes/9100' && (await text('quiz-answered')) === '4/7')

  // ---- 7. Nộp bài: 503 → Gửi lại cùng payload ----
  await control({ personalSubmitQueue: [{ status: 503, body: { message: 'Hệ thống đang bận.', code: 'submission_busy' } }] })
  t0 = Date.now()
  await js(`${testid('quiz-open-submit')}.click()`)
  await waitFor(`Boolean(${DIALOG})`)
  await check('7a. Xác nhận nộp: 4/7 câu, cảnh báo còn 3 câu chưa trả lời', (await js(`${DIALOG}.innerText`)).includes('4/7') && (await js(`${DIALOG}.innerText`)).includes('Còn 3 câu chưa trả lời'))
  await js(`${testid('quiz-confirm-submit')}.click()`)
  await waitFor(has('Hệ thống đang bận'))
  await check('7b. 503 → "Hệ thống đang bận", có Gửi lại, câu trả lời bị khóa', (await btn('Gửi lại'))?.disabled === false && !(await js(has('Xem lại từng câu'))) && (await js(`[...document.querySelectorAll('main fieldset input')].every((i) => i.disabled)`)))
  await js(`${testid('quiz-resend')}.click()`)
  await waitFor(has('Xem lại từng câu'))
  const posts = await calls(t0, isSubmit)
  const payload = posts[0] ? JSON.parse(posts[0].body) : {}
  await check('7c. 2 POST cùng body (token UUID v4, đủ 7 câu, câu bỏ trống = null), kèm XSRF', posts.length === 2 && posts[0].body === posts[1].body && UUID_V4.test(payload.client_attempt_token) && payload.answers.length === 7 && payload.answers.filter((a) => a.selected_answer === null).length === 3 && posts.every((p) => p.xsrf), `POST: ${posts.length}`)
  const stored = (await storedSubmissions()).filter((s) => s.quiz_id === 9100)
  await check('7d. Mock lưu đúng 1 bài: course_id null, attempt_type practice', stored.length === 1 && stored[0].course_id === null && stored[0].attempt_type === 'practice', JSON.stringify(stored))

  // ---- 8. Kết quả ----
  const main = await js(`document.querySelector('main').innerText`)
  await check('8a. Kết quả: 3/7 câu đúng, điểm 42,86, "Luyện tập", ghi chú quiz cá nhân không ảnh hưởng khóa học', main.includes('3/7') && main.includes('42,86') && main.includes('Quiz cá nhân là lượt luyện tập') && !main.includes('chứng chỉ đã có'), main.replace(/\s+/g, ' ').slice(0, 300))
  await check('8b. Hiển thị đáp án đúng và giải thích sau khi nộp', main.includes('Giải thích câu 1') && main.includes('Đáp án đúng'))
  await check('8c. Đã nộp → không còn chặn beforeunload; có "Về Luyện tập Quiz AI" và "Làm lại quiz này"', !(await beforeUnloadPrevented()) && (await btn('Về Luyện tập Quiz AI'))?.href === '/quizzes' && (await btn('Làm lại quiz này')) !== null)
  await js(`${testid('quiz-retake')}.click()`)
  await waitFor(has('Câu 1 / 7'))
  await check('8d. "Làm lại quiz này" → lượt mới, 0/7, đồng hồ chạy lại', (await text('quiz-answered')) === '0/7' && /00:0\d/.test(await text('quiz-clock')))

  // ---- 9. Danh sách cập nhật, lịch sử, xem lại ----
  await click('Về Luyện tập Quiz AI')
  await waitFor(listReady)
  list = await listItems()
  const card = list.find((i) => i.id === 9100)
  await check('9a. Rời trang khi chưa trả lời câu nào → không hỏi; thẻ 9100 "Đã làm 1 lần", Cao nhất/Lần gần nhất 42,86, nút "Làm lại"', (await path()) === '/quizzes' && card?.text.includes('Đã làm 1 lần') && card.stats?.includes('42,86') && (await js(`${inCard(9100, 'quiz-start')}.innerText`)).includes('Làm lại'), JSON.stringify(card))
  await check('9b. Hero "3 quiz · 1 lượt làm"', (await text('quiz-hero-stats')).includes('3 quiz · 1 lượt làm'))
  await js(`${inCard(9100, 'quiz-history-toggle')}.click()`)
  await waitFor(`document.querySelector('li[data-quiz-id="9100"] li[data-submission-id]') !== null`)
  const hist = await js(`[...document.querySelectorAll('li[data-quiz-id="9100"] li[data-submission-id]')].map((li) => ({ id: Number(li.dataset.submissionId), text: li.innerText.replace(/\\s+/g, ' '), href: li.querySelector('a') ? new URL(li.querySelector('a').href).pathname : null }))`)
  await check('9c. Lịch sử: 1 bài, 42,86 điểm, 3/7 câu đúng, liên kết xem lại', hist.length === 1 && hist[0].text.includes('42,86 điểm') && hist[0].text.includes('3/7 câu đúng') && hist[0].href === `/quizzes/9100/submissions/${stored[0].id}`, JSON.stringify(hist))
  await js(`document.querySelector('li[data-quiz-id="9100"] li[data-submission-id] a').click()`)
  await waitFor(has('Xem lại từng câu'))
  const review = await js(`document.querySelector('main').innerText`)
  await check('9d. Trang xem lại: tiêu đề quiz, 3/7, giải thích, "Làm lại quiz này" → /quizzes/9100', (await path()) === `/quizzes/9100/submissions/${stored[0].id}` && review.includes('Kết quả: Ôn tập: Chương 1 – Mô hình quan hệ') && review.includes('3/7') && review.includes('Giải thích câu 2') && (await btn('Làm lại quiz này'))?.href === '/quizzes/9100')

  // ---- 10. Quiz/bài làm không thuộc về mình ----
  await go('/quizzes/9001')
  await waitFor(has('Không tìm thấy quiz'))
  await check('10a. /quizzes/9001 (của người khác) → "Không tìm thấy quiz", không lộ tiêu đề', (await js(has('Không tìm thấy quiz'))) && !(await js(has('Quiz của người khác'))))
  await go(`/quizzes/9002/submissions/${stored[0].id}`)
  await waitFor(has('Không tìm thấy bài làm'))
  await check('10b. Bài làm của quiz khác → "Không tìm thấy bài làm"', await js(has('Không tìm thấy bài làm')))
  await go('/quizzes/abc')
  await check('10c. /quizzes/abc không khớp route quiz cá nhân', !(await js(`document.querySelector('[data-testid="personal-quiz-take"]') !== null`)))

  // ---- 11. Xóa quiz ----
  await go('/quizzes')
  await waitFor(listReady)
  await js(`${inCard(9100, 'quiz-delete')}.click()`)
  await waitFor(`Boolean(${DIALOG})`)
  await check('11a. Hộp xác nhận xóa nêu tên quiz, không trả lại lượt tạo', (await js(`${DIALOG}.innerText`)).includes('Ôn tập: Chương 1 – Mô hình quan hệ') && (await js(`${DIALOG}.innerText`)).includes('không trả lại lượt tạo'))
  t0 = Date.now()
  await js(`${testid('quiz-delete-confirm')}.click()`)
  await waitFor(`${DIALOG} === null`)
  await sleep(300)
  await check('11b. DELETE /personal-quizzes/9100; còn 2 quiz; mock xóa mềm, bài làm vẫn còn', (await calls(t0, (l) => l.method === 'DELETE')).map((l) => l.path).join() === '/api/student/personal-quizzes/9100' && (await listItems()).length === 2 && (await mockQuizzes()).find((q) => q.id === 9100).deleted === true && (await storedSubmissions()).some((s) => s.quiz_id === 9100))

  // ---- 12. Hết lượt, đủ số quiz tối đa ----
  await control({ personalQuizRemaining: 0 })
  await go('/quizzes')
  await waitFor(listReady)
  await check('12a. Hết lượt: "Còn 0/10", nút tạo bị vô hiệu, cảnh báo "Đã hết lượt tạo"', (await quota()).includes('Còn 0/10') && (await js(`${FORM}.querySelector('[data-testid="quiz-submit"]').disabled`)) && (await formText()).includes('Đã hết lượt tạo'))
  await control({ personalQuizRemaining: 10, maxPersonalQuizzes: 2 })
  await go('/quizzes')
  await waitFor(listReady)
  await check('12b. Đủ số quiz tối đa (2/2) → nút tạo bị vô hiệu', (await js(`${FORM}.querySelector('[data-testid="quiz-submit"]').disabled`)) && (await js(`${PAGE}.innerText`)).includes('2/2'))
  await control({ maxPersonalQuizzes: 30 })

  // ---- 13. Rỗng, lỗi, thử lại ----
  await control({ personalQuizList: 'empty', personalQuizSources: 'empty' })
  await go('/quizzes')
  await waitFor(`${testid('quiz-empty')} !== null`)
  await check('13a. Chưa có quiz → trạng thái rỗng; chưa có nguồn → hướng dẫn tải tài liệu, nút tạo bị vô hiệu', (await js(`${testid('quiz-empty')} !== null`)) && (await js(`${testid('quiz-no-sources')} !== null`)) && (await js(`${FORM}.querySelector('[data-testid="quiz-submit"]').disabled`)))
  await control({ personalQuizList: { status: 500, body: { message: 'Server Error' } }, personalQuizSources: 'normal' })
  await go('/quizzes')
  await waitFor(`${PAGE}.innerText.includes('Không tải được danh sách quiz')`)
  const errText = await js(`${PAGE}.innerText`)
  await check('13b. 500 → "Máy chủ đang gặp sự cố", không lộ thông điệp thô', errText.includes('Máy chủ đang gặp sự cố') && !errText.includes('Server Error'))
  await control({ personalQuizList: 'normal' })
  await js(`[...${PAGE}.querySelectorAll('button')].find((b) => b.innerText.includes('Thử lại')).click()`)
  await check('13c. Thử lại → tải được danh sách', await waitFor(listReady))

  // ---- 14. Phân quyền, lưu trữ, responsive, console ----
  await setRole('admin')
  t0 = Date.now()
  await go('/quizzes/9002')
  await waitFor(`location.pathname === '/403'`)
  await check('14a. Admin vào /quizzes/9002 → 403, không gọi API quiz cá nhân', (await path()) === '/403' && (await calls(t0, (l) => l.path.startsWith('/api/student/personal-quizzes'))).length === 0)
  await setRole('student')
  await go('/quizzes')
  await waitFor(listReady)
  await check('14b. Không lưu quiz/câu trả lời vào localStorage/sessionStorage', await js(`!/quiz|answer|token|[0-9a-f]{8}-[0-9a-f]{4}-4/i.test(JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage }))`))
  await check('14c. /quizzes 390px không tràn ngang', (await overflowAt('quizzes', 390)) === 0)
  await check('14d. /quizzes 1366px không tràn ngang', (await overflowAt('quizzes', 1366)) === 0)
  await go('/quizzes/9002')
  await waitFor(has('Câu 1 / 5'))
  await check('14e. Trang làm bài 390px không tràn ngang', (await overflowAt('take', 390)) === 0)
  await check('14f. Trang làm bài 1366px không tràn ngang', (await overflowAt('take', 1366)) === 0)
  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|422|500|503)/.test(e.text))
  await check('14g. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
  const writes = (await apiLog()).filter((l) => l.at >= tStart && !['GET', 'OPTIONS'].includes(l.method) && l.path.startsWith('/api/') && !l.path.startsWith('/api/auth/') && !isPqWrite(l))
  await check('14h. Không có request ghi dữ liệu nào ngoài API quiz cá nhân', writes.length === 0, JSON.stringify(writes.map((w) => `${w.method} ${w.path}`)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s13-personal-quiz-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
