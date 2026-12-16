<script setup>
import { computed, watch } from 'vue'
import { ChevronLeft, ChevronRight, ChevronsLeft, ChevronsRight } from 'lucide-vue-next'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  totalItems: {
    type: Number,
    required: true
  },
  page: {
    type: Number,
    default: 1
  },
  perPage: {
    type: Number,
    default: 10
  },
  perPageOptions: {
    type: Array,
    default: () => [5, 10, 25, 50]
  }
})

const emit = defineEmits(['update:page', 'update:perPage'])

const totalPages = computed(() => Math.max(1, Math.ceil(props.totalItems / Math.max(1, props.perPage))))

const currentPage = computed({
  get: () => Math.min(Math.max(1, props.page), totalPages.value),
  set: (val) => emit('update:page', Math.min(Math.max(1, Number(val) || 1), totalPages.value))
})

const itemsPerPage = computed({
  get: () => props.perPage,
  set: (val) => {
    emit('update:perPage', Number(val) || 10)
    emit('update:page', 1)
  }
})

watch(totalPages, (tp) => {
  if (props.page > tp) {
    emit('update:page', tp)
  }
})

const startItem = computed(() => {
  if (props.totalItems === 0) return 0
  return (currentPage.value - 1) * itemsPerPage.value + 1
})

const endItem = computed(() => {
  return Math.min(currentPage.value * itemsPerPage.value, props.totalItems)
})

const pageNumbers = computed(() => {
  const pages = []
  const total = totalPages.value
  const curr = currentPage.value
  if (total <= 7) {
    for (let i = 1; i <= total; i++) pages.push(i)
  } else if (curr <= 3) {
    pages.push(1, 2, 3, 4, '...', total)
  } else if (curr >= total - 2) {
    pages.push(1, '...', total - 3, total - 2, total - 1, total)
  } else {
    pages.push(1, '...', curr - 1, curr, curr + 1, '...', total)
  }
  return pages
})
</script>

<template>
  <div
    v-if="totalItems > 0"
    class="px-4 py-2.5 border-t border-gray-100 bg-white flex flex-col sm:flex-row items-center justify-between gap-2.5 text-xs text-gray-500"
  >
    <div class="flex items-center gap-3 flex-wrap">
      <span>
        {{ l('Showing', 'Menampilkan') }}
        <strong class="text-gray-800 font-semibold">{{ startItem }}–{{ endItem }}</strong>
        {{ l('of', 'dari') }}
        <strong class="text-gray-800 font-semibold">{{ totalItems }}</strong>
        {{ l('records', 'data') }}
      </span>

      <div class="flex items-center gap-1.5 pl-3 border-l border-gray-200">
        <label class="text-gray-400 text-[11px]">{{ l('Rows:', 'Baris:') }}</label>
        <select
          v-model.number="itemsPerPage"
          class="bg-[#f4f6f5] text-xs font-semibold text-gray-700 px-2 py-1 rounded-lg border border-transparent focus:border-[#0067AC] focus:outline-none cursor-pointer"
        >
          <option v-for="opt in perPageOptions" :key="opt" :value="opt">{{ opt }}</option>
        </select>
      </div>
    </div>

    <div v-if="totalPages > 1" class="flex items-center gap-1">
      <button
        type="button"
        @click="currentPage = 1"
        :disabled="currentPage === 1"
        :title="l('First Page', 'Halaman Pertama')"
        class="w-7 h-7 rounded-lg flex items-center justify-center border border-gray-200 hover:bg-gray-100 disabled:opacity-30 disabled:cursor-not-allowed cursor-pointer transition"
      >
        <ChevronsLeft class="w-3.5 h-3.5" />
      </button>

      <button
        type="button"
        @click="currentPage--"
        :disabled="currentPage === 1"
        :title="l('Previous Page', 'Halaman Sebelumnya')"
        class="w-7 h-7 rounded-lg flex items-center justify-center border border-gray-200 hover:bg-gray-100 disabled:opacity-30 disabled:cursor-not-allowed cursor-pointer transition"
      >
        <ChevronLeft class="w-3.5 h-3.5" />
      </button>

      <template v-for="(p, i) in pageNumbers" :key="i">
        <span v-if="p === '...'" class="px-1 text-gray-400 select-none">...</span>
        <button
          v-else
          type="button"
          @click="currentPage = p"
          class="min-w-[28px] h-7 px-2 rounded-lg font-semibold text-xs cursor-pointer transition"
          :class="currentPage === p ? 'bg-[#0067AC] text-white shadow-xs' : 'border border-gray-200 text-gray-700 hover:bg-gray-100'"
        >
          {{ p }}
        </button>
      </template>

      <button
        type="button"
        @click="currentPage++"
        :disabled="currentPage === totalPages"
        :title="l('Next Page', 'Halaman Berikutnya')"
        class="w-7 h-7 rounded-lg flex items-center justify-center border border-gray-200 hover:bg-gray-100 disabled:opacity-30 disabled:cursor-not-allowed cursor-pointer transition"
      >
        <ChevronRight class="w-3.5 h-3.5" />
      </button>

      <button
        type="button"
        @click="currentPage = totalPages"
        :disabled="currentPage === totalPages"
        :title="l('Last Page', 'Halaman Terakhir')"
        class="w-7 h-7 rounded-lg flex items-center justify-center border border-gray-200 hover:bg-gray-100 disabled:opacity-30 disabled:cursor-not-allowed cursor-pointer transition"
      >
        <ChevronsRight class="w-3.5 h-3.5" />
      </button>
    </div>
  </div>
</template>
