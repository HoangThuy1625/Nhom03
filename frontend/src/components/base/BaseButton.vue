<script setup>
import { computed } from 'vue'
import { RouterLink } from 'vue-router'

import MaterialIcon from './MaterialIcon.vue'

const props = defineProps({
  /**
   * primary: nút hành động chính (cobalt)
   * secondary: nền trắng, viền mảnh
   * soft: nền surface nhạt (nút phụ, nút liên kết tổ chức)
   * dark: nền navy – dùng cho hành động AI (icon màu secondary-fixed)
   * ghost: không nền
   * danger: hành động xóa
   */
  variant: {
    type: String,
    default: 'primary',
    validator: (value) =>
      ['primary', 'secondary', 'soft', 'dark', 'ghost', 'danger'].includes(value),
  },
  size: {
    type: String,
    default: 'md',
    validator: (value) => ['sm', 'md', 'lg'].includes(value),
  },
  /** Khi có `to`, nút được render là RouterLink */
  to: { type: [String, Object], default: null },
  type: { type: String, default: 'button' },
  iconLeft: { type: String, default: null },
  iconRight: { type: String, default: null },
  loading: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
  block: { type: Boolean, default: false },
})

const variantClasses = {
  primary:
    'bg-secondary text-on-secondary shadow-primary-cta hover:bg-secondary-container hover:text-on-secondary-container',
  secondary:
    'bg-surface-container-lowest text-on-surface border border-outline-variant/40 hover:bg-surface-container-low hover:border-outline-variant',
  soft: 'bg-surface-container-low text-on-surface border border-outline-variant/30 hover:bg-surface-container',
  dark: 'bg-primary text-on-primary shadow-tier-2 hover:bg-primary-container',
  ghost: 'text-primary hover:bg-surface-container-high',
  danger: 'bg-error text-on-error hover:bg-on-error-container',
}

const sizeClasses = {
  sm: 'h-9 px-space-sm gap-1.5 font-label-md text-label-md',
  md: 'h-11 px-space-md gap-space-sm font-label-lg text-label-lg',
  lg: 'h-12 px-space-lg gap-space-sm font-label-lg text-label-lg',
}

const iconSize = computed(() => (props.size === 'sm' ? 16 : 18))
const isDisabled = computed(() => props.disabled || props.loading)
const isLink = computed(() => props.to !== null)

const buttonClasses = computed(() => [
  'inline-flex items-center justify-center rounded-lg transition-all select-none',
  'disabled:cursor-not-allowed disabled:opacity-60',
  variantClasses[props.variant],
  sizeClasses[props.size],
  { 'w-full': props.block, 'pointer-events-none opacity-60': isLink.value && isDisabled.value },
])
</script>

<template>
  <RouterLink
    v-if="isLink"
    :to="to"
    :class="buttonClasses"
    :aria-disabled="isDisabled || undefined"
  >
    <MaterialIcon v-if="iconLeft" :name="iconLeft" :size="iconSize" class="text-current" />
    <slot />
    <MaterialIcon v-if="iconRight" :name="iconRight" :size="iconSize" />
  </RouterLink>
  <button
    v-else
    :type="type"
    :class="buttonClasses"
    :disabled="isDisabled"
    :aria-busy="loading || undefined"
  >
    <span
      v-if="loading"
      class="size-4 animate-spin rounded-full border-2 border-current border-t-transparent"
      aria-hidden="true"
    />
    <MaterialIcon
      v-else-if="iconLeft"
      :name="iconLeft"
      :size="iconSize"
      :class="variant === 'dark' ? 'text-secondary-fixed' : ''"
    />
    <slot />
    <MaterialIcon v-if="iconRight" :name="iconRight" :size="iconSize" />
  </button>
</template>
