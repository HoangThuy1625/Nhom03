<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StudyPlanForm from '@/components/features/roadmap/StudyPlanForm.vue'
import StudyPlanList from '@/components/features/roadmap/StudyPlanList.vue'
import StudyPlanOverview from '@/components/features/roadmap/StudyPlanOverview.vue'
import StudyPlanTimeline from '@/components/features/roadmap/StudyPlanTimeline.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listMyCourses } from '@/services/studentCourseService'
import {
  deleteStudyPlan,
  getStudyPlan,
  listMyStudyPlans,
  setStudyPlanTaskDone,
} from '@/services/studyPlanService'

/**
 * Lộ trình cá nhân hóa (ROADMAP-B) – Stitch: design-stitch/.../l_tr_nh_h_c_t_p_c_nh_n_h_a_ai (Layout A).
 * Dữ liệu thật: lộ trình do AI tạo ở backend từ hồ sơ học tập của chính sinh viên (/student/study-plans). Các số liệu
 * minh họa trong thiết kế (chuỗi ngày học, dự báo xác suất, giảng viên…) không có dữ liệu tương ứng nên không hiển thị.
 */
const LIST_ERROR = 'Không tải được danh sách lộ trình.'

const plans = ref([])
const meta = ref({ maxPlans: null, dailyLimit: null, remainingGenerations: null })
const listStatus = ref('loading') // loading | ready | error
const listError = ref('')

const courses = ref([])

const selectedId = ref(null)
const plan = ref(null)
const planStatus = ref('idle') // idle | loading | ready | error
const planError = ref('')
const notice = ref('')

const busyTaskId = ref(null)
const taskError = ref('')

const deleting = ref(null)
const deleteOpen = ref(false)
const deleteBusy = ref(false)
const deleteError = ref('')

let planRequestId = 0
let alive = true

const limitReached = computed(
  () => meta.value.maxPlans !== null && plans.value.length >= meta.value.maxPlans,
)

function serverMessage(error, fallbackNotFound) {
  const apiError = normalizeCourseApiError(error, { notFoundMessage: fallbackNotFound })
  return apiError.status >= 500 && !apiError.code
    ? 'Máy chủ đang gặp sự cố. Vui lòng thử lại sau.'
    : apiError.message
}

async function loadList({ silent = false } = {}) {
  if (!silent) listStatus.value = 'loading'
  try {
    const result = await listMyStudyPlans()
    if (!alive) return
    plans.value = result.items
    meta.value = {
      maxPlans: result.maxPlans,
      dailyLimit: result.dailyLimit,
      remainingGenerations: result.remainingGenerations,
    }
    listStatus.value = 'ready'
    return result
  } catch (error) {
    if (!alive) return
    if (silent && listStatus.value === 'ready') return
    listError.value = serverMessage(error) || LIST_ERROR
    listStatus.value = 'error'
  }
}

async function loadCourses() {
  try {
    const result = await listMyCourses({ perPage: 50 })
    if (alive)
      courses.value = result.items.map((course) => ({ id: course.id, title: course.title }))
  } catch {
    // Không có danh sách khóa học vẫn tạo được lộ trình theo môn tự chọn
    courses.value = []
  }
}

async function selectPlan(id) {
  if (id === selectedId.value && planStatus.value === 'ready') return
  const current = ++planRequestId
  selectedId.value = id
  planStatus.value = 'loading'
  taskError.value = ''
  try {
    const result = await getStudyPlan(id)
    if (current !== planRequestId) return
    plan.value = result
    planStatus.value = 'ready'
  } catch (error) {
    if (current !== planRequestId) return
    planError.value = serverMessage(error, 'Lộ trình không còn tồn tại.')
    planStatus.value = 'error'
  }
}

async function init() {
  const [result] = await Promise.all([loadList(), loadCourses()])
  if (result?.items.length) await selectPlan(result.items[0].id)
}

async function onGenerated(created) {
  planRequestId++
  plan.value = created
  selectedId.value = created.id
  planStatus.value = 'ready'
  notice.value = 'AI đã tạo lộ trình mới. Hãy đánh dấu từng nhiệm vụ khi bạn hoàn thành.'
  const summary = {
    id: created.id,
    subject: created.subject,
    level: created.level,
    durationWeeks: created.durationWeeks,
    hoursPerWeek: created.hoursPerWeek,
    focus: created.focus,
    course: created.course,
    overview: created.overview,
    progress: created.progress,
    createdAt: created.createdAt,
  }
  plans.value = [summary, ...plans.value.filter((item) => item.id !== created.id)]
  await loadList({ silent: true })
}

async function toggleTask(task, done) {
  if (!plan.value || busyTaskId.value !== null) return
  busyTaskId.value = task.id
  taskError.value = ''
  const planId = plan.value.id
  try {
    const updated = await setStudyPlanTaskDone(planId, task.id, done)
    if (selectedId.value !== planId) return
    plan.value = updated
    plans.value = plans.value.map((item) =>
      item.id === updated.id ? { ...item, progress: updated.progress } : item,
    )
  } catch (error) {
    taskError.value = serverMessage(error, 'Lộ trình hoặc nhiệm vụ không còn tồn tại.')
  } finally {
    busyTaskId.value = null
  }
}

function askDelete(item) {
  deleting.value = item
  deleteError.value = ''
  deleteOpen.value = true
}

async function confirmDelete() {
  if (!deleting.value || deleteBusy.value) return
  deleteBusy.value = true
  deleteError.value = ''
  const id = deleting.value.id
  try {
    await deleteStudyPlan(id)
  } catch (error) {
    const apiError = normalizeCourseApiError(error)
    if (apiError.status !== 404) {
      deleteError.value = serverMessage(error)
      deleteBusy.value = false
      return
    }
  }
  plans.value = plans.value.filter((item) => item.id !== id)
  deleteOpen.value = false
  deleteBusy.value = false
  notice.value = ''
  if (selectedId.value === id) {
    planRequestId++
    plan.value = null
    selectedId.value = null
    planStatus.value = 'idle'
    if (plans.value.length) await selectPlan(plans.value[0].id)
  }
  await loadList({ silent: true })
}

onMounted(init)
onBeforeUnmount(() => {
  alive = false
  planRequestId++
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-[1600px] flex-col gap-space-xl" data-testid="roadmap">
    <!-- Header (Stitch: Header Section with Ambient AI Glow) -->
    <header
      class="relative overflow-hidden rounded-xl bg-gradient-to-r from-primary via-primary-container to-primary p-space-lg text-on-primary shadow-xl md:p-space-xl"
    >
      <div
        class="pointer-events-none absolute -top-24 -right-20 size-96 rounded-full bg-secondary-container/20 blur-3xl"
        aria-hidden="true"
      />
      <div
        class="pointer-events-none absolute right-1/3 -bottom-20 size-80 rounded-full bg-on-tertiary-container/15 blur-2xl"
        aria-hidden="true"
      />
      <div
        class="relative z-10 flex flex-col justify-between gap-space-lg lg:flex-row lg:items-center"
      >
        <div class="max-w-3xl space-y-space-xs">
          <div
            class="inline-flex items-center gap-space-xs rounded-full bg-white/10 px-space-sm py-1 font-label-md text-label-md text-secondary-fixed backdrop-blur-md"
          >
            <MaterialIcon name="auto_fix_high" :size="16" class="text-secondary-fixed-dim" />
            Đề xuất bởi AI từ kết quả học tập thật của bạn
          </div>
          <h1
            class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-white md:font-headline-xl md:text-headline-xl"
          >
            Lộ trình học tập cá nhân hóa do AI thiết kế riêng cho bạn
          </h1>
          <p class="font-body-md text-body-md text-primary-fixed-dim">
            Tùy biến theo môn học, thời gian rảnh mỗi tuần và tiến độ hiện tại: học liệu chưa hoàn
            thành, điểm quiz và những câu bạn từng làm sai.
          </p>
        </div>
        <div
          v-if="plan && planStatus === 'ready'"
          class="flex items-center gap-space-md self-start rounded-xl bg-white/10 p-space-md backdrop-blur-md lg:self-center"
          data-testid="hero-progress"
        >
          <div
            class="flex size-12 items-center justify-center rounded-lg bg-on-tertiary-container/20 text-on-tertiary-container"
          >
            <MaterialIcon name="flag" :size="28" />
          </div>
          <div>
            <div
              class="font-label-sm text-label-sm tracking-wider text-secondary-fixed-dim uppercase"
            >
              Tiến độ lộ trình đang xem
            </div>
            <div class="font-headline-md text-headline-md font-bold whitespace-nowrap text-white">
              {{ plan.progress.done }}/{{ plan.progress.total }} nhiệm vụ
            </div>
          </div>
        </div>
      </div>
    </header>

    <StudyPlanForm
      :courses="courses"
      :remaining="meta.remainingGenerations"
      :daily-limit="meta.dailyLimit"
      :limit-reached="limitReached"
      @generated="onGenerated"
      @failed="loadList({ silent: true })"
    />

    <BaseAlert v-if="notice" tone="success">
      <span data-testid="roadmap-notice">{{ notice }}</span>
    </BaseAlert>

    <div
      v-if="listStatus === 'loading'"
      class="grid grid-cols-1 gap-space-xl xl:grid-cols-12"
      aria-busy="true"
      aria-label="Đang tải lộ trình"
    >
      <div class="flex flex-col gap-space-lg xl:col-span-8">
        <SkeletonBlock class="h-64 rounded-xl" />
        <SkeletonBlock class="h-64 rounded-xl" />
      </div>
      <SkeletonBlock class="h-96 rounded-xl xl:col-span-4" />
    </div>

    <BaseAlert v-else-if="listStatus === 'error'" tone="error" title="Không tải được lộ trình">
      {{ listError }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="init()"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>

    <div
      v-else-if="!plans.length"
      class="rounded-xl bg-surface-container-lowest shadow-sm"
      data-testid="roadmap-empty"
    >
      <EmptyState
        icon="alt_route"
        title="Bạn chưa có lộ trình nào"
        description="Điền cấu hình ở trên và bấm “Yêu cầu AI tạo lộ trình”. Chọn khóa học đã ghi danh để lộ trình gắn với học liệu và quiz thật của bạn."
      />
    </div>

    <div v-else class="grid grid-cols-1 items-start gap-space-xl xl:grid-cols-12">
      <div class="flex min-w-0 flex-col gap-space-lg xl:col-span-8">
        <div v-if="planStatus === 'loading'" class="flex flex-col gap-space-lg" aria-busy="true">
          <SkeletonBlock class="h-64 rounded-xl" />
          <SkeletonBlock class="h-64 rounded-xl" />
        </div>
        <BaseAlert v-else-if="planStatus === 'error'" tone="error" title="Không mở được lộ trình">
          {{ planError }}
          <div class="mt-space-sm">
            <BaseButton
              variant="secondary"
              size="sm"
              icon-left="refresh"
              @click="selectedId && selectPlan(selectedId)"
              >Thử lại</BaseButton
            >
          </div>
        </BaseAlert>
        <template v-else-if="plan && planStatus === 'ready'">
          <BaseAlert v-if="taskError" tone="error">
            <span data-testid="task-error">{{ taskError }}</span>
          </BaseAlert>
          <StudyPlanTimeline :plan="plan" :busy-task-id="busyTaskId" @toggle="toggleTask" />
        </template>
      </div>

      <aside
        class="flex min-w-0 flex-col gap-space-lg xl:col-span-4"
        aria-label="Thông tin lộ trình"
      >
        <StudyPlanOverview v-if="plan && planStatus === 'ready'" :plan="plan" />
        <StudyPlanList
          :items="plans"
          :selected-id="selectedId"
          :max-plans="meta.maxPlans"
          :disabled="planStatus === 'loading' || busyTaskId !== null"
          @select="selectPlan"
          @delete="askDelete"
        />
      </aside>
    </div>

    <BaseModal v-model:open="deleteOpen" title="Xóa lộ trình?">
      <p class="font-body-md text-body-md break-words text-on-surface-variant">
        Lộ trình "{{ deleting?.subject }}" và tiến độ các nhiệm vụ sẽ bị xóa vĩnh viễn. Thao tác này
        không thể hoàn tác và không trả lại lượt tạo bằng AI.
      </p>
      <BaseAlert v-if="deleteError" tone="error" class="mt-space-md">{{ deleteError }}</BaseAlert>
      <template #footer>
        <BaseButton variant="secondary" :disabled="deleteBusy" @click="deleteOpen = false"
          >Giữ lại</BaseButton
        >
        <BaseButton
          variant="danger"
          icon-left="delete"
          :loading="deleteBusy"
          data-testid="plan-delete-confirm"
          @click="confirmDelete"
        >
          Xóa lộ trình
        </BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
