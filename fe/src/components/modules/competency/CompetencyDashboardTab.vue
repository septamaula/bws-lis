<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  Award,
  Users,
  Briefcase,
  AlertTriangle,
  CheckCircle2,
  RefreshCw,
  Search,
  Eye,
  X,
  TrendingUp,
  BookOpen,
  ArrowRight,
  Layers
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const emit = defineEmits(['open-employee', 'open-dictionary'])

const loading = ref(true)
const syncing = ref(false)
const feedback = ref({ type: '', message: '' })

const kpis = ref({
  total_employees: 0,
  mapped_employees: 0,
  ready_employees: 0,
  needs_development_employees: 0,
  total_positions: 0,
  mapped_positions: 0,
  total_active_competencies: 0,
  avg_readiness_pct: 0,
  total_required_pairs: 0,
  total_met_pairs: 0,
  total_gap_pairs: 0
})

const employeeAggregations = ref([])
const positionSummaries = ref([])
const topGapCompetencies = ref([])
const filterJabatans = ref([])
const filterDepartemens = ref([])

const selectedJabatan = ref('ALL')
const selectedDepartemen = ref('ALL')
const selectedStatus = ref('ALL')
const searchQuery = ref('')
const activeSubView = ref('employees') // 'employees' | 'positions'

const detailModalEmployee = ref(null)

async function fetchDashboard() {
  loading.value = true
  try {
    const { data } = await apiClient.get('/competencies/dashboard', {
      params: {
        jabatan: selectedJabatan.value !== 'ALL' ? selectedJabatan.value : undefined,
        departemen: selectedDepartemen.value !== 'ALL' ? selectedDepartemen.value : undefined,
        search: searchQuery.value.trim() || undefined
      }
    })
    kpis.value = data.kpis || kpis.value
    employeeAggregations.value = data.employee_aggregations || []
    positionSummaries.value = data.position_summaries || []
    topGapCompetencies.value = data.top_gap_competencies || []
    filterJabatans.value = data.filters?.jabatans || []
    filterDepartemens.value = data.filters?.departemens || []
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load competency aggregation.', 'Gagal memuat agregasi kompetensi.')
    }
  } finally {
    loading.value = false
  }
}

async function handleSyncAllPassed() {
  syncing.value = true
  feedback.value = { type: '', message: '' }
  try {
    const { data } = await apiClient.post('/competencies/sync-all-passed')
    feedback.value = {
      type: 'success',
      message: data.message || l('Competencies synced from passed trainings.', 'Kompetensi berhasil disinkronkan dari pelatihan lulus.')
    }
    await fetchDashboard()
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to sync from trainings.', 'Gagal sinkronisasi dari riwayat pelatihan.')
    }
  } finally {
    syncing.value = false
  }
}

const filteredEmployees = computed(() => {
  return employeeAggregations.value.filter(emp => {
    if (selectedStatus.value !== 'ALL' && emp.overall_status !== selectedStatus.value) {
      return false
    }
    return true
  })
})

function itemPillClass(status) {
  if (status === 'MET') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (status === 'BELOW_LEVEL') return 'bg-amber-50 text-amber-800 border-amber-200'
  return 'bg-rose-50 text-rose-700 border-rose-200'
}

function itemDotClass(status) {
  if (status === 'MET') return 'bg-emerald-500'
  if (status === 'BELOW_LEVEL') return 'bg-amber-500'
  return 'bg-rose-500'
}

function overallBadgeClass(status) {
  if (status === 'READY') return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  if (status === 'NEEDS_DEVELOPMENT') return 'bg-amber-50 text-amber-800 border-amber-200'
  return 'bg-gray-100 text-gray-600 border-gray-200'
}

function overallLabel(status) {
  if (status === 'READY') return l('Fully Met', 'Memenuhi Semua')
  if (status === 'NEEDS_DEVELOPMENT') return l('Has Gap', 'Ada Gap Kompetensi')
  return l('Role Unmapped', 'Jabatan Belum Dipetakan')
}

onMounted(() => {
  fetchDashboard()
})
</script>

<template>
  <div class="space-y-6">
    <!-- Feedback Banner -->
    <div
      v-if="feedback.message"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center justify-between border shadow-2xs"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <AlertTriangle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedback.message }}</span>
      </div>
      <button @click="feedback = { type: '', message: '' }" class="cursor-pointer"><X class="w-4 h-4" /></button>
    </div>

    <!-- KPI Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
          <TrendingUp class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Avg. Role Readiness', 'Rata-rata Kesiapan Jabatan') }}</p>
          <p class="text-2xl font-extrabold text-[#002855] font-mono">{{ kpis.avg_readiness_pct }}%</p>
          <p class="text-[10px] text-gray-400">{{ kpis.total_met_pairs }} / {{ kpis.total_required_pairs }} {{ $l('competencies met', 'standar terpenuhi') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Employees Ready (100%)', 'Karyawan Memenuhi (100%)') }}</p>
          <p class="text-2xl font-extrabold text-emerald-700 font-mono">{{ kpis.ready_employees }}</p>
          <p class="text-[10px] text-gray-400">{{ $l('of', 'dari') }} {{ kpis.mapped_employees }} {{ $l('mapped employees', 'pegawai berstandar') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-indigo-50 text-indigo-600 flex items-center justify-center shrink-0">
          <Briefcase class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Mapped Positions', 'Jabatan Terpetakan') }}</p>
          <p class="text-2xl font-extrabold text-gray-900 font-mono">{{ kpis.mapped_positions }} <span class="text-sm text-gray-400">/ {{ kpis.total_positions }}</span></p>
          <p class="text-[10px] text-gray-400">{{ kpis.total_active_competencies }} {{ $l('active competencies', 'kompetensi aktif') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 border border-gray-100 shadow-2xs flex items-center gap-3.5">
        <div class="w-11 h-11 rounded-2xl bg-amber-50 text-amber-600 flex items-center justify-center shrink-0">
          <AlertTriangle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] font-semibold text-gray-500 uppercase">{{ $l('Competency Gaps', 'Total Gap Kompetensi') }}</p>
          <p class="text-2xl font-extrabold text-amber-700 font-mono">{{ kpis.total_gap_pairs }}</p>
          <p class="text-[10px] text-gray-400">{{ kpis.needs_development_employees }} {{ $l('employees need training', 'pegawai perlu pelatihan') }}</p>
        </div>
      </div>
    </div>

    <!-- Top Gap Highlights + Controls -->
    <div v-if="topGapCompetencies.length > 0" class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-3">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
        <div class="flex items-center gap-2">
          <Layers class="w-4 h-4 text-amber-600" />
          <h3 class="text-xs font-extrabold uppercase tracking-wider text-gray-800">
            {{ $l('Top Competency Gaps Across Organization', 'Gap Kompetensi Terbesar Bank-Wide') }}
          </h3>
        </div>
        <button
          type="button"
          :disabled="syncing"
          @click="handleSyncAllPassed"
          class="px-3.5 py-1.5 rounded-full bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-xs flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50 self-start sm:self-auto"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncing }" />
          <span>{{ syncing ? $l('Syncing...', 'Menyinkronkan...') : $l('Sync Passed Trainings', 'Sinkronkan Pelatihan Lulus') }}</span>
        </button>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div
          v-for="gap in topGapCompetencies.slice(0, 4)"
          :key="gap.competency_id"
          class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200/70 space-y-1.5"
        >
          <div class="flex items-center justify-between gap-2">
            <span class="font-mono text-[11px] font-bold text-[#0067AC]">{{ gap.code }}</span>
            <span class="px-2 py-0.5 rounded-full bg-rose-50 text-rose-700 border border-rose-200 text-[10px] font-bold font-mono">
              {{ gap.total_gap_employees }} {{ $l('Gaps', 'Pegawai Gap') }}
            </span>
          </div>
          <p class="text-xs font-bold text-gray-900 line-clamp-1" :title="gap.name">{{ gap.name }}</p>
          <p class="text-[10px] text-gray-500">
            {{ gap.missing_count }} {{ $l('Missing', 'Belum Punya') }} • {{ gap.below_level_count }} {{ $l('Below Level', 'Kurang Level') }}
          </p>
        </div>
      </div>
    </div>

    <!-- Main Aggregation Panel -->
    <div class="bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden">
      <div class="p-4 sm:p-5 border-b border-gray-100 flex flex-col lg:flex-row lg:items-center justify-between gap-3">
        <!-- View Switcher + Filters -->
        <div class="flex flex-wrap items-center gap-2.5 flex-1">
          <div class="flex items-center bg-gray-100 p-1 rounded-xl text-xs font-bold">
            <button
              @click="activeSubView = 'employees'"
              class="px-3.5 py-1.5 rounded-lg transition cursor-pointer"
              :class="activeSubView === 'employees' ? 'bg-white text-[#0067AC] shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
            >
              {{ $l('By Employee (Gap Aggregation)', 'Agregasi per Karyawan') }}
            </button>
            <button
              @click="activeSubView = 'positions'"
              class="px-3.5 py-1.5 rounded-lg transition cursor-pointer"
              :class="activeSubView === 'positions' ? 'bg-white text-[#0067AC] shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
            >
              {{ $l('By Position (Role Summary)', 'Ringkasan per Jabatan') }}
            </button>
          </div>

          <div class="relative min-w-[200px] flex-1 max-w-xs">
            <Search class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="searchQuery"
              @keyup.enter="fetchDashboard"
              type="text"
              :placeholder="$l('Search employee, NIK, position...', 'Cari nama, NIK, jabatan...')"
              class="w-full pl-9 pr-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs focus:bg-white focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <select
            v-model="selectedJabatan"
            @change="fetchDashboard"
            class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs font-semibold text-gray-700 focus:border-[#0067AC] focus:outline-none max-w-[220px]"
          >
            <option value="ALL">{{ $l('All Positions (Jabatan)', 'Semua Jabatan') }}</option>
            <option v-for="j in filterJabatans" :key="j" :value="j">{{ j }}</option>
          </select>

          <select
            v-if="activeSubView === 'employees'"
            v-model="selectedStatus"
            class="px-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs font-semibold text-gray-700 focus:border-[#0067AC] focus:outline-none"
          >
            <option value="ALL">{{ $l('All Readiness Status', 'Semua Status Kesiapan') }}</option>
            <option value="NEEDS_DEVELOPMENT">{{ $l('Has Competency Gap', 'Ada Gap Kompetensi') }}</option>
            <option value="READY">{{ $l('Fully Met (100%)', 'Memenuhi Semua (100%)') }}</option>
            <option value="UNMAPPED_ROLE">{{ $l('Role Unmapped', 'Jabatan Belum Dipetakan') }}</option>
          </select>
        </div>

        <button
          v-if="topGapCompetencies.length === 0"
          type="button"
          :disabled="syncing"
          @click="handleSyncAllPassed"
          class="px-3.5 py-2 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-xs flex items-center gap-1.5 transition cursor-pointer shrink-0"
        >
          <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncing }" />
          <span>{{ $l('Sync Passed Trainings', 'Sinkronkan Pelatihan Lulus') }}</span>
        </button>
      </div>

      <div v-if="loading" class="p-10 text-center text-xs text-gray-500">
        {{ $l('Calculating competency aggregation...', 'Menghitung agregasi standar jabatan vs kompetensi karyawan...') }}
      </div>

      <!-- View A: Employee Aggregation Table -->
      <div v-else-if="activeSubView === 'employees'" class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#F8FAFC] text-[11px] font-bold text-gray-600 uppercase tracking-wider border-b border-gray-200">
              <th class="py-3 px-4 w-12 text-center">No</th>
              <th class="py-3 px-4 min-w-[200px]">{{ $l('Employee', 'Karyawan') }}</th>
              <th class="py-3 px-4 min-w-[180px]">{{ $l('Position (Jabatan)', 'Jabatan') }}</th>
              <th class="py-3 px-4 min-w-[280px]">{{ $l('Role Required vs Actual Competencies', 'Agregasi Standar Jabatan vs Aktual') }}</th>
              <th class="py-3 px-4 w-40">{{ $l('Readiness Score', 'Skor Kesiapan') }}</th>
              <th class="py-3 px-4 w-36 text-center">{{ $l('Status', 'Status') }}</th>
              <th class="py-3 px-4 w-28 text-center">{{ $l('Detail', 'Rincian') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="filteredEmployees.length === 0">
              <td colspan="7" class="py-10 text-center text-gray-400">
                {{ $l('No employee aggregation records match the filter.', 'Tidak ada data agregasi karyawan yang sesuai filter.') }}
              </td>
            </tr>
            <tr v-for="(emp, idx) in filteredEmployees" :key="emp.karyawan_id" class="hover:bg-blue-50/20 transition">
              <td class="py-3.5 px-4 text-center font-mono text-gray-500 align-top">{{ idx + 1 }}</td>
              <td class="py-3.5 px-4 align-top">
                <p class="font-bold text-gray-900">{{ emp.nama }}</p>
                <p class="text-[11px] text-gray-500 font-mono">{{ emp.nik }} • {{ emp.departemen }}</p>
              </td>
              <td class="py-3.5 px-4 align-top">
                <span class="font-bold text-[#002855]">{{ emp.jabatan }}</span>
                <span class="block text-[10px] text-gray-500 mt-0.5">{{ emp.kantor_cabang }}</span>
              </td>
              <td class="py-3.5 px-4 align-top">
                <div v-if="emp.items.length > 0" class="flex flex-wrap gap-1.5">
                  <span
                    v-for="item in emp.items"
                    :key="item.competency_id"
                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold border"
                    :class="itemPillClass(item.status)"
                    :title="`${item.name}: Aktual Lv.${item.actual_level} / Wajib Lv.${item.required_level}`"
                  >
                    <span class="w-1.5 h-1.5 rounded-full" :class="itemDotClass(item.status)"></span>
                    <span class="font-mono">{{ item.code }}</span>
                    <span>({{ item.actual_level }}/{{ item.required_level }} • {{ item.fulfillment_pct ?? (item.status === 'MET' ? 100 : item.progress_weight || 0) }}%)</span>
                  </span>
                </div>
                <span v-else class="text-[11px] text-gray-400 italic">
                  {{ $l('No competency dictionary mapped for this position yet.', 'Jabatan ini belum memiliki standar kompetensi di Kamus Kompetensi.') }}
                </span>
                <p v-if="emp.extra_count > 0" class="text-[10px] text-[#0067AC] font-semibold mt-1">
                  + {{ emp.extra_count }} {{ $l('additional competencies beyond role', 'kompetensi tambahan di luar jabatan') }}
                </p>
              </td>
              <td class="py-3.5 px-4 align-top">
                <div v-if="emp.readiness_pct !== null" class="space-y-1">
                  <div class="flex items-center justify-between text-[11px] font-mono font-bold">
                    <span>{{ emp.met_count }} / {{ emp.required_count }}</span>
                    <span :class="emp.readiness_pct === 100 ? 'text-emerald-700' : 'text-amber-700'">{{ emp.readiness_pct }}%</span>
                  </div>
                  <div class="w-full h-2 rounded-full bg-gray-100 overflow-hidden">
                    <div
                      class="h-full rounded-full transition-all"
                      :class="emp.readiness_pct === 100 ? 'bg-emerald-500' : emp.readiness_pct >= 50 ? 'bg-amber-500' : 'bg-rose-500'"
                      :style="{ width: `${emp.readiness_pct}%` }"
                    ></div>
                  </div>
                </div>
                <span v-else class="text-xs font-mono text-gray-400">-</span>
              </td>
              <td class="py-3.5 px-4 text-center align-top">
                <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[10px] font-bold border" :class="overallBadgeClass(emp.overall_status)">
                  {{ overallLabel(emp.overall_status) }}
                </span>
              </td>
              <td class="py-3.5 px-4 text-center align-top">
                <button
                  type="button"
                  @click="detailModalEmployee = emp"
                  class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-[11px] transition cursor-pointer"
                >
                  <Eye class="w-3.5 h-3.5" />
                  <span>{{ $l('Inspect', 'Detail') }}</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- View B: Position Summary Table -->
      <div v-else class="overflow-x-auto">
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="bg-[#F8FAFC] text-[11px] font-bold text-gray-600 uppercase tracking-wider border-b border-gray-200">
              <th class="py-3 px-4 w-12 text-center">No</th>
              <th class="py-3 px-4 min-w-[210px]">{{ $l('Position (Jabatan)', 'Jabatan') }}</th>
              <th class="py-3 px-4 w-28 text-center">{{ $l('Employees', 'Pegawai') }}</th>
              <th class="py-3 px-4 min-w-[280px]">{{ $l('Required Competencies (Dictionary)', 'Standar Kompetensi Wajib (A, B, C, D)') }}</th>
              <th class="py-3 px-4 w-36 text-center">{{ $l('Avg Readiness', 'Rata-rata Siap') }}</th>
              <th class="py-3 px-4 w-28 text-center">{{ $l('Total Gaps', 'Total Gap') }}</th>
              <th class="py-3 px-4 w-32 text-center">{{ $l('Action', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="(pos, idx) in positionSummaries" :key="pos.jabatan" class="hover:bg-blue-50/20 transition">
              <td class="py-3.5 px-4 text-center font-mono text-gray-500">{{ idx + 1 }}</td>
              <td class="py-3.5 px-4 font-bold text-gray-900">{{ pos.jabatan }}</td>
              <td class="py-3.5 px-4 text-center font-mono font-bold text-[#0067AC]">{{ pos.employee_count }}</td>
              <td class="py-3.5 px-4">
                <div v-if="pos.required_competencies.length > 0" class="flex flex-wrap gap-1.5">
                  <span
                    v-for="rc in pos.required_competencies"
                    :key="rc.id"
                    class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-blue-50 text-[#002855] border border-blue-200 text-[10px] font-bold"
                  >
                    <span class="font-mono text-[#0067AC]">{{ rc.code }}</span>
                    <span>• Lv.{{ rc.required_level }}</span>
                  </span>
                </div>
                <span v-else class="text-[11px] text-gray-400 italic">{{ $l('Not mapped yet', 'Belum dipetakan') }}</span>
              </td>
              <td class="py-3.5 px-4 text-center font-mono font-bold">
                <span v-if="pos.avg_readiness_pct !== null" :class="pos.avg_readiness_pct === 100 ? 'text-emerald-700' : 'text-amber-700'">
                  {{ pos.avg_readiness_pct }}%
                </span>
                <span v-else class="text-gray-400">-</span>
              </td>
              <td class="py-3.5 px-4 text-center font-mono font-bold" :class="pos.total_gaps > 0 ? 'text-rose-600' : 'text-emerald-600'">
                {{ pos.total_gaps }}
              </td>
              <td class="py-3.5 px-4 text-center">
                <button
                  type="button"
                  @click="emit('open-dictionary', pos.jabatan)"
                  class="px-2.5 py-1.5 rounded-xl bg-gray-100 hover:bg-[#EBF4FC] text-gray-700 hover:text-[#0067AC] font-bold text-[11px] transition cursor-pointer"
                >
                  {{ $l('Configure', 'Atur Kamus') }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Detail Aggregation Modal for Selected Employee -->
    <div v-if="detailModalEmployee" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl max-w-3xl w-full max-h-[90vh] flex flex-col shadow-2xl border border-gray-100 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-[#F8FAFC]">
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">
              {{ $l('Competency Gap Aggregation:', 'Rincian Agregasi Kompetensi:') }} {{ detailModalEmployee.nama }}
            </h3>
            <p class="text-xs text-gray-500">
              {{ detailModalEmployee.nik }} • <strong class="text-[#0067AC]">{{ detailModalEmployee.jabatan }}</strong> • {{ detailModalEmployee.departemen }}
            </p>
          </div>
          <button @click="detailModalEmployee = null" class="text-gray-400 hover:text-gray-700 cursor-pointer"><X class="w-4 h-4" /></button>
        </div>

        <div class="p-6 overflow-y-auto space-y-5 text-xs">
          <div class="grid grid-cols-3 gap-3">
            <div class="p-3 rounded-2xl bg-emerald-50 border border-emerald-200 text-center">
              <p class="text-[10px] font-bold uppercase text-emerald-700">{{ $l('Met Standard', 'Memenuhi') }}</p>
              <p class="text-xl font-extrabold font-mono text-emerald-800">{{ detailModalEmployee.met_count }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-amber-50 border border-amber-200 text-center">
              <p class="text-[10px] font-bold uppercase text-amber-700">{{ $l('Below Level', 'Kurang Level') }}</p>
              <p class="text-xl font-extrabold font-mono text-amber-800">{{ detailModalEmployee.below_level_count }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-rose-50 border border-rose-200 text-center">
              <p class="text-[10px] font-bold uppercase text-rose-700">{{ $l('Missing', 'Belum Punya') }}</p>
              <p class="text-xl font-extrabold font-mono text-rose-800">{{ detailModalEmployee.missing_count }}</p>
            </div>
          </div>

          <div class="overflow-x-auto rounded-2xl border border-gray-200">
            <table class="w-full text-left border-collapse text-xs">
              <thead class="bg-gray-50 border-b border-gray-200 text-[11px] font-bold text-gray-600 uppercase">
                <tr>
                  <th class="py-2.5 px-3">{{ $l('Required Competency', 'Kompetensi Wajib Jabatan') }}</th>
                  <th class="py-2.5 px-3 text-center">{{ $l('Target', 'Standar') }}</th>
                  <th class="py-2.5 px-3 text-center">{{ $l('Actual', 'Aktual') }}</th>
                  <th class="py-2.5 px-3 text-center">{{ $l('Gap', 'Selisih') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Status & Recommended Programs', 'Status & Rekomendasi Program') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="detailModalEmployee.items.length === 0">
                  <td colspan="5" class="py-6 text-center text-gray-400">
                    {{ $l('No competency requirements set for this position.', 'Belum ada standar kompetensi untuk jabatan ini.') }}
                  </td>
                </tr>
                <tr v-for="item in detailModalEmployee.items" :key="item.competency_id">
                  <td class="py-3 px-3">
                    <span class="font-mono font-bold text-[#0067AC]">{{ item.code }}</span>
                    <p class="font-bold text-gray-900">{{ item.name }}</p>
                  </td>
                  <td class="py-3 px-3 text-center font-mono font-bold">Lv.{{ item.required_level }}</td>
                  <td class="py-3 px-3 text-center font-mono font-bold">
                    {{ item.actual_level > 0 ? `Lv.${item.actual_level}` : '-' }}
                  </td>
                  <td class="py-3 px-3 text-center font-mono font-bold" :class="item.gap >= 0 ? 'text-emerald-600' : 'text-rose-600'">
                    {{ item.gap >= 0 ? `+${item.gap}` : item.gap }}
                  </td>
                  <td class="py-3 px-3 space-y-1.5">
                    <span class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[10px] font-bold border" :class="itemPillClass(item.status)">
                      {{ item.status === 'MET' ? $l('Met', 'Memenuhi') : item.status === 'BELOW_LEVEL' ? $l('Below Level', 'Kurang Level') : $l('Missing', 'Belum Dimiliki') }}
                    </span>
                    <div v-if="item.recommended_programs && item.recommended_programs.length > 0" class="text-[10px] text-gray-600 space-y-0.5">
                      <p class="font-bold text-[#0067AC] flex items-center gap-1">
                        <BookOpen class="w-3 h-3" />
                        <span>{{ $l('Recommended Training:', 'Rekomendasi Program:') }}</span>
                      </p>
                      <p v-for="rp in item.recommended_programs.slice(0, 2)" :key="rp.id" class="truncate">
                        • {{ rp.program_code }} — {{ rp.title }}
                      </p>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-between">
          <button
            type="button"
            @click="detailModalEmployee = null"
            class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer"
          >
            {{ $l('Close', 'Tutup') }}
          </button>
          <button
            type="button"
            @click="const id = detailModalEmployee.karyawan_id; detailModalEmployee = null; emit('open-employee', id)"
            class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 cursor-pointer"
          >
            <span>{{ $l('Manage Employee Competencies & Training History', 'Kelola Kompetensi & Riwayat Pelatihan') }}</span>
            <ArrowRight class="w-3.5 h-3.5" />
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
