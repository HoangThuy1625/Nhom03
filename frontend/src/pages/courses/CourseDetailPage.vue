<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import BaseTabs from '@/components/base/BaseTabs.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import CertificateStatusNotice from '@/components/features/certificates/CertificateStatusNotice.vue'
import EnrollButton from '@/components/features/student-courses/EnrollButton.vue'
import EnrollmentProgress from '@/components/features/student-courses/EnrollmentProgress.vue'
import StudentMaterialList from '@/components/features/student-courses/StudentMaterialList.vue'
import StudentQuizList from '@/components/features/student-courses/StudentQuizList.vue'
import { enrollmentLabel, pickCourseSource } from '@/config/studentCourses'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { getStudentCourse } from '@/services/studentCourseService'
import { formatDateTime } from '@/utils/format'

/**
 * Chi tiết khóa học cho sinh viên (GET /student/courses/{id}) và đăng ký (EnrollButton).
 * Backend quyết định quyền xem: khóa học đã công bố, hoặc đã gỡ công bố nhưng sinh viên đã đăng ký; còn lại 404
 * (giao diện không suy đoán nguyên nhân). Chỉ hiển thị trường có trong API – không tiến độ, giảng viên, ảnh bìa.
 */
const props = defineProps({
  id: { type: String, required: true },
})

const route = useRoute()
const router = useRouter()

/**
 * Nút quay lại theo nguồn điều hướng (?from=). Chỉ nhận khóa trong danh sách cho phép và luôn trả về route có tên
 * trong ứng dụng – không bao giờ dùng giá trị query làm URL, nên không thể tạo chuyển hướng ra ngoài.
 */
const BACK_TARGETS = Object.freeze({
  courses: { name: 'courses', label: 'Danh mục khóa học', emptyLabel: 'Về danh mục khóa học' },
  'my-courses': {
    name: 'my-courses',
    label: 'Khóa học của tôi',
    emptyLabel: 'Về khóa học của tôi',
  },
  // S4 – mở từ Tổng quan (/dashboard)
  dashboard: { name: 'dashboard', label: 'Tổng quan', emptyLabel: 'Về trang tổng quan' },
})
const backTarget = computed(() => {
  const from = route.query.from
  return typeof from === 'string' && Object.hasOwn(BACK_TARGETS, from)
    ? BACK_TARGETS[from]
    : BACK_TARGETS.courses
})

/**
 * Khu vực học tập (S3) – tab đồng bộ với ?tab= (materials | quizzes; mặc định Tổng quan), giữ nguyên ?from.
 * Chỉ hiển thị khi sinh viên đã đăng ký.
 */
const LEARNING_TABS = [
  { value: 'overview', label: 'Tổng quan', icon: 'info' },
  { value: 'materials', label: 'Học liệu', icon: 'menu_book' },
  { value: 'quizzes', label: 'Quiz', icon: 'quiz' },
]
const activeTab = computed({
  get: () =>
    LEARNING_TABS.some((tab) => tab.value === route.query.tab) ? route.query.tab : 'overview',
  set: (tab) =>
    router.replace({
      query: { ...route.query, tab: tab === 'overview' ? undefined : tab },
    }),
})
const courseSource = computed(() => pickCourseSource(route.query.from))

const course = ref(null)
const status = ref('loading')
const notFound = ref(false)
const errorMessage = ref('')
const successMessage = ref('')
const unavailableMessage = ref('')

// Vue Router dùng lại component khi chỉ đổi :id → chỉ request mới nhất được cập nhật trang
// (request cũ trả về muộn, kể cả lỗi, bị bỏ qua; unmount cũng vô hiệu hóa request đang chạy).
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  // Không giữ dữ liệu khóa học trước trong lúc tải ID mới (EnrollButton chỉ hiện khi có dữ liệu của ID hiện tại)
  course.value = null
  notFound.value = false
  errorMessage.value = ''
  unavailableMessage.value = ''
  try {
    const result = await getStudentCourse(props.id)
    if (current !== requestId) return
    course.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy khóa học hoặc bạn không có quyền truy cập.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    notFound.value = apiError.isNotFound
    errorMessage.value = apiError.message
    status.value = 'error'
  }
}

onMounted(load)
onBeforeUnmount(() => {
  requestId++
})
watch(
  () => props.id,
  () => {
    successMessage.value = ''
    load()
  },
)

const enrollment = computed(() => course.value?.enrollment ?? null)
const enrollmentStatus = computed(() => enrollmentLabel(enrollment.value))
const canEnroll = computed(
  () => !enrollment.value && course.value?.isPublished === true && !unavailableMessage.value,
)

/** Chỉ cập nhật theo dữ liệu server trả về (201: đăng ký mới, 200: đã đăng ký trước đó) */
function onEnrolled({ enrollment: serverEnrollment, course: serverCourse, created }) {
  const fresh = serverCourse
    ? Object.fromEntries(Object.entries(serverCourse).filter(([, value]) => value !== undefined))
    : {}
  course.value = { ...course.value, ...fresh, enrollment: serverEnrollment }
  successMessage.value = created
    ? 'Đăng ký khóa học thành công.'
    : 'Bạn đã đăng ký khóa học này trước đó.'
}

function onUnavailable(message) {
  successMessage.value = ''
  unavailableMessage.value = message
}

function formatScore(value) {
  const number = Number(value)
  return Number.isFinite(number)
    ? number.toLocaleString('vi-VN', { maximumFractionDigits: 2 })
    : '—'
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-5xl flex-col gap-space-lg">
    <BaseButton
      variant="ghost"
      size="sm"
      icon-left="arrow_back"
      class="self-start"
      :to="{ name: backTarget.name }"
    >
      {{ backTarget.label }}
    </BaseButton>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-md" aria-busy="true">
      <SkeletonBlock class="h-48 w-full rounded-xl" />
      <SkeletonBlock class="h-32 w-full rounded-xl" />
    </div>
    <EmptyState
      v-else-if="status === 'error' && notFound"
      icon="search_off"
      title="Không tìm thấy khóa học"
      description="Khóa học không tồn tại hoặc bạn không có quyền truy cập."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="{ name: backTarget.name }">
        {{ backTarget.emptyLabel }}
      </BaseButton>
    </EmptyState>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được khóa học">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>

    <template v-else-if="course">
      <header
        class="flex flex-col gap-space-md rounded-xl bg-surface-container-lowest p-space-lg shadow-sm lg:flex-row lg:items-start lg:justify-between"
      >
        <div class="flex min-w-0 flex-col gap-space-xs">
          <div class="flex flex-wrap items-center gap-space-sm">
            <StatusChip :tone="enrollmentStatus.tone" :icon="enrollmentStatus.icon">
              {{ enrollmentStatus.label }}
            </StatusChip>
            <StatusChip v-if="!course.isPublished" tone="warning" icon="block">
              Ngừng nhận đăng ký
            </StatusChip>
            <span class="font-label-md text-label-md break-words text-outline">
              {{ course.subject }}<span v-if="course.level"> • {{ course.level }}</span>
            </span>
          </div>
          <h1 class="font-headline-lg text-headline-lg break-words text-on-surface">
            {{ course.title }}
          </h1>
          <p
            v-if="course.publishedAt"
            class="inline-flex items-center gap-1 font-body-sm text-body-sm text-on-surface-variant"
          >
            <MaterialIcon name="event_available" :size="16" />Công bố
            {{ formatDateTime(course.publishedAt) }}
          </p>
        </div>
        <div v-if="canEnroll" class="shrink-0">
          <EnrollButton
            :course-id="course.id"
            :course-title="course.title"
            @enrolled="onEnrolled"
            @unavailable="onUnavailable"
          />
        </div>
      </header>

      <!-- P0.3-3C: chỉ khi backend đã đặt completed; nút "Xem chứng chỉ" chỉ với chứng chỉ đang hiệu lực -->
      <CertificateStatusNotice :enrollment="enrollment" />

      <BaseAlert v-if="successMessage" tone="success">{{ successMessage }}</BaseAlert>
      <BaseAlert v-if="unavailableMessage" tone="warning" title="Không thể đăng ký">
        {{ unavailableMessage }}
        <div class="mt-space-sm">
          <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
            >Tải lại thông tin khóa học</BaseButton
          >
        </div>
      </BaseAlert>
      <BaseAlert v-if="!course.isPublished" tone="warning">
        Khóa học đã ngừng nhận đăng ký mới.
        <template v-if="enrollment">Bạn vẫn truy cập được vì đã đăng ký trước đó.</template>
      </BaseAlert>

      <!-- Khu vực học tập: chỉ khi đã đăng ký (backend vẫn kiểm tra enrollment ở mọi API học liệu/quiz) -->
      <div v-if="enrollment" class="overflow-x-auto">
        <BaseTabs
          v-model="activeTab"
          :tabs="LEARNING_TABS"
          aria-label="Khu vực học tập"
          class="min-w-max"
        />
      </div>

      <StudentMaterialList
        v-if="enrollment && activeTab === 'materials'"
        :course-id="course.id"
        :from="courseSource"
      />
      <StudentQuizList v-else-if="enrollment && activeTab === 'quizzes'" :course-id="course.id" />

      <template v-else>
        <BaseCard v-if="enrollment" class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">
            Thông tin đăng ký của bạn
          </h2>
          <dl class="grid gap-space-sm font-body-md text-body-md sm:grid-cols-2">
            <div>
              <dt class="font-label-sm text-label-sm text-outline">Trạng thái</dt>
              <dd class="text-on-surface">{{ enrollmentStatus.label }}</dd>
            </div>
            <div>
              <dt class="font-label-sm text-label-sm text-outline">Ngày đăng ký</dt>
              <dd class="text-on-surface">{{ formatDateTime(enrollment.enrolledAt) }}</dd>
            </div>
            <div v-if="enrollment.completedAt">
              <dt class="font-label-sm text-label-sm text-outline">Ngày hoàn thành</dt>
              <dd class="text-on-surface">{{ formatDateTime(enrollment.completedAt) }}</dd>
            </div>
          </dl>
          <EnrollmentProgress :progress="enrollment.progress" />
          <p
            v-if="enrollment.status === 'completed'"
            class="font-body-sm text-body-sm text-on-surface-variant"
          >
            Bạn đã hoàn thành khóa học và có thể học lại để ôn tập. Việc ôn tập không thay đổi kết
            quả hay chứng chỉ đã có.
          </p>
        </BaseCard>

        <BaseCard class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Giới thiệu khóa học</h2>
          <p
            v-if="course.description"
            class="font-body-md text-body-md break-words whitespace-pre-line text-on-surface-variant"
          >
            {{ course.description }}
          </p>
          <p v-else class="font-body-sm text-body-sm text-outline">Khóa học chưa có mô tả.</p>
        </BaseCard>

        <BaseCard v-if="course.completionRequirement" class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Điều kiện hoàn thành</h2>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            Điều kiện để hoàn thành khóa học và nhận chứng chỉ.
          </p>
          <dl class="grid gap-space-sm font-body-md text-body-md sm:grid-cols-3">
            <div class="rounded-lg bg-surface-container-low p-space-md">
              <dt class="font-label-sm text-label-sm text-outline">Điểm tối thiểu</dt>
              <dd class="font-headline-sm text-headline-sm text-on-surface">
                {{ formatScore(course.completionRequirement.minFinalScore) }}/100
              </dd>
            </div>
            <div class="rounded-lg bg-surface-container-low p-space-md">
              <dt class="font-label-sm text-label-sm text-outline">Học liệu cần hoàn thành</dt>
              <dd class="font-headline-sm text-headline-sm text-on-surface">
                {{ course.completionRequirement.requiredLearningMaterialPercent ?? '—' }}%
              </dd>
            </div>
            <div class="rounded-lg bg-surface-container-low p-space-md">
              <dt class="font-label-sm text-label-sm text-outline">Ngưỡng xem mỗi video</dt>
              <dd class="font-headline-sm text-headline-sm text-on-surface">
                {{ course.completionRequirement.videoWatchThresholdPercent ?? '—' }}%
              </dd>
            </div>
          </dl>
        </BaseCard>
      </template>
    </template>
  </div>
</template>
