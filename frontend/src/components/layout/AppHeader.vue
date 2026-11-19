<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { useAuthStore } from '@/stores/auth'

import BrandLogo from './BrandLogo.vue'
import UserMenu from './UserMenu.vue'

defineProps({
  isNavOpen: { type: Boolean, default: false },
})

const emit = defineEmits(['open-nav'])

const route = useRoute()
const router = useRouter()
const authStore = useAuthStore()
const searchQuery = ref('')

// Tìm kiếm trong tài liệu của sinh viên; trang Tài liệu xử lý tham số q ở Sprint 3
function submitSearch() {
  const query = searchQuery.value.trim()
  if (!query) return
  router.push({ name: 'documents', query: { q: query } })
}
</script>

<template>
  <!-- Header Layout A (thiết kế "Tổng quan trợ lý học tập AI") -->
  <header class="fixed inset-x-0 top-0 z-50 h-16 bg-surface/90 shadow-header backdrop-blur-xl">
    <div
      class="flex h-16 w-full items-center justify-between gap-space-md px-margin-mobile md:px-margin-tablet lg:px-margin"
    >
      <div class="flex shrink-0 items-center gap-space-sm lg:gap-space-lg">
        <button
          type="button"
          class="flex size-10 items-center justify-center rounded-lg text-on-surface hover:bg-surface-container-high lg:hidden"
          aria-label="Mở menu điều hướng"
          aria-controls="app-mobile-nav"
          :aria-expanded="isNavOpen"
          @click="emit('open-nav')"
        >
          <MaterialIcon name="menu" :size="24" />
        </button>

        <BrandLogo :to="authStore.homeRoute" size="sm" />

        <nav
          class="hidden items-center gap-space-xs rounded-lg bg-surface-container-low px-space-sm py-space-xs font-label-md text-label-md text-on-surface-variant xl:flex"
          aria-label="Breadcrumb"
        >
          <MaterialIcon :name="authStore.isAdmin ? 'admin_panel_settings' : 'school'" :size="16" />
          <span>{{ authStore.isAdmin ? 'Khu vực quản trị' : 'Không gian học tập' }}</span>
          <MaterialIcon name="chevron_right" :size="14" class="text-outline" />
          <span class="font-semibold text-on-surface" aria-current="page">
            {{ route.meta.title }}
          </span>
        </nav>
      </div>

      <!-- Tìm kiếm tài liệu và nút Hỏi AI chỉ dành cho sinh viên -->
      <form
        v-if="authStore.isStudent"
        class="mx-space-sm hidden max-w-xl flex-1 md:block"
        role="search"
        @submit.prevent="submitSearch"
      >
        <label for="app-search" class="sr-only">Tìm kiếm tài liệu</label>
        <div class="relative flex w-full items-center">
          <MaterialIcon
            name="search"
            :size="20"
            class="pointer-events-none absolute left-3 text-outline"
          />
          <input
            id="app-search"
            v-model="searchQuery"
            type="search"
            placeholder="Tìm kiếm môn học, tài liệu..."
            class="h-10 w-full rounded-xl bg-surface-container-low pr-space-md pl-10 font-body-sm text-body-sm text-on-surface transition-all placeholder:text-on-surface-variant focus:bg-surface-container-lowest focus:ring-2 focus:ring-secondary/20 focus:outline-none"
          />
        </div>
      </form>

      <div class="flex shrink-0 items-center gap-space-sm">
        <RouterLink
          v-if="authStore.isStudent"
          :to="{ name: 'chat' }"
          class="flex items-center gap-space-xs rounded-xl bg-primary px-space-md py-space-xs text-on-primary shadow-tier-2 transition-all hover:bg-primary-container"
        >
          <MaterialIcon name="auto_awesome" :size="18" class="text-secondary-fixed" />
          <span class="hidden font-label-lg text-label-lg sm:inline">Hỏi AI</span>
          <span class="sr-only sm:hidden">Hỏi AI</span>
        </RouterLink>
        <UserMenu />
      </div>
    </div>
  </header>
</template>
