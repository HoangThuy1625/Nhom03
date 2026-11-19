<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'

import MaterialIcon from '@/components/base/MaterialIcon.vue'
import { useAuthStore } from '@/stores/auth'
import { ROLE_LABELS } from '@/utils/roles'

const authStore = useAuthStore()
const router = useRouter()

const isOpen = ref(false)
const rootRef = ref(null)

// Thông tin do server trả về sau khi xác thực (route này chỉ vào được khi đã đăng nhập)
const roleLabel = computed(() => ROLE_LABELS[authStore.role] ?? '')
const displayName = computed(() => authStore.user?.fullName || roleLabel.value || 'Tài khoản')
const email = computed(() => authStore.user?.email ?? '')

function onDocumentClick(event) {
  if (!rootRef.value?.contains(event.target)) isOpen.value = false
}

function onKeydown(event) {
  if (event.key === 'Escape') isOpen.value = false
}

const isLoggingOut = ref(false)

async function logout() {
  isLoggingOut.value = true
  await authStore.logout()
  isLoggingOut.value = false
  isOpen.value = false
  router.push({ name: 'login' })
}

onMounted(() => {
  document.addEventListener('click', onDocumentClick)
  document.addEventListener('keydown', onKeydown)
})

onBeforeUnmount(() => {
  document.removeEventListener('click', onDocumentClick)
  document.removeEventListener('keydown', onKeydown)
})
</script>

<template>
  <div ref="rootRef" class="relative">
    <button
      type="button"
      class="group flex items-center gap-space-xs rounded-full p-1 transition-colors hover:bg-surface-container-low"
      :aria-expanded="isOpen"
      aria-haspopup="menu"
      aria-label="Tài khoản"
      @click="isOpen = !isOpen"
    >
      <span class="flex size-8 items-center justify-center rounded-full bg-primary text-on-primary">
        <MaterialIcon name="person" :size="18" />
      </span>
      <MaterialIcon
        name="expand_more"
        :size="18"
        class="hidden text-outline transition-colors group-hover:text-on-surface lg:inline"
      />
    </button>

    <Transition
      enter-active-class="transition duration-150 ease-out"
      enter-from-class="scale-95 opacity-0"
      leave-active-class="transition duration-100 ease-in"
      leave-to-class="scale-95 opacity-0"
    >
      <div
        v-if="isOpen"
        class="absolute right-0 mt-2 w-60 origin-top-right rounded-xl border border-outline-variant/30 bg-surface-container-lowest p-space-xs shadow-tier-2"
        role="menu"
      >
        <div class="border-b border-outline-variant/30 px-space-sm py-space-sm">
          <p class="truncate font-label-lg text-label-lg text-on-surface">{{ displayName }}</p>
          <p class="truncate font-body-sm text-body-sm text-on-surface-variant">{{ email }}</p>
          <p
            v-if="roleLabel"
            class="mt-1 inline-flex rounded-full bg-secondary-fixed px-space-sm py-0.5 font-label-sm text-label-sm text-on-secondary-fixed-variant"
          >
            {{ roleLabel }}
          </p>
        </div>
        <button
          type="button"
          role="menuitem"
          class="mt-space-xs flex w-full items-center gap-space-sm rounded-lg px-space-sm py-space-sm font-label-lg text-label-lg text-on-surface-variant hover:bg-surface-container-low hover:text-error disabled:opacity-60"
          :disabled="isLoggingOut"
          @click="logout"
        >
          <MaterialIcon name="logout" :size="18" />
          {{ isLoggingOut ? 'Đang đăng xuất...' : 'Đăng xuất' }}
        </button>
      </div>
    </Transition>
  </div>
</template>
