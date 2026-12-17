<script setup>
import { ref, computed, onMounted, onBeforeUnmount, nextTick } from 'vue'
import { ChevronDown, Search, X, Check } from 'lucide-vue-next'
import { useI18n } from '@/i18n'

const { t, l } = useI18n()

const props = defineProps({
  modelValue: {
    type: [String, Number, Boolean, null],
    default: ''
  },
  options: {
    type: Array,
    default: () => []
  },
  placeholder: {
    type: String,
    default: ''
  },
  disabled: {
    type: Boolean,
    default: false
  },
  searchPlaceholder: {
    type: String,
    default: ''
  },
  clearable: {
    type: Boolean,
    default: false
  },
  allowCustom: {
    type: Boolean,
    default: false
  },
  customActionLabel: {
    type: String,
    default: ''
  },
  valueKey: {
    type: String,
    default: 'value'
  },
  labelKey: {
    type: String,
    default: 'label'
  },
  inputClass: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['update:modelValue', 'change'])

const isOpen = ref(false)
const searchQuery = ref('')
const searchInputRef = ref(null)
const containerRef = ref(null)
const panelRef = ref(null)
const highlightedIndex = ref(-1)
const dropdownStyle = ref({})

function updateDropdownPosition() {
  if (!containerRef.value) return
  const rect = containerRef.value.getBoundingClientRect()
  const spaceBelow = window.innerHeight - rect.bottom
  const spaceAbove = rect.top
  const panelWidth = Math.max(rect.width, 240)
  const maxLeft = Math.max(8, window.innerWidth - panelWidth - 8)
  const left = Math.min(Math.max(8, rect.left), maxLeft)

  if (spaceBelow < 240 && spaceAbove > spaceBelow) {
    dropdownStyle.value = {
      position: 'fixed',
      bottom: `${Math.max(8, window.innerHeight - rect.top + 6)}px`,
      left: `${left}px`,
      width: `${panelWidth}px`,
      zIndex: 9999
    }
  } else {
    dropdownStyle.value = {
      position: 'fixed',
      top: `${rect.bottom + 6}px`,
      left: `${left}px`,
      width: `${panelWidth}px`,
      zIndex: 9999
    }
  }
}

// Normalize options to { value, label, subLabel } format
const normalizedOptions = computed(() => {
  return props.options.map(opt => {
    if (typeof opt === 'object' && opt !== null) {
      const val = opt[props.valueKey] !== undefined ? opt[props.valueKey] : (opt.value !== undefined ? opt.value : opt.id)
      const lbl = opt[props.labelKey] !== undefined ? opt[props.labelKey] : (opt.label !== undefined ? opt.label : (opt.name || opt.title || String(val ?? '')))
      const sub = opt.subLabel || opt.description || ''
      const badge = opt.badge || ''
      const badgeClass = opt.badgeClass || ''
      return {
        value: val,
        label: String(lbl ?? ''),
        subLabel: String(sub ?? ''),
        badge: String(badge ?? ''),
        badgeClass: String(badgeClass ?? ''),
        raw: opt
      }
    }
    return {
      value: opt,
      label: String(opt ?? ''),
      subLabel: '',
      badge: '',
      badgeClass: '',
      raw: opt
    }
  })
})

// Filtered options based on searchQuery
const filteredOptions = computed(() => {
  if (!searchQuery.value.trim()) return normalizedOptions.value
  const q = searchQuery.value.toLowerCase().trim()
  return normalizedOptions.value.filter(opt => {
    return opt.label.toLowerCase().includes(q)
      || (opt.subLabel && opt.subLabel.toLowerCase().includes(q))
      || (opt.badge && opt.badge.toLowerCase().includes(q))
  })
})

// Current selected item
const selectedOption = computed(() => {
  return normalizedOptions.value.find(opt => {
    if (props.modelValue === '' || props.modelValue === null || props.modelValue === undefined) {
      return opt.value === '' || opt.value === null || opt.value === undefined
    }
    return String(opt.value) === String(props.modelValue)
  })
})

const displayLabel = computed(() => {
  if (selectedOption.value && selectedOption.value.label) {
    return selectedOption.value.label
  }
  return props.modelValue ? String(props.modelValue) : ''
})

function toggleDropdown() {
  if (props.disabled) return
  isOpen.value = !isOpen.value
  if (isOpen.value) {
    searchQuery.value = ''
    highlightedIndex.value = -1
    updateDropdownPosition()
    nextTick(() => {
      updateDropdownPosition()
      searchInputRef.value?.focus()
    })
  }
}

function selectOption(opt) {
  const newVal = opt.value
  emit('update:modelValue', newVal)
  emit('change', newVal)
  isOpen.value = false
  searchQuery.value = ''
  highlightedIndex.value = -1
}

function clearSelection(e) {
  e?.stopPropagation()
  emit('update:modelValue', '')
  emit('change', '')
  searchQuery.value = ''
  highlightedIndex.value = -1
}

function handleClickOutside(event) {
  const insideContainer = containerRef.value && containerRef.value.contains(event.target)
  const insidePanel = panelRef.value && panelRef.value.contains(event.target)
  if (!insideContainer && !insidePanel) {
    isOpen.value = false
  }
}

function handleViewportChange() {
  if (isOpen.value) {
    updateDropdownPosition()
  }
}

function handleKeyDown(e) {
  if (!isOpen.value) {
    if (e.key === 'ArrowDown' || e.key === 'Enter') {
      toggleDropdown()
      e.preventDefault()
    }
    return
  }

  if (e.key === 'Escape') {
    isOpen.value = false
    e.preventDefault()
  } else if (e.key === 'ArrowDown') {
    e.preventDefault()
    if (filteredOptions.value.length === 0) return
    highlightedIndex.value = (highlightedIndex.value + 1) % filteredOptions.value.length
  } else if (e.key === 'ArrowUp') {
    e.preventDefault()
    if (filteredOptions.value.length === 0) return
    highlightedIndex.value = (highlightedIndex.value - 1 + filteredOptions.value.length) % filteredOptions.value.length
  } else if (e.key === 'Enter') {
    e.preventDefault()
    if (highlightedIndex.value >= 0 && highlightedIndex.value < filteredOptions.value.length) {
      selectOption(filteredOptions.value[highlightedIndex.value])
    } else if (props.allowCustom && searchQuery.value.trim()) {
      selectCustomOption()
    }
  }
}

function selectCustomOption() {
  const val = searchQuery.value.trim()
  if (!val) return
  emit('update:modelValue', val)
  emit('change', val)
  isOpen.value = false
  searchQuery.value = ''
  highlightedIndex.value = -1
}

onMounted(() => {
  document.addEventListener('click', handleClickOutside)
  window.addEventListener('scroll', handleViewportChange, true)
  window.addEventListener('resize', handleViewportChange)
})

onBeforeUnmount(() => {
  document.removeEventListener('click', handleClickOutside)
  window.removeEventListener('scroll', handleViewportChange, true)
  window.removeEventListener('resize', handleViewportChange)
})
</script>

<template>
  <div
    ref="containerRef"
    class="relative w-full text-xs"
    @keydown="handleKeyDown"
  >
    <!-- Trigger Button -->
    <div
      @click="toggleDropdown"
      class="w-full bg-[#f8fafc] border border-gray-200 rounded-xl px-3 py-2 text-xs font-medium text-gray-700 flex items-center justify-between cursor-pointer transition select-none hover:border-gray-300 focus-within:border-[#0067AC]"
      :class="[
        inputClass,
        disabled ? 'opacity-60 cursor-not-allowed bg-gray-100' : '',
        isOpen ? 'border-[#0067AC] ring-2 ring-blue-100 bg-white' : ''
      ]"
      tabindex="0"
    >
      <span
        class="truncate pr-2"
        :class="displayLabel ? 'text-gray-800 font-semibold' : 'text-gray-400'"
      >
        {{ displayLabel || placeholder || t('common.selectPlaceholder') }}
      </span>

      <div class="flex items-center gap-1 shrink-0 text-gray-400">
        <button
          v-if="clearable && modelValue !== '' && modelValue !== null && modelValue !== undefined"
          type="button"
          @click="clearSelection"
          class="w-4 h-4 rounded-full hover:bg-gray-200 text-gray-400 hover:text-gray-600 flex items-center justify-center transition cursor-pointer"
          :title="t('common.clearSelection')"
        >
          <X class="w-3 h-3" />
        </button>
        <ChevronDown
          class="w-3.5 h-3.5 transition-transform duration-200"
          :class="{ 'rotate-180 text-[#0067AC]': isOpen }"
        />
      </div>
    </div>

    <!-- Dropdown Panel (Teleported to body so tables/cards never clip options) -->
    <Teleport to="body">
      <div
        v-if="isOpen"
        ref="panelRef"
        :style="dropdownStyle"
        class="bg-white border border-gray-200 rounded-2xl shadow-xl overflow-hidden flex flex-col py-1 max-h-72 min-w-[240px]"
        @keydown="handleKeyDown"
      >
        <!-- Search Input Header -->
        <div class="p-2 border-b border-gray-100 bg-[#f8fafc] sticky top-0 z-10">
          <div class="relative flex items-center">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-2.5 pointer-events-none" />
            <input
              ref="searchInputRef"
              v-model="searchQuery"
              type="text"
              class="w-full bg-white border border-gray-200 rounded-lg pl-8 pr-7 py-1.5 text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:border-[#0067AC] focus:ring-1 focus:ring-[#0067AC]"
              :placeholder="searchPlaceholder || t('common.searchPlaceholder')"
              @click.stop
            />
            <button
              v-if="searchQuery"
              type="button"
              @click.stop="searchQuery = ''"
              class="absolute right-2 text-gray-400 hover:text-gray-600 cursor-pointer"
            >
              <X class="w-3 h-3" />
            </button>
          </div>
        </div>

        <!-- Options List -->
        <div class="overflow-y-auto max-h-56 divide-y divide-gray-50 py-1">
          <div
            v-for="(opt, idx) in filteredOptions"
            :key="String(opt.value) + '-' + idx"
            @click.stop="selectOption(opt)"
            class="px-3 py-2 text-xs cursor-pointer flex items-center justify-between gap-2 transition"
            :class="{
              'bg-[#EBF4FC] text-[#0067AC] font-bold': String(opt.value) === String(modelValue),
              'bg-gray-100': idx === highlightedIndex && String(opt.value) !== String(modelValue),
              'text-gray-700 hover:bg-[#F8FAFC] hover:text-[#0067AC]': String(opt.value) !== String(modelValue) && idx !== highlightedIndex
            }"
          >
            <div class="flex flex-col min-w-0 flex-1">
              <span class="truncate" :class="{ 'font-bold text-[#0067AC]': String(opt.value) === String(modelValue) }">{{ opt.label }}</span>
              <span v-if="opt.subLabel" class="text-[10px] text-gray-400 truncate font-normal mt-0.5">{{ opt.subLabel }}</span>
            </div>
            <span
              v-if="opt.badge"
              class="px-2 py-0.5 rounded-full text-[10px] font-bold shrink-0 whitespace-nowrap"
              :class="opt.badgeClass || 'bg-gray-100 text-gray-600'"
            >
              {{ opt.badge }}
            </span>
            <Check
              v-if="String(opt.value) === String(modelValue)"
              class="w-3.5 h-3.5 text-[#0067AC] shrink-0"
            />
          </div>

          <div
            v-if="allowCustom && searchQuery.trim() && !filteredOptions.some(o => String(o.label).toLowerCase() === searchQuery.trim().toLowerCase())"
            @click.stop="selectCustomOption"
            class="px-3 py-2 text-xs cursor-pointer flex items-center gap-2 text-[#0067AC] bg-blue-50/60 hover:bg-blue-100/80 font-bold border-t border-blue-100 transition"
          >
            <span>+ {{ customActionLabel ? `${customActionLabel}: ` : '' }}"{{ searchQuery.trim() }}"</span>
          </div>

          <div
            v-if="filteredOptions.length === 0 && !(allowCustom && searchQuery.trim())"
            class="px-3 py-4 text-center text-gray-400 text-xs italic"
          >
            {{ t('common.noResults') }}
          </div>
        </div>
      </div>
    </Teleport>
  </div>
</template>
