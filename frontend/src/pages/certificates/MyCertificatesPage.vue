<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatFinalScore, listMyCertificates } from '@/services/studentCertificateService'
import { formatDateTime } from '@/utils/format'

/**
 * Chứng chỉ của tôi (GET /student/certificates) – P0.3-3C. Chỉ chứng chỉ đang hiệu lực của chính sinh viên; chưa có
 * thiết kế Stitch nên dựng theo design token và bố cục lưới của "Khóa học của tôi" (P3-UI). Chỉ request mới nhất
 * cập nhật trang.
 */
const router = useRouter()

const certificates = ref([])
const status = ref('loading') // loading | ready | error
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  try {
    const items = await listMyCertificates()
    if (current !== requestId) return
    certificates.value = items
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error)
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    errorMessage.value = apiError.message
    status.value = 'error'
  }
}

onMounted(load)
onBeforeUnmount(() => {
  requestId++
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Chứng chỉ của tôi</h1>
      <p class="max-w-2xl font-body-md text-body-md text-on-surface-variant">
        Chứng chỉ được cấp tự động khi bạn đạt đủ điều kiện hoàn thành khóa học. Mở chứng chỉ để xem
        chi tiết và in.
      </p>
    </header>

    <div
      v-if="status === 'loading'"
      class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3"
      aria-busy="true"
      aria-label="Đang tải chứng chỉ của bạn"
    >
      <SkeletonBlock v-for="index in 3" :key="index" class="h-44 rounded-xl" />
    </div>
    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được chứng chỉ của bạn">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>
    <EmptyState
      v-else-if="certificates.length === 0"
      icon="workspace_premium"
      title="Bạn chưa có chứng chỉ nào"
      description="Hoàn thành học liệu và đạt điểm quiz bắt buộc của khóa học để được cấp chứng chỉ."
    >
      <BaseButton variant="dark" icon-left="bookmark" :to="{ name: 'my-courses' }">
        Đến khóa học của tôi
      </BaseButton>
    </EmptyState>
    <ul
      v-else
      class="grid gap-space-md md:grid-cols-2 xl:grid-cols-3"
      data-testid="certificate-list"
    >
      <li v-for="certificate in certificates" :key="certificate.id">
        <RouterLink
          :to="{ name: 'certificate-view', params: { id: certificate.id } }"
          class="group flex h-full flex-col gap-space-sm rounded-xl bg-surface-container-lowest p-space-md shadow-sm transition-shadow hover:shadow-tier-2 focus:ring-2 focus:ring-secondary/30 focus:outline-none"
          data-testid="certificate-card"
        >
          <div class="flex items-start justify-between gap-space-sm">
            <StatusChip tone="success" icon="workspace_premium">Đang hiệu lực</StatusChip>
            <span class="font-code-sm text-label-sm break-all text-outline">{{
              certificate.code
            }}</span>
          </div>
          <h2 class="line-clamp-2 font-headline-sm text-headline-sm break-words text-on-surface">
            {{ certificate.courseTitle }}
          </h2>
          <dl class="grid grid-cols-2 gap-space-sm font-body-sm text-body-sm">
            <div>
              <dt class="font-label-sm text-label-sm text-outline">Ngày cấp</dt>
              <dd class="text-on-surface">{{ formatDateTime(certificate.issuedAt) }}</dd>
            </div>
            <div>
              <dt class="font-label-sm text-label-sm text-outline">Điểm cuối</dt>
              <dd class="text-on-surface">{{ formatFinalScore(certificate.finalScore) }}/100</dd>
            </div>
          </dl>
          <span
            class="mt-auto ml-auto inline-flex items-center gap-1 pt-space-sm font-label-md text-label-md text-secondary group-hover:underline"
          >
            Xem chứng chỉ<MaterialIcon name="arrow_forward" :size="16" />
          </span>
        </RouterLink>
      </li>
    </ul>
  </div>
</template>
