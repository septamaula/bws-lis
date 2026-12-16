<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  BarChart3,
  PieChart as PieChartIcon,
  ClipboardCheck,
  FileText,
  CheckCircle2,
  Clock,
  RefreshCw,
  ListTodo,
  ArrowRight
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  tasks: {
    type: Array,
    default: () => []
  },
  trainingClasses: {
    type: Array,
    default: () => []
  }
})

const emit = defineEmits(['open-tasks', 'open-memos'])

const loadingMemos = ref(false)
const memos = ref([])
const hoveredTaskSlice = ref(null)
const hoveredMemoSlice = ref(null)

async function fetchMemos() {
  loadingMemos.value = true
  try {
    const { data } = await apiClient.get('/memos')
    memos.value = data.data || []
  } finally {
    loadingMemos.value = false
  }
}

onMounted(() => {
  fetchMemos()
})

const taskKpis = computed(() => {
  const all = props.tasks || []
  const submitted = all.filter(t => t.status === 'SUBMITTED').length
  const graded = all.filter(t => t.status === 'GRADED').length
  const pending = Math.max(0, all.length - submitted - graded)
  const withClass = all.filter(t => Boolean(t.training_class_id)).length
  const standalone = all.length - withClass
  const scores = all.filter(t => t.status === 'GRADED' && t.score !== null && t.score !== undefined).map(t => Number(t.score))
  const avgScore = scores.length > 0 ? Math.round((scores.reduce((a, b) => a + b, 0) / scores.length) * 10) / 10 : 0
  return { total: all.length, submitted, graded, pending, withClass, standalone, avgScore }
})

const memoKpis = computed(() => {
  const all = memos.value || []
  const internal = all.filter(m => String(m.category).toUpperCase() === 'INTERNAL').length
  const eksternal = all.filter(m => String(m.category).toUpperCase() === 'EKSTERNAL').length
  return { total: all.length, internal, eksternal }
})

const RADIUS = 54
const CIRCUMFERENCE = 2 * Math.PI * RADIUS

function buildPie(items) {
  const total = items.reduce((s, it) => s + Number(it.value || 0), 0)
  if (total <= 0) return []
  let acc = 0
  return items
    .filter(it => Number(it.value || 0) > 0)
    .map((it) => {
      const frac = it.value / total
      const dashLen = frac * CIRCUMFERENCE
      const offset = -acc
      acc += dashLen
      return {
        ...it,
        pct: Math.round(frac * 1000) / 10,
        dashArray: `${dashLen} ${CIRCUMFERENCE - dashLen}`,
        dashOffset: offset
      }
    })
}

const taskStatusItems = computed(() => [
  { key: 'GRADED', label: l('Graded / Completed', 'Sudah Dinilai'), value: taskKpis.value.graded, color: '#10B981' },
  { key: 'SUBMITTED', label: l('Submitted (Waiting Grade)', 'Menunggu Penilaian'), value: taskKpis.value.submitted, color: '#F59E0B' },
  { key: 'PENDING', label: l('Draft / Pending', 'Draft / Belum Kumpul'), value: taskKpis.value.pending, color: '#64748B' }
])
const taskPieSegments = computed(() => buildPie(taskStatusItems.value))

const memoCategoryItems = computed(() => [
  { key: 'INTERNAL', label: l('Internal Memo', 'Memo Internal'), value: memoKpis.value.internal, color: '#0067AC' },
  { key: 'EKSTERNAL', label: l('External Memo', 'Memo Eksternal'), value: memoKpis.value.eksternal, color: '#0EA5E9' }
])
const memoPieSegments = computed(() => buildPie(memoCategoryItems.value))

// Bar Chart 1: Tasks by Class / Program
const classTaskBars = computed(() => {
  const map = new Map()
  ;(props.tasks || []).forEach((t) => {
    const cls = t.training_class || (props.trainingClasses || []).find(c => Number(c.id) === Number(t.training_class_id))
    const label = cls ? `${cls.class_code} — ${cls.batch_name}` : l('Without Class (General Task)', 'Tanpa Kelas (Tugas Umum)')
    const key = cls ? String(cls.id) : 'NO_CLASS'
    if (!map.has(key)) {
      map.set(key, { key, label, total: 0, graded: 0, submitted: 0 })
    }
    const row = map.get(key)
    row.total += 1
    if (t.status === 'GRADED') row.graded += 1
    else if (t.status === 'SUBMITTED') row.submitted += 1
  })
  return Array.from(map.values()).sort((a, b) => b.total - a.total).slice(0, 6)
})

const maxClassTasks = computed(() =>
  Math.max(1, ...classTaskBars.value.map(r => r.total))
)

// Bar Chart 2: Monthly Task & Memo Activity (Jan-Dec)
const monthlyActivityBars = computed(() => {
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
  const rows = months.map((label, idx) => ({ month_num: idx + 1, label, tasks: 0, memos: 0, total: 0 }))

  ;(props.tasks || []).forEach((t) => {
    const dt = t.created_at || t.updated_at
    if (!dt) return
    const m = new Date(dt).getMonth()
    if (m >= 0 && m < 12) {
      rows[m].tasks += 1
      rows[m].total += 1
    }
  })

  ;(memos.value || []).forEach((mItem) => {
    const dt = mItem.memo_date || mItem.created_at
    if (!dt) return
    const m = new Date(dt).getMonth()
    if (m >= 0 && m < 12) {
      rows[m].memos += 1
      rows[m].total += 1
    }
  })
  return rows
})

const maxMonthlyActivity = computed(() =>
  Math.max(1, ...monthlyActivityBars.value.map(r => r.total))
)
</script>

<template>
  <div class="space-y-5">
    <!-- Top Header -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-[#002855] text-white flex items-center justify-center shadow-xs">
          <BarChart3 class="w-5 h-5 text-sky-300" />
        </div>
        <div>
          <h2 class="text-lg font-extrabold text-gray-900">
            {{ $l('Task & Official Memo Monitoring', 'Monitoring Penugasan & Memo Kedinasan') }}
          </h2>
          <p class="text-xs text-gray-500">
            {{ $l('Consolidated overview of participant tasks, grading progress, and internal/external correspondence.', 'Ringkasan terpadu progres tugas peserta, penilaian fasilitator, serta memo dinas internal & eksternal.') }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2 text-xs">
        <button
          type="button"
          @click="fetchMemos"
          class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold cursor-pointer flex items-center gap-1.5"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="loadingMemos ? 'animate-spin' : ''" />
          <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
        </button>
        <button
          type="button"
          @click="emit('open-tasks')"
          class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-bold cursor-pointer flex items-center gap-1.5"
        >
          <ListTodo class="w-3.5 h-3.5" />
          <span>{{ $l('Task Management', 'Daftar Tugas') }}</span>
        </button>
        <button
          type="button"
          @click="emit('open-memos')"
          class="px-4 py-2 rounded-xl bg-slate-900 hover:bg-slate-800 text-white font-bold cursor-pointer flex items-center gap-1.5"
        >
          <FileText class="w-3.5 h-3.5" />
          <span>{{ $l('Official Memos', 'Daftar Memo') }}</span>
        </button>
      </div>
    </div>

    <!-- KPI Cards -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Total Tasks', 'Total Tugas') }}</span>
          <ClipboardCheck class="w-4 h-4 text-[#0067AC]" />
        </div>
        <p class="text-2xl font-extrabold text-gray-900 mt-1">{{ taskKpis.total }}</p>
        <p class="text-[10px] text-gray-500 mt-0.5">{{ taskKpis.withClass }} Class &bull; {{ taskKpis.standalone }} General</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Waiting Grading', 'Menunggu Penilaian') }}</span>
          <Clock class="w-4 h-4 text-amber-500" />
        </div>
        <p class="text-2xl font-extrabold text-amber-600 mt-1">{{ taskKpis.submitted }}</p>
        <p class="text-[10px] text-emerald-700 font-bold mt-0.5">{{ taskKpis.graded }} {{ $l('Graded', 'Sudah Dinilai') }} (Avg: {{ taskKpis.avgScore }})</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Total Official Memos', 'Total Memo Kedinasan') }}</span>
          <FileText class="w-4 h-4 text-sky-600" />
        </div>
        <p class="text-2xl font-extrabold text-[#0067AC] mt-1">{{ memoKpis.total }}</p>
        <p class="text-[10px] text-gray-500 mt-0.5">{{ memoKpis.internal }} Internal &bull; {{ memoKpis.eksternal }} Eksternal</p>
      </div>

      <div class="bg-[#EBF4FC] rounded-2xl p-4 border border-blue-200 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-[#002855]">
          <span>{{ $l('Task Grading Completion', 'Tingkat Penilaian Tugas') }}</span>
          <CheckCircle2 class="w-4 h-4 text-[#0067AC]" />
        </div>
        <p class="text-2xl font-extrabold text-[#002855] mt-1">
          {{ taskKpis.total > 0 ? Math.round((taskKpis.graded / taskKpis.total) * 100) : 0 }}%
        </p>
        <p class="text-[10px] text-[#0067AC] mt-0.5">{{ taskKpis.graded }} / {{ taskKpis.total }} tasks completed</p>
      </div>
    </div>

    <!-- Pie Charts Row -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <!-- Pie Chart 1: Task Status -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <PieChartIcon class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Pie Chart: Task Grading Status', 'Pie Chart: Status Penilaian Tugas') }}</h3>
          </div>
          <span class="text-xs font-bold text-gray-500">{{ taskKpis.total }} {{ $l('Tasks', 'Tugas') }}</span>
        </div>

        <div v-if="taskPieSegments.length > 0" class="grid grid-cols-1 sm:grid-cols-12 gap-4 items-center">
          <div class="sm:col-span-5 flex justify-center">
            <div class="relative w-40 h-40">
              <svg viewBox="0 0 140 140" class="w-full h-full -rotate-90">
                <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke="#f1f5f9" stroke-width="20" />
                <circle
                  v-for="seg in taskPieSegments"
                  :key="seg.key"
                  cx="70"
                  cy="70"
                  :r="RADIUS"
                  fill="none"
                  :stroke="seg.color"
                  :stroke-width="hoveredTaskSlice === seg.key ? 24 : 20"
                  :stroke-dasharray="seg.dashArray"
                  :stroke-dashoffset="seg.dashOffset"
                  class="transition-all cursor-pointer"
                  @mouseenter="hoveredTaskSlice = seg.key"
                  @mouseleave="hoveredTaskSlice = null"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center text-center pointer-events-none">
                <span class="text-xl font-extrabold text-gray-900">{{ taskKpis.total }}</span>
                <span class="text-[10px] font-bold text-gray-400">Tasks</span>
              </div>
            </div>
          </div>
          <div class="sm:col-span-7 space-y-2">
            <div
              v-for="it in taskStatusItems"
              :key="it.key"
              @mouseenter="hoveredTaskSlice = it.key"
              @mouseleave="hoveredTaskSlice = null"
              class="flex items-center justify-between px-3 py-2 rounded-xl bg-[#F8FAFC] border border-gray-100 text-xs"
            >
              <div class="flex items-center gap-2">
                <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: it.color }"></span>
                <span class="font-bold text-gray-800">{{ it.label }}</span>
              </div>
              <span class="font-mono font-extrabold text-gray-900">{{ it.value }}</span>
            </div>
          </div>
        </div>
        <div v-else class="py-10 text-center text-xs text-gray-400">{{ $l('No tasks recorded yet.', 'Belum ada data tugas.') }}</div>
      </div>

      <!-- Pie Chart 2: Memo Internal vs External -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <PieChartIcon class="w-4 h-4 text-sky-600" />
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Pie Chart: Official Memo Distribution', 'Pie Chart: Distribusi Memo Internal vs Eksternal') }}</h3>
          </div>
          <span class="text-xs font-bold text-gray-500">{{ memoKpis.total }} {{ $l('Memos', 'Memo') }}</span>
        </div>

        <div v-if="memoPieSegments.length > 0" class="grid grid-cols-1 sm:grid-cols-12 gap-4 items-center">
          <div class="sm:col-span-5 flex justify-center">
            <div class="relative w-40 h-40">
              <svg viewBox="0 0 140 140" class="w-full h-full -rotate-90">
                <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke="#f1f5f9" stroke-width="20" />
                <circle
                  v-for="seg in memoPieSegments"
                  :key="seg.key"
                  cx="70"
                  cy="70"
                  :r="RADIUS"
                  fill="none"
                  :stroke="seg.color"
                  :stroke-width="hoveredMemoSlice === seg.key ? 24 : 20"
                  :stroke-dasharray="seg.dashArray"
                  :stroke-dashoffset="seg.dashOffset"
                  class="transition-all cursor-pointer"
                  @mouseenter="hoveredMemoSlice = seg.key"
                  @mouseleave="hoveredMemoSlice = null"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center text-center pointer-events-none">
                <span class="text-xl font-extrabold text-gray-900">{{ memoKpis.total }}</span>
                <span class="text-[10px] font-bold text-gray-400">Memos</span>
              </div>
            </div>
          </div>
          <div class="sm:col-span-7 space-y-2">
            <div
              v-for="it in memoCategoryItems"
              :key="it.key"
              @mouseenter="hoveredMemoSlice = it.key"
              @mouseleave="hoveredMemoSlice = null"
              class="flex items-center justify-between px-3 py-2 rounded-xl bg-[#F8FAFC] border border-gray-100 text-xs"
            >
              <div class="flex items-center gap-2">
                <span class="w-3 h-3 rounded-full" :style="{ backgroundColor: it.color }"></span>
                <span class="font-bold text-gray-800">{{ it.label }}</span>
              </div>
              <span class="font-mono font-extrabold text-gray-900">{{ it.value }}</span>
            </div>
          </div>
        </div>
        <div v-else class="py-10 text-center text-xs text-gray-400">{{ $l('No official memos recorded yet.', 'Belum ada data memo.') }}</div>
      </div>
    </div>

    <!-- Bar Charts Row -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <!-- Bar Chart 1: Tasks by Class -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <BarChart3 class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Bar Chart: Tasks per Class Batch', 'Bar Chart: Tugas per Batch Kelas') }}</h3>
          </div>
          <button type="button" @click="emit('open-tasks')" class="text-[11px] font-bold text-[#0067AC] hover:underline flex items-center gap-1 cursor-pointer">
            <span>{{ $l('Manage Tasks', 'Kelola Tugas') }}</span>
            <ArrowRight class="w-3.5 h-3.5" />
          </button>
        </div>

        <div v-if="classTaskBars.length > 0" class="space-y-3">
          <div v-for="row in classTaskBars" :key="row.key" class="space-y-1">
            <div class="flex items-center justify-between text-xs">
              <span class="font-bold text-gray-800 truncate pr-2">{{ row.label }}</span>
              <span class="font-mono font-extrabold text-gray-900 shrink-0">{{ row.total }} tasks ({{ row.graded }} graded)</span>
            </div>
            <div class="w-full h-3 bg-gray-100 rounded-full overflow-hidden flex">
              <div class="h-full bg-emerald-500" :style="{ width: `${(row.graded / maxClassTasks) * 100}%` }"></div>
              <div class="h-full bg-amber-400" :style="{ width: `${(row.submitted / maxClassTasks) * 100}%` }"></div>
            </div>
          </div>
        </div>
        <div v-else class="py-10 text-center text-xs text-gray-400">{{ $l('No class task activity yet.', 'Belum ada aktivitas tugas per kelas.') }}</div>
      </div>

      <!-- Bar Chart 2: Monthly Task & Memo Activity -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <BarChart3 class="w-4 h-4 text-sky-600" />
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Bar Chart: Monthly Task & Memo Volume', 'Bar Chart: Aktivitas Tugas & Memo Bulanan') }}</h3>
          </div>
          <div class="flex items-center gap-3 text-[10px] font-bold text-gray-600">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-[#0067AC]"></span> Memos</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-emerald-500"></span> Tasks</span>
          </div>
        </div>

        <div class="grid grid-cols-12 gap-1.5 items-end h-44 border-b border-gray-200 pb-2 pt-2">
          <div v-for="m in monthlyActivityBars" :key="m.month_num" class="flex flex-col items-center justify-end h-full group relative">
            <div class="hidden group-hover:block absolute bottom-full mb-1.5 z-20 bg-slate-900 text-white text-[10px] rounded-lg px-2 py-1 whitespace-nowrap">
              {{ m.label }}: {{ m.memos }} Memos, {{ m.tasks }} Tasks
            </div>
            <span v-if="m.total > 0" class="text-[9px] font-mono font-bold text-gray-600 mb-0.5">{{ m.total }}</span>
            <div
              class="w-full max-w-[22px] flex flex-col-reverse rounded-t-md overflow-hidden bg-gray-100"
              :style="{ height: m.total > 0 ? `${Math.max(10, (m.total / maxMonthlyActivity) * 82)}%` : '5px' }"
            >
              <div v-if="m.memos > 0" class="w-full bg-[#0067AC]" :style="{ height: `${(m.memos / Math.max(1, m.total)) * 100}%` }"></div>
              <div v-if="m.tasks > 0" class="w-full bg-emerald-500" :style="{ height: `${(m.tasks / Math.max(1, m.total)) * 100}%` }"></div>
            </div>
          </div>
        </div>
        <div class="grid grid-cols-12 gap-1.5 text-center text-[10px] font-bold text-gray-500">
          <div v-for="m in monthlyActivityBars" :key="m.month_num">{{ m.label }}</div>
        </div>
      </div>
    </div>
  </div>
</template>
