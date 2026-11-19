<script setup>
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import { useAuthStore } from '@/stores/auth'

const authStore = useAuthStore()
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-space-2xl sm:px-6 lg:px-8">
    <EmptyState
      icon="travel_explore"
      title="Không tìm thấy trang"
      description="Đường dẫn bạn truy cập không tồn tại hoặc đã bị thay đổi."
    >
      <BaseButton :to="{ name: 'landing' }" variant="secondary" icon-left="home">
        Về trang chủ
      </BaseButton>
      <BaseButton
        :to="authStore.isAuthenticated ? authStore.homeRoute : { name: 'login' }"
        icon-right="arrow_forward"
      >
        {{ authStore.isAuthenticated ? 'Về trang chính của tôi' : 'Đăng nhập' }}
      </BaseButton>
    </EmptyState>
  </div>
</template>
