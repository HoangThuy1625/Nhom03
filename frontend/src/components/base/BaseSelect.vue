<script setup>
import { computed, useId } from 'vue'

import MaterialIcon from './MaterialIcon.vue'

defineOptions({ inheritAttrs: false })

const model = defineModel({ type: [String, Number], default: '' })

const props = defineProps({
  label: { type: String, default: '' },
  id: { type: String, default: null },
  /** [{ value, label }] */
  options: { type: Array, required: true },
  placeholder: { type: String, default: '' },
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
})

const generatedId = useId()
const selectId = computed(() => props.id ?? generatedId)
const errorId = computed(() => `${selectId.value}-error`)
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label
      v-if="label"
      :for="selectId"
      class="font-label-md text-label-md font-semibold text-on-surface"
    >
      {{ label }}<span v-if="required" class="text-error" aria-hidden="true"> *</span>
    </label>
    <div class="relative flex items-center">
      <select
        :id="selectId"
        v-model="model"
        v-bind="$attrs"
        :required="required"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="error ? errorId : undefined"
        class="h-11 w-full cursor-pointer appearance-none rounded-lg border bg-surface-container-low pr-10 pl-3 font-body-sm text-body-sm text-on-surface transition-all focus:bg-surface-container-lowest focus:ring-2 focus:outline-none"
        :class="
          error
            ? 'border-error focus:ring-error/20'
            : 'border-outline-variant/30 focus:ring-secondary/20'
        "
      >
        <option v-if="placeholder" value="" disabled>{{ placeholder }}</option>
        <option v-for="option in options" :key="option.value" :value="option.value">
          {{ option.label }}
        </option>
      </select>
      <MaterialIcon
        name="expand_more"
        :size="20"
        class="pointer-events-none absolute right-3 text-outline"
      />
    </div>
    <p v-if="error" :id="errorId" class="text-[12px] leading-4 text-error" role="alert">
      {{ error }}
    </p>
  </div>
</template>
