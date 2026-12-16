<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  Users,
  Award,
  GraduationCap,
  History,
  Plus,
  Trash2,
  RefreshCw,
  Search,
  CheckCircle2,
  AlertCircle,
  X,
  Save,
  ArrowRight
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  initialKaryawanId: {
    type: [Number, String],
    default: null
  }
})

const loadingList = ref(true)
const loadingDetail = ref(false)
const syncing = ref(false)
const savingComp = ref(false)
const feedback = ref({ type: '', message: '' })

const employees = ref([])
const searchQuery = ref('')
const selectedJabatanFilter = ref('ALL')
const selectedKaryawanId = ref(null)

// Selected employee detail payload
const detail = ref(null) // { karyawan, aggregation, actual_competencies, training_history, competency_histories, active_competencies }

// Add/Update Competency Modal
const showModal = ref(false)
const form = ref({
  competency_id: '',
  current_level: 1,
  progress_weight: 100,
  source: 'ASSESSMENT',
  notes: ''
})

const levelOptions = [
  { value: 1, label: 'Level 1 - Dasar' },
  { value: 2, label: 'Level 2 - Menengah' },
  { value: 3, label: 'Level 3 - Lanjutan' },
  { value: 4, label: 'Level 4 - Ahli' }
]

const sourceOptions = [
  { value: 'ASSESSMENT', label: 'Asesmen Kompetensi' },
  { value: 'TRAINING', label: 'Pelatihan Internal / Eksternal' },
  { value: 'CERTIFICATION', label: 'Sertifikasi Profesi' },
  { value: 'MANUAL', label: 'Penetapan HC / Atasan' }
]

async function fetchEmployees() {
  loadingList.value = true
  try {
    const { data } = await apiClient.get('/competencies/employees')
    employees.value = data.employees || []

    if (props.initialKaryawanId && employees.value.some(e => Number(e.karyawan_id) === Number(props.initialKaryawanId))) {
      await selectEmployee(Number(props.initialKaryawanId))
    } else if (selectedKaryawanId.value && employees.value.some(e => Number(e.karyawan_id) === Number(selectedKaryawanId.value))) {
      await selectEmployee(selectedKaryawanId.value)
    } else if (employees.value.length > 0) {
      await selectEmployee(employees.value[0].karyawan_id)
    }
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load employees list.', 'Gagal memuat daftar kompetensi karyawan.')
    }
  } finally {
    loadingList.value = false
  }
}

async function selectEmployee(karyawanId) {
  selectedKaryawanId.value = karyawanId
  loadingDetail.value = true
  try {
    const { data } = await apiClient.get(`/competencies/employees/${karyawanId}`)
    detail.value = data
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to load employee competency profile.', 'Gagal memuat profil kompetensi karyawan.')
    }
  } finally {
    loadingDetail.value = false
  }
}

watch(
  () => props.initialKaryawanId,
  (val) => {
    if (val && employees.value.some(e => Number(e.karyawan_id) === Number(val))) {
      selectEmployee(Number(val))
    }
  }
)

const jabatanFilterOptions = computed(() => {
  const set = new Set(employees.value.map(e => e.jabatan).filter(Boolean))
  return Array.from(set).sort()
})

const filteredEmployees = computed(() => {
  const q = searchQuery.value.trim().toLowerCase()
  return employees.value.filter(emp => {
    if (selectedJabatanFilter.value !== 'ALL' && emp.jabatan !== selectedJabatanFilter.value) return false
    if (!q) return true
    return (
      emp.nama?.toLowerCase().includes(q) ||
      emp.nik?.toLowerCase().includes(q) ||
      emp.jabatan?.toLowerCase().includes(q) ||
      emp.departemen?.toLowerCase().includes(q)
    )
  })
})

const competencyPickerOptions = computed(() =>
  (detail.value?.active_competencies || []).map(c => ({
    value: c.id,
    label: `[${c.code}] ${c.name} (${c.level_label || 'Level ' + c.level})`
  }))
)

function openAddModal(prefillCompId = null, prefillLevel = 1) {
  form.value = {
    competency_id: prefillCompId || '',
    current_level: Number(prefillLevel || 1),
    progress_weight: 100,
    source: 'ASSESSMENT',
    notes: ''
  }
  showModal.value = true
}

async function handleSaveCompetency() {
  if (!form.value.competency_id) {
    feedback.value = { type: 'error', message: l('Please select a competency.', 'Silakan pilih kompetensi.') }
    return
  }

  const ok = await confirmAction({
    title: l('Save Employee Competency?', 'Simpan Kompetensi Karyawan?'),
    message: l('Are you sure you want to save this employee competency record?', 'Apakah Anda yakin ingin menyimpan data kompetensi karyawan ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  savingComp.value = true
  feedback.value = { type: '', message: '' }

  try {
    const { data } = await apiClient.post(`/competencies/employees/${selectedKaryawanId.value}`, {
      competency_id: Number(form.value.competency_id),
      current_level: Number(form.value.current_level),
      progress_weight: Number(form.value.progress_weight ?? 100),
      source: form.value.source,
      notes: form.value.notes?.trim() || null
    })
    feedback.value = {
      type: 'success',
      message: data.message || l('Employee competency saved.', 'Kompetensi karyawan berhasil diperbarui.')
    }
    showModal.value = false
    await Promise.all([fetchEmployees(), selectEmployee(selectedKaryawanId.value)])
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save employee competency.', 'Gagal menyimpan kompetensi karyawan.')
    }
  } finally {
    savingComp.value = false
  }
}

async function handleDeleteItem(itemId) {
  const ok = await confirmAction({
    title: l('Remove Competency?', 'Hapus Kompetensi?'),
    message: l('Are you sure you want to remove this competency from the employee profile?', 'Apakah Anda yakin ingin menghapus kompetensi ini dari profil karyawan?'),
    confirmText: l('Yes, Remove', 'Ya, Hapus'),
    variant: 'danger'
  })
  if (!ok) return

  try {
    await apiClient.delete(`/competencies/employees/${selectedKaryawanId.value}/items/${itemId}`)
    feedback.value = { type: 'success', message: l('Competency removed from employee.', 'Kompetensi dihapus dari profil karyawan.') }
    await Promise.all([fetchEmployees(), selectEmployee(selectedKaryawanId.value)])
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to remove competency.', 'Gagal menghapus kompetensi.')
    }
  }
}

async function handleSyncTraining() {
  if (!selectedKaryawanId.value) return
  syncing.value = true
  feedback.value = { type: '', message: '' }
  try {
    const { data } = await apiClient.post(`/competencies/employees/${selectedKaryawanId.value}/sync-training`)
    feedback.value = {
      type: 'success',
      message: data.message || l('Competencies synced from passed training history.', 'Kompetensi disinkronkan dari riwayat pelatihan lulus.')
    }
    await Promise.all([fetchEmployees(), selectEmployee(selectedKaryawanId.value)])
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to sync training history.', 'Gagal menyinkronkan riwayat pelatihan.')
    }
  } finally {
    syncing.value = false
  }
}

function levelBadgeClass(level) {
  switch (Number(level)) {
    case 1: return 'bg-sky-50 text-sky-700 border-sky-200'
    case 2: return 'bg-emerald-50 text-emerald-700 border-emerald-200'
    case 3: return 'bg-amber-50 text-amber-800 border-amber-200'
    case 4: return 'bg-purple-50 text-purple-800 border-purple-200'
    default: return 'bg-gray-50 text-gray-700 border-gray-200'
  }
}

function formatDateTime(dt) {
  if (!dt) return '-'
  try {
    return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : 'id-ID', {
      day: '2-digit',
      month: 'short',
      year: 'numeric',
      hour: '2-digit',
      minute: '2-digit'
    }).format(new Date(dt))
  } catch {
    return dt
  }
}

onMounted(() => {
  fetchEmployees()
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
        <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
        <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
        <span>{{ feedback.message }}</span>
      </div>
      <button @click="feedback = { type: '', message: '' }" class="cursor-pointer"><X class="w-4 h-4" /></button>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
      <!-- Left: Employees Directory -->
      <div class="lg:col-span-4 bg-white rounded-3xl border border-gray-200/80 shadow-xs overflow-hidden">
        <div class="p-4 border-b border-gray-100 space-y-2.5">
          <h3 class="text-xs font-extrabold uppercase tracking-wider text-gray-800 flex items-center gap-2">
            <Users class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Employees (Master Karyawan)', 'Daftar Karyawan') }}</span>
          </h3>

          <div class="relative">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="searchQuery"
              type="text"
              :placeholder="$l('Search name, NIK, position...', 'Cari nama, NIK, jabatan...')"
              class="w-full pl-8 pr-3 py-2 rounded-xl bg-gray-50 border border-gray-200 text-xs focus:bg-white focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <select
            v-model="selectedJabatanFilter"
            class="w-full px-3 py-1.5 rounded-xl bg-gray-50 border border-gray-200 text-xs font-semibold text-gray-700 focus:border-[#0067AC] focus:outline-none"
          >
            <option value="ALL">{{ $l('All Positions', 'Semua Jabatan') }}</option>
            <option v-for="j in jabatanFilterOptions" :key="j" :value="j">{{ j }}</option>
          </select>
        </div>

        <div v-if="loadingList" class="p-6 text-center text-xs text-gray-400">
          {{ $l('Loading employees...', 'Memuat daftar karyawan...') }}
        </div>

        <div v-else class="max-h-[640px] overflow-y-auto divide-y divide-gray-100">
          <button
            v-for="emp in filteredEmployees"
            :key="emp.karyawan_id"
            type="button"
            @click="selectEmployee(emp.karyawan_id)"
            class="w-full text-left px-4 py-3 transition flex items-start justify-between gap-2 cursor-pointer"
            :class="Number(selectedKaryawanId) === Number(emp.karyawan_id) ? 'bg-[#EBF4FC] border-l-4 border-l-[#0067AC]' : 'hover:bg-gray-50'"
          >
            <div class="min-w-0">
              <p class="text-xs font-bold truncate text-gray-900">{{ emp.nama }}</p>
              <p class="text-[11px] font-semibold text-[#0067AC] truncate">{{ emp.jabatan }}</p>
              <p class="text-[10px] text-gray-500 font-mono mt-0.5">{{ emp.nik }} • {{ emp.total_actual_count }} KMP • {{ emp.passed_classes_count }} {{ $l('Passed', 'Lulus') }}</p>
            </div>
            <span
              v-if="emp.readiness_pct !== null"
              class="px-2 py-0.5 rounded-full text-[10px] font-bold font-mono shrink-0 border"
              :class="emp.readiness_pct === 100 ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-800 border-amber-200'"
            >
              {{ emp.readiness_pct }}%
            </span>
          </button>
        </div>
      </div>

      <!-- Right: Selected Employee Competency Profile, Aggregation & Training History -->
      <div class="lg:col-span-8 space-y-6">
        <div v-if="loadingDetail || !detail" class="bg-white rounded-3xl p-12 text-center text-xs text-gray-500 border border-gray-100">
          {{ loadingDetail ? $l('Loading employee competency profile...', 'Memuat profil kompetensi karyawan...') : $l('Select an employee from the left list.', 'Pilih karyawan di daftar sebelah kiri.') }}
        </div>

        <template v-else>
          <!-- Employee Header & Quick Aggregation Card -->
          <div class="bg-white rounded-3xl p-6 border border-gray-200/80 shadow-2xs space-y-4">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
              <div>
                <div class="flex flex-wrap items-center gap-2">
                  <span class="font-mono text-xs font-bold px-2.5 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC]">{{ detail.karyawan.nik }}</span>
                  <span class="text-xs font-semibold text-gray-500">{{ detail.karyawan.departemen }} • {{ detail.karyawan.kantor_cabang }}</span>
                </div>
                <h3 class="text-lg font-extrabold text-gray-900 mt-1">{{ detail.karyawan.nama }}</h3>
                <p class="text-xs font-bold text-[#002855]">{{ $l('Position:', 'Jabatan:') }} {{ detail.karyawan.jabatan }}</p>
              </div>

              <div class="flex flex-wrap items-center gap-2">
                <button
                  type="button"
                  :disabled="syncing"
                  @click="handleSyncTraining"
                  class="px-3.5 py-2 rounded-full bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] text-xs font-bold flex items-center gap-1.5 transition cursor-pointer disabled:opacity-50"
                >
                  <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncing }" />
                  <span>{{ $l('Sync Passed Training', 'Sinkronkan Pelatihan Lulus') }}</span>
                </button>

                <button
                  type="button"
                  @click="openAddModal()"
                  class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
                >
                  <Plus class="w-3.5 h-3.5" />
                  <span>{{ $l('Add / Update Competency', 'Tambah / Ubah Kompetensi') }}</span>
                </button>
              </div>
            </div>

            <!-- Role Standards Comparison Chips (with Per-Competency Progress Bar) -->
            <div v-if="detail.aggregation" class="p-4 rounded-2xl bg-[#F8FAFC] border border-gray-200/80 space-y-3">
              <div class="space-y-1.5">
                <div class="flex items-center justify-between text-xs gap-2 flex-wrap">
                  <span class="font-bold text-gray-800">{{ $l('Position Standard Fulfillment (Role vs Actual):', 'Agregasi Pemenuhan Standar Jabatan:') }}</span>
                  <div class="flex items-center gap-2 font-mono font-extrabold text-[#0067AC]">
                    <span>
                      {{ detail.aggregation.readiness_pct !== null ? `${detail.aggregation.met_count}/${detail.aggregation.required_count} Met (${detail.aggregation.readiness_pct}%)` : $l('Role Unmapped', 'Jabatan Belum Dipetakan') }}
                    </span>
                    <span
                      v-if="detail.aggregation.avg_competency_progress_pct !== null && detail.aggregation.avg_competency_progress_pct !== undefined"
                      class="px-2 py-0.5 rounded-full bg-white border border-blue-200 text-[10px]"
                    >
                      {{ $l('Avg Progress:', 'Rata-rata Progres:') }} {{ detail.aggregation.avg_competency_progress_pct }}%
                    </span>
                  </div>
                </div>
                <div v-if="detail.aggregation.required_count > 0" class="w-full h-1.5 rounded-full bg-gray-200/80 overflow-hidden">
                  <div
                    class="h-full rounded-full transition-all duration-300"
                    :class="(detail.aggregation.avg_competency_progress_pct ?? detail.aggregation.readiness_pct ?? 0) >= 100 ? 'bg-emerald-500' : 'bg-[#0067AC]'"
                    :style="{ width: Math.min(100, Number(detail.aggregation.avg_competency_progress_pct ?? detail.aggregation.readiness_pct ?? 0)) + '%' }"
                  ></div>
                </div>
              </div>

              <div v-if="detail.aggregation.items.length > 0" class="grid grid-cols-1 sm:grid-cols-2 gap-2.5 pt-1">
                <div
                  v-for="item in detail.aggregation.items"
                  :key="item.competency_id"
                  class="p-3 rounded-xl border bg-white flex flex-col justify-between gap-2 text-xs"
                  :class="item.status === 'MET' ? 'border-emerald-200' : item.status === 'BELOW_LEVEL' ? 'border-amber-200' : 'border-rose-200'"
                >
                  <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0 flex-1">
                      <span class="font-mono text-[10px] font-bold text-[#0067AC]">{{ item.code }}</span>
                      <p class="font-bold text-gray-900 truncate">{{ item.name }}</p>
                      <p class="text-[10px] text-gray-500 mt-0.5">
                        {{ $l('Target:', 'Standar:') }} Lv.{{ item.required_level }} • {{ $l('Actual:', 'Aktual:') }} {{ item.actual_level > 0 ? `Lv.${item.actual_level}` : $l('None', 'Belum') }}
                      </p>
                    </div>
                    <button
                      v-if="item.status !== 'MET'"
                      type="button"
                      @click="openAddModal(item.competency_id, item.required_level)"
                      class="px-2.5 py-1 rounded-lg bg-[#EBF4FC] text-[#0067AC] hover:bg-[#d5e9f8] text-[10px] font-bold shrink-0 cursor-pointer"
                    >
                      {{ $l('Update', 'Lengkapi') }}
                    </button>
                    <CheckCircle2 v-else class="w-4 h-4 text-emerald-500 shrink-0" />
                  </div>

                  <!-- Per-Competency Progress Bar -->
                  <div class="space-y-1">
                    <div class="flex items-center justify-between text-[10px] font-bold">
                      <span
                        v-if="item.status === 'MET'"
                        class="text-emerald-700"
                      >
                        100% CLEAR (Lv.{{ item.actual_level }}/{{ item.required_level }})
                      </span>
                      <span
                        v-else-if="(item.progress_weight || 0) > 0 && !item.is_cleared"
                        class="text-[#0067AC]"
                      >
                        {{ $l('Weight Progress:', 'Progres Bobot:') }} {{ item.progress_weight }}% / 100% (Lv.{{ item.target_level || item.required_level }})
                      </span>
                      <span
                        v-else-if="item.actual_level > 0"
                        class="text-amber-700"
                      >
                        Lv.{{ item.actual_level }} / Lv.{{ item.required_level }}
                      </span>
                      <span v-else class="text-gray-400">
                        {{ $l('Not Started', 'Belum Ditempuh') }}
                      </span>

                      <span
                        class="font-mono"
                        :class="item.status === 'MET' ? 'text-emerald-700' : (item.fulfillment_pct ?? 0) > 0 ? 'text-[#0067AC]' : 'text-gray-400'"
                      >
                        {{ item.fulfillment_pct ?? (item.status === 'MET' ? 100 : item.progress_weight || 0) }}%
                      </span>
                    </div>

                    <div class="w-full h-2 rounded-full bg-gray-100 overflow-hidden">
                      <div
                        class="h-full rounded-full transition-all duration-300"
                        :class="item.status === 'MET' ? 'bg-emerald-500' : (item.fulfillment_pct ?? 0) > 0 ? 'bg-[#0067AC]' : 'bg-gray-300'"
                        :style="{ width: Math.min(100, Number(item.fulfillment_pct ?? (item.status === 'MET' ? 100 : item.progress_weight || 0))) + '%' }"
                      ></div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- Actual Employee Competencies -->
          <div class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
              <div class="flex items-center gap-2">
                <Award class="w-4 h-4 text-[#0067AC]" />
                <h4 class="text-sm font-bold text-gray-900">{{ $l('Employee Actual Competencies', 'Kompetensi yang Dimiliki Karyawan') }}</h4>
              </div>
              <span class="text-xs font-mono font-bold text-gray-500">{{ detail.actual_competencies.length }}</span>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-left border-collapse text-xs">
                <thead class="bg-[#F8FAFC] text-[11px] font-bold text-gray-600 uppercase border-b border-gray-200">
                  <tr>
                    <th class="py-3 px-4">{{ $l('Competency', 'Kompetensi') }}</th>
                    <th class="py-3 px-4 w-44">{{ $l('Achieved Level & Progress', 'Level & Progres Bobot') }}</th>
                    <th class="py-3 px-4 w-44">{{ $l('Source / Program', 'Sumber / Program') }}</th>
                    <th class="py-3 px-4 w-24 text-center">{{ $l('Actions', 'Aksi') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-if="detail.actual_competencies.length === 0">
                    <td colspan="4" class="py-6 text-center text-gray-400">
                      {{ $l('No actual competencies recorded yet.', 'Belum ada kompetensi tercatat pada karyawan ini.') }}
                    </td>
                  </tr>
                  <tr v-for="ec in detail.actual_competencies" :key="ec.id" class="hover:bg-blue-50/15">
                    <td class="py-3 px-4">
                      <span class="font-mono text-[11px] font-bold text-[#0067AC]">{{ ec.competency?.code }}</span>
                      <p class="font-bold text-gray-900">{{ ec.competency?.name }}</p>
                      <p v-if="ec.notes" class="text-[11px] text-gray-500 mt-0.5">{{ ec.notes }}</p>
                    </td>
                    <td class="py-3 px-4">
                      <div class="space-y-1">
                        <div class="flex flex-wrap items-center gap-1.5">
                          <span
                            v-if="ec.current_level > 0"
                            class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold border"
                            :class="levelBadgeClass(ec.current_level)"
                          >
                            Level {{ ec.current_level }}
                          </span>
                          <span
                            v-if="ec.is_cleared !== false && (ec.progress_weight ?? 100) >= 100"
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-50 text-emerald-700 border border-emerald-200"
                          >
                            100% CLEAR
                          </span>
                          <span
                            v-else
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-amber-50 text-amber-800 border border-amber-200"
                          >
                            {{ ec.progress_weight ?? 0 }}% / 100% (Lv.{{ ec.target_level || 1 }})
                          </span>
                        </div>
                        <div v-if="(ec.progress_weight ?? 100) < 100" class="w-32 h-1.5 rounded-full bg-gray-100 overflow-hidden">
                          <div class="h-full bg-[#0067AC] rounded-full" :style="{ width: Math.min(100, Number(ec.progress_weight || 0)) + '%' }"></div>
                        </div>
                      </div>
                    </td>
                    <td class="py-3 px-4">
                      <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-slate-100 text-slate-700">{{ ec.source }}</span>
                      <p v-if="ec.training_program" class="text-[11px] text-gray-600 mt-1 truncate max-w-[180px]" :title="ec.training_program.title">
                        {{ ec.training_program.title }}
                      </p>
                    </td>
                    <td class="py-3 px-4 text-center">
                      <button
                        type="button"
                        @click="handleDeleteItem(ec.id)"
                        class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg cursor-pointer"
                        :title="$l('Remove', 'Hapus')"
                      >
                        <Trash2 class="w-4 h-4" />
                      </button>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Training History (Class Enrollments) -->
          <div class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
              <div class="flex items-center gap-2">
                <GraduationCap class="w-4 h-4 text-[#0067AC]" />
                <h4 class="text-sm font-bold text-gray-900">{{ $l('Training Participation & Graduation History', 'Riwayat Pelatihan Karyawan') }}</h4>
              </div>
              <span class="text-xs font-mono font-bold text-gray-500">{{ detail.training_history.length }} {{ $l('Classes', 'Kelas') }}</span>
            </div>

            <div class="overflow-x-auto">
              <table class="w-full text-left border-collapse text-xs">
                <thead class="bg-[#F8FAFC] text-[11px] font-bold text-gray-600 uppercase border-b border-gray-200">
                  <tr>
                    <th class="py-3 px-4">{{ $l('Program & Class Batch', 'Program & Kelas') }}</th>
                    <th class="py-3 px-4">{{ $l('Program Competencies', 'Kompetensi Program') }}</th>
                    <th class="py-3 px-4 text-center w-28">{{ $l('Final Score', 'Nilai Akhir') }}</th>
                    <th class="py-3 px-4 text-center w-28">{{ $l('Status', 'Status') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-if="detail.training_history.length === 0">
                    <td colspan="4" class="py-6 text-center text-gray-400">
                      {{ $l('No training history found for this employee.', 'Belum ada riwayat keikutsertaan kelas pelatihan.') }}
                    </td>
                  </tr>
                  <tr v-for="th in detail.training_history" :key="th.id" class="hover:bg-blue-50/15">
                    <td class="py-3 px-4">
                      <p class="font-bold text-gray-900">{{ th.program_title || th.batch_name }}</p>
                      <p class="text-[11px] text-[#0067AC] font-mono">{{ th.class_code }} • {{ th.start_date || '-' }}</p>
                    </td>
                    <td class="py-3 px-4">
                      <div v-if="th.program_competencies && th.program_competencies.length > 0" class="flex flex-wrap gap-1">
                        <span
                          v-for="(pc, idx) in th.program_competencies"
                          :key="idx"
                          class="px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200 text-[10px] font-bold"
                        >
                          {{ pc.code || pc.name }} (Lv.{{ pc.level }} • +{{ pc.weight ?? 100 }}%)
                        </span>
                      </div>
                      <span v-else class="text-[11px] text-gray-400 italic">-</span>
                    </td>
                    <td class="py-3 px-4 text-center font-mono font-bold text-gray-800">
                      {{ th.final_score !== null ? th.final_score : '-' }}
                    </td>
                    <td class="py-3 px-4 text-center">
                      <span
                        class="inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-bold border"
                        :class="th.completion_status === 'PASSED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : th.completion_status === 'FAILED' ? 'bg-rose-50 text-rose-700 border-rose-200' : 'bg-gray-100 text-gray-600 border-gray-200'"
                      >
                        {{ th.completion_status }}
                      </span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Competency Achievement / Upgrade Timeline -->
          <div class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
              <div class="flex items-center gap-2">
                <History class="w-4 h-4 text-[#0067AC]" />
                <h4 class="text-sm font-bold text-gray-900">{{ $l('Competency Progression History', 'Histori Pembaruan Kompetensi') }}</h4>
              </div>
              <span class="text-xs font-mono font-bold text-gray-500">{{ detail.competency_histories.length }}</span>
            </div>

            <div class="p-5 space-y-2.5">
              <p v-if="detail.competency_histories.length === 0" class="text-xs text-center text-gray-400 py-4">
                {{ $l('No competency change history recorded yet.', 'Belum ada histori perubahan kompetensi.') }}
              </p>
              <div
                v-for="h in detail.competency_histories"
                :key="h.id"
                class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2 text-xs"
              >
                <div class="space-y-0.5">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="font-mono font-bold text-[#0067AC]">{{ h.competency_code }}</span>
                    <span class="font-bold text-gray-900">{{ h.competency_name }}</span>
                    <span class="px-2 py-0.5 rounded-full bg-white border border-gray-200 text-[10px] font-bold text-gray-600">{{ h.source }}</span>
                  </div>
                  <p class="text-[11px] text-gray-600">{{ h.notes }}</p>
                </div>

                <div class="text-right shrink-0 space-y-0.5">
                  <div class="inline-flex items-center gap-1.5 font-mono font-bold text-[11px]">
                    <span v-if="Number(h.weight_gained || 0) > 0" class="px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200">
                      +{{ h.weight_gained }}% &rarr; {{ h.total_weight_after ?? 100 }}%
                    </span>
                    <span class="text-gray-500">{{ h.previous_level ? `Lv.${h.previous_level}` : $l('None', 'Baru') }}</span>
                    <ArrowRight class="w-3 h-3 text-[#0067AC]" />
                    <span
                      v-if="(h.total_weight_after ?? 100) >= 100 && h.new_level > 0"
                      class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200"
                    >
                      Lv.{{ h.new_level }} CLEAR
                    </span>
                    <span v-else class="px-2 py-0.5 rounded-full bg-amber-50 text-amber-800 border border-amber-200">
                      {{ $l('Target', 'Target') }} Lv.{{ h.target_level || 1 }} ({{ h.total_weight_after ?? 0 }}%)
                    </span>
                  </div>
                  <p class="text-[10px] text-gray-400">{{ formatDateTime(h.recorded_at) }} • {{ h.recorded_by_name }}</p>
                </div>
              </div>
            </div>
          </div>
        </template>
      </div>
    </div>

    <!-- Add/Update Employee Competency Modal -->
    <div v-if="showModal" class="fixed inset-0 z-50 bg-slate-900/45 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl max-w-lg w-full shadow-2xl border border-gray-100 overflow-hidden">
        <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between bg-[#F8FAFC]">
          <h3 class="text-sm font-bold text-gray-900">
            {{ $l('Add / Update Employee Competency', 'Tambah / Ubah Kompetensi Karyawan') }}
          </h3>
          <button @click="showModal = false" class="text-gray-400 hover:text-gray-700 cursor-pointer"><X class="w-4 h-4" /></button>
        </div>

        <div class="p-6 space-y-4 text-xs">
          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Competency', 'Kompetensi') }} *</label>
            <AppSearchableSelect
              v-model="form.competency_id"
              :options="competencyPickerOptions"
              :placeholder="$l('-- Select Competency --', '-- Pilih Kompetensi --')"
              :search-placeholder="$l('Search competency...', 'Cari kompetensi...')"
              input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-2"
            />
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Achieved Level', 'Level Aktual') }} *</label>
              <select
                v-model.number="form.current_level"
                class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
              >
                <option v-for="lvl in levelOptions" :key="lvl.value" :value="lvl.value">{{ lvl.label }}</option>
              </select>
            </div>

            <div>
              <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Source', 'Sumber Perolehan') }}</label>
              <select
                v-model="form.source"
                class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
              >
                <option v-for="s in sourceOptions" :key="s.value" :value="s.value">{{ s.label }}</option>
              </select>
            </div>

            <div class="sm:col-span-2">
              <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Progress Weight (%) — 100% = Clear', 'Bobot Progres (%) — 100% = Clear') }}</label>
              <input
                v-model.number="form.progress_weight"
                type="number"
                min="1"
                max="100"
                class="w-full px-3.5 py-2 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
              />
            </div>
          </div>

          <div>
            <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Notes / Verification Reference', 'Catatan / Referensi Asesmen') }}</label>
            <textarea
              v-model="form.notes"
              rows="2"
              class="w-full px-3.5 py-2 rounded-xl border border-gray-300 text-gray-800 focus:border-[#0067AC] focus:outline-none"
              :placeholder="$l('e.g. Assessment committee evaluation 2026', 'mis. Hasil asesmen tahunan / sertifikat resmi')"
            ></textarea>
          </div>
        </div>

        <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-2">
          <button
            type="button"
            @click="showModal = false"
            class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="savingComp"
            @click="handleSaveCompetency"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs disabled:opacity-50 cursor-pointer"
          >
            <Save class="w-3.5 h-3.5" />
            <span>{{ savingComp ? $l('Saving...', 'Menyimpan...') : $l('Save', 'Simpan') }}</span>
          </button>
        </div>
      </div>
    </div>
  </div>
</template>
