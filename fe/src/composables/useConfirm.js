import { reactive } from 'vue'

const confirmState = reactive({
  isOpen: false,
  title: '',
  message: '',
  confirmText: '',
  cancelText: '',
  variant: 'primary', // 'primary' | 'danger'
  resolver: null
})

export function useConfirm() {
  function confirmAction({
    title = '',
    message = '',
    confirmText = '',
    cancelText = '',
    variant = 'primary'
  } = {}) {
    if (confirmState.resolver) {
      confirmState.resolver(false)
      confirmState.resolver = null
    }
    confirmState.title = title
    confirmState.message = message
    confirmState.confirmText = confirmText
    confirmState.cancelText = cancelText
    confirmState.variant = variant
    confirmState.isOpen = true

    return new Promise(resolve => {
      confirmState.resolver = resolve
    })
  }

  function resolveConfirm(result) {
    confirmState.isOpen = false
    if (confirmState.resolver) {
      confirmState.resolver(result)
      confirmState.resolver = null
    }
  }

  return {
    confirmState,
    confirmAction,
    resolveConfirm
  }
}
