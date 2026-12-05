// Kiểm thử E2E S9 (CHATBOT-MVP) – trang Trợ lý AI: tạo cuộc trò chuyện theo khóa học đã đăng ký, gửi câu hỏi (Enter /
// Shift+Enter, chặn gửi trùng), hiển thị câu trả lời + nguồn (văn bản thuần), không tìm thấy, lỗi AI (không mất câu hỏi),
// hội thoại của người khác, lịch sử sau khi tải lại, auto-scroll, mobile.
// CDP, Chrome headless, không cần package ngoài. Câu trả lời là MOCK của mock-student-api.mjs – KHÔNG gọi AI.
// Backend: mock-student-api.mjs (8003). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s9-chat.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s9 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9392
const profile = join(outDir, 'profile-s9')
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
const chatState = async () => (await (await fetch(`${API}/__chat`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname + location.search, main: (document.querySelector('main') ?? document.body).textContent.replace(/\\s+/g, ' ').slice(0, 600) })`)))
}
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const location = () => js('location.pathname + location.search')
const text = (selector = 'main') => js(`(document.querySelector(${JSON.stringify(selector)})?.textContent ?? '').replace(/\\s+/g, ' ')`)
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.textContent ?? '').includes(${JSON.stringify(s)})`
const messages = () => js(`[...document.querySelectorAll('[data-testid="chat-message"]')].map((m) => ({ role: m.dataset.role, pending: m.dataset.pending === 'true', content: m.querySelector('[data-testid="chat-message-content"]').textContent.trim(), sources: [...m.querySelectorAll('[data-testid="chat-message-sources"] a')].map((a) => ({ href: new URL(a.href).pathname, text: a.textContent.replace(/\\s+/g, ' ').trim() })), html: m.querySelector('[data-testid="chat-message-content"]').innerHTML }))`)
const input = '[data-testid="chat-input"]'
const inputValue = () => js(`document.querySelector('${input}').value`)
const sendDisabled = () => js(`document.querySelector('[data-testid="chat-send"]').disabled`)
const typeText = async (value) => {
  await js(`(document.querySelector('${input}').focus(), true)`)
  await send('Input.insertText', { text: value })
  await sleep(50)
}
const pressEnter = async (shift = false) => {
  const base = { key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, nativeVirtualKeyCode: 13, modifiers: shift ? 8 : 0 }
  await send('Input.dispatchKeyEvent', { type: 'keyDown', ...base, text: '\r', unmodifiedText: '\r' })
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base })
  await sleep(50)
}
const listItems = () => js(`[...document.querySelectorAll('[data-testid="chat-conversation-list"] button')].map((b) => ({ id: Number(b.dataset.conversationId), current: b.getAttribute('aria-current'), text: b.textContent.replace(/\\s+/g, ' ').trim() }))`)
const shot = async (name) => {
  const { result } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  writeFileSync(join(outDir, 'shots', `s9-${name}.png`), Buffer.from(result.data, 'base64'))
}
const overflow = async (name) => {
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 900, deviceScaleFactor: 1, mobile: true })
  await sleep(500)
  await shot(`${name}-390`)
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
  await send('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false })
  tStart = Date.now()

  // 1. Trang trống: chưa có cuộc trò chuyện, khóa học đã đăng ký trong ô chọn, ô nhập bị khóa
  await go('/chat')
  await waitFor(has('Chưa có cuộc trò chuyện nào'))
  await waitFor(`Boolean(document.querySelector('[data-testid="chat-course-select"]'))`)
  const options = await js(`[...document.querySelectorAll('[data-testid="chat-course-select"] option')].map((o) => ({ value: o.value, text: o.textContent.trim() }))`)
  await check('1a. Trang /chat: "Chưa có cuộc trò chuyện nào" + trạng thái "Chọn hoặc tạo một cuộc trò chuyện"', (await js(has('Chọn hoặc tạo một cuộc trò chuyện'))) && (await js(has('EduAI Tutor Copilot'))))
  await check('1b. Ô chọn khóa học chỉ gồm khóa đã đăng ký (2, 20, 7) – không có hội thoại/khóa của người khác', options.map((o) => o.value).sort().join() === '2,20,7'.split(',').sort().join(), JSON.stringify(options))
  await check('1c. Chưa chọn hội thoại → ô nhập và nút gửi bị khóa', (await js(`document.querySelector('${input}').disabled`)) && (await sendDisabled()))
  const navCurrent = await js(`[...document.querySelectorAll('a[aria-current="page"]')].map((a) => new URL(a.href).pathname)`)
  await check('1d. Liên kết /chat trong điều hướng đang active', navCurrent.includes('/chat'), JSON.stringify(navCurrent))
  await shot('empty-1366')

  // 2. Tạo cuộc trò chuyện cho khóa 2
  await js(`(() => { const s = document.querySelector('[data-testid="chat-course-select"]'); s.value = '2'; s.dispatchEvent(new Event('change')); return true })()`)
  await js(`(document.querySelector('[data-testid="chat-create"]').click(), true)`)
  await waitFor(`location.search === '?c=8900'`)
  await waitFor(has('Hãy đặt câu hỏi về nội dung khóa học'))
  const created = (await chatState()).conversations.find((c) => c.id === 8900)
  await check('2a. Tạo hội thoại → POST course_id=2, URL ?c=8900, lời chào nêu tên khóa học', created?.course_id === 2 && (await location()) === '/chat?c=8900' && (await text('[data-testid="chat-messages"]')).includes('Lập trình Web với Laravel'), JSON.stringify(created))
  await check('2b. Header hiển thị khóa học của hội thoại; danh sách có mục đang chọn', (await text('[data-testid="chat-course-badge"]')).includes('Lập trình Web với Laravel') && (await listItems()).some((i) => i.id === 8900 && i.current === 'true'))
  await check('2c. Ô nhập được focus sau khi tạo', await js(`document.activeElement === document.querySelector('${input}')`))

  // 3. Shift+Enter xuống dòng, không gửi
  await typeText('Khóa chính là gì?')
  await pressEnter(true)
  await typeText('Cho ví dụ.')
  await check('3. Shift+Enter chèn xuống dòng, không gửi request', (await inputValue()) === 'Khóa chính là gì?\nCho ví dụ.' && (await chatState()).stats.sends === 0, JSON.stringify(await inputValue()))

  // 4. Enter gửi; trong lúc chờ: bong bóng "Đang gửi…", chỉ báo đang soạn, nút khóa; Enter/bấm thêm không gửi trùng
  await control({ chatSendDelayMs: 1200 })
  await pressEnter()
  await waitFor(`Boolean(document.querySelector('[data-testid="chat-typing"]'))`, 2000)
  const during = await messages()
  await check('4a. Đang chờ: bong bóng câu hỏi (pending) + chỉ báo AI đang soạn, ô nhập đã xóa', during.some((m) => m.role === 'user' && m.pending && m.content === 'Khóa chính là gì?\nCho ví dụ.') && (await inputValue()) === '', JSON.stringify(during))
  await typeText('Câu hỏi thứ hai')
  await pressEnter()
  await js(`(document.querySelector('[data-testid="chat-send"]').click(), true)`)
  await check('4b. Nút gửi bị khóa trong lúc chờ', await sendDisabled())
  await waitFor(`!document.querySelector('[data-testid="chat-typing"]')`, 5000)
  await sleep(200)
  const stats = (await chatState()).stats
  await check('4c. Chỉ 1 request gửi câu hỏi (không gửi trùng, không song song)', stats.sends === 1 && stats.maxConcurrent === 1, JSON.stringify(stats))
  await control({ chatSendDelayMs: 0 })
  await check('4d. Nội dung gõ trong lúc chờ được giữ nguyên trong ô nhập', (await inputValue()) === 'Câu hỏi thứ hai', JSON.stringify(await inputValue()))

  // 5. Câu trả lời: văn bản thuần (không render HTML), nguồn liên kết tới trang học liệu
  let list = await messages()
  const answer = list.find((m) => m.role === 'assistant')
  await check('5a. Hiển thị cặp hỏi–đáp đã lưu (không còn pending)', list.length === 2 && list[0].role === 'user' && !list[0].pending && answer?.content.startsWith('[MOCK] Trả lời cho: Khóa chính là gì?'), JSON.stringify(list))
  await check('5b. Câu trả lời hiển thị dạng văn bản: "<b>" không thành thẻ HTML', answer?.content.includes('<b>không phải HTML</b>') && !answer.html.includes('<b>'), answer?.html)
  await check('5c. Nguồn [1] "Chương 1 – Khóa chính" → /courses/2/materials/201', answer?.sources.length === 1 && answer.sources[0].href === '/courses/2/materials/201' && answer.sources[0].text.includes('Chương 1 – Khóa chính'), JSON.stringify(answer?.sources))
  await check('5d. Danh sách: hội thoại cập nhật "2 tin nhắn"', (await listItems()).find((i) => i.id === 8900)?.text.includes('2 tin nhắn'))

  // 6. Không tìm thấy trong học liệu → trả lời rõ ràng, KHÔNG có nguồn
  await js(`(() => { const t = document.querySelector('${input}'); t.value = ''; t.dispatchEvent(new Event('input')); return true })()`)
  await typeText('Thuật toán Dijkstra hoạt động ra sao?')
  await pressEnter()
  await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length === 4`)
  list = await messages()
  await check('6. Không tìm thấy: câu trả lời "chưa tìm thấy…", không có khối nguồn', list[3]?.content.includes('chưa tìm thấy thông tin') && list[3].sources.length === 0 && !(await js(`Boolean([...document.querySelectorAll('[data-testid="chat-message"]')][3].querySelector('[data-testid="chat-message-sources"]'))`)), JSON.stringify(list[3]))

  // 7. Auto-scroll tới tin nhắn mới nhất
  for (let i = 0; i < 3; i++) { await typeText(`Câu hỏi bổ sung số ${i + 1} về khóa chính?`); await pressEnter(); await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length === ${6 + i * 2}`) }
  await sleep(300)
  const scroll = await js(`(() => { const c = document.querySelector('[data-testid="chat-messages"]'); return { top: c.scrollTop, client: c.clientHeight, height: c.scrollHeight } })()`)
  await check('7. Khung tin nhắn tự cuộn xuống cuối (có thanh cuộn)', scroll.height > scroll.client && scroll.height - scroll.top - scroll.client < 4, JSON.stringify(scroll))
  await shot('conversation-1366')

  // 8. Lỗi AI → thông báo tiếng Việt, câu hỏi trả lại ô nhập, không thêm tin nhắn
  const before = (await messages()).length
  await control({ chatSendQueue: [{ status: 504, body: { message: 'Provider timeout sk-secret', code: 'ai_timeout' } }] })
  await typeText('Câu hỏi khi AI lỗi')
  await pressEnter()
  await waitFor(`Boolean(document.querySelector('[data-testid="chat-send-error"]'))`)
  const errorText = await text('[data-testid="chat-send-error"]')
  await check('8a. AI timeout → "phản hồi quá lâu… chưa được lưu", không lộ nội dung lỗi thô', errorText.includes('phản hồi quá lâu') && errorText.includes('chưa được lưu') && !errorText.includes('sk-secret'), errorText)
  await check('8b. Câu hỏi được trả lại ô nhập; không thêm bong bóng nào', (await inputValue()) === 'Câu hỏi khi AI lỗi' && (await messages()).length === before)
  await control({ chatSendQueue: [{ status: 429, body: { message: 'Too Many Attempts.' } }] })
  await pressEnter()
  await waitFor(`(document.querySelector('[data-testid="chat-send-error"]')?.textContent ?? '').includes('quá nhanh')`)
  await check('8c. 429 → "Bạn đang hỏi quá nhanh…", câu hỏi vẫn còn', (await text('[data-testid="chat-send-error"]')).includes('quá nhanh') && (await inputValue()) === 'Câu hỏi khi AI lỗi')
  await pressEnter()
  await waitFor(`!document.querySelector('[data-testid="chat-send-error"]') && document.querySelectorAll('[data-testid="chat-message"]').length === ${before + 2}`)
  await check('8d. Gửi lại thành công → lỗi biến mất, thêm đúng 2 tin nhắn', (await messages()).length === before + 2 && !(await js(`Boolean(document.querySelector('[data-testid="chat-send-error"]'))`)))

  // 9. Tải lại trang → lịch sử lấy từ máy chủ
  await go('/chat?c=8900')
  await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length === ${before + 2}`)
  list = await messages()
  await check('9. Tải lại /chat?c=8900 → đủ lịch sử, đúng thứ tự, nguồn vẫn còn', list.length === before + 2 && list[0].content === 'Khóa chính là gì?\nCho ví dụ.' && list[1].sources.length === 1, String(list.length))

  // 10. Hội thoại của người khác / không tồn tại → 404, không hiển thị nội dung
  await go('/chat?c=8801')
  await waitFor(has('Không mở được cuộc trò chuyện'))
  await check('10a. ?c=8801 (của người khác) → "Không mở được cuộc trò chuyện", không có tin nhắn, ô nhập khóa', (await js(has('Không tìm thấy cuộc trò chuyện'))) && (await messages()).length === 0 && (await js(`document.querySelector('${input}').disabled`)) && !(await js(has('Hội thoại của người khác'))))
  await go('/chat?c=abc')
  await waitFor(has('Chọn hoặc tạo một cuộc trò chuyện'))
  await check('10b. ?c=abc → coi như chưa chọn hội thoại, không gọi API chi tiết', !(await apiLog()).some((l) => l.path === '/api/student/chat/conversations/abc'))

  // 11. Chuyển hội thoại trong lúc chờ trả lời → câu trả lời không lẫn sang hội thoại khác
  await go('/chat?c=8900')
  await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length > 0`)
  await js(`(() => { const s = document.querySelector('[data-testid="chat-course-select"]'); s.value = '7'; s.dispatchEvent(new Event('change')); return true })()`)
  await js(`(document.querySelector('[data-testid="chat-create"]').click(), true)`)
  await waitFor(`location.search === '?c=8901'`)
  await waitFor(has('Hãy đặt câu hỏi về nội dung khóa học'))
  await control({ chatSendDelayMs: 1500 })
  await typeText('Câu hỏi trong hội thoại 8901')
  await pressEnter()
  await sleep(200)
  await js(`(document.querySelector('[data-conversation-id="8900"]').click(), true)`)
  await waitFor(`location.search === '?c=8900'`)
  await sleep(2000)
  await control({ chatSendDelayMs: 0 })
  const in8900 = await messages()
  await check('11a. Câu trả lời của 8901 không hiện trong 8900', !in8900.some((m) => m.content.includes('hội thoại 8901')), String(in8900.length))
  await js(`(document.querySelector('[data-conversation-id="8901"]').click(), true)`)
  await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length === 2`)
  await check('11b. Mở lại 8901 → có cặp hỏi–đáp đã lưu', (await messages())[0]?.content === 'Câu hỏi trong hội thoại 8901')

  // 12. Lỗi danh sách hội thoại → thông báo + Thử lại
  await control({ chatList: { status: 500, body: { message: 'Lỗi' } } })
  await go('/chat')
  await waitFor(`[...document.querySelectorAll('main button')].some((b) => b.textContent.trim() === 'Thử lại')`)
  await control({ chatList: 'normal' })
  await js(`([...document.querySelectorAll('main button')].find((b) => b.textContent.trim() === 'Thử lại').click(), true)`)
  await waitFor(`document.querySelectorAll('[data-testid="chat-conversation-list"] button').length === 2`)
  await check('12. Lỗi tải danh sách → Thử lại → hiển thị 2 hội thoại của mình (8901 mới nhất trước)', (await listItems()).map((i) => i.id).join() === '8901,8900', JSON.stringify(await listItems()))

  // 13. Mobile 390px: không tràn ngang
  await go('/chat?c=8900')
  await waitFor(`document.querySelectorAll('[data-testid="chat-message"]').length > 0`)
  const overflowPx = await overflow('conversation')
  await check('13. Mobile 390px: không tràn ngang', overflowPx <= 0, `${overflowPx}px`)

  // 14. Request: không gọi API nào khác ngoài chat/my-courses/auth; không gửi document_id
  const chatWrites = (await apiLog()).filter((l) => l.at >= tStart && l.method === 'POST' && l.path.startsWith('/api/student/chat'))
  await check('14. POST chat chỉ gửi course_id hoặc content (không document_id/ngữ cảnh từ client)', chatWrites.length > 0 && chatWrites.every((w) => { const b = JSON.parse(w.body); return Object.keys(b).every((k) => ['course_id', 'title', 'content'].includes(k)) }), JSON.stringify(chatWrites.map((w) => w.body)).slice(0, 300))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|422|429|500|504)|CORS|Access-Control/.test(e.text))
  await check('15. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s9-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
