<script setup>
defineProps({
  as: { type: String, default: 'section' },
  padding: {
    type: String,
    default: 'lg',
    validator: (value) => ['none', 'md', 'lg'].includes(value),
  },
})

const paddingClasses = {
  none: '',
  md: 'p-space-md',
  lg: 'p-space-md md:p-space-lg',
}
</script>

<template>
  <!-- Tầng 1 (DESIGN.md): nền trắng, viền mảnh, bóng nhẹ -->
  <component
    :is="as"
    class="rounded-xl border border-outline-variant/30 bg-surface-container-lowest shadow-tier-1"
    :class="paddingClasses[padding]"
  >
    <slot />
  </component>
</template>
