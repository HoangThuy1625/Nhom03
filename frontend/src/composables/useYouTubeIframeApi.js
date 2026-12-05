/**
 * Nạp YouTube IFrame Player API đúng MỘT lần cho cả ứng dụng (không dùng package npm).
 *
 * - Script chính thức `https://www.youtube.com/iframe_api` chỉ được chèn một lần; mọi component dùng chung một Promise.
 * - Player nhúng qua host `https://www.youtube-nocookie.com` (chế độ bảo mật nâng cao – hạn chế cookie theo dõi).
 * - Lỗi tải script hoặc quá thời gian → Promise bị từ chối, trạng thái được đặt lại để lần sau có thể thử lại;
 *   callback toàn cục `onYouTubeIframeAPIReady` được khôi phục về giá trị trước đó.
 */
export const YOUTUBE_IFRAME_API_SRC = 'https://www.youtube.com/iframe_api'
export const YOUTUBE_PLAYER_HOST = 'https://www.youtube-nocookie.com'
export const YOUTUBE_API_TIMEOUT_MS = 15000

let pending = null

export function loadYouTubeIframeApi({ timeoutMs = YOUTUBE_API_TIMEOUT_MS } = {}) {
  if (window.YT?.Player) return Promise.resolve(window.YT)
  if (pending) return pending

  pending = new Promise((resolve, reject) => {
    const previousReady = window.onYouTubeIframeAPIReady
    let script = document.querySelector(`script[src="${YOUTUBE_IFRAME_API_SRC}"]`)
    let timer = null

    const cleanup = () => {
      window.clearTimeout(timer)
      script?.removeEventListener('error', onError)
      if (window.onYouTubeIframeAPIReady === onReady) window.onYouTubeIframeAPIReady = previousReady
    }
    const fail = (reason) => {
      cleanup()
      pending = null
      reject(new Error(reason))
    }
    function onReady() {
      cleanup()
      if (typeof previousReady === 'function') previousReady()
      if (window.YT?.Player) resolve(window.YT)
      else fail('youtube_api_invalid')
    }
    function onError() {
      script?.remove()
      script = null
      fail('youtube_api_load_failed')
    }

    window.onYouTubeIframeAPIReady = onReady
    if (!script) {
      script = document.createElement('script')
      script.src = YOUTUBE_IFRAME_API_SRC
      script.async = true
      document.head.appendChild(script)
    }
    script.addEventListener('error', onError)
    timer = window.setTimeout(() => fail('youtube_api_timeout'), timeoutMs)
  })
  return pending
}

export function useYouTubeIframeApi() {
  return { load: loadYouTubeIframeApi, host: YOUTUBE_PLAYER_HOST }
}
