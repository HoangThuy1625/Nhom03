import { InvalidResponseError } from './apiError'
import { normalizeCourseApiError } from './courseApiError'
import { ensureCsrf } from './csrf'
import http from './http'

/**
 * Theo dõi thời gian xem video của sinh viên (backend P0.5c V-3B-3 – StudentVideoWatchController; auth:sanctum +
 * role:student). Máy chủ là bên DUY NHẤT tính thời gian trôi qua, số giây được cộng, % đã xem và trạng thái hoàn thành;
 * client chỉ khai sequence_no, player_state và đoạn vừa phát [from_seconds, to_seconds].
 *
 *   POST /student/courses/{c}/materials/{d}/watch-sessions                       (throttle 20/phút)
 *        → 201 { data: { session_token, heartbeat_interval_seconds, expires_after_seconds, max_playback_rate,
 *                        video: { video_id, duration_seconds }, progress } }
 *   POST …/watch-sessions/{token}/heartbeats  { sequence_no, player_state, from_seconds, to_seconds } (60/phút)
 *        → 200 { data: { result, credited_seconds, completed_now, progress } }
 *   POST …/watch-sessions/{token}/close       {} | { sequence_no, player_state, from_seconds, to_seconds }
 *        → 200 { data: { status, credited_seconds, progress } } (idempotent)
 *   progress = { watched_seconds, progress_percent, threshold_percent, is_completed, counts_toward_progress,
 *                resume_position_seconds }
 *
 * Lỗi: 404 (không được xem / token sai) · 422 course_material_not_video hoặc lỗi theo trường · 409
 * video_watch_session_superseded | _expired | _ended, enrollment_completed, course_material_retired,
 * course_completion_requirements_missing, video_watch_conflict · 429.
 *
 * Mọi phản hồi được chuẩn hóa theo allowlist; không có URL video nào (backend không bao giờ trả video_url cho sinh viên).
 */
export const WATCH_ERROR = Object.freeze({
  SUPERSEDED: 'video_watch_session_superseded',
  EXPIRED: 'video_watch_session_expired',
  ENDED: 'video_watch_session_ended',
  CONFLICT: 'video_watch_conflict',
  ENROLLMENT_COMPLETED: 'enrollment_completed',
  MATERIAL_RETIRED: 'course_material_retired',
  REQUIREMENTS_MISSING: 'course_completion_requirements_missing',
  NOT_VIDEO: 'course_material_not_video',
})

export const PLAYER_STATES = Object.freeze(['playing', 'paused', 'buffering', 'ended'])

const RESULTS = ['accepted', 'clamped', 'rejected', 'keepalive', 'duplicate']
const SESSION_STATUSES = ['active', 'ended', 'expired', 'superseded']
const VIDEO_ID_PATTERN = /^[A-Za-z0-9_-]{11}$/
const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i
/** Khớp giới hạn backend (VideoSegments::MAX_DURATION_SECONDS) */
const MAX_POSITION_SECONDS = 14400

const isCount = (value) => Number.isInteger(value) && value >= 0
const isPercent = (value) => Number.isInteger(value) && value >= 0 && value <= 100

function watchPath(courseId, documentId, suffix = '') {
  return `/student/courses/${encodeURIComponent(courseId)}/materials/${encodeURIComponent(documentId)}/watch-sessions${suffix}`
}

/** ID video YouTube hợp lệ (11 ký tự) hoặc null – dùng chung với chuẩn hóa học liệu */
export function toVideoId(value) {
  return typeof value === 'string' && VIDEO_ID_PATTERN.test(value) ? value : null
}

/**
 * Khối video { video_id, duration_seconds } → { videoId, durationSeconds } | null. Không giữ bất kỳ URL nào.
 */
export function toVideo(raw) {
  if (!raw || typeof raw !== 'object') return null
  const videoId = toVideoId(raw.video_id)
  const duration = raw.duration_seconds
  if (!videoId || !Number.isInteger(duration) || duration < 1 || duration > MAX_POSITION_SECONDS)
    return null
  return { videoId, durationSeconds: duration }
}

/**
 * Tiến độ xem (phần số) – dùng cho cả khối progress của API theo dõi và video_progress của API danh sách học liệu.
 * @returns {{ watchedSeconds: number, progressPercent: number, thresholdPercent: number|null,
 *   resumePositionSeconds: number|null } | null}
 */
export function toWatchNumbers(raw) {
  if (!raw || typeof raw !== 'object') return null
  const threshold = raw.threshold_percent
  const resume = raw.resume_position_seconds
  if (!isCount(raw.watched_seconds) || !isPercent(raw.progress_percent)) return null
  if (threshold !== null && !(Number.isInteger(threshold) && threshold >= 1 && threshold <= 100))
    return null
  if (resume !== null && resume !== undefined && !isCount(resume)) return null
  return {
    watchedSeconds: raw.watched_seconds,
    progressPercent: raw.progress_percent,
    thresholdPercent: threshold,
    resumePositionSeconds: resume ?? null,
  }
}

/** Khối progress đầy đủ của API theo dõi */
function toWatchProgress(raw) {
  const numbers = toWatchNumbers(raw)
  if (
    !numbers ||
    typeof raw.is_completed !== 'boolean' ||
    typeof raw.counts_toward_progress !== 'boolean'
  ) {
    throw new InvalidResponseError()
  }
  return {
    ...numbers,
    isCompleted: raw.is_completed,
    countsTowardProgress: raw.counts_toward_progress,
  }
}

/** Vị trí phát (giây) làm tròn 3 chữ số thập phân, trong 0–14.400 – khớp validation backend */
function position(value) {
  if (value === null || value === undefined) return null
  const number = Math.min(MAX_POSITION_SECONDS, Math.max(0, Number(value)))
  if (!Number.isFinite(number)) return null
  return Math.round(number * 1000) / 1000
}

/**
 * Payload nhịp báo – CHỈ 4 trường backend cho phép (không bao giờ gửi elapsed, credited, progress…).
 * @param {{ sequenceNo: number, playerState: string, fromSeconds: number|null, toSeconds: number|null }} segment
 */
export function toHeartbeatPayload({
  sequenceNo,
  playerState,
  fromSeconds = null,
  toSeconds = null,
}) {
  const from = position(fromSeconds)
  const to = position(toSeconds)
  const paired = from !== null && to !== null
  return {
    sequence_no: sequenceNo,
    player_state: PLAYER_STATES.includes(playerState) ? playerState : 'paused',
    from_seconds: paired ? from : null,
    to_seconds: paired ? to : null,
  }
}

export async function openWatchSession(courseId, documentId) {
  await ensureCsrf()
  const response = await http.post(watchPath(courseId, documentId))
  const raw = response.data?.data
  if (response.status !== 201 || !raw || typeof raw !== 'object') throw new InvalidResponseError()
  const video = toVideo(raw.video)
  const interval = raw.heartbeat_interval_seconds
  const expires = raw.expires_after_seconds
  const rate = raw.max_playback_rate
  if (
    typeof raw.session_token !== 'string' ||
    !UUID_PATTERN.test(raw.session_token) ||
    !Number.isInteger(interval) ||
    interval < 1 ||
    interval > 300 ||
    !Number.isInteger(expires) ||
    expires <= interval ||
    typeof rate !== 'number' ||
    rate <= 0 ||
    !video
  ) {
    throw new InvalidResponseError()
  }
  return {
    sessionToken: raw.session_token,
    heartbeatIntervalSeconds: interval,
    expiresAfterSeconds: expires,
    maxPlaybackRate: rate,
    video,
    progress: toWatchProgress(raw.progress),
  }
}

/**
 * @param {ReturnType<typeof toHeartbeatPayload>} payload  payload đã dựng sẵn – gửi lại nguyên văn khi thử lại
 */
export async function sendHeartbeat(courseId, documentId, sessionToken, payload) {
  await ensureCsrf()
  const response = await http.post(
    watchPath(courseId, documentId, `/${encodeURIComponent(sessionToken)}/heartbeats`),
    payload,
  )
  const raw = response.data?.data
  if (
    response.status !== 200 ||
    !raw ||
    !RESULTS.includes(raw.result) ||
    !isCount(raw.credited_seconds) ||
    typeof raw.completed_now !== 'boolean'
  ) {
    throw new InvalidResponseError()
  }
  return {
    result: raw.result,
    creditedSeconds: raw.credited_seconds,
    completedNow: raw.completed_now,
    progress: toWatchProgress(raw.progress),
  }
}

/**
 * @param {ReturnType<typeof toHeartbeatPayload>|null} payload  đoạn cuối (tùy chọn)
 */
export async function closeWatchSession(courseId, documentId, sessionToken, payload = null) {
  await ensureCsrf()
  const response = await http.post(
    watchPath(courseId, documentId, `/${encodeURIComponent(sessionToken)}/close`),
    payload ?? {},
  )
  const raw = response.data?.data
  if (
    response.status !== 200 ||
    !raw ||
    !SESSION_STATUSES.includes(raw.status) ||
    !isCount(raw.credited_seconds)
  ) {
    throw new InvalidResponseError()
  }
  return {
    status: raw.status,
    creditedSeconds: raw.credited_seconds,
    progress: toWatchProgress(raw.progress),
  }
}

function xsrfToken() {
  const cookie = document.cookie
    .split(';')
    .map((item) => item.trim())
    .find((item) => item.startsWith('XSRF-TOKEN='))
  return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : null
}

/**
 * Đóng phiên khi trang bị ẩn/đóng hẳn (pagehide) – BEST EFFORT: fetch keepalive kèm cookie và header CSRF. Trình duyệt
 * có thể không gửi (preflight CORS với keepalive, giới hạn kích thước, CSRF hết hạn…) → không bao giờ ném lỗi; phiên
 * sẽ tự hết hạn ở máy chủ. Không dùng sendBeacon vì không đặt được header CSRF.
 * @returns {boolean} đã gửi được request (không có nghĩa máy chủ đã đóng phiên)
 */
export function closeWatchSessionOnPageHide(courseId, documentId, sessionToken, payload = null) {
  try {
    const token = xsrfToken()
    if (!token || typeof fetch !== 'function') return false
    const base = new URL(http.defaults.baseURL ?? '/', window.location.origin)
    const path = watchPath(courseId, documentId, `/${encodeURIComponent(sessionToken)}/close`)
    const url = `${base.href.replace(/\/$/, '')}${path}`
    fetch(url, {
      method: 'POST',
      keepalive: true,
      credentials: 'include',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-XSRF-TOKEN': token,
      },
      body: JSON.stringify(payload ?? {}),
    }).catch(() => {})
    return true
  } catch {
    return false
  }
}

/**
 * Phân loại lỗi để tracker quyết định: dừng hẳn, chờ lần phát sau, thử lại cùng payload, hay bỏ payload.
 * @returns {{ kind: 'conflict'|'validation'|'rate_limited'|'network'|'server'|'not_found'|'unauthorized'|'forbidden'|'invalid_response'|'unknown',
 *   code: string|null, status: number, message: string, retryAfterMs: number|null }}
 */
export function classifyWatchError(error) {
  const normalized = normalizeCourseApiError(error, {
    notFoundMessage: 'Không tìm thấy học liệu hoặc phiên xem video.',
  })
  const status = normalized.status
  let kind
  if (normalized.kind === 'invalid_response') kind = 'invalid_response'
  else if (!error?.response) kind = 'network'
  else if (status === 409) kind = 'conflict'
  else if (status === 404) kind = 'not_found'
  else if (status === 422) kind = 'validation'
  else if (status === 429) kind = 'rate_limited'
  else if (status === 401 || status === 419) kind = 'unauthorized'
  else if (status === 403) kind = 'forbidden'
  else if (status >= 500) kind = 'server'
  else kind = 'unknown'

  let retryAfterMs = null
  if (kind === 'rate_limited') {
    const header = Number(error?.response?.headers?.['retry-after'])
    if (Number.isFinite(header) && header > 0) retryAfterMs = Math.min(header, 120) * 1000
  }
  return { kind, code: normalized.code, status, message: normalized.message, retryAfterMs }
}
