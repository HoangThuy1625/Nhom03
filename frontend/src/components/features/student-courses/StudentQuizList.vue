<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { pickCourseSource } from '@/config/studentCourses'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { listCourseQuizzes } from '@/services/studentCourseMaterialService'

/**
 * Quiz đã duyệt của khóa học (GET /student/courses/{c}/quizzes): tên, số câu, bắt buộc hay không; danh sách không có
 * câu hỏi/đáp án (backend không trả). "Làm bài" mở trang course-quiz (P0.3-1) – backend vẫn kiểm tra quyền khi tải đề.
 */
const props = defineProps({
  courseId: { type: [Number, String], required: true },
})

const route = useRoute()
// Giữ nguồn điều hướng (?from=) của trang khóa học để trang làm quiz quay lại đúng chỗ (chỉ khóa trong danh sách cho phép)
const courseSource = computed(() => pickCourseSource(route.query.from))

function quizRoute(quiz) {
  return {
    name: 'course-quiz',
    params: { id: String(props.courseId), quizId: String(quiz.id) },
    query: courseSource.value ? { from: courseSource.value } : {},
  }
}

const quizzes = ref([])
const status = ref('loading')
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listCourseQuizzes(props.courseId)
    if (current !== requestId) return
    quizzes.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    errorMessage.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy quiz của khóa học hoặc bạn không có quyền truy cập.',
    }).message
    status.value = 'error'
  }
}

watch(() => props.courseId, load, { immediate: true })
onBeforeUnmount(() => {
  requestId++
})
</script>

<template>
  <section class="flex flex-col gap-space-md" aria-labelledby="course-quizzes-heading">
    <h2 id="course-quizzes-heading" class="font-headline-sm text-headline-sm text-on-surface">
      Quiz của khóa học
    </h2>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-sm" aria-busy="true">
      <SkeletonBlock v-for="index in 2" :key="index" class="h-16 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được danh sách quiz">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="quizzes.length === 0"
      icon="quiz"
      title="Khóa học chưa có quiz"
      description="Quiz đã được duyệt sẽ xuất hiện tại đây."
    />
    <ol v-else class="flex flex-col gap-space-sm">
      <li
        v-for="quiz in quizzes"
        :key="quiz.id"
        class="flex flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm sm:flex-row sm:items-center sm:justify-between"
      >
        <div class="flex min-w-0 flex-col gap-1">
          <h3 class="font-label-lg text-label-lg break-words text-on-surface">{{ quiz.title }}</h3>
          <div class="flex flex-wrap items-center gap-space-xs">
            <span
              v-if="quiz.questionCount !== null"
              class="font-body-sm text-body-sm text-on-surface-variant"
            >
              {{ quiz.questionCount }} câu hỏi
            </span>
            <StatusChip v-if="quiz.isRequired" tone="info" icon="star">Bắt buộc</StatusChip>
            <StatusChip v-else tone="neutral">Không bắt buộc</StatusChip>
          </div>
        </div>
        <BaseButton
          variant="secondary"
          size="sm"
          icon-left="play_arrow"
          class="self-start sm:self-center"
          :to="quizRoute(quiz)"
          :aria-label="`Làm bài ${quiz.title}`"
        >
          Làm bài
        </BaseButton>
      </li>
    </ol>
  </section>
</template>
