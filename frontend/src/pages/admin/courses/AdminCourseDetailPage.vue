<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import BaseTabs from '@/components/base/BaseTabs.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import CompletionRequirementsPanel from '@/components/features/admin-courses/CompletionRequirementsPanel.vue'
import ConfirmActionDialog from '@/components/features/admin-courses/ConfirmActionDialog.vue'
import CourseMaterialsPanel from '@/components/features/admin-courses/CourseMaterialsPanel.vue'
import CoursePublicationPanel from '@/components/features/admin-courses/CoursePublicationPanel.vue'
import AiQuizGeneratorPanel from '@/components/features/admin-courses/AiQuizGeneratorPanel.vue'
import CourseQuizzesPanel from '@/components/features/admin-courses/CourseQuizzesPanel.vue'
import CourseStatusChip from '@/components/features/admin-courses/CourseStatusChip.vue'
import CourseStatusHistoryList from '@/components/features/admin-courses/CourseStatusHistoryList.vue'
import { deleteCourse, getCourse } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatDateTime } from '@/utils/format'

/**
 * Chi tiết khóa học (GET /admin/courses/{id}, kèm kết quả kiểm tra điều kiện công bố) và các tab quản lý.
 * Tab đồng bộ với ?tab= để giữ vị trí khi tải lại trang.
 */
const props = defineProps({
  id: { type: String, required: true },
})

const route = useRoute()
const router = useRouter()

const TABS = [
  { value: 'overview', label: 'Tổng quan', icon: 'dashboard' },
  { value: 'requirements', label: 'Điều kiện hoàn thành', icon: 'rule' },
  { value: 'materials', label: 'Học liệu', icon: 'folder_open' },
  { value: 'quizzes', label: 'Quiz', icon: 'quiz' },
  { value: 'history', label: 'Lịch sử trạng thái', icon: 'history' },
]

const course = ref(null)
const status = ref('loading')
const errorMessage = ref('')
const notFound = ref(false)
const historyVersion = ref(0)
const savedNotice = ref(
  route.query.saved === 'created'
    ? 'Đã tạo khóa học.'
    : route.query.saved === 'updated'
      ? 'Đã lưu thay đổi.'
      : '',
)

const activeTab = computed({
  get: () => (TABS.some((tab) => tab.value === route.query.tab) ? route.query.tab : 'overview'),
  set: (tab) =>
    router.replace({
      query: { ...route.query, tab: tab === 'overview' ? undefined : tab, saved: undefined },
    }),
})

async function load({ silent = false } = {}) {
  if (!silent) status.value = 'loading'
  notFound.value = false
  try {
    course.value = await getCourse(props.id)
    status.value = 'ready'
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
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
watch(
  () => props.id,
  () => load(),
)

/** Panel con báo thay đổi → tải lại chi tiết (điều kiện công bố, số lượt đăng ký) mà không hiện skeleton */
function refreshCourse() {
  load({ silent: true })
}

/** Quiz AI vừa được gắn vào khóa học → tải lại danh sách quiz của khóa học và chi tiết khóa học */
const quizzesVersion = ref(0)
function onAiQuizAttached() {
  quizzesVersion.value++
  refreshCourse()
}

/** Công bố/gỡ công bố thành công, hoặc server báo trạng thái đã khác → luôn đọc lại từ server */
function onPublicationUpdated() {
  historyVersion.value++
  refreshCourse()
}

function onRequirementSaved() {
  refreshCourse()
}

// ---------- Xóa khóa học ----------
const isDeleteOpen = ref(false)
const deleting = ref(false)
const deleteError = ref('')

function askDelete() {
  deleteError.value = ''
  isDeleteOpen.value = true
}

async function confirmDelete() {
  if (deleting.value) return
  deleting.value = true
  deleteError.value = ''
  try {
    await deleteCourse(props.id)
    isDeleteOpen.value = false
    await router.replace({ name: 'admin-courses' })
  } catch (error) {
    deleteError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Khóa học không còn tồn tại.',
    }).message
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-6xl flex-col gap-space-lg">
    <BaseButton
      variant="ghost"
      size="sm"
      icon-left="arrow_back"
      class="self-start"
      :to="{ name: 'admin-courses' }"
    >
      Danh sách khóa học
    </BaseButton>

    <SkeletonBlock v-if="status === 'loading'" class="h-64 w-full rounded-xl" />
    <EmptyState
      v-else-if="status === 'error' && notFound"
      icon="search_off"
      title="Không tìm thấy khóa học"
      description="Khóa học không tồn tại hoặc đã bị xóa."
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="{ name: 'admin-courses' }"
        >Về danh sách</BaseButton
      >
    </EmptyState>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được khóa học">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load()"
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
            <CourseStatusChip :status="course.status" />
            <span class="font-label-md text-label-md text-outline">
              {{ course.subject }}<span v-if="course.level"> • {{ course.level }}</span>
            </span>
          </div>
          <h1 class="font-headline-lg text-headline-lg break-words text-on-surface">
            {{ course.title }}
          </h1>
          <p class="font-body-sm text-body-sm text-on-surface-variant">
            {{ course.enrollmentsCount ?? 0 }} lượt đăng ký
            <span v-if="course.createdBy"> · Tạo bởi {{ course.createdBy.fullName }}</span>
            · Cập nhật {{ formatDateTime(course.updatedAt) }}
          </p>
        </div>
        <div class="flex shrink-0 flex-wrap gap-space-sm">
          <BaseButton
            variant="secondary"
            icon-left="edit"
            :to="{ name: 'admin-course-edit', params: { id: course.id } }"
          >
            Chỉnh sửa
          </BaseButton>
          <BaseButton
            variant="ghost"
            icon-left="delete"
            :disabled="(course.enrollmentsCount ?? 0) > 0"
            :title="
              (course.enrollmentsCount ?? 0) > 0
                ? 'Không xóa được khóa học đã có sinh viên đăng ký'
                : undefined
            "
            @click="askDelete"
          >
            Xóa
          </BaseButton>
        </div>
      </header>

      <BaseAlert v-if="savedNotice" tone="success">{{ savedNotice }}</BaseAlert>

      <!-- 5 tab: cuộn ngang trên màn hình hẹp thay vì làm tràn trang -->
      <div class="overflow-x-auto">
        <BaseTabs
          v-model="activeTab"
          :tabs="TABS"
          aria-label="Quản lý khóa học"
          class="min-w-max"
        />
      </div>

      <template v-if="activeTab === 'overview'">
        <CoursePublicationPanel :course="course" @updated="onPublicationUpdated" />
        <BaseCard class="flex flex-col gap-space-sm">
          <h2 class="font-headline-sm text-headline-sm text-on-surface">Mô tả khóa học</h2>
          <p
            v-if="course.description"
            class="font-body-md text-body-md whitespace-pre-line text-on-surface-variant"
          >
            {{ course.description }}
          </p>
          <p v-else class="font-body-sm text-body-sm text-outline">Chưa có mô tả.</p>
        </BaseCard>
      </template>
      <CompletionRequirementsPanel
        v-else-if="activeTab === 'requirements'"
        :course-id="course.id"
        :requirement="course.completionRequirement ?? null"
        :enrollments-count="course.enrollmentsCount"
        @saved="onRequirementSaved"
      />
      <CourseMaterialsPanel
        v-else-if="activeTab === 'materials'"
        :course-id="course.id"
        :enrollments-count="course.enrollmentsCount"
        @changed="refreshCourse"
      />
      <template v-else-if="activeTab === 'quizzes'">
        <!-- AI-MVP: AI tạo quiz từ học liệu → admin duyệt → gắn vào khóa học (danh sách bên dưới tải lại) -->
        <AiQuizGeneratorPanel :course-id="course.id" @changed="onAiQuizAttached" />
        <CourseQuizzesPanel
          :key="quizzesVersion"
          :course-id="course.id"
          :enrollments-count="course.enrollmentsCount"
          @changed="refreshCourse"
        />
      </template>
      <CourseStatusHistoryList v-else :course-id="course.id" :version="historyVersion" />

      <ConfirmActionDialog
        v-model:open="isDeleteOpen"
        title="Xóa khóa học?"
        confirm-label="Xóa khóa học"
        busy-label="Đang xóa..."
        confirm-icon="delete"
        tone="danger"
        :busy="deleting"
        :error-message="deleteError"
        @confirm="confirmDelete"
      >
        <p>
          Khóa học <strong class="text-on-surface">“{{ course.title }}”</strong> sẽ bị xóa khỏi danh
          sách quản trị. Chỉ xóa được khi chưa có sinh viên đăng ký. Hệ thống không hỗ trợ khôi phục
          khóa học đã xóa.
        </p>
      </ConfirmActionDialog>
    </template>
  </div>
</template>
