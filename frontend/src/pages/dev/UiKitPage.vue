<script setup>
import { ref } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import BaseCard from '@/components/base/BaseCard.vue'
import BaseCheckbox from '@/components/base/BaseCheckbox.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseModal from '@/components/base/BaseModal.vue'
import BasePasswordInput from '@/components/base/BasePasswordInput.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import BaseTabs from '@/components/base/BaseTabs.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MockDataBadge from '@/components/base/MockDataBadge.vue'
import ProgressBar from '@/components/base/ProgressBar.vue'
import ProgressRing from '@/components/base/ProgressRing.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import StatusChip from '@/components/base/StatusChip.vue'

// Trang chỉ dùng khi phát triển (route /dev/ui-kit không có trong bản build production).
// Mọi giá trị dưới đây là dữ liệu mẫu để xem trước component.
const email = ref('')
const password = ref('')
const remember = ref(true)
const subject = ref('')
const activeTab = ref('login')
const isModalOpen = ref(false)
const isLoading = ref(false)

const subjectOptions = [
  { value: 'database', label: 'Cơ sở dữ liệu' },
  { value: 'algorithms', label: 'Cấu trúc dữ liệu & Giải thuật' },
]

const authTabs = [
  { value: 'login', label: 'Đăng nhập', icon: 'lock' },
  { value: 'register', label: 'Đăng ký sinh viên', icon: 'person_add' },
]

function simulateLoading() {
  isLoading.value = true
  setTimeout(() => (isLoading.value = false), 1500)
}
</script>

<template>
  <div class="flex flex-col gap-gutter-lg">
    <header class="flex flex-wrap items-center gap-space-sm">
      <h1 class="font-headline-lg text-headline-lg text-on-surface">UI Kit</h1>
      <MockDataBadge />
    </header>

    <BaseCard>
      <h2 class="mb-space-md font-headline-sm text-headline-sm">Typography</h2>
      <div class="flex flex-col gap-space-sm">
        <p
          class="font-display-lg-mobile text-display-lg-mobile md:font-display-lg md:text-display-lg"
        >
          Display LG
        </p>
        <p class="font-headline-xl text-headline-xl">Headline XL</p>
        <p class="font-headline-lg text-headline-lg">Headline LG</p>
        <p class="font-headline-md text-headline-md">Headline MD</p>
        <p class="font-headline-sm text-headline-sm">Headline SM</p>
        <p class="font-body-lg text-body-lg">Body LG – Tiếng Việt có dấu: Học tập cá nhân hóa</p>
        <p class="font-body-md text-body-md">Body MD</p>
        <p class="font-body-sm text-body-sm text-on-surface-variant">Body SM</p>
        <p class="font-label-lg text-label-lg">Label LG</p>
        <p class="font-label-sm text-label-sm uppercase">Label SM</p>
      </div>
    </BaseCard>

    <BaseCard>
      <h2 class="mb-space-md font-headline-sm text-headline-sm">Buttons</h2>
      <div class="flex flex-wrap gap-space-sm">
        <BaseButton icon-right="arrow_forward">Primary</BaseButton>
        <BaseButton variant="secondary">Secondary</BaseButton>
        <BaseButton variant="soft">Soft</BaseButton>
        <BaseButton variant="dark" icon-left="auto_awesome">Hỏi AI</BaseButton>
        <BaseButton variant="ghost">Ghost</BaseButton>
        <BaseButton variant="danger" icon-left="delete">Xóa</BaseButton>
        <BaseButton :loading="isLoading" @click="simulateLoading">Loading</BaseButton>
        <BaseButton disabled>Disabled</BaseButton>
        <BaseButton size="sm">Small</BaseButton>
        <BaseButton size="lg">Large</BaseButton>
      </div>
    </BaseCard>

    <div class="grid grid-cols-1 gap-gutter lg:grid-cols-2">
      <BaseCard>
        <h2 class="mb-space-md font-headline-sm text-headline-sm">Form</h2>
        <div class="flex flex-col gap-space-md">
          <BaseTabs v-model="activeTab" :tabs="authTabs" aria-label="Chế độ xác thực" />
          <BaseInput
            v-model="email"
            label="Email sinh viên"
            type="email"
            icon-left="alternate_email"
            placeholder="email@example.com"
            hint="Dùng email bạn đăng ký tài khoản."
            required
          />
          <BasePasswordInput
            v-model="password"
            label="Mật khẩu"
            error="Mật khẩu tối thiểu 8 ký tự."
          >
            <template #label-action>
              <a href="#" class="font-label-md text-label-md text-secondary hover:underline">
                Quên mật khẩu?
              </a>
            </template>
          </BasePasswordInput>
          <BaseSelect
            v-model="subject"
            label="Môn học"
            :options="subjectOptions"
            placeholder="Chọn môn học"
          />
          <BaseCheckbox v-model="remember" label="Ghi nhớ đăng nhập" />
        </div>
      </BaseCard>

      <BaseCard>
        <h2 class="mb-space-md font-headline-sm text-headline-sm">Trạng thái & tiến độ</h2>
        <div class="flex flex-col gap-space-lg">
          <div class="flex flex-wrap gap-space-sm">
            <StatusChip tone="info">Đang học</StatusChip>
            <StatusChip tone="success" icon="check">Hoàn thành</StatusChip>
            <StatusChip tone="ai" icon="auto_awesome">AI gợi ý</StatusChip>
            <StatusChip tone="warning">Cần ôn tập</StatusChip>
            <StatusChip tone="danger">Lỗi</StatusChip>
            <StatusChip>Nháp</StatusChip>
          </div>
          <ProgressBar :value="64" label="Tiến độ mục tiêu" show-value />
          <ProgressBar :value="100" tone="tertiary" label="Hoàn thành" show-value size="sm" />
          <div class="flex items-center gap-space-lg">
            <ProgressRing :value="85" label="Tiến độ giai đoạn" />
            <ProgressRing :value="40" :size="96" :stroke-width="8" label="Điểm quiz">
              <span class="font-headline-md text-headline-md">4.0</span>
              <span class="font-label-sm text-label-sm text-on-surface-variant">/ 10 điểm</span>
            </ProgressRing>
          </div>
          <div class="flex flex-col gap-space-sm">
            <SkeletonBlock class="h-4 w-3/4" />
            <SkeletonBlock class="h-4 w-1/2" />
          </div>
          <BaseButton variant="secondary" icon-left="open_in_new" @click="isModalOpen = true">
            Mở modal
          </BaseButton>
        </div>
      </BaseCard>
    </div>

    <BaseCard>
      <EmptyState
        icon="upload_file"
        title="Chưa có tài liệu"
        description="Tải lên tài liệu đầu tiên để AI tóm tắt và tạo quiz."
      >
        <BaseButton icon-left="upload">Tải lên tài liệu</BaseButton>
      </EmptyState>
    </BaseCard>

    <BaseModal v-model:open="isModalOpen" title="Xóa môn học?">
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Tài liệu thuộc môn học này sẽ không bị xóa. Hành động không thể hoàn tác.
      </p>
      <template #footer>
        <BaseButton variant="secondary" @click="isModalOpen = false">Hủy</BaseButton>
        <BaseButton variant="danger" @click="isModalOpen = false">Xóa</BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
