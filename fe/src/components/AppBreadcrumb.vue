<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { Home, ChevronRight, MoreHorizontal } from 'lucide-vue-next'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  items: {
    type: Array,
    default: () => []
  },
  maxVisible: {
    type: Number,
    default: 4
  }
})

const showCollapsedMenu = ref(false)
const dropdownRef = ref(null)

const shouldCollapse = computed(() => props.items.length > props.maxVisible && props.items.length >= 4)

const headItem = computed(() => (shouldCollapse.value ? props.items[0] : null))
const collapsedItems = computed(() => (shouldCollapse.value ? props.items.slice(1, -2) : []))
const tailItems = computed(() => (shouldCollapse.value ? props.items.slice(-2) : props.items))

function handleItemClick(item) {
  if (!item || typeof item.onClick !== 'function') return
  showCollapsedMenu.value = false
  item.onClick()
}

function handleOutsideClick(e) {
  if (dropdownRef.value && !dropdownRef.value.contains(e.target)) {
    showCollapsedMenu.value = false
  }
}

onMounted(() => {
  document.addEventListener('click', handleOutsideClick)
})

onUnmounted(() => {
  document.removeEventListener('click', handleOutsideClick)
})
</script>

<template>
  <nav
    v-if="items.length > 0"
    :aria-label="l('Breadcrumb navigation', 'Navigasi breadcrumb')"
    class="flex items-center flex-wrap gap-1 px-3 py-1.5 bg-white/85 backdrop-blur-xs border border-gray-200/80 rounded-2xl shadow-2xs text-xs w-fit max-w-full"
  >
    <!-- Head Item when collapsed -->
    <template v-if="shouldCollapse && headItem">
      <button
        type="button"
        @click="handleItemClick(headItem)"
        :title="headItem.fullLabel || headItem.label"
        class="inline-flex items-center gap-1.5 px-2 py-1 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-[#EBF4FC]/70 font-medium transition cursor-pointer max-w-[140px] sm:max-w-[190px]"
      >
        <Home class="w-3.5 h-3.5 shrink-0 text-[#0067AC]" />
        <span class="truncate">{{ headItem.label }}</span>
      </button>

      <ChevronRight class="w-3.5 h-3.5 text-gray-300 shrink-0" />

      <!-- Collapsed Middle Items Dropdown (...) -->
      <div ref="dropdownRef" class="relative inline-flex items-center">
        <button
          type="button"
          @click.stop="showCollapsedMenu = !showCollapsedMenu"
          :title="l('Show intermediate pages', 'Lihat halaman sebelumnya')"
          class="inline-flex items-center justify-center w-7 h-6 rounded-lg bg-gray-100 hover:bg-[#EBF4FC] text-gray-600 hover:text-[#0067AC] transition cursor-pointer"
        >
          <MoreHorizontal class="w-3.5 h-3.5" />
        </button>

        <div
          v-if="showCollapsedMenu"
          class="absolute left-0 top-full mt-1.5 min-w-[200px] max-w-[280px] bg-white border border-gray-200 rounded-xl shadow-lg p-1.5 z-50 space-y-0.5"
        >
          <button
            v-for="mid in collapsedItems"
            :key="mid.key"
            type="button"
            @click="handleItemClick(mid)"
            :title="mid.fullLabel || mid.label"
            class="w-full text-left px-2.5 py-1.5 rounded-lg text-xs font-medium text-gray-700 hover:bg-[#EBF4FC] hover:text-[#0067AC] transition flex items-center gap-1.5 cursor-pointer"
          >
            <ChevronRight class="w-3 h-3 text-gray-400 shrink-0" />
            <span class="truncate">{{ mid.label }}</span>
          </button>
        </div>
      </div>

      <ChevronRight class="w-3.5 h-3.5 text-gray-300 shrink-0" />
    </template>

    <!-- Visible Tail Items (or All Items when not collapsed) -->
    <template v-for="(item, idx) in tailItems" :key="item.key">
      <ChevronRight
        v-if="idx > 0"
        class="w-3.5 h-3.5 text-gray-300 shrink-0"
      />

      <span
        v-if="idx === tailItems.length - 1 || !item.onClick"
        :title="item.fullLabel || item.label"
        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg font-bold text-[#002855] bg-[#EBF4FC]/70 border border-blue-100 max-w-[160px] sm:max-w-[240px]"
      >
        <Home v-if="!shouldCollapse && idx === 0" class="w-3.5 h-3.5 shrink-0 text-[#0067AC]" />
        <span class="truncate">{{ item.label }}</span>
      </span>

      <button
        v-else
        type="button"
        @click="handleItemClick(item)"
        :title="item.fullLabel || item.label"
        class="inline-flex items-center gap-1.5 px-2 py-1 rounded-lg text-gray-500 hover:text-[#0067AC] hover:bg-[#EBF4FC]/70 font-medium transition cursor-pointer max-w-[140px] sm:max-w-[200px]"
      >
        <Home v-if="!shouldCollapse && idx === 0" class="w-3.5 h-3.5 shrink-0 text-[#0067AC]" />
        <span class="truncate">{{ item.label }}</span>
      </button>
    </template>
  </nav>
</template>
