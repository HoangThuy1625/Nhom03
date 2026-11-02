<script setup>
import MaterialIcon from './MaterialIcon.vue'

defineProps({
  icon: { type: String, default: 'inbox' },
  title: { type: String, required: true },
  description: { type: String, default: '' },
})
</script>

<template>
  <div class="flex flex-col items-center justify-center px-space-md py-space-2xl text-center">
    <div
      class="mb-space-md flex size-14 items-center justify-center rounded-2xl bg-surface-container-low text-secondary"
    >
      <MaterialIcon :name="icon" :size="28" />
    </div>
    <h2 class="font-headline-sm text-headline-sm text-on-surface">{{ title }}</h2>
    <p
      v-if="description"
      class="mt-space-xs max-w-md font-body-sm text-body-sm text-on-surface-variant"
    >
      {{ description }}
    </p>
    <div v-if="$slots.default" class="mt-space-lg flex flex-wrap justify-center gap-space-sm">
      <slot />
    </div>
  </div>
</template>
