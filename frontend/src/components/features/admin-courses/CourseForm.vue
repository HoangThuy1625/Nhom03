<script setup>
import { reactive, ref, watch } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseTextarea from '@/components/base/BaseTextarea.vue'
import { focusFirstInvalidField, useFormValidation } from '@/composables/useFormValidation'
import { COURSE_FIELD_LIMITS } from '@/services/adminCourseService'

/**
 * Form nội dung khóa học – đúng các trường của StoreCourseRequest/UpdateCourseRequest:
 * title (bắt buộc, ≤255), subject (bắt buộc, ≤255), level (≤100), description (≤5000).
 * Không có status/published_at/created_by (backend tự quản lý).
 */
const props = defineProps({
  initial: { type: Object, default: null },
  submitting: { type: Boolean, default: false },
  submitLabel: { type: String, required: true },
  cancelTo: { type: [String, Object], required: true },
})

const emit = defineEmits(['submit'])

const values = reactive({ title: '', subject: '', level: '', description: '' })

watch(
  () => props.initial,
  (initial) => {
    if (!initial) return
    values.title = initial.title ?? ''
    values.subject = initial.subject ?? ''
    values.level = initial.level ?? ''
    values.description = initial.description ?? ''
  },
  { immediate: true },
)

function limit(field, label, { required = false } = {}) {
  return (value) => {
    const text = (value ?? '').trim()
    if (required && !text) return `Vui lòng nhập ${label}.`
    if (text.length > COURSE_FIELD_LIMITS[field])
      return `${label[0].toUpperCase()}${label.slice(1)} không được vượt quá ${COURSE_FIELD_LIMITS[field]} ký tự.`
    return ''
  }
}

const { errors, touch, validateAll, setFieldErrors } = useFormValidation(values, {
  title: limit('title', 'tiêu đề khóa học', { required: true }),
  subject: limit('subject', 'môn học', { required: true }),
  level: limit('level', 'trình độ'),
  description: limit('description', 'mô tả khóa học'),
})

const formRef = ref(null)

async function submit() {
  if (props.submitting) return
  if (!validateAll()) {
    await focusFirstInvalidField(formRef.value)
    return
  }
  emit('submit', { ...values })
}

/** Gắn lỗi validation từ server; trả về thông báo không gắn được vào field nào */
defineExpose({
  applyServerErrors(fieldErrors) {
    const unmatched = setFieldErrors(fieldErrors)
    focusFirstInvalidField(formRef.value)
    return unmatched
  },
})
</script>

<template>
  <form ref="formRef" class="flex flex-col gap-space-md" novalidate @submit.prevent="submit">
    <BaseInput
      v-model="values.title"
      label="Tiêu đề khóa học"
      placeholder="Ví dụ: Nhập môn Cơ sở dữ liệu quan hệ"
      :error="errors.title"
      :disabled="submitting"
      required
      @blur="touch('title')"
    />
    <div class="grid gap-space-md md:grid-cols-2">
      <BaseInput
        v-model="values.subject"
        label="Môn học"
        placeholder="Ví dụ: Cơ sở dữ liệu"
        :error="errors.subject"
        :disabled="submitting"
        required
        @blur="touch('subject')"
      />
      <BaseInput
        v-model="values.level"
        label="Trình độ"
        placeholder="Ví dụ: Cơ bản, Trung cấp"
        hint="Không bắt buộc."
        :error="errors.level"
        :disabled="submitting"
        @blur="touch('level')"
      />
    </div>
    <BaseTextarea
      v-model="values.description"
      label="Mô tả khóa học"
      placeholder="Mục tiêu, nội dung chính và đối tượng phù hợp của khóa học."
      :rows="6"
      :max-length="COURSE_FIELD_LIMITS.description"
      :error="errors.description"
      :disabled="submitting"
      @blur="touch('description')"
    />
    <div class="flex flex-col-reverse gap-space-sm sm:flex-row sm:justify-end">
      <BaseButton variant="secondary" :to="cancelTo" :disabled="submitting">Hủy</BaseButton>
      <BaseButton type="submit" variant="dark" icon-left="save" :loading="submitting">
        {{ submitting ? 'Đang lưu...' : submitLabel }}
      </BaseButton>
    </div>
  </form>
</template>
