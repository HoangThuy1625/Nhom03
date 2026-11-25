<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import CourseForm from '@/components/features/admin-courses/CourseForm.vue'
import { createCourse, getCourse, updateCourse } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'

/**
 * Tạo (POST /admin/courses) hoặc sửa nội dung (PATCH /admin/courses/{id}) khóa học.
 * Khóa học mới luôn là bản nháp; trạng thái chỉ đổi qua công bố/gỡ công bố.
 */
const props = defineProps({
  mode: { type: String, required: true, validator: (value) => ['create', 'edit'].includes(value) },
  id: { type: String, default: null },
})

const router = useRouter()
const formRef = ref(null)
const course = ref(null)
const status = ref(props.mode === 'edit' ? 'loading' : 'ready')
const loadError = ref('')
const notFound = ref(false)
const submitting = ref(false)
const errorMessage = ref('')

const isEdit = computed(() => props.mode === 'edit')
const cancelTo = computed(() =>
  isEdit.value
    ? { name: 'admin-course-detail', params: { id: props.id } }
    : { name: 'admin-courses' },
)

function handleAccessError(apiError) {
  if (apiError.kind === 'forbidden') {
    router.replace({ name: 'forbidden' })
    return true
  }
  return false
}

async function load() {
  status.value = 'loading'
  notFound.value = false
  try {
    course.value = await getCourse(props.id)
    status.value = 'ready'
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    if (handleAccessError(apiError)) return
    notFound.value = apiError.isNotFound
    loadError.value = apiError.message
    status.value = 'error'
  }
}

onMounted(() => {
  if (isEdit.value) load()
})

async function submit(values) {
  if (submitting.value) return
  submitting.value = true
  errorMessage.value = ''
  try {
    const saved = isEdit.value ? await updateCourse(props.id, values) : await createCourse(values)
    await router.push({
      name: 'admin-course-detail',
      params: { id: saved.id },
      query: { saved: isEdit.value ? 'updated' : 'created' },
    })
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    if (handleAccessError(apiError)) return
    const unmatched = formRef.value?.applyServerErrors(apiError.fieldErrors) ?? []
    errorMessage.value =
      Object.keys(apiError.fieldErrors).length > 0 && unmatched.length === 0 ? '' : apiError.message
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="mx-auto flex w-full max-w-3xl flex-col gap-space-lg">
    <header class="flex flex-col gap-space-xs">
      <p class="font-label-md text-label-md text-secondary uppercase">Quản lý khóa học</p>
      <h1 class="font-headline-lg text-headline-lg text-on-surface">
        {{ isEdit ? 'Chỉnh sửa khóa học' : 'Tạo khóa học' }}
      </h1>
      <p class="font-body-md text-body-md text-on-surface-variant">
        {{
          isEdit
            ? 'Sửa thông tin nội dung. Trạng thái công bố được quản lý ở trang chi tiết.'
            : 'Khóa học mới được lưu ở trạng thái bản nháp. Sau đó thêm học liệu, quiz và điều kiện hoàn thành để công bố.'
        }}
      </p>
    </header>

    <SkeletonBlock v-if="status === 'loading'" class="h-96 w-full rounded-xl" />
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
      {{ loadError }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <BaseCard v-else class="flex flex-col gap-space-md">
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
      <CourseForm
        ref="formRef"
        :initial="course"
        :submitting="submitting"
        :submit-label="isEdit ? 'Lưu thay đổi' : 'Tạo khóa học'"
        :cancel-to="cancelTo"
        @submit="submit"
      />
    </BaseCard>
  </div>
</template>
