// Kiểm thử E2E S8 (P0.5c V-4B) – trình phát YouTube + ghi nhận thời gian xem video theo phiên.
// CDP, Chrome headless, không cần package ngoài. KHÔNG gọi YouTube thật:
//   - https://www.youtube.com/iframe_api bị chặn bằng CDP Fetch và thay bằng YT API GIẢ (điều khiển play/pause/seek/
//     buffering/ended/currentTime); mọi request khác tới YouTube bị chặn và ghi lại (phải bằng 0);
//   - đồng hồ của tracker là window.__EDUAI_FAKE_CLOCK__ (chỉ đọc ở môi trường DEV) → nhịp báo 15 giây, thử lại,
//     keepalive 10 phút chạy tất định bằng tick().
// Backend: mock-student-api.mjs (8003, fixture videoFixture). Frontend: Vite dev 5174 (VITE_API_BASE_URL=http://localhost:8003/api).
// Usage: node e2e-student-s8-video.mjs <outDir>
// <outDir> phải là thư mục tạm NGOÀI repository: script xóa <outDir>/profile-s8 trước khi chạy.
import { spawn } from 'node:child_process'
import { mkdirSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const outDir = process.argv[2]
const APP = 'http://localhost:5174'
const API = 'http://localhost:8003'
const port = 9383
const profile = join(outDir, 'profile-s8')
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
const youtubeRequests = [] // mọi request tới YouTube/Google video quan sát được ở tầng mạng
const blockedYoutube = [] // request YouTube KHÔNG phải iframe_api (bị chặn) – phải rỗng
let stubServed = 0

/** YT IFrame API giả – thời gian phát tính theo đồng hồ giả của tracker */
const YT_STUB = `(() => {
  const clock = () => window.__EDUAI_FAKE_CLOCK__.now()
  const stub = window.__ytStub = { players: [], errorFor: { NoEmbed_v01: 150 } }
  class Player {
    constructor(el, opts) {
      this.opts = opts; this.state = -1; this.rate = 1; this.since = null; this.destroyed = false
      this.base = opts.playerVars && opts.playerVars.start ? opts.playerVars.start : 0
      const node = document.createElement('div')
      node.setAttribute('data-testid', 'yt-stub'); node.dataset.videoId = opts.videoId; node.dataset.host = opts.host || ''
      node.textContent = 'YouTube giả lập'
      el.replaceWith(node); this.node = node
      stub.players.push(this)
      setTimeout(() => {
        if (this.destroyed) return
        const code = stub.errorFor[opts.videoId]
        if (code) opts.events.onError({ data: code, target: this }); else opts.events.onReady({ target: this })
      }, 0)
    }
    getCurrentTime() { return this.since === null ? this.base : this.base + ((clock() - this.since) / 1000) * this.rate }
    getPlaybackRate() { return this.rate }
    _emit(s) { this.state = s; this.opts.events.onStateChange({ data: s, target: this }) }
    playVideo() { if (this.since === null) this.since = clock(); this._emit(1) }
    pauseVideo() { this.base = this.getCurrentTime(); this.since = null; this._emit(2) }
    seekTo(t) { const playing = this.since !== null; this.base = t; this.since = playing ? clock() : null }
    buffer() { this.base = this.getCurrentTime(); this.since = null; this._emit(3) }
    end() { this.base = this.getCurrentTime(); this.since = null; this._emit(0) }
    destroy() { this.destroyed = true; this.node.remove() }
  }
  window.YT = { Player, PlayerState: { UNSTARTED: -1, ENDED: 0, PLAYING: 1, PAUSED: 2, BUFFERING: 3, CUED: 5 } }
  setTimeout(() => { if (typeof window.onYouTubeIframeAPIReady === 'function') window.onYouTubeIframeAPIReady() }, 0)
})()`

/** Đồng hồ giả – tick(ms) chạy tuần tự mọi hẹn giờ đến hạn (đồng bộ) */
const FAKE_CLOCK = `window.__EDUAI_FAKE_CLOCK__ = (() => {
  let now = 1700000000000; let seq = 0; const timers = new Map()
  return {
    now: () => now,
    setTimeout(fn, ms) { const id = ++seq; timers.set(id, { at: now + Math.max(0, Number(ms) || 0), fn }); return id },
    clearTimeout(id) { timers.delete(id) },
    tick(ms) {
      const end = now + ms
      for (;;) {
        let pick = null
        for (const [id, t] of timers) if (t.at <= end && (!pick || t.at < pick[1].at || (t.at === pick[1].at && id < pick[0]))) pick = [id, t]
        if (!pick) break
        timers.delete(pick[0]); now = Math.max(now, pick[1].at)
        try { pick[1].fn() } catch (e) { console.error(e) }
      }
      now = end
    },
    size: () => timers.size,
  }
})()`

ws.addEventListener('message', ({ data }) => {
  const msg = JSON.parse(data)
  if (msg.id && pending.has(msg.id)) { pending.get(msg.id)(msg); pending.delete(msg.id); return }
  if (msg.method === 'Runtime.exceptionThrown') consoleEntries.push({ level: 'exception', text: msg.params.exceptionDetails.exception?.description ?? msg.params.exceptionDetails.text })
  else if (msg.method === 'Runtime.consoleAPICalled' && ['error', 'warning', 'assert'].includes(msg.params.type)) consoleEntries.push({ level: msg.params.type, text: msg.params.args.map((a) => a.value ?? a.description).join(' ') })
  else if (msg.method === 'Network.requestWillBeSent' && /youtube|ytimg|googlevideo/.test(msg.params.request.url)) youtubeRequests.push(msg.params.request.url)
  else if (msg.method === 'Fetch.requestPaused') {
    const { requestId, request } = msg.params
    if (/^https:\/\/www\.youtube\.com\/iframe_api/.test(request.url)) {
      stubServed++
      send('Fetch.fulfillRequest', { requestId, responseCode: 200, responseHeaders: [{ name: 'Content-Type', value: 'text/javascript' }, { name: 'Access-Control-Allow-Origin', value: '*' }], body: Buffer.from(YT_STUB).toString('base64') })
    } else {
      blockedYoutube.push(request.url)
      send('Fetch.failRequest', { requestId, errorReason: 'BlockedByClient' })
    }
  }
})
const send = (method, params = {}) => new Promise((resolve) => { const id = nextId++; pending.set(id, resolve); ws.send(JSON.stringify({ id, method, params })) })
const js = async (expression) => {
  const res = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })
  if (res.result?.exceptionDetails) throw new Error(`JS error: ${res.result.exceptionDetails.exception?.description} in ${expression}`)
  return res.result?.result?.value
}
await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable')
await send('Page.addScriptToEvaluateOnNewDocument', { source: FAKE_CLOCK })
await send('Fetch.enable', { patterns: [{ urlPattern: '*youtube.com/*' }, { urlPattern: '*youtube-nocookie.com/*' }, { urlPattern: '*ytimg.com/*' }, { urlPattern: '*googlevideo.com/*' }] })

const results = []
const apiLog = async () => (await (await fetch(`${API}/__log`)).json())
const watchState = async () => (await (await fetch(`${API}/__watch`)).json())
const control = (patch) => fetch(`${API}/__control`, { method: 'POST', body: JSON.stringify(patch) })
const resetMock = () => fetch(`${API}/__reset`, { method: 'POST' })
const check = async (name, ok, detail = '') => {
  results.push({ name, ok: Boolean(ok), detail })
  console.log(`${ok ? 'ĐẠT ' : 'LỖI '} ${name}${detail ? ' – ' + detail : ''}`)
  if (!ok) console.log('   ↳', JSON.stringify(await js(`({ url: location.pathname, main: (document.querySelector('main') ?? document.body).textContent.replace(/\\s+/g, ' ').slice(0, 500) })`)))
}
const go = async (path) => { await send('Page.navigate', { url: APP + path }); await sleep(1000) }
const waitFor = async (expr, ms = 6000) => { for (let t = 0; t < ms; t += 100) { if (await js(expr)) return true; await sleep(100) } return false }
const has = (s) => `(document.querySelector('main')?.textContent ?? '').includes(${JSON.stringify(s)})`
const player = (call) => js(`window.__ytStub.players.at(-1).${call}`)
const tick = async (ms) => { await js(`window.__EDUAI_FAKE_CLOCK__.tick(${ms})`); await sleep(60) }
/** Chờ mock ghi nhận thêm request theo dõi (đến khi đủ n entry sau mốc) rồi chờ phản hồi về tới trình duyệt */
const waitWatch = async (since, n = 1, ms = 4000) => { for (let t = 0; t < ms; t += 50) { const l = (await watchState()).log.slice(since); if (l.length >= n) { await sleep(250); return l } await sleep(50) } return (await watchState()).log.slice(since) }
const logLen = async () => (await watchState()).log.length
const notice = () => js(`document.querySelector('main [data-testid="video-tracking-notice"]')?.textContent.replace(/\\s+/g, ' ').trim() ?? ''`)
const clickText = (selector, text) => js(`(() => { const el = [...document.querySelectorAll(${JSON.stringify(selector)})].find((e) => e.textContent.includes(${JSON.stringify(text)})); if (!el) return false; el.click(); return true })()`)
const setHidden = (hidden) => js(`(() => { Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => '${hidden ? 'hidden' : 'visible'}' }); Object.defineProperty(document, 'hidden', { configurable: true, get: () => ${hidden} }); document.dispatchEvent(new Event('visibilitychange')); return true })()`)
const beats = (entries) => entries.filter((e) => e.action === 'beat')
const opens = (entries) => entries.filter((e) => e.action === 'open')
const conflict = (code) => ({ status: 409, body: { message: `Mô phỏng ${code}.`, code } })
let tStart

try {
  await resetMock()
  await control({ videoFixture: true, delayMs: 20 })
  await send('Network.setCookie', { name: 'XSRF-TOKEN', value: 'x', domain: 'localhost', path: '/' })
  await send('Network.setCookie', { name: 'mock_role', value: 'student', domain: 'localhost', path: '/' })
  tStart = Date.now()

  // 1. Danh sách học liệu
  await go('/courses/15?tab=materials')
  await waitFor(`document.querySelectorAll('main ol > li').length === 3`)
  const items = await js(`[...document.querySelectorAll('main ol > li')].map((li) => ({ title: li.querySelector('h3')?.textContent.trim(), text: li.textContent.replace(/\\s+/g, ' '), links: [...li.querySelectorAll('a')].map((a) => a.textContent.trim()) }))`)
  const v1 = items.find((i) => i.title === 'V1 – Video bài giảng')
  const v2 = items.find((i) => i.title === 'V2 – Tài liệu đọc thêm')
  // Văn bản link kèm tên icon Material Symbols (vd "Xem videoplay_arrow") → so khớp tiền tố
  const linkStarts = (item, label) => Boolean(item?.links.some((l) => l.startsWith(label)))
  await check('1. Danh sách: video có "Xem video", nhãn "Video · 2:00", không có "Chưa có nội dung văn bản"; tài liệu giữ "Đọc nội dung"', linkStarts(v1, 'Xem video') && v1.text.includes('Video · 2:00') && !v1.text.includes('Chưa có nội dung văn bản') && linkStarts(v2, 'Đọc nội dung') && !v2.text.includes('Xem video'), JSON.stringify(items))

  // 2. Mở trình phát (điều hướng SPA từ danh sách)
  let mark = await logLen()
  await clickText('main ol > li a', 'Xem video')
  await waitFor(`location.pathname === '/courses/15/materials/1501'`)
  await waitFor(`Boolean(document.querySelector('[data-testid="yt-stub"]'))`)
  const stubInfo = await js(`(() => { const n = document.querySelector('[data-testid="yt-stub"]'); return n && { videoId: n.dataset.videoId, host: n.dataset.host, ratio: getComputedStyle(n.closest('[data-player-status]')).aspectRatio } })()`)
  const contentCalls = (await apiLog()).filter((l) => l.at >= tStart && /\/materials\/1501\/content$/.test(l.path))
  await check('2. Trang đọc hiển thị player (16:9, youtube-nocookie, đúng video_id), KHÔNG gọi /content', stubInfo?.videoId === 'dQw4w9WgXcQ' && stubInfo.host === 'https://www.youtube-nocookie.com' && stubInfo.ratio.replace(/\s/g, '') === '16/9' && contentCalls.length === 0 && stubServed === 1, JSON.stringify({ stubInfo, contentCalls: contentCalls.length, stubServed }))

  // 3. Mở phiên khi player sẵn sàng
  let entries = await waitWatch(mark, 1)
  await waitFor(has('cần xem 80%'))
  await check('3. Mở phiên thành công (1 POST watch-sessions, body rỗng); hiển thị tiến độ xem + ngưỡng', opens(entries).length === 1 && entries[0].body === null && (await js(has('Đã xem 0:00 / 2:00'))), JSON.stringify(entries))
  const html = await js('document.documentElement.outerHTML')
  await check('18. DOM không chứa video_url / URL xem YouTube', !/video_url|youtube\.com\/watch|youtu\.be\//.test(html))

  // 4. Nhịp báo 15 giây, sequence tăng dần, đoạn liền nhau
  mark = await logLen()
  await player('playVideo()')
  await tick(15000); await waitWatch(mark, 1)
  await tick(15000); entries = beats(await waitWatch(mark, 2))
  await check('4. Nhịp báo theo 15 giây: seq 1, 2; đoạn [0,15] rồi [15,30]; chỉ 4 trường', entries.length === 2 && entries[0].body.sequence_no === 1 && entries[1].body.sequence_no === 2 && entries[0].body.from_seconds === 0 && entries[0].body.to_seconds === 15 && entries[1].body.from_seconds === 15 && entries[1].body.to_seconds === 30 && entries.every((e) => Object.keys(e.body).sort().join() === 'from_seconds,player_state,sequence_no,to_seconds' && e.body.player_state === 'playing'), JSON.stringify(entries.map((e) => e.body)))

  // 5 + 7. Không có hai nhịp báo song song; tua không cộng khoảng nhảy
  await control({ watchBeatDelayMs: 900 })
  mark = await logLen()
  await tick(15000) // seq 3 [30,45] đang chờ phản hồi
  await player('seekTo(70)')
  await tick(1000) // phát hiện tua trong lúc seq 3 chưa xong → chờ, không gửi song song
  await sleep(1500)
  await control({ watchBeatDelayMs: 0 })
  await tick(15000); entries = beats(await waitWatch(mark, 2))
  const ws5 = await watchState()
  await check('5. Không có hai nhịp báo đồng thời (tối đa 1 request chờ)', ws5.maxConcurrent === 1, `maxConcurrent=${ws5.maxConcurrent}`)
  const covers = (await watchState()).log.filter((e) => e.action === 'beat' && e.body?.from_seconds !== null && e.body.from_seconds < 70 && e.body.to_seconds > 46)
  await check('7. Tua 45 → 70: đoạn sau bắt đầu từ ≥ 70, không có đoạn nào phủ khoảng nhảy', entries.length === 2 && entries[0].body.to_seconds === 45 && entries[1].body.from_seconds >= 70 && covers.length === 0, JSON.stringify(entries.map((e) => e.body)))

  // 6. Lỗi mạng rồi 500 → gửi lại NGUYÊN sequence và payload
  await control({ watchBeatQueue: ['network', 'server'] })
  mark = await logLen()
  await tick(15000); await waitWatch(mark, 1)
  await tick(2000); await waitWatch(mark, 2)
  await tick(4000); entries = beats(await waitWatch(mark, 3))
  const bodies = entries.map((e) => JSON.stringify(e.body))
  await check('6. Thử lại sau lỗi mạng/500 giữ nguyên sequence và payload (3 lần cùng nội dung, lần cuối thành công)', entries.length === 3 && new Set(bodies).size === 1 && entries[2].mode === 'normal', JSON.stringify(entries.map((e) => [e.mode, e.body])))

  // 8. Tab ẩn → tạm dừng player, gửi đoạn cuối, ngừng nhịp báo
  mark = await logLen()
  await tick(5000)
  await setHidden(true)
  entries = beats(await waitWatch(mark, 1))
  const hiddenState = await player('state')
  const hiddenNotice = await notice()
  await tick(60000)
  const afterHidden = beats((await watchState()).log.slice(mark))
  await check('8. Tab ẩn: player bị tạm dừng, gửi ngay đoạn cuối (paused), sau đó không còn nhịp báo trong 60 giây', hiddenState === 2 && entries.length === 1 && entries[0].body.player_state === 'paused' && entries[0].body.to_seconds > entries[0].body.from_seconds && afterHidden.length === 1 && hiddenNotice.includes('chuyển sang tab khác'), JSON.stringify({ hiddenState, entries: entries.map((e) => e.body), after: afterHidden.length, hiddenNotice }))

  // 9. Tab hiện lại: KHÔNG tự phát
  mark = await logLen()
  await setHidden(false)
  await tick(15000)
  await check('9. Tab hiện lại: không tự phát, không gửi gì (phiên đã quá hạn → chờ lần phát sau)', (await player('state')) === 2 && (await watchState()).log.length === mark)

  // 10. Keepalive khi tạm dừng (tab hiện) tối đa 10 phút
  mark = await logLen()
  await player('seekTo(0)')
  await player('playVideo()') // phiên đã quá hạn → mở phiên mới
  entries = await waitWatch(mark, 1)
  const reopenedAfterHidden = opens(entries).length === 1
  await tick(15000); await waitWatch(mark, 2)
  await player('pauseVideo()')
  await sleep(200)
  const pauseMark = await logLen()
  for (let i = 0; i < 44; i++) { await tick(15000); await sleep(150) } // 11 phút (chờ từng keepalive về)
  await sleep(300)
  const keepalives = beats((await watchState()).log.slice(pauseMark))
  const late = await logLen()
  for (let i = 0; i < 8; i++) await tick(15000) // thêm 2 phút
  await sleep(300)
  await check('10. Tạm dừng: keepalive (from/to null, paused) mỗi 15 giây, dừng sau 10 phút', reopenedAfterHidden && keepalives.length >= 38 && keepalives.length <= 40 && keepalives.every((e) => e.body.from_seconds === null && e.body.to_seconds === null && e.body.player_state === 'paused') && (await logLen()) === late, `reopen=${reopenedAfterHidden} keepalives=${keepalives.length}`)

  // 11. Superseded → dừng, chờ người dùng bấm
  mark = await logLen()
  await player('playVideo()') // phiên quá hạn → mở phiên mới
  await waitWatch(mark, 1)
  await control({ watchBeatQueue: [conflict('video_watch_session_superseded')] })
  await tick(15000); await waitWatch(mark, 2)
  await waitFor(`(document.querySelector('main [data-testid="video-tracking-notice"]')?.textContent ?? '').includes('Ghi nhận ở tab này')`)
  const beforeIdle = await logLen()
  await tick(30000)
  const idle11 = (await logLen()) === beforeIdle
  const n11 = await notice()
  await clickText('main [data-testid="video-tracking-notice"] button', 'Ghi nhận ở tab này')
  entries = (await waitWatch(beforeIdle, 1))
  await check('11. Superseded: dừng ghi nhận, không tự mở lại; bấm "Ghi nhận ở tab này" → mở phiên mới', idle11 && n11.includes('tab hoặc thiết bị khác') && opens(entries).length === 1, JSON.stringify({ idle11, n11, entries: entries.map((e) => e.action) }))

  // 12. Expired / ended → chỉ mở phiên mới ở lần phát tiếp theo
  const expiredCase = async (code) => {
    const m = await logLen()
    await control({ watchBeatQueue: [conflict(code)] })
    await tick(15000); await waitWatch(m, 1)
    const waitMark = await logLen()
    await tick(15000) // vẫn đang phát nhưng không tự mở phiên
    const quiet = (await logLen()) === waitMark
    const text = await notice()
    await player('pauseVideo()'); await player('playVideo()')
    const after = await waitWatch(waitMark, 1)
    return { quiet, text, reopened: opens(after).length === 1 }
  }
  const expired = await expiredCase('video_watch_session_expired')
  const ended = await expiredCase('video_watch_session_ended')
  await check('12. Expired/ended: thông báo tạm dừng, không tự mở phiên khi đang phát; mở phiên mới ở lần phát tiếp theo', [expired, ended].every((c) => c.quiet && c.reopened && c.text.includes('khi bạn phát lại video')), JSON.stringify({ expired, ended }))

  // 13a. Học liệu ngừng sử dụng (409) → dừng hẳn, vẫn xem được
  mark = await logLen()
  await control({ watchBeatQueue: [{ status: 409, body: { message: 'Học liệu đã ngừng sử dụng nên không thể thực hiện thao tác này.', code: 'course_material_retired' } }] })
  await tick(15000); await waitWatch(mark, 1)
  await tick(30000)
  await check('13a. course_material_retired: hiển thị thông báo backend, ngừng nhịp báo, player vẫn phát', (await logLen()) === mark + 1 && (await notice()).includes('Học liệu đã ngừng sử dụng') && (await player('state')) === 1 && !(await js(`Boolean(document.querySelector('[data-testid="video-player-error"]'))`)))

  // 13b. Enrollment đã hoàn thành (409 khi mở phiên) → không theo dõi, vẫn xem được
  await control({ watchOpenQueue: [{ status: 409, body: { message: 'Bạn đã hoàn thành khóa học nên tiến độ học liệu không còn thay đổi.', code: 'enrollment_completed' } }] })
  mark = await logLen()
  await go('/courses/15/materials/1501')
  await waitFor(`Boolean(document.querySelector('[data-testid="yt-stub"]'))`)
  await waitWatch(mark, 1)
  await waitFor(`(document.querySelector('main [data-testid="video-tracking-notice"]')?.textContent ?? '').includes('Bạn đã hoàn thành khóa học')`)
  const m13 = await logLen()
  await player('playVideo()'); await tick(30000)
  await check('13b. enrollment_completed khi mở phiên: thông báo, không gửi nhịp báo, vẫn phát được', (await logLen()) === m13 && (await player('state')) === 1)

  // 14. 429 → chờ Retry-After rồi gửi lại nguyên văn
  mark = await logLen()
  await go('/courses/15/materials/1501')
  await waitFor(`Boolean(document.querySelector('[data-testid="yt-stub"]'))`)
  await waitWatch(mark, 1)
  await player('seekTo(0)'); await player('playVideo()')
  await control({ watchBeatQueue: [{ status: 429, body: { message: 'Too Many Attempts.' }, headers: { 'Retry-After': '3' } }] })
  mark = await logLen()
  await tick(15000); await waitWatch(mark, 1)
  await tick(2000); await sleep(400)
  const early = beats((await watchState()).log.slice(mark)).length
  await tick(1000); entries = beats(await waitWatch(mark, 2))
  await check('14. 429: không gửi lại trước Retry-After (3 giây); gửi lại đúng payload sau đó', early === 1 && entries.length === 2 && JSON.stringify(entries[0].body) === JSON.stringify(entries[1].body) && entries[1].mode === 'normal', JSON.stringify({ early, entries: entries.map((e) => [e.mode, e.body]) }))

  // 16. Điều hướng SPA → gửi close (sau khi nhịp báo đang chờ đã xong)
  await player('pauseVideo()')
  await sleep(400)
  const sessionsBefore = (await watchState()).sessions.filter((s) => s.status === 'active').map((s) => s.token)
  mark = await logLen()
  await clickText('main nav a', 'Bài sau')
  await waitFor(`location.pathname === '/courses/15/materials/1502'`)
  entries = await waitWatch(mark, 1)
  const closes = entries.filter((e) => e.action === 'close')
  await check('16. Điều hướng SPA sang bài sau → POST close cho phiên đang mở, không chạy song song nhịp báo', closes.length === 1 && sessionsBefore.includes(closes[0].token) && (await watchState()).maxConcurrent === 1 && (await watchState()).sessions.find((s) => s.token === closes[0].token)?.status === 'ended', JSON.stringify({ sessionsBefore, entries: entries.map((e) => [e.action, e.token]) }))

  // 15. completed_now → cập nhật trạng thái + đọc lại khóa học (tiến độ, chứng chỉ)
  mark = await logLen()
  await clickText('main nav a', 'Bài trước')
  await waitFor(`location.pathname === '/courses/15/materials/1501'`)
  await waitFor(`Boolean(document.querySelector('[data-testid="yt-stub"]'))`)
  await waitWatch(mark, 1)
  await player('seekTo(45)'); await player('playVideo()')
  mark = await logLen()
  const t15 = Date.now()
  await tick(15000); entries = beats(await waitWatch(mark, 1))
  await waitFor(`(document.querySelector('main [data-testid="material-completion"]')?.textContent ?? '').includes('Đã hoàn thành')`)
  const courseReloads = (await apiLog()).filter((l) => l.at >= t15 && l.method === 'GET' && l.path === '/api/student/courses/15')
  const panel15 = await js(`document.querySelector('main [data-testid="material-completion"]')?.textContent.replace(/\\s+/g, ' ') ?? ''`)
  await check('15. completed_now: "Đã hoàn thành", đọc lại GET khóa học (có chứng chỉ mới), tiến độ xem ≥ 80%', entries.length >= 1 && entries.some((e) => e.credited > 0) && courseReloads.length >= 1 && panel15.includes('Đã hoàn thành') && (await js(`Number(document.querySelector('[data-testid="video-watch-progress"] [role=progressbar]')?.getAttribute('aria-valuenow'))`)) >= 80, JSON.stringify({ reloads: courseReloads.length, panel15: panel15.slice(0, 200), entries: entries.map((e) => [e.body, e.credited]) }))

  // 17. Lỗi player 150 (không cho nhúng)
  await go('/courses/15/materials/1503')
  await waitFor(`Boolean(document.querySelector('[data-testid="video-player-error"]'))`)
  const err17 = await js(`document.querySelector('[data-testid="video-player-error"]')?.textContent.replace(/\\s+/g, ' ').trim()`)
  await check('17. Lỗi YouTube 150 → thông báo dễ hiểu, trang đọc vẫn hoạt động (tiêu đề, khối hoàn thành)', err17?.includes('không cho phép phát trên trang web khác') && !/\b150\b/.test(err17) && (await js(has('V3 – Video không cho nhúng'))) && (await js(`Boolean(document.querySelector('main [data-testid="material-completion"]'))`)), err17)
  const shot = await send('Page.captureScreenshot', { format: 'png' })
  writeFileSync(join(outDir, 'shots', 's8-player-error.png'), Buffer.from(shot.result.data, 'base64'))

  // 18b, 20. Không lộ URL video; không gọi YouTube thật
  await check('18b. DOM trang lỗi không chứa video_url / URL xem YouTube', !/video_url|youtube\.com\/watch|youtu\.be\//.test(await js('document.documentElement.outerHTML')))
  await check('20. Không gọi YouTube thật: chỉ iframe_api (được thay bằng bản giả), không request YouTube nào khác', blockedYoutube.length === 0 && youtubeRequests.every((u) => /^https:\/\/www\.youtube\.com\/iframe_api/.test(u)), JSON.stringify({ blockedYoutube, youtubeRequests }))

  const relevant = consoleEntries.filter((e) => !/Failed to load resource|net::ERR_|status of (401|403|404|409|422|429|500|504)|CORS|Access-Control/.test(e.text))
  await check('19. Không có lỗi/exception console ngoài lỗi HTTP chủ đích', relevant.length === 0, JSON.stringify(relevant.slice(0, 3)))
} catch (error) {
  console.error('LỖI SCRIPT', error)
  results.push({ name: 'script', ok: false, detail: String(error) })
} finally {
  writeFileSync(join(outDir, 'e2e-s8-results.json'), JSON.stringify({ results, consoleEntries }, null, 2))
  console.log(`\nKết quả: ${results.filter((r) => r.ok).length}/${results.length} đạt`)
  ws.close(); chrome.kill()
}
