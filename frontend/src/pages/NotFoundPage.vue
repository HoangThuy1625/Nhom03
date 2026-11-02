<script setup>
import BaseButton from '@/components/base/BaseButton.vue'
import EmptyState from '@/components/base/EmptyState.vue'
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
      <BaseButton :to="{ name: 'dashboard' }" icon-right="arrow_forward">
        Vào không gian học tập
      </BaseButton>
    </EmptyState>
  </div>
</template>
