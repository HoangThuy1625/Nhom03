<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import ChatConversationList from '@/components/features/chat/ChatConversationList.vue'
import ChatMessageBubble from '@/components/features/chat/ChatMessageBubble.vue'
import { listMyCourses } from '@/services/studentCourseService'
import {
  CHAT_QUESTION_MAX_LENGTH,
  createConversation,
  getConversation,
  listConversations,
  normalizeChatApiError,
  sendMessage,
} from '@/services/studentChatService'

/**
 * Trợ lý AI hỏi đáp học liệu (/chat, CHATBOT-MVP). Khung chat theo Stitch "Tổng quan trợ lý học tập AI" (header
 * navy, thân bong bóng, gợi ý nhanh, ô nhập); cột trái là danh sách cuộc trò chuyện + tạo mới theo khóa học đã ghi danh.
 *
 * - URL ?c=<id> là cuộc trò chuyện đang mở (nguồn sự thật); chỉ request mới nhất cập nhật khung chat.
 * - Mỗi lần chỉ gửi MỘT câu hỏi (chặn gửi trùng); Enter gửi, Shift+Enter xuống dòng, bỏ qua Enter khi đang gõ bộ gõ
 *   tiếng Việt (isComposing).
 * - Máy chủ chỉ lưu cặp hỏi–đáp khi AI trả lời thành công → khi lỗi, câu hỏi được trả lại ô nhập để gửi lại.
 */
const route = useRoute()
const router = useRouter()

const QUICK_PROMPTS = Object.freeze([
  { icon: '📝', label: 'Giải thích khái niệm', text: 'Giải thích khái niệm ' },
  { icon: '🔍', label: 'So sánh hai nội dung', text: 'So sánh ' },
  { icon: '🎯', label: 'Cho ví dụ minh họa', text: 'Cho ví dụ minh họa về ' },
])

// ---- Khóa học đã ghi danh (để tạo cuộc trò chuyện) ----
const courses = ref([])
const coursesStatus = ref('loading')
const selectedCourseId = ref('')
const courseOptions = computed(() =>
  courses.value.map((course) => ({ value: course.id, label: course.title })),
)

// ---- Danh sách cuộc trò chuyện ----
const conversations = ref([])
const listStatus = ref('loading')
const listError = ref('')

// ---- Cuộc trò chuyện đang mở ----
const conversation = ref(null)
const detailStatus = ref('idle')
const detailError = ref('')
let detailRequestId = 0

// ---- Gửi câu hỏi / tạo mới ----
const draft = ref('')
const sending = ref(false)
const pendingQuestion = ref(null) // { conversationId, content }
const sendError = ref('')
const creating = ref(false)
const createError = ref('')

const messagesContainer = ref(null)
const composer = ref(null)
let unmounted = false
let focusComposerOnReady = null // id hội thoại vừa tạo: focus ô nhập khi đã tải xong

const activeId = computed(() => {
  const id = Number.parseInt(route.query.c, 10)
  return Number.isInteger(id) && id > 0 ? id : null
})

const visiblePending = computed(() =>
  pendingQuestion.value && pendingQuestion.value.conversationId === conversation.value?.id
    ? pendingQuestion.value
    : null,
)

const canSend = computed(
  () =>
    detailStatus.value === 'ready' &&
    !sending.value &&
    draft.value.trim() !== '' &&
    draft.value.length <= CHAT_QUESTION_MAX_LENGTH,
)

async function loadCourses() {
  coursesStatus.value = 'loading'
  try {
    // Tối đa 50 khóa học gần nhất (giới hạn per_page của API)
    const result = await listMyCourses({ page: 1, perPage: 50 })
    if (unmounted) return
    courses.value = result.items
    if (!selectedCourseId.value && courses.value.length)
      selectedCourseId.value = courses.value[0].id
    coursesStatus.value = 'ready'
  } catch {
    if (unmounted) return
    coursesStatus.value = 'error'
  }
}

async function loadConversations() {
  listStatus.value = 'loading'
  try {
    const items = await listConversations()
    if (unmounted) return
    conversations.value = items
    listStatus.value = 'ready'
  } catch (error) {
    if (unmounted) return
    listError.value = normalizeChatApiError(error).message
    listStatus.value = 'error'
  }
}

async function loadConversation(id) {
  const current = ++detailRequestId
  sendError.value = ''
  if (id === null) {
    conversation.value = null
    detailStatus.value = 'idle'
    return
  }
  detailStatus.value = 'loading'
  try {
    const result = await getConversation(id)
    if (current !== detailRequestId) return // bỏ kết quả của request cũ
    conversation.value = result
    detailStatus.value = 'ready'
    scrollToBottom()
    if (focusComposerOnReady === id) {
      // Ô nhập chỉ bật sau khi hội thoại tải xong
      focusComposerOnReady = null
      nextTick(() => composer.value?.focus())
    }
  } catch (error) {
    if (current !== detailRequestId) return
    conversation.value = null
    detailError.value = normalizeChatApiError(error).message
    detailStatus.value = 'error'
  }
}

function selectConversation(id) {
  if (id === activeId.value) return
  router.replace({ query: { ...route.query, c: String(id) } })
}

async function startConversation() {
  if (creating.value || !selectedCourseId.value) return
  creating.value = true
  createError.value = ''
  try {
    const created = await createConversation({ courseId: Number(selectedCourseId.value) })
    if (unmounted) return
    conversations.value = [created, ...conversations.value.filter((item) => item.id !== created.id)]
    focusComposerOnReady = created.id
    selectConversation(created.id)
  } catch (error) {
    if (unmounted) return
    createError.value = normalizeChatApiError(error).message
  } finally {
    creating.value = false
  }
}

/** Cập nhật mục trong danh sách sau khi gửi thành công và đưa lên đầu (mới cập nhật trước) */
function touchConversation(id, updatedAt) {
  const item = conversations.value.find((entry) => entry.id === id)
  if (!item) return
  const updated = {
    ...item,
    updatedAt: updatedAt ?? item.updatedAt,
    messagesCount: item.messagesCount === null ? null : item.messagesCount + 2,
  }
  conversations.value = [updated, ...conversations.value.filter((entry) => entry.id !== id)]
}

async function submitQuestion() {
  if (!canSend.value) return
  const target = conversation.value
  const content = draft.value.trim()
  sending.value = true
  sendError.value = ''
  pendingQuestion.value = { conversationId: target.id, content }
  draft.value = ''
  scrollToBottom()
  try {
    const result = await sendMessage(target.id, content)
    if (unmounted) return
    // Người dùng có thể đã chuyển sang cuộc trò chuyện khác trong lúc chờ: chỉ ghép vào đúng hội thoại
    if (conversation.value?.id === target.id) {
      conversation.value = {
        ...conversation.value,
        messages: [...conversation.value.messages, result.userMessage, result.assistantMessage],
      }
    }
    touchConversation(target.id, result.assistantMessage.createdAt)
  } catch (error) {
    if (unmounted) return
    const apiError = normalizeChatApiError(error)
    if (conversation.value?.id === target.id) {
      sendError.value = apiError.message
      // Máy chủ không lưu câu hỏi khi lỗi → trả lại ô nhập (nếu người dùng chưa gõ nội dung mới)
      if (draft.value.trim() === '') draft.value = content
    }
  } finally {
    if (!unmounted) {
      sending.value = false
      pendingQuestion.value = null
      scrollToBottom()
    }
  }
}

function onComposerKeydown(event) {
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return
  event.preventDefault()
  submitQuestion()
}

function applyQuickPrompt(prompt) {
  if (detailStatus.value !== 'ready' || sending.value) return
  draft.value = prompt.text
  nextTick(() => {
    const element = composer.value
    if (!element) return
    element.focus()
    element.setSelectionRange(element.value.length, element.value.length)
  })
}

function scrollToBottom() {
  nextTick(() => {
    const element = messagesContainer.value
    if (element) element.scrollTop = element.scrollHeight
  })
}

watch(activeId, (id) => loadConversation(id), { immediate: true })

onMounted(() => {
  loadConversations()
  loadCourses()
})

onBeforeUnmount(() => {
  unmounted = true
  detailRequestId++
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Trợ lý AI</h1>
      <p class="max-w-2xl font-body-md text-body-md text-on-surface-variant">
        Hỏi đáp dựa trên học liệu của các khóa học bạn đã đăng ký. Câu trả lời do AI tạo, hãy đối
        chiếu với học liệu được trích dẫn.
      </p>
    </header>

    <div class="grid grid-cols-1 items-start gap-gutter-lg lg:grid-cols-12">
      <!-- Cột trái: tạo mới + danh sách cuộc trò chuyện -->
      <aside class="space-y-space-md lg:col-span-4">
        <section
          class="space-y-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm"
          aria-labelledby="chat-new-heading"
        >
          <h2
            id="chat-new-heading"
            class="flex items-center gap-space-xs font-headline-sm text-headline-sm text-on-surface"
          >
            <MaterialIcon name="add_comment" :size="20" class="text-secondary" />
            Cuộc trò chuyện mới
          </h2>
          <SkeletonBlock v-if="coursesStatus === 'loading'" class="h-11 rounded-lg" />
          <BaseAlert v-else-if="coursesStatus === 'error'" tone="error">
            Không tải được khóa học của bạn.
            <button type="button" class="font-semibold underline" @click="loadCourses">
              Thử lại
            </button>
          </BaseAlert>
          <template v-else-if="courses.length">
            <BaseSelect
              v-model="selectedCourseId"
              label="Khóa học"
              :options="courseOptions"
              data-testid="chat-course-select"
            />
            <BaseButton
              variant="dark"
              icon-left="auto_awesome"
              block
              :loading="creating"
              :disabled="!selectedCourseId"
              data-testid="chat-create"
              @click="startConversation"
            >
              Bắt đầu hỏi AI
            </BaseButton>
            <p v-if="createError" class="text-[12px] leading-4 text-error" role="alert">
              {{ createError }}
            </p>
          </template>
          <p v-else class="font-body-sm text-body-sm text-on-surface-variant">
            Bạn chưa đăng ký khóa học nào.
            <RouterLink :to="{ name: 'courses' }" class="font-semibold text-secondary">
              Xem danh mục khóa học
            </RouterLink>
          </p>
        </section>

        <section
          class="rounded-xl bg-surface-container-lowest py-space-md shadow-sm"
          aria-labelledby="chat-list-heading"
        >
          <p
            id="chat-list-heading"
            class="mb-space-xs px-space-md font-label-sm text-label-sm tracking-wider text-outline uppercase"
          >
            Cuộc trò chuyện của bạn
          </p>
          <div class="px-space-sm">
            <div v-if="listStatus === 'loading'" class="space-y-2 px-space-sm" aria-busy="true">
              <SkeletonBlock v-for="index in 3" :key="index" class="h-14 rounded-xl" />
            </div>
            <BaseAlert v-else-if="listStatus === 'error'" tone="error" class="mx-space-sm">
              {{ listError }}
              <button type="button" class="font-semibold underline" @click="loadConversations">
                Thử lại
              </button>
            </BaseAlert>
            <p
              v-else-if="conversations.length === 0"
              class="px-space-md py-space-sm font-body-sm text-body-sm text-on-surface-variant"
            >
              Chưa có cuộc trò chuyện nào.
            </p>
            <ChatConversationList
              v-else
              :conversations="conversations"
              :active-id="activeId"
              @select="selectConversation"
            />
          </div>
        </section>
      </aside>

      <!-- Khung chat (Stitch) -->
      <section
        class="flex h-[min(760px,calc(100dvh-7rem))] min-h-[520px] flex-col overflow-hidden rounded-xl bg-surface-container-lowest shadow-md lg:col-span-8"
        aria-label="Khung trò chuyện với trợ lý AI"
      >
        <div
          class="flex items-center justify-between gap-space-sm bg-primary-container p-space-md text-on-primary-container"
        >
          <div class="flex min-w-0 items-center gap-space-sm">
            <div
              class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-gradient-to-tr from-secondary to-secondary-container text-white shadow-sm"
              aria-hidden="true"
            >
              <MaterialIcon name="smart_toy" :size="22" />
            </div>
            <div class="min-w-0">
              <div class="flex min-w-0 items-center gap-1.5">
                <h2 class="font-headline-sm text-headline-sm font-bold text-white">
                  EduAI Tutor Copilot
                </h2>
                <span
                  v-if="conversation"
                  class="truncate rounded bg-secondary/40 px-1.5 text-[10px] font-bold text-secondary-fixed uppercase"
                  data-testid="chat-course-badge"
                >
                  {{ conversation.course.title }}
                </span>
              </div>
              <p class="truncate font-label-sm text-label-sm text-primary-fixed-dim">
                {{ conversation ? conversation.title : 'Trả lời dựa trên học liệu khóa học' }}
              </p>
            </div>
          </div>
          <button
            v-if="activeId"
            type="button"
            class="rounded-lg p-1.5 text-primary-fixed-dim transition-colors hover:bg-surface-container-lowest/10 hover:text-white disabled:opacity-50"
            title="Tải lại cuộc trò chuyện"
            aria-label="Tải lại cuộc trò chuyện"
            :disabled="sending || detailStatus === 'loading'"
            @click="loadConversation(activeId)"
          >
            <MaterialIcon name="refresh" :size="20" />
          </button>
        </div>

        <div
          ref="messagesContainer"
          class="flex-1 space-y-space-md overflow-y-auto bg-surface-container-low/40 p-space-md"
          data-testid="chat-messages"
          aria-live="polite"
        >
          <div v-if="detailStatus === 'loading'" class="space-y-space-md" aria-busy="true">
            <SkeletonBlock class="h-16 w-3/4 rounded-2xl" />
            <SkeletonBlock class="ml-auto h-12 w-1/2 rounded-2xl" />
            <SkeletonBlock class="h-24 w-4/5 rounded-2xl" />
          </div>
          <BaseAlert
            v-else-if="detailStatus === 'error'"
            tone="error"
            title="Không mở được cuộc trò chuyện"
          >
            {{ detailError }}
          </BaseAlert>
          <EmptyState
            v-else-if="detailStatus === 'idle'"
            icon="smart_toy"
            title="Chọn hoặc tạo một cuộc trò chuyện"
            description="Mỗi cuộc trò chuyện gắn với một khóa học; trợ lý chỉ trả lời dựa trên học liệu của khóa học đó."
          />
          <template v-else-if="conversation">
            <div
              v-if="conversation.messages.length === 0 && !visiblePending"
              class="flex items-start gap-space-sm"
            >
              <div
                class="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-secondary text-on-secondary shadow-sm"
                aria-hidden="true"
              >
                <MaterialIcon name="smart_toy" :size="18" />
              </div>
              <div
                class="max-w-[85%] rounded-2xl rounded-tl-sm bg-surface-container-lowest p-space-md font-body-sm text-body-sm text-on-surface shadow-sm"
              >
                Chào bạn! 👋 Hãy đặt câu hỏi về nội dung khóa học
                <strong>{{ conversation.course.title }}</strong
                >. Mình sẽ trả lời dựa trên học liệu văn bản của khóa và ghi rõ nguồn; nếu học liệu
                không có thông tin, mình sẽ nói rõ là chưa tìm thấy.
              </div>
            </div>
            <ChatMessageBubble
              v-for="message in conversation.messages"
              :key="message.id"
              :message="message"
              :course-id="conversation.course.id"
            />
            <template v-if="visiblePending">
              <ChatMessageBubble
                :message="{ id: 0, role: 'user', content: visiblePending.content, sources: [] }"
                :course-id="conversation.course.id"
                pending
              />
              <div class="flex items-start gap-space-sm" data-testid="chat-typing">
                <div
                  class="mt-1 flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-secondary text-on-secondary shadow-sm"
                  aria-hidden="true"
                >
                  <MaterialIcon name="smart_toy" :size="18" />
                </div>
                <div
                  class="flex items-center gap-1 rounded-2xl rounded-tl-sm bg-surface-container-lowest px-space-md py-3 shadow-sm"
                  role="status"
                >
                  <span class="sr-only">Trợ lý AI đang soạn câu trả lời</span>
                  <span class="h-2 w-2 animate-pulse rounded-full bg-secondary"></span>
                  <span
                    class="h-2 w-2 animate-pulse rounded-full bg-secondary [animation-delay:150ms]"
                  ></span>
                  <span
                    class="h-2 w-2 animate-pulse rounded-full bg-secondary [animation-delay:300ms]"
                  ></span>
                </div>
              </div>
            </template>
          </template>
        </div>

        <!-- Gợi ý nhanh (điền sẵn đầu câu hỏi, không tự gửi) -->
        <div
          v-if="detailStatus === 'ready'"
          class="space-y-1.5 bg-surface-container-lowest px-space-md py-space-xs"
        >
          <p class="flex items-center gap-1 font-label-sm text-label-sm text-outline">
            <MaterialIcon name="tips_and_updates" :size="14" class="text-secondary" />
            Gợi ý câu hỏi nhanh:
          </p>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="prompt in QUICK_PROMPTS"
              :key="prompt.label"
              type="button"
              class="flex items-center gap-1 rounded-full bg-surface-container-low px-space-sm py-1 text-left font-label-sm text-label-sm text-on-surface transition-colors hover:bg-secondary hover:text-on-secondary disabled:opacity-50"
              :disabled="sending"
              @click="applyQuickPrompt(prompt)"
            >
              <span>{{ prompt.icon }} {{ prompt.label }}</span>
            </button>
          </div>
        </div>

        <div class="bg-surface-container-lowest p-space-md">
          <BaseAlert
            v-if="sendError"
            tone="error"
            class="mb-space-sm"
            data-testid="chat-send-error"
          >
            {{ sendError }}
          </BaseAlert>
          <form class="space-y-space-xs" @submit.prevent="submitQuestion">
            <div
              class="relative flex items-end rounded-xl bg-surface-container-low p-1.5 transition-all focus-within:ring-2 focus-within:ring-secondary/30"
            >
              <label for="ai-chat-input" class="sr-only">Câu hỏi cho trợ lý AI</label>
              <textarea
                id="ai-chat-input"
                ref="composer"
                v-model="draft"
                rows="2"
                :maxlength="CHAT_QUESTION_MAX_LENGTH"
                :disabled="detailStatus !== 'ready'"
                class="w-full resize-none bg-transparent px-space-sm py-1.5 font-body-sm text-body-sm text-on-surface placeholder-on-surface-variant focus:outline-none disabled:cursor-not-allowed"
                :placeholder="
                  detailStatus === 'ready'
                    ? 'Hỏi AI về khái niệm, nội dung trong học liệu của khóa học...'
                    : 'Chọn hoặc tạo cuộc trò chuyện để bắt đầu hỏi'
                "
                data-testid="chat-input"
                @keydown="onComposerKeydown"
              ></textarea>
              <div class="flex shrink-0 items-center gap-1 pr-1 pb-1">
                <button
                  type="submit"
                  class="flex items-center justify-center rounded-lg bg-secondary p-2 text-on-secondary shadow-sm transition-all hover:bg-secondary-container disabled:cursor-not-allowed disabled:opacity-50"
                  :disabled="!canSend"
                  :aria-busy="sending ? 'true' : undefined"
                  aria-label="Gửi câu hỏi"
                  data-testid="chat-send"
                >
                  <MaterialIcon :name="sending ? 'hourglass_top' : 'send'" :size="18" />
                </button>
              </div>
            </div>
            <div
              class="flex flex-wrap items-center justify-between gap-x-space-sm px-1 font-label-sm text-[11px] text-outline"
            >
              <span>
                Nhấn
                <kbd
                  class="rounded bg-surface-container-high px-1 py-0.5 font-code-sm text-on-surface"
                  >Enter ↵</kbd
                >
                để gửi · Shift + Enter để xuống dòng
                <span :class="draft.length > CHAT_QUESTION_MAX_LENGTH - 200 ? 'text-error' : ''">
                  · {{ draft.length }}/{{ CHAT_QUESTION_MAX_LENGTH }}
                </span>
              </span>
              <span class="flex items-center gap-1 text-secondary">
                <MaterialIcon name="security" :size="12" /> Chỉ dùng học liệu của khóa học
              </span>
            </div>
          </form>
        </div>
      </section>
    </div>
  </div>
</template>
