<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { formatVideoDuration } from '@/config/documentTypes'
import { loadYouTubeIframeApi, YOUTUBE_PLAYER_HOST } from '@/composables/useYouTubeIframeApi'
import { useVideoWatchTracker } from '@/composables/useVideoWatchTracker'

/**
 * Trình phát video YouTube của học liệu khóa học (P0.5c V-4B) + ghi nhận thời gian xem (useVideoWatchTracker).
 *
 * - Chỉ nhận ID video (không có URL) – player nhúng qua youtube-nocookie.com; phát tiếp từ vị trí máy chủ lưu.
 * - Lỗi player (101/150 không cho nhúng, 100 không tồn tại…) hoặc không tải được API → thông báo dễ hiểu, không làm
 *   hỏng trang đọc. Lỗi ghi nhận tiến độ KHÔNG chặn việc xem.
 * - Tiến độ xem (% đã xem, ngưỡng) chỉ hiển thị số máy chủ trả về. Vừa hoàn thành → emit('completed').
 * - Phần tử nhúng do YouTube thay thế được tạo thủ công bên trong khung (Vue không quản lý), nên unmount luôn an toàn.
 */
const props = defineProps({
  courseId: { type: [String, Number], required: true },
  documentId: { type: [String, Number], required: true },
  /** { videoId, durationSeconds } */
  video: { type: Object, required: true },
  /** { watchedSeconds, progressPercent, thresholdPercent, resumePositionSeconds, isCompleted?, countsTowardProgress? } */
  initialProgress: { type: Object, default: null },
  title: { type: String, default: 'Video bài giảng' },
})

const emit = defineEmits(['progress', 'completed'])

const PLAYER_STATE = {
  '-1': 'unstarted',
  0: 'ended',
  1: 'playing',
  2: 'paused',
  3: 'buffering',
  5: 'cued',
}
const ERROR_MESSAGES = {
  2: 'Không phát được video do thông tin video không hợp lệ.',
  5: 'Trình duyệt không phát được video này. Vui lòng thử trình duyệt khác.',
  100: 'Video không tồn tại hoặc đã bị gỡ khỏi YouTube.',
  101: 'Chủ sở hữu video không cho phép phát trên trang web khác. Vui lòng liên hệ quản trị viên khóa học.',
  150: 'Chủ sở hữu video không cho phép phát trên trang web khác. Vui lòng liên hệ quản trị viên khóa học.',
}

const frame = ref(null)
const playerStatus = ref('loading') // loading | ready | playing | paused | buffering | ended | error
const playerError = ref('')
let player = null
let unmounted = false

const tracker = useVideoWatchTracker({
  courseId: props.courseId,
  documentId: props.documentId,
  initialProgress: props.initialProgress,
  getPlayer: () =>
    player && {
      currentTime: () => player.getCurrentTime(),
      playbackRate: () => player.getPlaybackRate(),
      pause: () => player.pauseVideo(),
    },
  onProgress: (progress) => emit('progress', progress),
  onCompleted: (progress) => emit('completed', progress),
})

async function createPlayer() {
  playerStatus.value = 'loading'
  playerError.value = ''
  let YT
  try {
    YT = await loadYouTubeIframeApi()
  } catch {
    if (unmounted) return
    playerStatus.value = 'error'
    playerError.value =
      'Không tải được trình phát YouTube. Vui lòng kiểm tra kết nối mạng rồi thử lại.'
    return
  }
  if (unmounted || !frame.value) return
  const target = document.createElement('div')
  target.className = 'h-full w-full'
  frame.value.replaceChildren(target)
  const resume = props.initialProgress?.resumePositionSeconds
  try {
    player = new YT.Player(target, {
      host: YOUTUBE_PLAYER_HOST,
      videoId: props.video.videoId,
      width: '100%',
      height: '100%',
      playerVars: {
        rel: 0,
        playsinline: 1,
        modestbranding: 1,
        origin: window.location.origin,
        ...(Number.isInteger(resume) && resume > 0 && resume < props.video.durationSeconds - 1
          ? { start: resume }
          : {}),
      },
      events: {
        onReady: () => {
          if (unmounted) return
          playerStatus.value = 'ready'
          tracker.start()
        },
        onStateChange: (event) => {
          const next = PLAYER_STATE[event?.data]
          if (!next || unmounted) return
          if (['playing', 'paused', 'buffering', 'ended'].includes(next)) playerStatus.value = next
          tracker.handlePlayerState(next)
        },
        onError: (event) => {
          if (unmounted) return
          playerStatus.value = 'error'
          playerError.value =
            ERROR_MESSAGES[event?.data] ?? 'Không phát được video. Vui lòng thử lại sau.'
          tracker.handlePlayerState('paused')
        },
      },
    })
  } catch {
    playerStatus.value = 'error'
    playerError.value = 'Không khởi tạo được trình phát video. Vui lòng tải lại trang.'
  }
}

function retryPlayer() {
  destroyPlayer()
  createPlayer()
}

function destroyPlayer() {
  try {
    player?.destroy()
  } catch {
    /* player đã bị hủy */
  }
  player = null
}

onMounted(createPlayer)
onBeforeUnmount(() => {
  unmounted = true
  tracker.dispose()
  destroyPlayer()
})

const watch = computed(() => tracker.progress.value ?? props.initialProgress)
const trackerState = computed(() => tracker.state.value)
const notice = computed(() => {
  switch (trackerState.value) {
    case 'opening':
      return { tone: 'info', text: 'Đang kết nối để ghi nhận tiến độ xem…' }
    case 'superseded':
    case 'error':
    case 'disabled':
      return {
        tone: trackerState.value === 'disabled' ? 'info' : 'warning',
        text: tracker.message.value,
      }
    case 'expired':
    case 'hidden':
      return { tone: 'info', text: tracker.message.value }
    default:
      return tracker.message.value ? { tone: 'warning', text: tracker.message.value } : null
  }
})
const canResume = computed(() => ['superseded', 'error'].includes(trackerState.value))
</script>

<template>
  <section
    class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-md shadow-sm"
    aria-label="Video bài giảng"
    data-testid="video-player"
  >
    <div
      class="relative aspect-video w-full overflow-hidden rounded-lg bg-surface-container-high"
      :data-player-status="playerStatus"
    >
      <div ref="frame" class="absolute inset-0" :title="title" />
      <SkeletonBlock
        v-if="playerStatus === 'loading'"
        class="pointer-events-none absolute inset-0 rounded-none"
        aria-hidden="true"
      />
      <div
        v-if="playerStatus === 'error'"
        class="absolute inset-0 flex flex-col items-center justify-center gap-space-sm bg-surface-container-high p-space-md text-center"
        role="alert"
        data-testid="video-player-error"
      >
        <MaterialIcon name="videocam_off" :size="40" class="text-on-surface-variant" />
        <p class="max-w-md font-body-md text-body-md text-on-surface">{{ playerError }}</p>
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="retryPlayer">
          Thử lại
        </BaseButton>
      </div>
    </div>

    <div class="flex flex-col gap-1" data-testid="video-watch-progress">
      <ProgressBar
        :value="watch?.progressPercent ?? 0"
        label="Đã xem"
        show-value
        size="sm"
        tone="cobalt"
      />
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Đã xem {{ formatVideoDuration(watch?.watchedSeconds ?? 0) }} /
        {{ formatVideoDuration(video.durationSeconds) }}
        <template v-if="watch?.thresholdPercent">
          · cần xem {{ watch.thresholdPercent }}% để hoàn thành
        </template>
      </p>
    </div>

    <BaseAlert v-if="notice" :tone="notice.tone" data-testid="video-tracking-notice">
      {{ notice.text }}
      <div v-if="canResume" class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="sync" @click="tracker.resume()">
          {{ trackerState === 'superseded' ? 'Ghi nhận ở tab này' : 'Thử ghi nhận lại' }}
        </BaseButton>
      </div>
    </BaseAlert>
  </section>
</template>
