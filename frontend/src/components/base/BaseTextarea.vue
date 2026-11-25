<script setup>
import { computed, useId } from 'vue'

defineOptions({ inheritAttrs: false })

const model = defineModel({ type: String, default: '' })

const props = defineProps({
  label: { type: String, default: '' },
  id: { type: String, default: null },
  rows: { type: Number, default: 4 },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
  /** Hiển thị bộ đếm ký tự khi có giới hạn */
  maxLength: { type: Number, default: null },
})

const generatedId = useId()
const inputId = computed(() => props.id ?? generatedId)
const messageId = computed(() => `${inputId.value}-message`)
const hasMessage = computed(() => Boolean(props.error || props.hint))
const length = computed(() => (model.value ?? '').length)
</script>

<template>
  <!-- Cùng phong cách với BaseInput (DESIGN.md – Form Elements) -->
  <div class="flex flex-col gap-1.5">
    <div v-if="label" class="flex items-center justify-between gap-2">
      <label :for="inputId" class="font-label-md text-label-md font-semibold text-on-surface">
        {{ label }}<span v-if="required" class="text-error" aria-hidden="true"> *</span>
      </label>
      <span
        v-if="maxLength"
        class="font-label-sm text-label-sm"
        :class="length > maxLength ? 'text-error' : 'text-outline'"
      >
        {{ length }}/{{ maxLength }}
      </span>
    </div>
    <textarea
      :id="inputId"
      v-model="model"
      v-bind="$attrs"
      :rows="rows"
      :required="required"
      :aria-invalid="error ? 'true' : undefined"
      :aria-describedby="hasMessage ? messageId : undefined"
      class="w-full resize-y rounded-lg border bg-surface-container-low px-3 py-2.5 font-body-sm text-body-sm text-on-surface transition-all placeholder:text-outline focus:bg-surface-container-lowest focus:ring-2 focus:outline-none disabled:cursor-not-allowed disabled:opacity-60"
      :class="
        error
          ? 'border-error focus:ring-error/20'
          : 'border-outline-variant/30 focus:ring-secondary/20'
      "
    />
    <p
      v-if="hasMessage"
      :id="messageId"
      class="font-body-sm text-[12px] leading-4"
      :class="error ? 'text-error' : 'text-on-surface-variant'"
      :role="error ? 'alert' : undefined"
    >
      {{ error || hint }}
    </p>
  </div>
</template>
