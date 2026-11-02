<script setup>
import { computed, useId } from 'vue'

import MaterialIcon from './MaterialIcon.vue'

defineOptions({ inheritAttrs: false })

const model = defineModel({ type: [String, Number], default: '' })

const props = defineProps({
  label: { type: String, default: '' },
  id: { type: String, default: null },
  type: { type: String, default: 'text' },
  iconLeft: { type: String, default: null },
  hint: { type: String, default: '' },
  /** 'success' dùng cho phản hồi hợp lệ, vd: "Mật khẩu xác nhận trùng khớp." */
  hintTone: {
    type: String,
    default: 'default',
    validator: (value) => ['default', 'success'].includes(value),
  },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
})

const generatedId = useId()
const inputId = computed(() => props.id ?? generatedId)
const messageId = computed(() => `${inputId.value}-message`)
const hasMessage = computed(() => Boolean(props.error || props.hint))
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <div v-if="label || $slots['label-action']" class="flex items-center justify-between gap-2">
      <label
        v-if="label"
        :for="inputId"
        class="font-label-md text-label-md font-semibold text-on-surface"
      >
        {{ label }}<span v-if="required" class="text-error" aria-hidden="true"> *</span>
      </label>
      <slot name="label-action" />
    </div>

    <div class="relative flex items-center">
      <MaterialIcon
        v-if="iconLeft"
        :name="iconLeft"
        :size="20"
        class="pointer-events-none absolute left-3 text-outline"
      />
      <input
        :id="inputId"
        v-model="model"
        v-bind="$attrs"
        :type="type"
        :required="required"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="hasMessage ? messageId : undefined"
        class="h-11 w-full rounded-lg border bg-surface-container-low font-body-sm text-body-sm text-on-surface transition-all placeholder:text-outline focus:bg-surface-container-lowest focus:ring-2 focus:outline-none disabled:cursor-not-allowed disabled:opacity-60"
        :class="[
          iconLeft ? 'pl-10' : 'pl-3',
          $slots.trailing ? 'pr-11' : 'pr-3',
          error
            ? 'border-error focus:ring-error/20'
            : 'border-outline-variant/30 focus:ring-secondary/20',
        ]"
      />
      <div v-if="$slots.trailing" class="absolute right-2 flex items-center">
        <slot name="trailing" />
      </div>
    </div>

    <p
      v-if="hasMessage"
      :id="messageId"
      class="font-body-sm text-[12px] leading-4"
      :class="
        error
          ? 'text-error'
          : hintTone === 'success'
            ? 'text-status-success'
            : 'text-on-surface-variant'
      "
      :role="error ? 'alert' : undefined"
    >
      {{ error || hint }}
    </p>
  </div>
</template>
