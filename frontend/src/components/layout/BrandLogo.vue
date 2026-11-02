<script setup>
import MaterialIcon from '@/components/base/MaterialIcon.vue'

defineProps({
  to: { type: [String, Object], default: '/' },
  /** Hiện dòng mô tả dưới tên (header Layout B) */
  showTagline: { type: Boolean, default: false },
  size: {
    type: String,
    default: 'md',
    validator: (value) => ['sm', 'md'].includes(value),
  },
})
</script>

<template>
  <RouterLink
    :to="to"
    class="group flex shrink-0 items-center gap-space-sm"
    aria-label="EduAI LMS – Trang chủ"
  >
    <span
      class="flex items-center justify-center rounded-lg bg-primary text-on-primary shadow-sm transition-colors group-hover:bg-secondary"
      :class="size === 'sm' ? 'size-8' : 'size-10'"
    >
      <MaterialIcon name="school" :size="size === 'sm' ? 20 : 24" />
    </span>
    <span class="flex flex-col">
      <span class="font-headline-sm text-headline-sm font-bold tracking-tight text-primary">
        EduAI <span class="text-secondary">LMS</span>
      </span>
      <span
        v-if="showTagline"
        class="hidden font-label-sm text-label-sm text-on-surface-variant sm:inline-block"
      >
        Học tập cá nhân hóa với AI
      </span>
    </span>
  </RouterLink>
</template>
