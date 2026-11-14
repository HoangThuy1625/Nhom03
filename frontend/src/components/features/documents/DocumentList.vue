<script setup>
import { computed } from 'vue'

import BaseButton from '@/components/base/BaseButton.vue'
import BaseInput from '@/components/base/BaseInput.vue'
import BaseSelect from '@/components/base/BaseSelect.vue'
import EmptyState from '@/components/base/EmptyState.vue'
import MaterialIcon from '@/components/base/MaterialIcon.vue'
import SkeletonBlock from '@/components/base/SkeletonBlock.vue'
import { DOCUMENT_TYPE_OPTIONS, DOCUMENT_TYPES } from '@/config/documentTypes'
import { formatDateTime, formatFileSize } from '@/utils/format'

import DocumentFileIcon from './DocumentFileIcon.vue'

/** { q, subject, type, page } – đồng bộ với query trên URL ở trang cha */
const filters = defineModel('filters', { type: Object, required: true })

const props = defineProps({
  items: { type: Array, required: true },
  meta: { type: Object, required: true },
  status: { type: String, required: true },
  errorMessage: { type: String, default: '' },
})

const emit = defineEmits(['delete', 'retry'])

const subjectOptions = computed(() => [
  { value: '', label: 'Tất cả môn học' },
  ...props.meta.subjects.map((subject) => ({ value: subject, label: subject })),
])

const hasActiveFilters = computed(() =>
  Boolean(filters.value.q || filters.value.subject || filters.value.type),
)

function updateFilter(key, value) {
  filters.value = { ...filters.value, [key]: value, page: 1 }
}

function clearFilters() {
  filters.value = { q: '', subject: '', type: '', page: 1 }
}

function goToPage(page) {
  filters.value = { ...filters.value, page }
}
</script>

<template>
  <!-- Bảng "Tài liệu gần đây" theo Stitch; cột AI (quiz, độ tin cậy) thay bằng Môn học, Ngày tải lên -->
  <section
    class="rounded-xl bg-surface-container-lowest p-space-lg shadow-sm"
    aria-labelledby="document-list-heading"
  >
    <div class="mb-space-md flex flex-col gap-space-xs">
      <h2 id="document-list-heading" class="font-headline-sm text-headline-sm text-on-surface">
        Tài liệu của bạn
      </h2>
      <p class="font-body-sm text-body-sm text-on-surface-variant">
        Chỉ bạn xem được các tài liệu này.
      </p>
    </div>

    <div class="mb-space-md grid grid-cols-1 gap-space-sm md:grid-cols-12" role="search">
      <div class="md:col-span-6">
        <BaseInput
          :model-value="filters.q"
          label="Tìm kiếm"
          type="search"
          icon-left="search"
          placeholder="Tên tài liệu, tên tệp hoặc môn học..."
          maxlength="100"
          @update:model-value="updateFilter('q', $event)"
        />
      </div>
      <div class="md:col-span-3">
        <BaseSelect
          :model-value="filters.subject"
          label="Môn học"
          :options="subjectOptions"
          @update:model-value="updateFilter('subject', $event)"
        />
      </div>
      <div class="md:col-span-3">
        <BaseSelect
          :model-value="filters.type"
          label="Loại tệp"
          :options="DOCUMENT_TYPE_OPTIONS"
          @update:model-value="updateFilter('type', $event)"
        />
      </div>
    </div>

    <div v-if="status === 'loading'" class="flex flex-col gap-space-sm" aria-busy="true">
      <span class="sr-only">Đang tải danh sách tài liệu...</span>
      <SkeletonBlock v-for="row in 3" :key="row" class="h-14 w-full" />
    </div>

    <EmptyState
      v-else-if="status === 'error'"
      icon="cloud_off"
      title="Không tải được danh sách tài liệu"
      :description="errorMessage"
    >
      <BaseButton variant="secondary" icon-left="refresh" @click="emit('retry')">
        Thử lại
      </BaseButton>
    </EmptyState>

    <EmptyState
      v-else-if="items.length === 0 && hasActiveFilters"
      icon="search_off"
      title="Không tìm thấy tài liệu phù hợp"
      description="Thử đổi từ khóa hoặc bỏ bớt bộ lọc."
    >
      <BaseButton variant="secondary" icon-left="filter_alt_off" @click="clearFilters">
        Xóa bộ lọc
      </BaseButton>
    </EmptyState>

    <EmptyState
      v-else-if="items.length === 0"
      icon="upload_file"
      title="Chưa có tài liệu nào"
      description="Tải giáo trình hoặc slide bài giảng đầu tiên lên ở khung phía trên."
    />

    <template v-else>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[640px] text-left font-body-sm text-body-sm">
          <caption class="sr-only">
            Danh sách tài liệu học tập
          </caption>
          <thead>
            <tr class="bg-surface-container-low font-label-md text-label-md text-outline">
              <th scope="col" class="rounded-l-xl px-space-md py-3">Tên tài liệu &amp; Loại</th>
              <th scope="col" class="px-space-md py-3">Môn học</th>
              <th scope="col" class="px-space-md py-3">Dung lượng</th>
              <th scope="col" class="px-space-md py-3">Ngày tải lên</th>
              <th scope="col" class="rounded-r-xl px-space-md py-3 text-right">Thao tác</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="document in items"
              :key="document.id"
              class="transition-colors hover:bg-surface-container-low/60"
            >
              <td class="px-space-md py-3.5">
                <div class="flex items-center gap-space-sm">
                  <DocumentFileIcon :type="document.fileType" />
                  <div class="min-w-0">
                    <RouterLink
                      :to="{ name: 'document-detail', params: { id: document.id } }"
                      class="block max-w-xs truncate font-label-lg text-label-lg font-semibold text-on-surface hover:text-secondary hover:underline"
                      :title="document.title"
                    >
                      {{ document.title }}
                    </RouterLink>
                    <span
                      class="block max-w-xs truncate font-label-sm text-label-sm text-outline"
                      :title="document.originalName"
                    >
                      {{ DOCUMENT_TYPES[document.fileType]?.label ?? 'Tệp' }} •
                      {{ document.originalName }}
                    </span>
                  </div>
                </div>
              </td>
              <td class="px-space-md py-3.5">
                <span
                  class="inline-block max-w-[12rem] truncate rounded-full bg-surface-container px-2.5 py-1 font-label-md text-label-md text-secondary"
                  :title="document.subject"
                >
                  {{ document.subject }}
                </span>
              </td>
              <td class="px-space-md py-3.5 font-medium whitespace-nowrap text-on-surface-variant">
                {{ formatFileSize(document.fileSize) }}
              </td>
              <td class="px-space-md py-3.5 whitespace-nowrap text-on-surface-variant">
                {{ formatDateTime(document.createdAt) }}
              </td>
              <td class="px-space-md py-3.5">
                <div class="flex items-center justify-end gap-1">
                  <RouterLink
                    :to="{ name: 'document-detail', params: { id: document.id } }"
                    class="rounded-lg p-1.5 text-outline transition-colors hover:bg-surface-container hover:text-on-surface"
                    :aria-label="`Xem chi tiết ${document.title}`"
                  >
                    <MaterialIcon name="visibility" :size="20" />
                  </RouterLink>
                  <button
                    type="button"
                    class="rounded-lg p-1.5 text-outline transition-colors hover:bg-error-container hover:text-on-error-container"
                    :aria-label="`Xóa ${document.title}`"
                    @click="emit('delete', document)"
                  >
                    <MaterialIcon name="delete" :size="20" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <nav
        class="mt-space-md flex flex-col items-center justify-between gap-space-sm font-label-md text-label-md text-on-surface-variant sm:flex-row"
        aria-label="Phân trang tài liệu"
      >
        <span>
          Trang {{ meta.currentPage }} / {{ meta.lastPage }} · {{ meta.total }} tài liệu
        </span>
        <div class="flex items-center gap-space-xs">
          <BaseButton
            variant="secondary"
            size="sm"
            icon-left="chevron_left"
            :disabled="meta.currentPage <= 1"
            @click="goToPage(meta.currentPage - 1)"
          >
            Trước
          </BaseButton>
          <BaseButton
            variant="secondary"
            size="sm"
            icon-right="chevron_right"
            :disabled="meta.currentPage >= meta.lastPage"
            @click="goToPage(meta.currentPage + 1)"
          >
            Sau
          </BaseButton>
        </div>
      </nav>
    </template>
  </section>
</template>
