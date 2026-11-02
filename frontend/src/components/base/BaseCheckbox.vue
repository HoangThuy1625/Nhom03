<script setup>
defineOptions({ inheritAttrs: false })

const model = defineModel({ type: Boolean, default: false })

defineProps({
  label: { type: String, default: '' },
})
</script>

<template>
  <label class="inline-flex cursor-pointer items-start gap-2.5 select-none">
    <input
      v-model="model"
      v-bind="$attrs"
      type="checkbox"
      class="mt-0.5 size-4 shrink-0 cursor-pointer rounded accent-secondary"
    />
    <span class="font-body-sm text-body-sm leading-snug text-on-surface">
      <slot>{{ label }}</slot>
    </span>
  </label>
</template>
