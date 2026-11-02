import { onBeforeUnmount, watch } from 'vue'

/**
 * Hành vi chung cho drawer/modal: khóa cuộn trang khi mở và đóng bằng phím Escape.
 * @param {import('vue').Ref<boolean>} isOpen
 * @param {() => void} close
 */
export function useOverlay(isOpen, close) {
  function onKeydown(event) {
    if (event.key === 'Escape') close()
  }

  function setOpenState(open) {
    document.body.style.overflow = open ? 'hidden' : ''
    if (open) document.addEventListener('keydown', onKeydown)
    else document.removeEventListener('keydown', onKeydown)
  }

  watch(isOpen, setOpenState, { immediate: true })

  onBeforeUnmount(() => setOpenState(false))
}
