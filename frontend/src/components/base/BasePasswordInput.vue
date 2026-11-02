<script setup>
import { ref } from 'vue'

import BaseInput from './BaseInput.vue'
import MaterialIcon from './MaterialIcon.vue'

const model = defineModel({ type: String, default: '' })

defineProps({
  iconLeft: { type: String, default: 'lock' },
  /** 'current-password' cho đăng nhập, 'new-password' cho đăng ký */
  autocomplete: { type: String, default: 'current-password' },
})

const isVisible = ref(false)
</script>

<template>
  <BaseInput
    v-model="model"
    :type="isVisible ? 'text' : 'password'"
    :icon-left="iconLeft"
    :autocomplete="autocomplete"
  >
    <template v-if="$slots['label-action']" #label-action>
      <slot name="label-action" />
    </template>
    <template #trailing>
      <button
        type="button"
        class="rounded p-1 text-outline transition-colors hover:text-on-surface"
        :aria-label="isVisible ? 'Ẩn mật khẩu' : 'Hiện mật khẩu'"
        :aria-pressed="isVisible"
        @click="isVisible = !isVisible"
      >
        <MaterialIcon :name="isVisible ? 'visibility_off' : 'visibility'" :size="20" />
      </button>
    </template>
  </BaseInput>
</template>
