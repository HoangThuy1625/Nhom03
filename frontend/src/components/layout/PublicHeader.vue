<script setup>
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'

import BaseButton from '@/components/base/BaseButton.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { publicNavItems } from '@/config/navigation'

import BrandLogo from './BrandLogo.vue'

const route = useRoute()
const isMenuOpen = ref(false)

watch(
  () => route.fullPath,
  () => {
    isMenuOpen.value = false
  },
)
</script>

<template>
  <!-- Header Layout B (thiết kế "Trang chủ trước đăng nhập" / "Đăng nhập & Đăng ký") -->
  <header
    class="fixed inset-x-0 top-0 z-50 bg-surface-container-lowest/90 shadow-header backdrop-blur-xl"
  >
    <div
      class="mx-auto flex h-20 max-w-7xl items-center justify-between gap-space-md px-4 sm:px-6 lg:px-8"
    >
      <BrandLogo show-tagline />

      <nav class="hidden items-center gap-space-lg lg:flex" aria-label="Điều hướng chính">
        <RouterLink
          v-for="item in publicNavItems"
          :key="item.label"
          :to="item.to"
          class="font-label-lg text-label-lg text-on-surface-variant transition-colors hover:text-secondary"
        >
          {{ item.label }}
        </RouterLink>
      </nav>

      <div class="flex shrink-0 items-center gap-space-sm">
        <!-- Bọc ngoài để ẩn trên mobile: class "hidden" truyền thẳng vào BaseButton sẽ bị inline-flex ghi đè -->
        <div class="hidden items-center gap-space-sm sm:flex">
          <BaseButton :to="{ name: 'login' }" variant="ghost">Đăng nhập</BaseButton>
          <BaseButton :to="{ name: 'register' }" icon-right="arrow_forward">
            Tạo tài khoản
          </BaseButton>
        </div>
        <button
          type="button"
          class="flex size-10 items-center justify-center rounded-lg text-on-surface hover:bg-surface-container-high lg:hidden"
          :aria-expanded="isMenuOpen"
          aria-controls="public-mobile-menu"
          :aria-label="isMenuOpen ? 'Đóng menu' : 'Mở menu'"
          @click="isMenuOpen = !isMenuOpen"
        >
          <MaterialIcon :name="isMenuOpen ? 'close' : 'menu'" :size="24" />
        </button>
      </div>
    </div>

    <!-- Menu mobile/tablet: bổ sung vì thiết kế Stitch ẩn nav dưới lg mà không có nút thay thế -->
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="-translate-y-2 opacity-0"
      leave-active-class="transition duration-150 ease-in"
      leave-to-class="-translate-y-2 opacity-0"
    >
      <nav
        v-if="isMenuOpen"
        id="public-mobile-menu"
        class="border-t border-outline-variant/30 bg-surface-container-lowest px-4 py-space-md shadow-tier-2 sm:px-6 lg:hidden"
        aria-label="Điều hướng chính (mobile)"
      >
        <ul class="flex flex-col gap-1">
          <li v-for="item in publicNavItems" :key="item.label">
            <RouterLink
              :to="item.to"
              class="block rounded-lg px-space-sm py-space-sm font-label-lg text-label-lg text-on-surface-variant hover:bg-surface-container-low hover:text-on-surface"
            >
              {{ item.label }}
            </RouterLink>
          </li>
        </ul>
        <div class="mt-space-md grid grid-cols-2 gap-space-sm sm:hidden">
          <BaseButton :to="{ name: 'login' }" variant="secondary" block>Đăng nhập</BaseButton>
          <BaseButton :to="{ name: 'register' }" block>Tạo tài khoản</BaseButton>
        </div>
      </nav>
    </Transition>
  </header>
</template>
