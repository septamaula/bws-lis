<script setup>
import { ref, onMounted, onUnmounted } from 'vue'

const visible = ref(false)
const text = ref('')
const pos = ref({ top: 0, left: 0, placement: 'top' })

let activeEl = null

function findTruncatedElement(startEl) {
  if (!(startEl instanceof Element)) return null
  if (startEl.closest('[data-custom-tooltip]')) return null

  const cell = startEl.closest('td, th')
  if (!cell || !cell.closest('table')) return null

  let cur = startEl
  while (cur && cur !== cell.parentElement) {
    const style = window.getComputedStyle(cur)
    const hasEllipsis =
      style.textOverflow === 'ellipsis' ||
      cur.classList.contains('truncate') ||
      (typeof cur.className === 'string' && cur.className.includes('line-clamp-'))

    if (hasEllipsis) {
      const isHorizontallyTruncated = cur.scrollWidth > cur.clientWidth + 1
      const isVerticallyClamped = cur.scrollHeight > cur.clientHeight + 1 && style.overflow !== 'visible'
      if (isHorizontallyTruncated || isVerticallyClamped) {
        return cur
      }
    }
    if (cur === cell) break
    cur = cur.parentElement
  }

  return null
}

function hideTooltip() {
  visible.value = false
  activeEl = null
}

function updatePosition(el) {
  const rect = el.getBoundingClientRect()
  const maxWidth = 300
  const left = Math.max(12, Math.min(rect.left, window.innerWidth - maxWidth - 16))
  const showAbove = rect.top > 80

  pos.value = {
    left,
    top: showAbove ? rect.top - 8 : rect.bottom + 8,
    placement: showAbove ? 'top' : 'bottom'
  }
}

function handlePointerOver(e) {
  const truncated = findTruncatedElement(e.target)
  if (!truncated) {
    if (activeEl && !activeEl.contains(e.target)) {
      hideTooltip()
    }
    return
  }

  // Promote native title attribute so browser default tooltip never overlaps
  const nativeTitle = truncated.getAttribute('title')
  if (nativeTitle) {
    truncated.setAttribute('data-tooltip', nativeTitle)
    truncated.removeAttribute('title')
  }

  const content = (truncated.getAttribute('data-tooltip') || truncated.innerText || '').trim()
  if (!content) {
    hideTooltip()
    return
  }

  activeEl = truncated
  text.value = content
  updatePosition(truncated)
  visible.value = true
}

function handlePointerOut(e) {
  if (!activeEl) return
  const related = e.relatedTarget
  if (!related || !(related instanceof Node) || !activeEl.contains(related)) {
    hideTooltip()
  }
}

onMounted(() => {
  document.addEventListener('mouseover', handlePointerOver, true)
  document.addEventListener('mouseout', handlePointerOut, true)
  window.addEventListener('scroll', hideTooltip, true)
  document.addEventListener('pointerdown', hideTooltip, true)
})

onUnmounted(() => {
  document.removeEventListener('mouseover', handlePointerOver, true)
  document.removeEventListener('mouseout', handlePointerOut, true)
  window.removeEventListener('scroll', hideTooltip, true)
  document.removeEventListener('pointerdown', hideTooltip, true)
})
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-150 ease-out"
      enter-from-class="opacity-0 scale-95"
      enter-to-class="opacity-100 scale-100"
      leave-active-class="transition duration-100 ease-in"
      leave-from-class="opacity-100 scale-100"
      leave-to-class="opacity-0 scale-95"
    >
      <div
        v-if="visible"
        role="tooltip"
        :style="{
          position: 'fixed',
          left: `${pos.left}px`,
          top: `${pos.top}px`,
          transform: pos.placement === 'top' ? 'translateY(-100%)' : 'translateY(0)'
        }"
        class="pointer-events-none z-[9999] max-w-[300px] rounded-xl bg-[#002855] text-white px-3 py-2 text-[11px] font-medium shadow-lg border border-white/10 leading-snug whitespace-normal break-words"
      >
        {{ text }}
      </div>
    </Transition>
  </Teleport>
</template>
