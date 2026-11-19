<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

import AuthInfoPanel from './AuthInfoPanel.vue'
import AuthModeTabs from './AuthModeTabs.vue'

defineProps({
  /** Nhãn breadcrumb của trang hiện tại */
  breadcrumb: { type: String, required: true },
  /** Tiêu đề (ẩn) của thẻ form cho trình đọc màn hình */
  formTitle: { type: String, required: true },
  /** Hiện thanh chuyển Đăng nhập / Đăng ký (ẩn ở trang quên và đặt lại mật khẩu) */
  showModeTabs: { type: Boolean, default: true },
})

// Thay cho 4 ô công nghệ trong Stitch (Chroma, CAS/SAML...) bằng các nguyên tắc có trong PROJECT_SCOPE.md
const principles = [
  {
    icon: 'lock_person',
    title: 'Dữ liệu thuộc về bạn',
    description: 'Chỉ bạn xem được tài liệu và kết quả',
  },
  {
    icon: 'dns',
    title: 'AI xử lý tại máy chủ',
    description: 'Khóa API không nằm trên trình duyệt',
  },
  {
    icon: 'fact_check',
    title: 'Kiểm chứng nội dung AI',
    description: 'Đối chiếu với tài liệu gốc',
  },
  { icon: 'trending_up', title: 'Phân tích tiến độ', description: 'Dựa trên kết quả quiz thật' },
]
</script>

<template>
  <!-- Bố cục trang "Đăng nhập & Đăng ký" (Stitch Layout B) -->
  <div class="flex w-full flex-col">
    <div class="w-full bg-surface-container-low/60 py-space-sm">
      <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
        <nav
          aria-label="Breadcrumb"
          class="flex items-center gap-space-xs font-label-md text-label-md text-on-surface-variant"
        >
          <RouterLink
            :to="{ name: 'landing' }"
            class="flex items-center gap-1 transition-colors hover:text-secondary"
          >
            <MaterialIcon name="home" :size="16" />
            <span>Trang chủ</span>
          </RouterLink>
          <MaterialIcon name="chevron_right" :size="14" class="text-outline" />
          <span class="font-semibold text-on-surface" aria-current="page">{{ breadcrumb }}</span>
        </nav>
      </div>
    </div>

    <div class="w-full py-space-xl sm:py-space-2xl">
      <div class="mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
        <div class="mx-auto mb-space-xl max-w-3xl text-center">
          <div
            class="mb-space-sm inline-flex items-center gap-space-xs rounded-full bg-secondary-fixed px-space-md py-1 font-label-sm text-label-sm tracking-wide text-on-secondary-fixed-variant uppercase shadow-sm"
          >
            <MaterialIcon name="verified_user" :size="16" />
            <span>Tài khoản EduAI LMS</span>
          </div>
          <h1
            class="font-headline-xl-mobile text-headline-xl-mobile tracking-tight text-primary md:font-headline-xl md:text-headline-xl"
          >
            Hệ Thống Học Tập Cá Nhân Hóa Tích Hợp Trí Tuệ Nhân Tạo
          </h1>
          <p class="mt-space-xs font-body-md text-body-md text-on-surface-variant">
            Hệ thống hỗ trợ sinh viên tự học với tóm tắt tài liệu, quiz trắc nghiệm và lộ trình học
            do AI gợi ý.
          </p>
        </div>

        <div class="grid grid-cols-1 items-start gap-space-xl lg:grid-cols-12">
          <section
            class="relative flex flex-col overflow-hidden rounded-xl border border-outline-variant/30 bg-surface-container-lowest p-space-lg shadow-xl sm:p-space-xl lg:col-span-6"
            :aria-label="formTitle"
          >
            <div
              class="pointer-events-none absolute -top-12 -right-12 size-48 rounded-full bg-secondary/10 blur-3xl"
            />
            <div class="relative z-10">
              <AuthModeTabs v-if="showModeTabs" class="mb-space-lg" />
              <h2 class="sr-only">{{ formTitle }}</h2>
              <slot />
            </div>
          </section>

          <div class="lg:col-span-6">
            <AuthInfoPanel />
          </div>
        </div>

        <ul
          class="mt-space-xl grid grid-cols-1 gap-space-md pt-space-lg sm:grid-cols-2 md:grid-cols-4"
        >
          <li
            v-for="principle in principles"
            :key="principle.title"
            class="flex items-center gap-space-sm rounded-lg bg-surface-container-low p-space-sm"
          >
            <MaterialIcon :name="principle.icon" :size="24" class="text-secondary" />
            <span class="flex flex-col">
              <span class="font-label-md text-label-md text-on-surface">{{ principle.title }}</span>
              <span class="font-label-sm text-label-sm text-on-surface-variant">
                {{ principle.description }}
              </span>
            </span>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
