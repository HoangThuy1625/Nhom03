<script setup>
import { computed, useId } from 'vue'

defineOptions({ inheritAttrs: false })

const model = defineModel({ type: Boolean, default: false })

const props = defineProps({
  label: { type: String, default: '' },
  error: { type: String, default: '' },
})

const errorId = useId()
const hasError = computed(() => Boolean(props.error))
</script>

<template>
  <div class="flex flex-col gap-1">
    <label class="inline-flex cursor-pointer items-start gap-2.5 select-none">
      <input
        v-model="model"
        v-bind="$attrs"
        type="checkbox"
        class="mt-0.5 size-4 shrink-0 cursor-pointer rounded accent-secondary"
        :aria-invalid="hasError ? 'true' : undefined"
        :aria-describedby="hasError ? errorId : undefined"
      />
      <span class="font-body-sm text-body-sm leading-snug text-on-surface">
        <slot>{{ label }}</slot>
      </span>
    </label>
    <p v-if="hasError" :id="errorId" class="pl-6.5 text-[12px] leading-4 text-error" role="alert">
      {{ error }}
    </p>
  </div>
</template>
