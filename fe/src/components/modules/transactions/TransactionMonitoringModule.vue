<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  BarChart3,
  PieChart as PieChartIcon,
  Wallet,
  CheckCircle2,
  Clock,
  FileSpreadsheet,
  FileCheck2,
  FilePlus2,
  RefreshCw,
  TrendingUp,
  Building2,
  Users,
  ArrowRight,
  AlertTriangle
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const emit = defineEmits([
  'open-create-payment',
  'open-list',
  'open-payment-details',
  'open-payment-forms',
  'open-payment-form-detail'
])

const loading = ref(true)
const selectedYear = ref('ALL')
const selectedProgramId = ref('ALL')
const hoveredComponentKey = ref(null)
const hoveredStatusKey = ref(null)

const years = ref([])
const programs = ref([])
const kpis = ref({
  total_budget: 0,
  total_realization: 0,
  active_submitted_amount: 0,
  pending_validation_amount: 0,
  remaining_budget: 0,
  absorption_pct: 0,
  transactions_count: 0,
  details_count: 0,
  pending_lnd_count: 0,
  approved_1_count: 0,
  in_pf_count: 0,
  final_approved_count: 0,
  rejected_count: 0,
  payment_forms_count: 0,
  payment_forms_amount: 0,
  vendor_amount: 0,
  participant_amount: 0
})

const componentPie = ref([])
const statusPie = ref([])
const programBars = ref([])
const monthlyBars = ref([])
const recentDetails = ref([])
const recentForms = ref([])

function formatRupiah(num) {
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(Number(num || 0))
}

function formatCompact(num) {
  const n = Number(num || 0)
  if (Math.abs(n) >= 1_000_000_000) return `${(n / 1_000_000_000).toFixed(1)} M`
  if (Math.abs(n) >= 1_000_000) return `${(n / 1_000_000).toFixed(1)} Jt`
  if (Math.abs(n) >= 1_000) return `${(n / 1_000).toFixed(0)} Rb`
  return String(Math.round(n))
}

function formatVariance(num) {
  const val = Number(num || 0)
  return val < 0 ? `(${formatRupiah(Math.abs(val))})` : formatRupiah(val)
}

// Helper to build SVG stroke-dasharray pie/donut segments around circumference = 2 * PI * r (r = 56 -> C = 351.858)
const RADIUS = 56
const CIRCUMFERENCE = 2 * Math.PI * RADIUS

function buildPieSegments(items, valueKey = 'amount') {
  const total = items.reduce((s, it) => s + Math.max(0, Number(it[valueKey] || 0)), 0)
  if (total <= 0) return []
  let accumulated = 0
  return items
    .filter(it => Number(it[valueKey] || 0) > 0)
    .map((it) => {
      const val = Number(it[valueKey] || 0)
      const fraction = val / total
      const dashLen = fraction * CIRCUMFERENCE
      const offset = -accumulated
      accumulated += dashLen
      return {
        ...it,
        fraction,
        dashArray: `${dashLen} ${CIRCUMFERENCE - dashLen}`,
        dashOffset: offset
      }
    })
}

const componentSegments = computed(() => buildPieSegments(componentPie.value, 'amount'))
const componentTotalAmount = computed(() =>
  componentPie.value.reduce((s, it) => s + Number(it.amount || 0), 0)
)
const hoveredComponent = computed(() =>
  componentSegments.value.find(s => s.key === hoveredComponentKey.value) || null
)

const statusSegments = computed(() => buildPieSegments(statusPie.value, 'amount'))
const statusTotalCount = computed(() =>
  statusPie.value.reduce((s, it) => s + Number(it.count || 0), 0)
)
const hoveredStatus = computed(() =>
  statusSegments.value.find(s => s.status === hoveredStatusKey.value) || null
)

const maxProgramAmount = computed(() => {
  const maxVal = programBars.value.reduce(
    (m, r) => Math.max(m, Number(r.budget || 0), Number(r.realization || 0) + Number(r.pending || 0)),
    0
  )
  return maxVal > 0 ? maxVal : 1
})

const maxMonthlyAmount = computed(() => {
  const maxVal = monthlyBars.value.reduce((m, r) => Math.max(m, Number(r.total_amount || 0)), 0)
  return maxVal > 0 ? maxVal : 1
})

async function fetchMonitoring() {
  loading.value = true
  try {
    const params = {}
    if (selectedYear.value !== 'ALL') params.year = selectedYear.value
    if (selectedProgramId.value !== 'ALL') params.training_program_id = selectedProgramId.value

    const { data } = await apiClient.get('/transactions/monitoring', { params })
    years.value = data.years || []
    programs.value = data.programs || []
    if (data.kpis) kpis.value = data.kpis
    componentPie.value = data.component_pie || []
    statusPie.value = data.status_pie || []
    programBars.value = data.program_bars || []
    monthlyBars.value = data.monthly_bars || []
    recentDetails.value = data.recent_details || []
    recentForms.value = data.recent_forms || []
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchMonitoring()
})
</script>

<template>
  <div class="space-y-5">
    <!-- Top Header & Filters -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-3">
        <div class="w-11 h-11 rounded-2xl bg-[#002855] text-white flex items-center justify-center shadow-xs">
          <BarChart3 class="w-5 h-5 text-sky-300" />
        </div>
        <div>
          <div class="flex items-center gap-2">
            <h2 class="text-lg font-extrabold text-gray-900">
              {{ $l('Transactions & Payment Monitoring', 'Monitoring Transaksi & Realisasi Pembayaran') }}
            </h2>
            <span class="px-2.5 py-0.5 rounded-full bg-blue-50 text-[#0067AC] text-[10px] font-extrabold border border-blue-200">
              {{ $l('Live Pipeline Analytics', 'Analitik Real-Time') }}
            </span>
          </div>
          <p class="text-xs text-gray-500">
            {{ $l('Track program budget absorption, cost component composition, L&D Approval 1 in Payment Details, and Kadiv Final Approval in Payment Realization.', 'Pantau serapan anggaran program, komposisi komponen biaya, antrean Validasi L&D di Detail Pembayaran, dan Persetujuan Final Kadiv di Realisasi Pembayaran.') }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2 text-xs">
        <select
          v-model="selectedYear"
          @change="selectedProgramId = 'ALL'; fetchMonitoring()"
          class="px-3 py-2 rounded-xl bg-[#f4f6f5] border border-gray-200 font-bold text-gray-800"
        >
          <option value="ALL">{{ $l('All Years', 'Semua Tahun') }}</option>
          <option v-for="y in years" :key="y" :value="y">{{ y }}</option>
        </select>

        <select
          v-model="selectedProgramId"
          @change="fetchMonitoring()"
          class="px-3 py-2 rounded-xl bg-[#f4f6f5] border border-gray-200 font-bold text-gray-800 max-w-[240px]"
        >
          <option value="ALL">{{ $l('All Training Programs', 'Semua Program Pelatihan') }}</option>
          <option v-for="p in programs" :key="p.id" :value="p.id">
            {{ p.program_code }} — {{ p.title }}
          </option>
        </select>

        <button
          type="button"
          @click="fetchMonitoring"
          class="px-3 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold cursor-pointer flex items-center gap-1.5"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="loading ? 'animate-spin' : ''" />
          <span>{{ $l('Refresh', 'Muat Ulang') }}</span>
        </button>

        <button
          type="button"
          @click="emit('open-create-payment')"
          class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white font-extrabold cursor-pointer flex items-center gap-1.5 shadow-2xs"
        >
          <FilePlus2 class="w-3.5 h-3.5" />
          <span>{{ $l('Create Payment', 'Buat Pembayaran') }}</span>
        </button>
      </div>
    </div>

    <!-- 5 Executive KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3.5">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Total Budget Plan (RAB)', 'Total Pagu Anggaran (RAB)') }}</span>
          <Wallet class="w-4 h-4 text-[#0067AC]" />
        </div>
        <p class="text-lg font-extrabold font-mono text-gray-900 mt-1">{{ formatRupiah(kpis.total_budget) }}</p>
        <p class="text-[10px] text-gray-400 mt-1">{{ programs.length }} {{ $l('Programs tracked', 'Program aktif') }}</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Final Realization', 'Realisasi Disetujui Final') }}</span>
          <CheckCircle2 class="w-4 h-4 text-emerald-600" />
        </div>
        <p class="text-lg font-extrabold font-mono text-emerald-700 mt-1">{{ formatRupiah(kpis.total_realization) }}</p>
        <p class="text-[10px] font-bold text-emerald-600 mt-1">{{ kpis.absorption_pct }}% {{ $l('Committed / Budget', 'Serapan + Proses') }}</p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Pending Validation Queue', 'Antrian Validasi') }}</span>
          <Clock class="w-4 h-4 text-amber-500" />
        </div>
        <p class="text-lg font-extrabold font-mono text-amber-600 mt-1">{{ formatRupiah(kpis.pending_validation_amount) }}</p>
        <p class="text-[10px] text-gray-500 mt-1">
          {{ kpis.pending_lnd_count }} App 1 &bull; {{ kpis.approved_1_count }} Ready
        </p>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs">
        <div class="flex items-center justify-between text-[11px] font-bold text-gray-500">
          <span>{{ $l('Payment Realizations', 'Realisasi Pembayaran') }}</span>
          <FileCheck2 class="w-4 h-4 text-indigo-600" />
        </div>
        <p class="text-lg font-extrabold font-mono text-indigo-700 mt-1">{{ formatRupiah(kpis.payment_forms_amount) }}</p>
        <p class="text-[10px] text-gray-500 mt-1">{{ kpis.payment_forms_count }} {{ $l('Documents', 'Dokumen') }}</p>
      </div>

      <div
        class="rounded-2xl p-4 border shadow-2xs"
        :class="Number(kpis.remaining_budget) < 0 ? 'bg-rose-50 border-rose-200' : 'bg-[#EBF4FC] border-blue-200'"
      >
        <div class="flex items-center justify-between text-[11px] font-bold" :class="Number(kpis.remaining_budget) < 0 ? 'text-rose-700' : 'text-[#002855]'">
          <span>{{ $l('Remaining Balance', 'Sisa Pagu Anggaran') }}</span>
          <TrendingUp class="w-4 h-4" />
        </div>
        <p class="text-lg font-extrabold font-mono mt-1" :class="Number(kpis.remaining_budget) < 0 ? 'text-rose-600' : 'text-[#002855]'">
          {{ formatVariance(kpis.remaining_budget) }}
        </p>
        <p class="text-[10px] mt-1" :class="Number(kpis.remaining_budget) < 0 ? 'text-rose-600 font-bold' : 'text-[#0067AC]'">
          {{ Number(kpis.remaining_budget) < 0 ? $l('Over-budget variance detected', 'Terdapat selisih over-budget') : $l('Within RAB ceiling', 'Dalam batas pagu RAB') }}
        </p>
      </div>
    </div>

    <!-- ROW 1 CHARTS: TWO PIE / DONUT CHARTS -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <!-- Pie Chart 1: Spending Composition by Cost Component -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col justify-between gap-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <PieChartIcon class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-gray-900">
              {{ $l('Pie Chart: Spending by Cost Component', 'Pie Chart: Komposisi Biaya per Komponen') }}
            </h3>
          </div>
          <span class="text-[11px] font-mono font-bold text-[#0067AC]">{{ formatRupiah(componentTotalAmount) }}</span>
        </div>

        <div v-if="componentSegments.length > 0" class="grid grid-cols-1 sm:grid-cols-12 gap-5 items-center my-auto">
          <!-- Interactive SVG Donut Pie -->
          <div class="sm:col-span-5 flex items-center justify-center">
            <div class="relative w-44 h-44">
              <svg viewBox="0 0 140 140" class="w-full h-full -rotate-90 drop-shadow-xs">
                <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke="#f1f5f9" stroke-width="20" />
                <circle
                  v-for="seg in componentSegments"
                  :key="seg.key"
                  cx="70"
                  cy="70"
                  :r="RADIUS"
                  fill="none"
                  :stroke="seg.color"
                  :stroke-width="hoveredComponentKey === seg.key ? 24 : 20"
                  :stroke-dasharray="seg.dashArray"
                  :stroke-dashoffset="seg.dashOffset"
                  class="transition-all duration-200 cursor-pointer"
                  @mouseenter="hoveredComponentKey = seg.key"
                  @mouseleave="hoveredComponentKey = null"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center text-center px-4 pointer-events-none">
                <span class="text-[10px] font-bold uppercase text-gray-400 truncate max-w-[95px]">
                  {{ hoveredComponent ? hoveredComponent.label : $l('Total Spend', 'Total Biaya') }}
                </span>
                <span class="text-xs font-extrabold font-mono text-gray-900 mt-0.5">
                  {{ formatCompact(hoveredComponent ? hoveredComponent.amount : componentTotalAmount) }}
                </span>
                <span v-if="hoveredComponent" class="text-[10px] font-extrabold text-[#0067AC]">
                  {{ hoveredComponent.pct }}%
                </span>
              </div>
            </div>
          </div>

          <!-- Legend List -->
          <div class="sm:col-span-7 space-y-2 max-h-56 overflow-y-auto pr-1">
            <div
              v-for="seg in componentSegments"
              :key="seg.key"
              @mouseenter="hoveredComponentKey = seg.key"
              @mouseleave="hoveredComponentKey = null"
              class="flex items-center justify-between gap-2 px-3 py-2 rounded-xl border transition cursor-pointer text-xs"
              :class="hoveredComponentKey === seg.key ? 'bg-blue-50/70 border-blue-200' : 'bg-[#F8FAFC] border-gray-100'"
            >
              <div class="flex items-center gap-2 min-w-0">
                <span class="w-3 h-3 rounded-full shrink-0" :style="{ backgroundColor: seg.color }"></span>
                <span class="font-bold text-gray-800 truncate">{{ seg.label }}</span>
              </div>
              <div class="text-right shrink-0">
                <span class="font-mono font-extrabold text-gray-900">{{ formatRupiah(seg.amount) }}</span>
                <span class="ml-1.5 px-1.5 py-0.5 rounded bg-white text-[10px] font-extrabold text-[#0067AC] border border-gray-200">{{ seg.pct }}%</span>
              </div>
            </div>
          </div>
        </div>

        <div v-else class="py-12 text-center text-xs text-gray-400">
          {{ $l('No cost component transactions recorded yet for the selected filter.', 'Belum ada data transaksi komponen biaya untuk filter yang dipilih.') }}
        </div>
      </div>

      <!-- Pie Chart 2: Payment Approval Status & Vendor vs Participant Split -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col justify-between gap-4">
        <div class="flex items-center justify-between border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <PieChartIcon class="w-4 h-4 text-emerald-600" />
            <h3 class="text-sm font-extrabold text-gray-900">
              {{ $l('Pie Chart: Approval Pipeline & Payee Type', 'Pie Chart: Status Approval & Penerima Bayar') }}
            </h3>
          </div>
          <span class="text-[11px] font-bold text-gray-500">{{ kpis.details_count }} {{ $l('Items', 'Item') }}</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-12 gap-5 items-center">
          <div class="sm:col-span-5 flex items-center justify-center">
            <div class="relative w-44 h-44">
              <svg viewBox="0 0 140 140" class="w-full h-full -rotate-90 drop-shadow-xs">
                <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke="#f1f5f9" stroke-width="20" />
                <circle
                  v-for="seg in statusSegments"
                  :key="seg.status"
                  cx="70"
                  cy="70"
                  :r="RADIUS"
                  fill="none"
                  :stroke="seg.color"
                  :stroke-width="hoveredStatusKey === seg.status ? 24 : 20"
                  :stroke-dasharray="seg.dashArray"
                  :stroke-dashoffset="seg.dashOffset"
                  class="transition-all duration-200 cursor-pointer"
                  @mouseenter="hoveredStatusKey = seg.status"
                  @mouseleave="hoveredStatusKey = null"
                />
              </svg>
              <div class="absolute inset-0 flex flex-col items-center justify-center text-center px-4 pointer-events-none">
                <span class="text-[10px] font-bold uppercase text-gray-400">
                  {{ hoveredStatus ? hoveredStatus.count + ' items' : $l('CF Items', 'Total CF') }}
                </span>
                <span class="text-sm font-extrabold font-mono text-gray-900 mt-0.5">
                  {{ hoveredStatus ? formatCompact(hoveredStatus.amount) : statusTotalCount }}
                </span>
                <span v-if="hoveredStatus" class="text-[10px] font-extrabold text-emerald-700">{{ hoveredStatus.pct }}%</span>
              </div>
            </div>
          </div>

          <div class="sm:col-span-7 space-y-2">
            <div
              v-for="st in statusPie"
              :key="st.status"
              @mouseenter="hoveredStatusKey = st.status"
              @mouseleave="hoveredStatusKey = null"
              class="flex items-center justify-between gap-2 px-3 py-1.5 rounded-xl border transition cursor-pointer text-xs"
              :class="hoveredStatusKey === st.status ? 'bg-emerald-50/70 border-emerald-200' : 'bg-[#F8FAFC] border-gray-100'"
            >
              <div class="flex items-center gap-2">
                <span class="w-3 h-3 rounded-full shrink-0" :style="{ backgroundColor: st.color }"></span>
                <span class="font-bold text-gray-800">{{ st.label }}</span>
              </div>
              <div class="text-right font-mono">
                <span class="font-extrabold text-gray-900">{{ formatRupiah(st.amount) }}</span>
                <span class="ml-1.5 text-[10px] text-gray-500">({{ st.count }})</span>
              </div>
            </div>

            <!-- Vendor vs Participant Quick Bar -->
            <div class="pt-2 border-t border-gray-100 grid grid-cols-2 gap-2 text-[11px]">
              <div class="p-2.5 rounded-xl bg-blue-50/60 border border-blue-100 flex items-center gap-2">
                <Building2 class="w-4 h-4 text-[#0067AC] shrink-0" />
                <div class="min-w-0">
                  <span class="text-[10px] font-bold text-gray-500 block">Vendor / External</span>
                  <span class="font-mono font-extrabold text-[#002855] truncate block">{{ formatRupiah(kpis.vendor_amount) }}</span>
                </div>
              </div>
              <div class="p-2.5 rounded-xl bg-emerald-50/60 border border-emerald-100 flex items-center gap-2">
                <Users class="w-4 h-4 text-emerald-700 shrink-0" />
                <div class="min-w-0">
                  <span class="text-[10px] font-bold text-gray-500 block">Participants / Reimburse</span>
                  <span class="font-mono font-extrabold text-emerald-800 truncate block">{{ formatRupiah(kpis.participant_amount) }}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- ROW 2 CHARTS: TWO BAR CHARTS -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <!-- Bar Chart 1: Program Budget vs Realization Horizontal Bar Chart -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <BarChart3 class="w-4 h-4 text-[#0067AC]" />
            <h3 class="text-sm font-extrabold text-gray-900">
              {{ $l('Bar Chart: Program Budget (RAB) vs Realization', 'Bar Chart: Budget (RAB) vs Realisasi per Program') }}
            </h3>
          </div>
          <div class="flex items-center gap-3 text-[10px] font-bold text-gray-600">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-slate-200 border border-slate-300"></span> RAB</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-[#0067AC]"></span> Final Realized</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-amber-400"></span> Pending Flow</span>
          </div>
        </div>

        <div v-if="programBars.length > 0" class="space-y-3.5">
          <div v-for="prog in programBars" :key="prog.id" class="space-y-1.5">
            <div class="flex items-center justify-between gap-2 text-xs">
              <div class="min-w-0 flex items-center gap-1.5">
                <span class="px-1.5 py-0.5 rounded bg-blue-50 text-[#0067AC] font-mono font-bold text-[10px] shrink-0">{{ prog.program_code }}</span>
                <span class="font-bold text-gray-800 truncate" :title="prog.title">{{ prog.title }}</span>
              </div>
              <div class="shrink-0 font-mono text-[11px] flex items-center gap-2">
                <span class="text-gray-500">RAB: {{ formatCompact(prog.budget) }}</span>
                <span class="font-extrabold" :class="prog.is_over_budget ? 'text-rose-600' : 'text-[#002855]'">
                  {{ prog.pct }}%
                </span>
              </div>
            </div>

            <!-- Dual / Stacked Comparison Bars -->
            <div class="space-y-1">
              <!-- Budget Bar -->
              <div class="w-full h-2.5 bg-gray-100 rounded-full overflow-hidden">
                <div
                  class="h-full bg-slate-300 rounded-full transition-all duration-300"
                  :style="{ width: `${Math.min(100, (prog.budget / maxProgramAmount) * 100)}%` }"
                ></div>
              </div>
              <!-- Realized + Pending Stacked Bar -->
              <div class="w-full h-3 bg-gray-100 rounded-full overflow-hidden flex">
                <div
                  class="h-full transition-all duration-300"
                  :class="prog.is_over_budget ? 'bg-rose-500' : 'bg-[#0067AC]'"
                  :style="{ width: `${Math.min(100, (prog.realization / maxProgramAmount) * 100)}%` }"
                  :title="`Final Realization: ${formatRupiah(prog.realization)}`"
                ></div>
                <div
                  class="h-full bg-amber-400 transition-all duration-300"
                  :style="{ width: `${Math.min(100, (prog.pending / maxProgramAmount) * 100)}%` }"
                  :title="`Pending Validation: ${formatRupiah(prog.pending)}`"
                ></div>
              </div>
            </div>
          </div>
        </div>

        <div v-else class="py-12 text-center text-xs text-gray-400">
          {{ $l('No training program budget records available.', 'Belum ada data anggaran program pelatihan.') }}
        </div>
      </div>

      <!-- Bar Chart 2: Vertical Monthly Payment Volume (Vendor vs Participants) -->
      <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs flex flex-col justify-between space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 pb-3">
          <div class="flex items-center gap-2">
            <BarChart3 class="w-4 h-4 text-indigo-600" />
            <h3 class="text-sm font-extrabold text-gray-900">
              {{ $l('Bar Chart: Monthly Payment Volume (Jan–Dec)', 'Bar Chart: Tren Pembayaran Bulanan (Jan–Des)') }}
            </h3>
          </div>
          <div class="flex items-center gap-3 text-[10px] font-bold text-gray-600">
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-[#0067AC]"></span> Vendor</span>
            <span class="inline-flex items-center gap-1"><span class="w-2.5 h-2.5 rounded-xs bg-emerald-500"></span> Participants</span>
          </div>
        </div>

        <div class="pt-4 pb-1">
          <div class="grid grid-cols-12 gap-1.5 sm:gap-2 items-end h-56 border-b border-gray-200 pb-2 px-1">
            <div
              v-for="m in monthlyBars"
              :key="m.month_num"
              class="flex flex-col items-center justify-end h-full group relative"
            >
              <!-- Hover Tooltip -->
              <div class="hidden group-hover:block absolute bottom-full mb-2 z-20 bg-slate-900 text-white text-[10px] rounded-xl px-2.5 py-1.5 whitespace-nowrap shadow-lg pointer-events-none">
                <div class="font-extrabold">{{ m.month_label }} ({{ m.count }} items)</div>
                <div>Vendor: {{ formatRupiah(m.vendor_amount) }}</div>
                <div>Participants: {{ formatRupiah(m.participant_amount) }}</div>
              </div>

              <span v-if="m.total_amount > 0" class="text-[9px] font-mono font-bold text-gray-600 mb-1 truncate max-w-full">
                {{ formatCompact(m.total_amount) }}
              </span>

              <div class="w-full max-w-[28px] flex flex-col-reverse rounded-t-lg overflow-hidden bg-gray-100 transition-all"
                :style="{ height: m.total_amount > 0 ? `${Math.max(8, (m.total_amount / maxMonthlyAmount) * 82)}%` : '6px' }"
              >
                <div
                  v-if="m.vendor_amount > 0"
                  class="w-full bg-[#0067AC] group-hover:bg-[#00528c] transition-all"
                  :style="{ height: `${(m.vendor_amount / Math.max(1, m.total_amount)) * 100}%` }"
                ></div>
                <div
                  v-if="m.participant_amount > 0"
                  class="w-full bg-emerald-500 group-hover:bg-emerald-600 transition-all"
                  :style="{ height: `${(m.participant_amount / Math.max(1, m.total_amount)) * 100}%` }"
                ></div>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-12 gap-1.5 sm:gap-2 pt-2 px-1 text-center text-[10px] font-bold text-gray-500">
            <div v-for="m in monthlyBars" :key="m.month_num">{{ m.month_label }}</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Bottom Quick Navigation Cards (Recent CF & PF Queues) -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
      <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-3">
        <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
          <div class="flex items-center gap-2 text-xs font-extrabold text-[#002855]">
            <FileSpreadsheet class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Latest Payment Details Queue', 'Antrean Terbaru Detail Pembayaran') }}</span>
          </div>
          <button type="button" @click="emit('open-payment-details')" class="text-[11px] font-bold text-[#0067AC] hover:underline flex items-center gap-1 cursor-pointer">
            <span>{{ $l('Open Payment Details', 'Buka Detail Pembayaran') }}</span>
            <ArrowRight class="w-3.5 h-3.5" />
          </button>
        </div>
        <div class="space-y-2 text-xs">
          <div v-for="d in recentDetails" :key="d.id" class="p-2.5 rounded-xl bg-gray-50 border border-gray-100 flex items-center justify-between gap-2">
            <div class="min-w-0">
              <div class="font-bold text-gray-900 truncate">
                <span class="font-mono text-[#0067AC] mr-1">#{{ d.detail_number }}</span>
                <span>{{ d.acc_name }}</span>
                <span class="text-gray-400 font-normal ml-1">&bull; {{ d.category }}</span>
              </div>
              <div class="text-[10px] text-gray-500">{{ d.cls_code }} &bull; {{ d.pic_name }}</div>
            </div>
            <div class="text-right shrink-0">
              <div class="font-mono font-extrabold text-gray-900">{{ formatRupiah(d.total_transfer) }}</div>
              <span class="px-2 py-0.5 rounded-full text-[9px] font-bold bg-white border border-gray-200">{{ d.validation_status }}</span>
            </div>
          </div>
          <p v-if="recentDetails.length === 0" class="text-center text-xs text-gray-400 py-4">{{ $l('No payment details recorded yet.', 'Belum ada data rincian pembayaran.') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-3">
        <div class="flex items-center justify-between border-b border-gray-100 pb-2.5">
          <div class="flex items-center gap-2 text-xs font-extrabold text-[#002855]">
            <FileCheck2 class="w-4 h-4 text-emerald-600" />
            <span>{{ $l('Recent Payment Realizations', 'Realisasi Pembayaran Terbaru') }}</span>
          </div>
          <button type="button" @click="emit('open-payment-forms')" class="text-[11px] font-bold text-[#0067AC] hover:underline flex items-center gap-1 cursor-pointer">
            <span>{{ $l('Open All Realizations', 'Buka Semua Realisasi') }}</span>
            <ArrowRight class="w-3.5 h-3.5" />
          </button>
        </div>
        <div class="space-y-2 text-xs">
          <div
            v-for="f in recentForms"
            :key="f.id"
            @click="emit('open-payment-form-detail', f.id)"
            class="p-2.5 rounded-xl bg-gray-50 hover:bg-blue-50/50 border border-gray-100 flex items-center justify-between gap-2 cursor-pointer transition"
          >
            <div class="min-w-0">
              <div class="font-mono font-extrabold text-[#002855]">{{ f.form_number }}</div>
              <div class="text-[10px] text-gray-500 truncate">{{ f.form_date ? String(f.form_date).slice(0, 10) : '-' }} &bull; Maker: {{ f.maker_name }}</div>
            </div>
            <div class="text-right shrink-0">
              <div class="font-mono font-extrabold text-[#0067AC]">{{ formatRupiah(f.total_amount) }}</div>
              <span class="px-2 py-0.5 rounded-full text-[9px] font-bold bg-white border border-gray-200">{{ f.status }}</span>
            </div>
          </div>
          <p v-if="recentForms.length === 0" class="text-center text-xs text-gray-400 py-4">{{ $l('No Payment Realizations created yet.', 'Belum ada Realisasi Pembayaran.') }}</p>
        </div>
      </div>
    </div>
  </div>
</template>
