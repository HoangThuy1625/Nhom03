import { getCurrentInstance, onBeforeUnmount, readonly, ref } from 'vue'

import {
  WATCH_ERROR,
  classifyWatchError,
  closeWatchSession,
  closeWatchSessionOnPageHide,
  openWatchSession,
  sendHeartbeat,
  toHeartbeatPayload,
} from '@/services/studentVideoWatchService'

/**
 * Ghi nhận thời gian xem video theo phiên do MÁY CHỦ tính (P0.5c V-4B). Frontend chỉ báo "đoạn vừa phát" lấy từ
 * currentTime của player; không tự cộng giây, không tự tính % hay trạng thái hoàn thành.
 *
 * Trạng thái: idle → opening → active (đang phát) ⇄ paused ⇄ hidden (tab ẩn) → closing; kết thúc theo lỗi:
 *   expired    – phiên hết hạn/đã đóng: chỉ mở phiên mới ở LẦN PHÁT TIẾP THEO;
 *   superseded – tab/thiết bị khác đã mở phiên: dừng, chờ người dùng bấm mở lại (resume);
 *   disabled   – enrollment đã hoàn thành / học liệu ngừng sử dụng / khóa học thiếu điều kiện: dừng hẳn, vẫn xem được;
 *   error      – không mở được phiên hoặc lỗi không thể thử lại: vẫn xem được, có nút thử lại (không tự thử vô hạn).
 *
 * Quy tắc gửi:
 *  - Nhịp báo theo heartbeat_interval_seconds của máy chủ; sequence bắt đầu từ 1, tăng dần; MỘT request tại một thời
 *    điểm (đoạn phát sinh trong lúc chờ được gửi ở lần sau).
 *  - Lỗi mạng/5xx/phản hồi sai dạng → gửi lại NGUYÊN sequence và payload (backoff, tối đa MAX_RETRIES lần); 429 → chờ
 *    Retry-After (hoặc mặc định) rồi gửi lại; trong lúc chờ không tạo nhịp báo mới.
 *  - Tua (vị trí lệch khỏi dự kiến) → kết thúc đoạn đang xem tại vị trí trước khi tua và gửi ngay; không cộng khoảng nhảy.
 *  - Tạm dừng/đệm/tab ẩn không sinh đoạn mới. Tạm dừng khi tab hiện: gửi keepalive (from/to null) tối đa 10 phút rồi
 *    dừng; phát lại khi phiên đã quá hạn → mở phiên mới.
 *  - Tab ẩn: tạm dừng player, gửi đoạn cuối (nếu có), ngừng nhịp báo; tab hiện lại: KHÔNG tự phát.
 *  - Unmount/điều hướng SPA: chờ nhịp báo đang gửi xong rồi mới gửi close (kèm đoạn cuối) – không chạy song song.
 *  - pagehide: thử fetch keepalive (best effort), không gửi nếu đang có nhịp báo chờ; phiên tự hết hạn ở máy chủ.
 *
 * Đồng hồ: Date.now/setTimeout; riêng môi trường DEV cho phép kiểm thử E2E thay bằng window.__EDUAI_FAKE_CLOCK__
 * (không có trong bản build production).
 */
export const TRACKER_STATES = Object.freeze([
  'idle',
  'opening',
  'active',
  'paused',
  'hidden',
  'closing',
  'expired',
  'superseded',
  'disabled',
  'error',
])

export const TRACKER_TIMING = Object.freeze({
  positionPollMs: 1000,
  seekToleranceSeconds: 2,
  keepaliveMaxMs: 10 * 60 * 1000,
  retryBaseMs: 2000,
  retryMaxMs: 30000,
  maxRetries: 5,
  rateLimitDefaultMs: 15000,
})

const MAX_SEQUENCE_NO = 1000000
const MIN_SEGMENT_SECONDS = 0.001
/** Trạng thái đang có phiên hợp lệ */
const TRACKING_STATES = ['active', 'paused', 'hidden']
/** Lỗi 409 dừng theo dõi hẳn (vẫn xem được) */
const DISABLING_CODES = [
  WATCH_ERROR.ENROLLMENT_COMPLETED,
  WATCH_ERROR.MATERIAL_RETIRED,
  WATCH_ERROR.REQUIREMENTS_MISSING,
  WATCH_ERROR.NOT_VIDEO,
]

const MESSAGES = {
  openFailed: 'Chưa ghi nhận được tiến độ xem. Bạn vẫn có thể xem video.',
  network: 'Mất kết nối khi ghi nhận tiến độ xem. Đang thử lại…',
  rateLimited: 'Hệ thống đang bận ghi nhận tiến độ. Sẽ thử lại sau ít giây…',
  gaveUp: 'Không ghi nhận được tiến độ xem do lỗi kết nối. Bạn vẫn có thể xem video.',
  superseded:
    'Video đang được xem ở một tab hoặc thiết bị khác nên tiến độ ở đây tạm dừng ghi nhận.',
  expired: 'Phiên ghi nhận đã tạm dừng. Tiến độ sẽ tiếp tục được ghi nhận khi bạn phát lại video.',
  hidden: 'Video đã tạm dừng khi bạn chuyển sang tab khác.',
  sessionLost: 'Phiên ghi nhận không còn hiệu lực. Bạn vẫn có thể xem video.',
}

const realClock = {
  now: () => Date.now(),
  setTimeout: (fn, ms) => window.setTimeout(fn, ms),
  clearTimeout: (id) => window.clearTimeout(id),
}

function resolveClock() {
  if (import.meta.env.DEV && typeof window !== 'undefined' && window.__EDUAI_FAKE_CLOCK__) {
    return window.__EDUAI_FAKE_CLOCK__
  }
  return realClock
}

/**
 * @param {{
 *   courseId: string|number, documentId: string|number,
 *   getPlayer: () => ({ currentTime: () => number|null, playbackRate: () => number, pause: () => void } | null),
 *   initialProgress?: object|null,
 *   onProgress?: (progress: object) => void,
 *   onCompleted?: (progress: object) => void,
 * }} options
 */
export function useVideoWatchTracker({
  courseId,
  documentId,
  getPlayer,
  initialProgress = null,
  onProgress,
  onCompleted,
}) {
  const clock = resolveClock()
  const state = ref('idle')
  const message = ref('')
  const progress = ref(initialProgress)

  /** @type {{ token: string, intervalMs: number, expiresMs: number } | null} */
  let session = null
  let sequence = 0
  let lastContactAt = 0
  let playerState = 'paused'
  /** Đoạn đang phát { from, to } (giây) và mẫu vị trí gần nhất { time, at } */
  let segment = null
  let lastSample = null
  /** Đoạn đã kết thúc, chờ gửi */
  const ready = []
  /** Nhịp báo đã gán sequence nhưng chưa được máy chủ xác nhận – gửi lại nguyên văn */
  let outbox = null
  let inFlight = null
  let flushRequested = false
  let pausedAt = null
  let retries = 0
  let needsNewSession = false
  let opening = null
  let disposed = false
  let listening = false
  let heartbeatTimer = null
  let pollTimer = null
  let retryTimer = null

  const setState = (next) => {
    if (!disposed) state.value = next
  }
  const isHidden = () => typeof document !== 'undefined' && document.visibilityState === 'hidden'
  const tracking = () => session !== null && TRACKING_STATES.includes(state.value)

  function currentTime() {
    try {
      const value = Number(getPlayer()?.currentTime())
      return Number.isFinite(value) && value >= 0 ? value : null
    } catch {
      return null
    }
  }

  function playbackRate() {
    try {
      const value = Number(getPlayer()?.playbackRate())
      return Number.isFinite(value) && value > 0 ? value : 1
    } catch {
      return 1
    }
  }

  function applyProgress(next) {
    progress.value = next
    onProgress?.(next)
  }

  // ---------------------------------------------------------------- hẹn giờ

  function clearTimer(id) {
    if (id !== null) clock.clearTimeout(id)
    return null
  }

  function clearTimers() {
    heartbeatTimer = clearTimer(heartbeatTimer)
    pollTimer = clearTimer(pollTimer)
    retryTimer = clearTimer(retryTimer)
  }

  function scheduleHeartbeat() {
    heartbeatTimer = clearTimer(heartbeatTimer)
    if (disposed || !session || !['active', 'paused'].includes(state.value)) return
    heartbeatTimer = clock.setTimeout(() => {
      heartbeatTimer = null
      pump(true)
    }, session.intervalMs)
  }

  function schedulePoll() {
    pollTimer = clearTimer(pollTimer)
    if (disposed || playerState !== 'playing' || !segment) return
    pollTimer = clock.setTimeout(() => {
      pollTimer = null
      if (playerState !== 'playing' || !segment) return
      if (sample() === 'seek') flushNow()
      schedulePoll()
    }, TRACKER_TIMING.positionPollMs)
  }

  // ---------------------------------------------------------------- đoạn phát

  function beginSegment() {
    const time = currentTime()
    if (time === null) return
    segment = { from: time, to: time }
    lastSample = { time, at: clock.now() }
    schedulePoll()
  }

  function finishSegment(endTime) {
    if (segment && endTime !== undefined && endTime - segment.from >= MIN_SEGMENT_SECONDS) {
      ready.push({ from: segment.from, to: endTime })
    }
    segment = null
  }

  /**
   * Cập nhật đoạn đang phát theo vị trí hiện tại. Vị trí lùi lại hoặc vượt quá dự kiến (theo tốc độ phát + dung sai)
   * là tua: đoạn cũ kết thúc tại mẫu trước, đoạn mới bắt đầu tại vị trí mới – khoảng nhảy không bao giờ được báo.
   * @returns {'ok'|'seek'|null}
   */
  function sample() {
    if (!segment || !lastSample) return null
    const time = currentTime()
    if (time === null) return null
    const now = clock.now()
    const expected = lastSample.time + ((now - lastSample.at) / 1000) * playbackRate()
    if (time < lastSample.time - 0.5 || time > expected + TRACKER_TIMING.seekToleranceSeconds) {
      finishSegment(lastSample.time)
      segment = { from: time, to: time }
      lastSample = { time, at: now }
      return 'seek'
    }
    segment.to = Math.max(segment.to, time)
    lastSample = { time, at: now }
    return 'ok'
  }

  /** Kết thúc đoạn đang phát (khi dừng/ẩn tab/đóng) */
  function closeSegment() {
    if (!segment) return
    sample()
    finishSegment(segment?.to)
    lastSample = null
  }

  /** Gửi phần đã phát của đoạn đang chạy ở mỗi nhịp báo; đoạn tiếp tục từ vị trí hiện tại */
  function cutSegment() {
    if (!segment) return
    sample()
    if (segment && segment.to - segment.from >= MIN_SEGMENT_SECONDS) {
      ready.push({ from: segment.from, to: segment.to })
      segment = { from: segment.to, to: segment.to }
    }
  }

  /** Đoạn kế tiếp cần gửi – gộp các đoạn liền nhau */
  function takeReady() {
    const first = ready.shift()
    if (!first) return null
    while (ready.length && Math.abs(ready[0].from - first.to) < MIN_SEGMENT_SECONDS) {
      first.to = ready.shift().to
    }
    return first
  }

  function payloadState() {
    return ['playing', 'paused', 'buffering', 'ended'].includes(playerState)
      ? playerState
      : 'paused'
  }

  function keepaliveAllowed() {
    if (isHidden() || !['active', 'paused'].includes(state.value)) return false
    if (playerState !== 'paused' && playerState !== 'ended') return true
    return pausedAt !== null && clock.now() - pausedAt < TRACKER_TIMING.keepaliveMaxMs
  }

  /** @param {boolean} allowKeepalive  chỉ nhịp báo theo hẹn giờ mới được gửi keepalive (flush thì không) */
  function nextPayload(allowKeepalive) {
    if (sequence >= MAX_SEQUENCE_NO) return null
    if (playerState === 'playing' && state.value === 'active') cutSegment()
    const part = takeReady()
    if (part) {
      return toHeartbeatPayload({
        sequenceNo: ++sequence,
        playerState: payloadState(),
        fromSeconds: part.from,
        toSeconds: part.to,
      })
    }
    if (allowKeepalive && keepaliveAllowed()) {
      return toHeartbeatPayload({
        sequenceNo: ++sequence,
        playerState: playerState === 'buffering' ? 'buffering' : 'paused',
      })
    }
    return null
  }

  // ---------------------------------------------------------------- gửi nhịp báo

  /** @param {boolean} [fromTimer]  gọi từ hẹn giờ nhịp báo (được phép keepalive) hay flush (chỉ gửi đoạn đã phát) */
  function pump(fromTimer = false) {
    if (disposed || !session) return
    if (inFlight) {
      flushRequested = true
      return
    }
    if (outbox || retryTimer) return
    const payload = nextPayload(fromTimer)
    if (!payload) {
      // Không còn gì để gửi: tạm dừng quá 10 phút hoặc tab ẩn → dừng nhịp báo (phiên tự hết hạn ở máy chủ)
      if (state.value === 'active' || (state.value === 'paused' && keepaliveAllowed()))
        scheduleHeartbeat()
      else heartbeatTimer = clearTimer(heartbeatTimer)
      return
    }
    outbox = { payload }
    transmit()
  }

  function flushNow() {
    if (inFlight) flushRequested = true
    else if (!outbox && !retryTimer) pump()
  }

  function transmit() {
    const current = session
    const pending = outbox
    if (!current || !pending) return
    heartbeatTimer = clearTimer(heartbeatTimer)
    inFlight = sendHeartbeat(courseId, documentId, current.token, pending.payload)
      .then(
        (result) => {
          if (outbox === pending) outbox = null
          retries = 0
          if (session !== current) return
          lastContactAt = clock.now()
          // Chỉ xóa thông báo tạm thời của lần thử lại (không xóa thông báo tab ẩn)
          if (message.value === MESSAGES.network || message.value === MESSAGES.rateLimited) {
            message.value = ''
          }
          applyProgress(result.progress)
          if (result.completedNow) onCompleted?.(result.progress)
        },
        (error) => handleHeartbeatError(error, current, pending),
      )
      .finally(() => {
        inFlight = null
        afterTransmit()
      })
  }

  function afterTransmit() {
    if (disposed || !session || outbox || retryTimer) return
    if (flushRequested || ready.length) {
      flushRequested = false
      pump()
      return
    }
    if (state.value === 'active' || (state.value === 'paused' && keepaliveAllowed()))
      scheduleHeartbeat()
  }

  function scheduleRetry(delayMs) {
    retryTimer = clearTimer(retryTimer)
    retryTimer = clock.setTimeout(() => {
      retryTimer = null
      if (!disposed && session && outbox && !inFlight) transmit()
    }, delayMs)
  }

  function stopTracking(nextState, text) {
    clearTimers()
    session = null
    outbox = null
    ready.length = 0
    segment = null
    lastSample = null
    flushRequested = false
    setState(nextState)
    message.value = text
  }

  function handleHeartbeatError(error, current, pending) {
    if (disposed || session !== current) return
    const info = classifyWatchError(error)
    if (info.kind === 'conflict') {
      if (info.code === WATCH_ERROR.SUPERSEDED)
        return stopTracking('superseded', MESSAGES.superseded)
      if (info.code === WATCH_ERROR.EXPIRED || info.code === WATCH_ERROR.ENDED) {
        needsNewSession = true
        return stopTracking('expired', MESSAGES.expired)
      }
      if (DISABLING_CODES.includes(info.code)) return stopTracking('disabled', info.message)
    }
    if (info.kind === 'validation') {
      // Payload không hợp lệ (lỗi phía client) – bỏ, không gửi lại; tiếp tục ở nhịp sau
      if (outbox === pending) outbox = null
      retries = 0
      return
    }
    if (info.kind === 'not_found' || info.kind === 'unauthorized' || info.kind === 'forbidden') {
      return stopTracking('error', info.kind === 'not_found' ? MESSAGES.sessionLost : info.message)
    }
    // Mạng, 5xx, phản hồi sai dạng, 409 video_watch_conflict, 429 → gửi lại NGUYÊN payload
    if (retries >= TRACKER_TIMING.maxRetries) return stopTracking('error', MESSAGES.gaveUp)
    retries++
    if (info.kind === 'rate_limited') {
      message.value = MESSAGES.rateLimited
      scheduleRetry(info.retryAfterMs ?? TRACKER_TIMING.rateLimitDefaultMs)
      return
    }
    message.value = MESSAGES.network
    scheduleRetry(
      Math.min(TRACKER_TIMING.retryMaxMs, TRACKER_TIMING.retryBaseMs * 2 ** (retries - 1)),
    )
  }

  // ---------------------------------------------------------------- phiên

  function open() {
    if (disposed) return Promise.resolve()
    if (opening) return opening
    clearTimers()
    session = null
    outbox = null
    ready.length = 0
    sequence = 0
    retries = 0
    needsNewSession = false
    flushRequested = false
    setState('opening')
    message.value = ''
    opening = openWatchSession(courseId, documentId)
      .then(
        (result) => {
          if (disposed) {
            closeWatchSession(courseId, documentId, result.sessionToken).catch(() => {})
            return
          }
          session = {
            token: result.sessionToken,
            intervalMs: result.heartbeatIntervalSeconds * 1000,
            expiresMs: result.expiresAfterSeconds * 1000,
          }
          lastContactAt = clock.now()
          applyProgress(result.progress)
          if (isHidden()) {
            setState('hidden')
            return
          }
          if (playerState === 'playing') {
            setState('active')
            beginSegment()
          } else {
            setState('paused')
            pausedAt = clock.now()
          }
          scheduleHeartbeat()
        },
        (error) => {
          if (disposed) return
          const info = classifyWatchError(error)
          const disabling =
            DISABLING_CODES.includes(info.code) &&
            (info.kind === 'conflict' || info.kind === 'validation')
          stopTracking(
            disabling ? 'disabled' : 'error',
            disabling ? info.message : MESSAGES.openFailed,
          )
        },
      )
      .finally(() => {
        opening = null
      })
    return opening
  }

  /** Gọi khi player sẵn sàng */
  function start() {
    addListeners()
    if (state.value === 'idle') return open()
    return Promise.resolve()
  }

  /** Người dùng chủ động mở lại (sau superseded/error) */
  function resume() {
    if (['superseded', 'error', 'expired'].includes(state.value)) return open()
    return Promise.resolve()
  }

  // ---------------------------------------------------------------- sự kiện player / trang

  /** @param {'playing'|'paused'|'buffering'|'ended'|'unstarted'|'cued'} next */
  function handlePlayerState(next) {
    if (disposed || next === 'unstarted' || next === 'cued') return
    const wasPlaying = playerState === 'playing'

    if (next === 'playing') {
      playerState = 'playing'
      if (isHidden()) {
        // Không ghi nhận khi tab ẩn
        getPlayer()?.pause()
        return
      }
      pausedAt = null
      const stale = session !== null && clock.now() - lastContactAt > session.expiresMs
      if (
        state.value === 'expired' ||
        (needsNewSession && state.value !== 'superseded') ||
        (stale && tracking())
      ) {
        open()
        return
      }
      if (!tracking()) return
      setState('active')
      beginSegment()
      if (!heartbeatTimer && !inFlight && !outbox && !retryTimer) scheduleHeartbeat()
      return
    }

    let seeked = false
    if (wasPlaying && segment) {
      seeked = sample() === 'seek'
      finishSegment(segment?.to)
      lastSample = null
    }
    playerState = next
    pollTimer = clearTimer(pollTimer)
    if (!tracking()) return
    if (next === 'paused' || next === 'ended') {
      pausedAt = clock.now()
      if (state.value === 'active') setState('paused')
      if (ready.length) flushNow()
      else if (!heartbeatTimer && !inFlight && !outbox && !retryTimer) scheduleHeartbeat()
    } else if (seeked) {
      flushNow()
    }
  }

  function onVisibilityChange() {
    if (disposed) return
    if (isHidden()) {
      if (playerState === 'playing') {
        closeSegment()
        playerState = 'paused'
        try {
          getPlayer()?.pause()
        } catch {
          /* player chưa sẵn sàng */
        }
      }
      pollTimer = clearTimer(pollTimer)
      if (!tracking()) return
      heartbeatTimer = clearTimer(heartbeatTimer)
      pausedAt = clock.now()
      setState('hidden')
      message.value = MESSAGES.hidden
      if (ready.length) flushNow()
      return
    }
    if (state.value !== 'hidden') return
    // Tab hiện lại: KHÔNG tự phát
    message.value = ''
    setState('paused')
    pausedAt = clock.now()
    if (session && clock.now() - lastContactAt > session.expiresMs) needsNewSession = true
    else if (!inFlight && !outbox && !retryTimer) scheduleHeartbeat()
  }

  function finalPayload() {
    if (outbox) return outbox.payload
    const part = takeReady()
    if (!part) return null
    return toHeartbeatPayload({
      sequenceNo: ++sequence,
      playerState: playerState === 'ended' ? 'ended' : 'paused',
      fromSeconds: part.from,
      toSeconds: part.to,
    })
  }

  function onPageHide() {
    if (disposed || !session) return
    if (playerState === 'playing') closeSegment()
    // Không gửi close song song với nhịp báo đang chờ – phiên sẽ tự hết hạn
    if (!inFlight) closeWatchSessionOnPageHide(courseId, documentId, session.token, finalPayload())
    stopTracking('expired', MESSAGES.expired)
    needsNewSession = true
  }

  function onPageShow(event) {
    if (event.persisted && !disposed && state.value !== 'expired' && session) {
      needsNewSession = true
    }
  }

  function addListeners() {
    if (listening || typeof window === 'undefined') return
    listening = true
    document.addEventListener('visibilitychange', onVisibilityChange)
    window.addEventListener('pagehide', onPageHide)
    window.addEventListener('pageshow', onPageShow)
  }

  function removeListeners() {
    if (!listening) return
    listening = false
    document.removeEventListener('visibilitychange', onVisibilityChange)
    window.removeEventListener('pagehide', onPageHide)
    window.removeEventListener('pageshow', onPageShow)
  }

  /**
   * Dọn dẹp và đóng phiên (best effort): chờ nhịp báo đang gửi xong rồi mới gửi close kèm đoạn cuối – không bao giờ có
   * request close chạy song song với nhịp báo có payload. Không ném lỗi.
   */
  async function dispose() {
    if (disposed) return
    if (playerState === 'playing') closeSegment()
    removeListeners()
    clearTimers()
    state.value = 'closing'
    disposed = true
    const current = session
    session = null
    if (opening) await opening.catch(() => {})
    if (!current) {
      state.value = 'idle'
      return
    }
    if (inFlight) await inFlight.catch(() => {})
    const payload = finalPayload()
    try {
      await closeWatchSession(courseId, documentId, current.token, payload)
    } catch {
      /* best effort – phiên tự hết hạn ở máy chủ */
    }
    state.value = 'idle'
  }

  if (getCurrentInstance()) onBeforeUnmount(() => dispose())

  return {
    state: readonly(state),
    message: readonly(message),
    progress: readonly(progress),
    start,
    resume,
    handlePlayerState,
    dispose,
  }
}
