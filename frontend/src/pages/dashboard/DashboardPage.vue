<script setup>
import { computed } from 'vue'

import DashboardCoursesSection from '@/components/features/dashboard/DashboardCoursesSection.vue'
import DashboardRecentDocuments from '@/components/features/dashboard/DashboardRecentDocuments.vue'
import { useAuthStore } from '@/stores/auth'

/**
 * Tổng quan sinh viên (S4 phần 2) – bố cục Layout A, chỉ dữ liệu thật: "Khóa học đang học" và "Tài liệu gần đây".
 * Hai khối tự tải song song, có trạng thái tải/rỗng/lỗi/thử lại riêng – một khối lỗi không ảnh hưởng khối còn lại.
 * Không có tiến độ, chuỗi ngày học, mục tiêu, điểm, giờ học hay gợi ý AI (chưa có dữ liệu/API).
 */
const authStore = useAuthStore()
const fullName = computed(() => authStore.user?.fullName ?? '')
</script>

<template>
  <div class="mx-auto flex w-full max-w-7xl flex-col gap-space-xl">
    <header class="flex flex-col gap-space-xs">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">Tổng quan</h1>
      <p class="font-body-md text-body-md break-words text-on-surface-variant">
        <template v-if="fullName">Xin chào, {{ fullName }}. </template>Tiếp tục khóa học đang học
        hoặc mở lại tài liệu bạn vừa tải lên.
      </p>
    </header>

    <DashboardCoursesSection />
    <DashboardRecentDocuments />
  </div>
</template>
