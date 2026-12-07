import { onBeforeUnmount, onMounted, ref } from 'vue'

/**
 * Chiều rộng thực (px) của khung biểu đồ, cập nhật khi đổi kích thước. Biểu đồ dùng giá trị này làm viewBox để chữ trục
 * và nhãn luôn đúng cỡ chữ thật (không bị co nhỏ trên màn hình hẹp như khi dùng viewBox cố định).
 */
export function useChartWidth(fallback = 640, min = 260) {
  const container = ref(null)
  const width = ref(fallback)
  let observer = null

  onMounted(() => {
    const measure = (value) => {
      if (value > 0) width.value = Math.max(min, Math.round(value))
    }
    measure(container.value?.clientWidth ?? 0)
    if (typeof ResizeObserver === 'function' && container.value) {
      observer = new ResizeObserver(([entry]) => measure(entry.contentRect.width))
      observer.observe(container.value)
    }
  })
  onBeforeUnmount(() => observer?.disconnect())

  return { container, width }
}
