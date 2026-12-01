<script setup>
import { computed } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { isViewableCertificate } from '@/services/studentCertificateService'
import { formatDateTime } from '@/utils/format'

/**
 * Trạng thái hoàn thành khóa học + chứng chỉ của một lượt đăng ký (P0.3-3C) – dùng chung ở trang chi tiết khóa học,
 * trình đọc học liệu và kết quả quiz.
 *
 * Chỉ hiển thị khi backend đã đặt enrollment.status = 'completed' (không suy ra từ tiến độ 100%):
 *  - chứng chỉ issued → thông báo kèm nút "Xem chứng chỉ";
 *  - chứng chỉ revoked → thông báo đã thu hồi, KHÔNG có nút xem (không hiển thị như còn hiệu lực);
 *  - không có thông tin chứng chỉ → không hiển thị gì (nơi dùng đã có nhãn "Đã hoàn thành").
 */
const props = defineProps({
  /** Enrollment đã chuẩn hóa (studentCourseService) hoặc { status, certificate } */
  enrollment: { type: Object, default: null },
})

const certificate = computed(() => props.enrollment?.certificate ?? null)
const completed = computed(() => props.enrollment?.status === 'completed')
const state = computed(() => {
  if (!completed.value || !certificate.value) return null
  if (isViewableCertificate(certificate.value)) return 'issued'
  return certificate.value.status === 'revoked' ? 'revoked' : null
})
</script>

<template>
  <div
    v-if="state === 'issued'"
    class="flex flex-col gap-space-sm rounded-lg bg-status-success-container p-space-md sm:flex-row sm:items-center sm:justify-between"
    data-testid="certificate-notice"
    data-state="issued"
    role="status"
  >
    <p class="flex items-start gap-space-xs font-body-md text-body-md text-on-surface">
      <MaterialIcon name="workspace_premium" class="mt-0.5 shrink-0 text-status-success" />
      <span>
        Bạn đã hoàn thành khóa học và được cấp chứng chỉ
        <template v-if="certificate.issuedAt">
          ngày {{ formatDateTime(certificate.issuedAt) }}</template
        >.
      </span>
    </p>
    <BaseButton
      icon-left="workspace_premium"
      size="sm"
      class="shrink-0 self-start sm:self-center"
      :to="{ name: 'certificate-view', params: { id: certificate.id } }"
    >
      Xem chứng chỉ
    </BaseButton>
  </div>
  <p
    v-else-if="state === 'revoked'"
    class="flex items-start gap-space-xs rounded-lg bg-surface-container-low p-space-md font-body-md text-body-md text-on-surface-variant"
    data-testid="certificate-notice"
    data-state="revoked"
    role="status"
  >
    <MaterialIcon name="block" class="mt-0.5 shrink-0" />
    <span>Chứng chỉ của khóa học này đã bị thu hồi và không còn hiệu lực.</span>
  </p>
</template>
