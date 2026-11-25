<script setup>
import { computed, ref, watch } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import {
  attachMaterial,
  listMaterials,
  MATERIAL_SORT_ORDER_MAX,
} from '@/services/adminCourseMaterialService'
import { listCourses } from '@/services/adminCourseService'
import { normalizeCourseApiError } from '@/services/courseApiError'

/**
 * Gắn học liệu ĐÃ CÓ vào khóa học này (POST /materials/attach { document_id, sort_order? }).
 * Backend không có API liệt kê mọi học liệu khóa học, nên học liệu được chọn qua khóa học đang chứa nó
 * (GET /admin/courses + GET /admin/courses/{khác}/materials). Không sao chép tệp: chỉ tạo liên kết.
 * Bị chặn khi khóa học đích đã có enrollment (course_structure_locked); trùng → course_material_already_attached.
 */
const isOpen = defineModel('open', { type: Boolean, default: false })

const props = defineProps({
  courseId: { type: [Number, String], required: true },
  /** ID tài liệu đã gắn vào khóa học này – ẩn khỏi danh sách chọn */
  attachedDocumentIds: { type: Array, default: () => [] },
})

const emit = defineEmits(['attached'])

const courseOptions = ref([])
const coursesStatus = ref('idle') // idle | loading | ready | error
const sourceCourseId = ref('')
const sourceMaterials = ref([])
const materialsStatus = ref('idle')
const documentId = ref('')
const sortOrder = ref('')
const busy = ref(false)
const errorMessage = ref('')
const loadError = ref('')

const materialOptions = computed(() =>
  sourceMaterials.value
    .filter((material) => !props.attachedDocumentIds.includes(material.id))
    .map((material) => ({
      value: String(material.id),
      label: `${material.title} (${material.fileType?.toUpperCase() ?? 'tệp'}${material.isRetired ? ', đã ngừng sử dụng ở khóa nguồn' : ''})`,
    })),
)

async function loadCourses() {
  coursesStatus.value = 'loading'
  loadError.value = ''
  try {
    const { items } = await listCourses({ perPage: 50 })
    courseOptions.value = items
      .filter((course) => String(course.id) !== String(props.courseId))
      .map((course) => ({ value: String(course.id), label: course.title }))
    coursesStatus.value = 'ready'
  } catch (error) {
    loadError.value = normalizeCourseApiError(error).message
    coursesStatus.value = 'error'
  }
}

watch(isOpen, (open) => {
  if (!open) return
  sourceCourseId.value = ''
  sourceMaterials.value = []
  documentId.value = ''
  sortOrder.value = ''
  errorMessage.value = ''
  loadCourses()
})

watch(sourceCourseId, async (id) => {
  documentId.value = ''
  sourceMaterials.value = []
  if (!id) return
  materialsStatus.value = 'loading'
  try {
    const items = await listMaterials(id)
    if (sourceCourseId.value !== id) return
    sourceMaterials.value = items
    materialsStatus.value = 'ready'
  } catch (error) {
    loadError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy khóa học nguồn.',
    }).message
    materialsStatus.value = 'error'
  }
})

async function submit() {
  if (busy.value) return
  errorMessage.value = ''
  if (!documentId.value) {
    errorMessage.value = 'Vui lòng chọn học liệu cần gắn.'
    return
  }
  const text = String(sortOrder.value ?? '').trim()
  if (text !== '' && (!/^\d+$/.test(text) || Number(text) > MATERIAL_SORT_ORDER_MAX)) {
    errorMessage.value = `Thứ tự hiển thị phải là số nguyên từ 0 đến ${MATERIAL_SORT_ORDER_MAX}.`
    return
  }
  busy.value = true
  try {
    const material = await attachMaterial(props.courseId, {
      documentId: Number(documentId.value),
      sortOrder: text === '' ? null : Number(text),
    })
    isOpen.value = false
    emit('attached', material)
  } catch (error) {
    const apiError = normalizeCourseApiError(error, { notFoundMessage: 'Không tìm thấy khóa học.' })
    errorMessage.value =
      apiError.fieldErrors.document_id ?? apiError.fieldErrors.sort_order ?? apiError.message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <BaseModal v-model:open="isOpen" title="Gắn học liệu đã có">
    <div class="flex flex-col gap-space-md">
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Chọn một học liệu đang thuộc khóa học khác. Hệ thống chỉ tạo liên kết, không sao chép tệp.
        Không gắn được khi khóa học này đã có sinh viên đăng ký.
      </p>
      <SkeletonBlock v-if="coursesStatus === 'loading'" class="h-11 w-full rounded-lg" />
      <BaseAlert v-else-if="coursesStatus === 'error' || loadError" tone="error">{{
        loadError
      }}</BaseAlert>
      <template v-else-if="coursesStatus === 'ready'">
        <BaseAlert v-if="courseOptions.length === 0" tone="info"
          >Chưa có khóa học nào khác để chọn học liệu.</BaseAlert
        >
        <template v-else>
          <BaseSelect
            v-model="sourceCourseId"
            label="Khóa học nguồn"
            :options="courseOptions"
            placeholder="Chọn khóa học"
            :disabled="busy"
          />
          <SkeletonBlock v-if="materialsStatus === 'loading'" class="h-11 w-full rounded-lg" />
          <template v-else-if="sourceCourseId && materialsStatus === 'ready'">
            <BaseAlert v-if="materialOptions.length === 0" tone="info">
              Khóa học này không có học liệu nào chưa gắn vào khóa học hiện tại.
            </BaseAlert>
            <BaseSelect
              v-else
              v-model="documentId"
              label="Học liệu"
              :options="materialOptions"
              placeholder="Chọn học liệu"
              :disabled="busy"
            />
          </template>
          <BaseInput
            v-model="sortOrder"
            label="Thứ tự hiển thị"
            inputmode="numeric"
            hint="Để trống: xếp cuối danh sách."
            :disabled="busy"
          />
        </template>
      </template>
      <BaseAlert v-if="errorMessage" tone="error">{{ errorMessage }}</BaseAlert>
    </div>
    <template #footer>
      <BaseButton variant="secondary" :disabled="busy" @click="isOpen = false">Hủy</BaseButton>
      <BaseButton
        variant="dark"
        icon-left="link"
        :loading="busy"
        :disabled="!documentId"
        @click="submit"
      >
        {{ busy ? 'Đang gắn...' : 'Gắn học liệu' }}
      </BaseButton>
    </template>
  </BaseModal>
</template>
