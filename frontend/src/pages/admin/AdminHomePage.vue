<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { confirmAdminAccess } from '@/services/adminService'
import { normalizeApiError } from '@/services/apiError'

const router = useRouter()

/** 'loading' | 'ready' | 'error' – quyền vào khu vực quản trị do server xác nhận (GET /admin/access) */
const status = ref('loading')
const errorMessage = ref('')

async function verifyAccess() {
  status.value = 'loading'
  try {
    if (!(await confirmAdminAccess())) throw new Error('unexpected_response')
    status.value = 'ready'
  } catch (error) {
    const apiError = normalizeApiError(error)
    if (apiError.kind === 'forbidden') {
      await router.replace({ name: 'forbidden' })
      return
    }
    errorMessage.value = apiError.message
    status.value = 'error'
  }
}

onMounted(verifyAccess)
</script>

<template>
  <div class="mx-auto flex max-w-5xl flex-col gap-space-lg">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Khu vực quản trị</h1>
      <p class="font-body-md text-body-md text-on-surface-variant">
        Quản trị viên quản lý khóa học, học liệu, bài kiểm tra, điều kiện hoàn thành và chứng chỉ.
      </p>
    </header>

    <SkeletonBlock v-if="status === 'loading'" class="h-48 w-full rounded-xl" />

    <BaseAlert
      v-else-if="status === 'error'"
      tone="error"
      title="Không xác nhận được quyền truy cập"
    >
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" icon-left="refresh" @click="verifyAccess">
          Thử lại
        </BaseButton>
      </div>
    </BaseAlert>

    <EmptyState
      v-else
      icon="school"
      title="Quản lý khóa học"
      description="Tạo khóa học, tải và quản lý học liệu, quiz, điều kiện hoàn thành, công bố khóa học. Tạo quiz bằng AI (P0.2c) và thu hồi chứng chỉ (P0.3) chưa khả dụng."
    >
      <BaseButton variant="dark" icon-right="arrow_forward" :to="{ name: 'admin-courses' }">
        Đi tới quản lý khóa học
      </BaseButton>
    </EmptyState>
  </div>
</template>
