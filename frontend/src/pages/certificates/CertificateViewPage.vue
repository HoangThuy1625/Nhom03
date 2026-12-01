<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'

import BaseAlert from '@/components/base/BaseAlert.vue'
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { normalizeCourseApiError } from '@/services/courseApiError'
import { formatFinalScore, getMyCertificate } from '@/services/studentCertificateService'
import { formatDateTime } from '@/utils/format'

/**
 * Chi tiết chứng chỉ (GET /student/certificates/{id}) – P0.3-3C. Trang HTML in được bằng trình duyệt (window.print);
 * không tạo/tải PDF (P3-D8). Nội dung lấy từ snapshot lúc cấp (tên sinh viên, tên khóa học).
 *
 * - Không phải của mình / không tồn tại → backend 404 → "Không tìm thấy chứng chỉ" (không phân biệt hai trường hợp).
 * - Chứng chỉ đã thu hồi → chỉ thông báo trạng thái; không hiển thị mẫu chứng chỉ và không có nút in.
 * - Khi in: chỉ phần tử [data-certificate-print] hiển thị (ẩn menu, header, nút) – quy tắc CSS chỉ áp dụng khi
 *   <html> có class certificate-print-mode (gắn khi trang mở, gỡ khi rời trang) để không ảnh hưởng việc in trang khác.
 */
const props = defineProps({
  id: { type: String, required: true },
})

const PRINT_MODE_CLASS = 'certificate-print-mode'

const router = useRouter()
const certificate = ref(null)
const status = ref('loading') // loading | ready | not-found | error
const errorMessage = ref('')
let requestId = 0

async function load() {
  const current = ++requestId
  status.value = 'loading'
  certificate.value = null
  try {
    const found = await getMyCertificate(props.id)
    if (current !== requestId) return
    certificate.value = found
    status.value = 'ready'
  } catch (error) {
    if (current !== requestId) return
    const apiError = normalizeCourseApiError(error, {
      notFoundMessage: 'Không tìm thấy chứng chỉ hoặc bạn không có quyền xem.',
    })
    if (apiError.kind === 'forbidden') {
      router.replace({ name: 'forbidden' })
      return
    }
    errorMessage.value = apiError.message
    status.value = apiError.isNotFound ? 'not-found' : 'error'
  }
}

function printCertificate() {
  window.print()
}

watch(() => props.id, load, { immediate: true })
onMounted(() => document.documentElement.classList.add(PRINT_MODE_CLASS))
onBeforeUnmount(() => {
  requestId++
  document.documentElement.classList.remove(PRINT_MODE_CLASS)
})
</script>

<template>
  <div class="mx-auto flex w-full max-w-5xl flex-col gap-space-lg">
    <BaseButton
      variant="ghost"
      icon-left="arrow_back"
      class="self-start"
      :to="{ name: 'certificates' }"
    >
      Chứng chỉ của tôi
    </BaseButton>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-md" aria-busy="true">
      <SkeletonBlock class="h-10 w-64" />
      <SkeletonBlock class="h-96 rounded-xl" />
    </div>

    <EmptyState
      v-else-if="status === 'not-found'"
      icon="workspace_premium"
      title="Không tìm thấy chứng chỉ"
      :description="errorMessage"
    >
      <BaseButton variant="secondary" icon-left="arrow_back" :to="{ name: 'certificates' }">
        Về danh sách chứng chỉ
      </BaseButton>
    </EmptyState>

    <BaseAlert v-else-if="status === 'error'" tone="error" title="Không tải được chứng chỉ">
      {{ errorMessage }}
      <div class="mt-space-sm">
        <BaseButton variant="secondary" size="sm" icon-left="refresh" @click="load"
          >Thử lại</BaseButton
        >
      </div>
    </BaseAlert>

    <BaseAlert
      v-else-if="certificate && certificate.status === 'revoked'"
      tone="warning"
      title="Chứng chỉ đã bị thu hồi"
      data-testid="certificate-revoked"
    >
      Chứng chỉ {{ certificate.code }} của khóa học “{{ certificate.courseTitle }}” đã bị thu hồi
      <template v-if="certificate.revokedAt">
        ngày {{ formatDateTime(certificate.revokedAt) }}</template
      >
      và không còn hiệu lực.
    </BaseAlert>

    <template v-else-if="certificate">
      <div class="flex flex-wrap items-center justify-between gap-space-sm">
        <h1 class="font-headline-lg text-headline-lg text-on-surface">Chứng chỉ hoàn thành</h1>
        <BaseButton icon-left="print" data-testid="certificate-print" @click="printCertificate">
          In chứng chỉ
        </BaseButton>
      </div>

      <article
        class="certificate-sheet flex flex-col items-center gap-space-lg rounded-xl border-4 border-double border-secondary bg-surface-container-lowest px-space-lg py-space-xl text-center shadow-tier-1 md:px-space-2xl"
        data-certificate-print
        data-testid="certificate-sheet"
        aria-labelledby="certificate-heading"
      >
        <p
          class="inline-flex items-center gap-space-xs font-label-lg text-label-lg tracking-widest text-secondary uppercase"
        >
          <MaterialIcon name="school" />EduAI LMS
        </p>
        <div class="flex flex-col gap-space-xs">
          <h2
            id="certificate-heading"
            class="font-headline-xl text-headline-xl text-primary uppercase"
          >
            Chứng chỉ hoàn thành khóa học
          </h2>
          <p class="font-body-md text-body-md text-on-surface-variant">Chứng nhận</p>
        </div>
        <p
          class="font-display-lg text-display-lg break-words text-on-surface"
          data-testid="certificate-student"
        >
          {{ certificate.studentName }}
        </p>
        <div class="flex flex-col gap-space-xs">
          <p class="font-body-md text-body-md text-on-surface-variant">đã hoàn thành khóa học</p>
          <p
            class="font-headline-md text-headline-md break-words text-on-surface"
            data-testid="certificate-course"
          >
            {{ certificate.courseTitle }}
          </p>
        </div>
        <dl class="grid w-full max-w-2xl gap-space-md font-body-md text-body-md sm:grid-cols-3">
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Điểm cuối</dt>
            <dd class="font-headline-sm text-headline-sm text-on-surface">
              {{ formatFinalScore(certificate.finalScore) }}/100
            </dd>
          </div>
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Hoàn thành học liệu</dt>
            <dd class="font-headline-sm text-headline-sm text-on-surface">
              {{ certificate.learningMaterialPercent }}%
            </dd>
          </div>
          <div class="rounded-lg bg-surface-container-low p-space-sm">
            <dt class="font-label-sm text-label-sm text-outline">Ngày cấp</dt>
            <dd class="font-label-lg text-label-lg text-on-surface">
              {{ formatDateTime(certificate.issuedAt) }}
            </dd>
          </div>
        </dl>
        <p class="font-body-sm text-body-sm text-on-surface-variant">
          Mã chứng chỉ:
          <span class="font-code-sm text-on-surface" data-testid="certificate-code">{{
            certificate.code
          }}</span>
        </p>
      </article>
    </template>
  </div>
</template>

<style>
/* Không scoped: quy tắc in chỉ hiệu lực khi <html> có class certificate-print-mode (trang chi tiết chứng chỉ đang mở) */
@media print {
  html.certificate-print-mode body * {
    visibility: hidden !important;
  }

  html.certificate-print-mode [data-certificate-print],
  html.certificate-print-mode [data-certificate-print] * {
    visibility: visible !important;
  }

  html.certificate-print-mode [data-certificate-print] {
    position: fixed;
    inset: 0;
    margin: 0;
    box-shadow: none !important;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
}
</style>
