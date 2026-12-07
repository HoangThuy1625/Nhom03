<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import {
  GOAL_FIELD_MAP,
  GOAL_MAX_LENGTH,
  createGoal,
  deleteGoal,
  listMyGoals,
  updateGoal,
} from '@/services/learningGoalService'

import { formatDate, localDateString } from './analyticsFormat'

/**
 * Mục tiêu học tập cá nhân (ANALYTICS-GOALS-A): tạo, sửa, đánh dấu hoàn thành / hủy / mở lại, xóa. Dữ liệu thật qua
 * /student/learning-goals; quá hạn và số ngày còn lại do backend tính theo giờ Việt Nam. Phát 'changed' sau mỗi thay đổi
 * để trang cập nhật số liệu tổng hợp.
 */
const emit = defineEmits(['changed'])

const STATUS_CONFIG = Object.freeze({
  in_progress: { label: 'Đang thực hiện', tone: 'info', icon: 'flag' },
  done: { label: 'Đã hoàn thành', tone: 'success', icon: 'task_alt' },
  cancelled: { label: 'Đã hủy', tone: 'neutral', icon: 'block' },
})

const goals = ref([])
const status = ref('loading') // loading | ready | error
const loadError = ref('')
const actionError = ref('')
const busyId = ref(null)
let requestId = 0

const emptyForm = () => ({ goal: '', startDate: localDateString(), endDate: localDateString(30) })
const form = reactive(emptyForm())
const formErrors = ref({})
const formMessage = ref('')
const editing = ref(null) // null = tạo mới; Goal = đang sửa
const modalOpen = ref(false)
const saving = ref(false)

const deleting = ref(null)
const deleteOpen = ref(false)

const activeCount = computed(
  () => goals.value.filter((goal) => goal.status === 'in_progress').length,
)

function deadlineText(goal) {
  if (goal.status !== 'in_progress' || goal.daysLeft === null) return ''
  if (goal.isOverdue) return `Quá hạn ${Math.abs(goal.daysLeft)} ngày`
  if (goal.daysLeft === 0) return 'Hạn chót hôm nay'
  return `Còn ${goal.daysLeft} ngày`
}

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const result = await listMyGoals()
    if (current !== requestId) return
    goals.value = result
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    loadError.value = normalizeCourseApiError(error).message
    status.value = 'error'
  }
}

function openCreate() {
  editing.value = null
  Object.assign(form, emptyForm())
  formErrors.value = {}
  formMessage.value = ''
  modalOpen.value = true
}

function openEdit(goal) {
  editing.value = goal
  Object.assign(form, { goal: goal.goal, startDate: goal.startDate, endDate: goal.endDate })
  formErrors.value = {}
  formMessage.value = ''
  modalOpen.value = true
}

function validateForm() {
  const errors = {}
  const text = form.goal.trim()
  if (text.length < 3) errors.goal = 'Nội dung mục tiêu cần ít nhất 3 ký tự.'
  else if (text.length > GOAL_MAX_LENGTH)
    errors.goal = `Nội dung mục tiêu tối đa ${GOAL_MAX_LENGTH} ký tự.`
  if (!form.startDate) errors.startDate = 'Vui lòng chọn ngày bắt đầu.'
  if (!form.endDate) errors.endDate = 'Vui lòng chọn ngày kết thúc.'
  else if (form.startDate && form.endDate < form.startDate) {
    errors.endDate = 'Ngày kết thúc phải từ ngày bắt đầu trở đi.'
  }
  formErrors.value = errors
  return Object.keys(errors).length === 0
}

async function submitForm() {
  if (saving.value || !validateForm()) return
  saving.value = true
  formMessage.value = ''
  const input = { goal: form.goal.trim(), startDate: form.startDate, endDate: form.endDate }
  try {
    if (editing.value) {
      const updated = await updateGoal(editing.value.id, input)
      goals.value = goals.value.map((goal) => (goal.id === updated.id ? updated : goal))
    } else {
      const created = await createGoal(input)
      goals.value = [created, ...goals.value]
    }
    modalOpen.value = false
    emit('changed')
    await load()
  } catch (error) {
    const apiError = normalizeCourseApiError(error, {
      fieldMap: GOAL_FIELD_MAP,
      notFoundMessage: 'Mục tiêu không còn tồn tại.',
    })
    formErrors.value = apiError.fieldErrors
    formMessage.value = Object.keys(apiError.fieldErrors).length ? '' : apiError.message
  } finally {
    saving.value = false
  }
}

async function changeStatus(goal, nextStatus) {
  if (busyId.value !== null) return
  busyId.value = goal.id
  actionError.value = ''
  try {
    await updateGoal(goal.id, { status: nextStatus })
    emit('changed')
    await load()
  } catch (error) {
    actionError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Mục tiêu không còn tồn tại.',
    }).message
  } finally {
    busyId.value = null
  }
}

function askDelete(goal) {
  deleting.value = goal
  actionError.value = ''
  deleteOpen.value = true
}

async function confirmDelete() {
  const goal = deleting.value
  if (!goal || busyId.value !== null) return
  busyId.value = goal.id
  try {
    await deleteGoal(goal.id)
    deleteOpen.value = false
    goals.value = goals.value.filter((item) => item.id !== goal.id)
    emit('changed')
  } catch (error) {
    deleteOpen.value = false
    actionError.value = normalizeCourseApiError(error, {
      notFoundMessage: 'Mục tiêu không còn tồn tại.',
    }).message
    await load()
  } finally {
    busyId.value = null
  }
}

onMounted(load)
onBeforeUnmount(() => {
  requestId++
})
</script>

<template>
  <section
    class="flex flex-col gap-space-md"
    aria-labelledby="goals-heading"
    data-testid="learning-goals"
  >
    <div class="flex flex-wrap items-center justify-between gap-space-sm">
      <div class="flex flex-wrap items-center gap-space-sm">
        <h2 id="goals-heading" class="font-headline-sm text-headline-sm text-on-surface">
          Mục tiêu học tập
        </h2>
        <StatusChip v-if="status === 'ready' && activeCount > 0" tone="info" icon="flag">
          {{ activeCount }} đang thực hiện
        </StatusChip>
      </div>
      <BaseButton size="sm" icon-left="add" :disabled="status === 'loading'" @click="openCreate">
        Thêm mục tiêu
      </BaseButton>
    </div>

    <BaseAlert v-if="actionError" tone="error" title="Không thực hiện được thao tác">{{
      actionError
    }}</BaseAlert>

    <div
      v-if="status === 'loading'"
      class="flex flex-col gap-space-sm"
      aria-busy="true"
      aria-label="Đang tải mục tiêu"
    >
      <SkeletonBlock v-for="index in 2" :key="index" class="h-20 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được mục tiêu học tập">
      {{ loadError }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <div
      v-else-if="goals.length === 0"
      class="flex flex-col items-start gap-space-sm rounded-xl border border-dashed border-outline-variant/60 bg-surface-container-lowest p-space-md"
      role="status"
    >
      <p class="font-label-lg text-label-lg text-on-surface">Chưa có mục tiêu học tập</p>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Đặt mục tiêu có thời hạn (ví dụ: "Hoàn thành khóa Cơ sở dữ liệu trước 31/12") để theo dõi
        tiến độ của bạn.
      </p>
    </div>
    <ul v-else class="flex flex-col gap-space-sm">
      <li
        v-for="goal in goals"
        :key="goal.id"
        class="flex flex-col gap-space-sm rounded-xl border bg-surface-container-lowest p-space-md sm:flex-row sm:items-start"
        :class="goal.isOverdue ? 'border-status-warning/50' : 'border-outline-variant/40'"
        :data-goal-id="goal.id"
        :data-goal-status="goal.status"
      >
        <div class="flex min-w-0 flex-1 flex-col gap-space-xs">
          <div class="flex flex-wrap items-center gap-x-space-sm gap-y-1">
            <p
              class="font-label-lg text-label-lg break-words"
              :class="
                goal.status === 'cancelled'
                  ? 'text-on-surface-variant line-through'
                  : 'text-on-surface'
              "
            >
              {{ goal.goal }}
            </p>
            <StatusChip
              :tone="STATUS_CONFIG[goal.status].tone"
              :icon="STATUS_CONFIG[goal.status].icon"
            >
              {{ STATUS_CONFIG[goal.status].label }}
            </StatusChip>
            <StatusChip v-if="goal.isOverdue" tone="warning" icon="schedule">Quá hạn</StatusChip>
          </div>
          <p
            class="flex flex-wrap items-center gap-x-space-sm font-body-sm text-body-sm text-on-surface-variant"
          >
            <span class="flex items-center gap-1">
              <MaterialIcon name="event" :size="16" />
              {{ formatDate(goal.startDate) }} – {{ formatDate(goal.endDate) }}
            </span>
            <span
              v-if="deadlineText(goal)"
              :class="goal.isOverdue ? 'font-semibold text-status-warning' : ''"
            >
              {{ deadlineText(goal) }}
            </span>
          </p>
        </div>
        <div class="flex shrink-0 flex-wrap gap-space-xs">
          <template v-if="goal.status === 'in_progress'">
            <BaseButton
              variant="secondary"
              size="sm"
              icon-left="task_alt"
              :loading="busyId === goal.id"
              :disabled="busyId !== null"
              @click="changeStatus(goal, 'done')"
            >
              Hoàn thành
            </BaseButton>
            <BaseButton
              variant="ghost"
              size="sm"
              icon-left="edit"
              :disabled="busyId !== null"
              @click="openEdit(goal)"
            >
              Sửa
            </BaseButton>
            <BaseButton
              variant="ghost"
              size="sm"
              icon-left="block"
              :disabled="busyId !== null"
              @click="changeStatus(goal, 'cancelled')"
            >
              Hủy
            </BaseButton>
          </template>
          <BaseButton
            v-else
            variant="ghost"
            size="sm"
            icon-left="undo"
            :loading="busyId === goal.id"
            :disabled="busyId !== null"
            @click="changeStatus(goal, 'in_progress')"
          >
            Mở lại
          </BaseButton>
          <BaseButton
            variant="ghost"
            size="sm"
            icon-left="delete"
            :disabled="busyId !== null"
            @click="askDelete(goal)"
          >
            Xóa
          </BaseButton>
        </div>
      </li>
    </ul>

    <BaseModal v-model:open="modalOpen" :title="editing ? 'Sửa mục tiêu' : 'Thêm mục tiêu học tập'">
      <form
        id="goal-form"
        class="flex flex-col gap-space-md"
        novalidate
        @submit.prevent="submitForm"
      >
        <BaseInput
          v-model="form.goal"
          label="Nội dung mục tiêu"
          required
          :maxlength="GOAL_MAX_LENGTH"
          placeholder="Ví dụ: Hoàn thành khóa Cơ sở dữ liệu với điểm từ 80"
          :error="formErrors.goal"
        />
        <div class="grid grid-cols-1 gap-space-md sm:grid-cols-2">
          <BaseInput
            v-model="form.startDate"
            type="date"
            label="Ngày bắt đầu"
            required
            :error="formErrors.startDate"
          />
          <BaseInput
            v-model="form.endDate"
            type="date"
            label="Ngày kết thúc"
            required
            :min="form.startDate || undefined"
            :error="formErrors.endDate"
          />
        </div>
        <BaseAlert v-if="formMessage" tone="error">{{ formMessage }}</BaseAlert>
      </form>
      <template #footer>
        <BaseButton variant="secondary" :disabled="saving" @click="modalOpen = false"
          >Hủy bỏ</BaseButton
        >
        <BaseButton type="submit" form="goal-form" :loading="saving" icon-left="save">
          {{ editing ? 'Lưu thay đổi' : 'Tạo mục tiêu' }}
        </BaseButton>
      </template>
    </BaseModal>

    <BaseModal v-model:open="deleteOpen" title="Xóa mục tiêu?">
      <p class="font-body-md text-body-md break-words text-on-surface-variant">
        Mục tiêu "{{ deleting?.goal }}" sẽ bị xóa vĩnh viễn. Thao tác này không thể hoàn tác.
      </p>
      <template #footer>
        <BaseButton variant="secondary" :disabled="busyId !== null" @click="deleteOpen = false"
          >Giữ lại</BaseButton
        >
        <BaseButton
          variant="danger"
          icon-left="delete"
          :loading="busyId !== null"
          @click="confirmDelete"
        >
          Xóa mục tiêu
        </BaseButton>
      </template>
    </BaseModal>
  </section>
</template>
