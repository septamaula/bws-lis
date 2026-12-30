<script setup>
import { ref, computed, onMounted, watch, defineAsyncComponent } from 'vue'
import {
  BookOpen,
  Plus,
  Layers,
  GraduationCap,
  MapPin,
  CheckCircle2,
  Wallet,
  Clock,
  ChevronRight,
  Eye,
  Edit3,
  Trash2,
  RotateCcw,
  Search,
  Calendar,
  AlertTriangle,
  X,
  FileText
} from 'lucide-vue-next'
import { useI18n } from '@/i18n'
import apiClient from '@/api/client'
const AuditTrailPanel = defineAsyncComponent(() => import('@/components/AuditTrailPanel.vue'))
const ProgramCreatePage = defineAsyncComponent(() => import('./programs/ProgramCreatePage.vue'))
const ProgramDetailPage = defineAsyncComponent(() => import('./programs/ProgramDetailPage.vue'))

const { l, t, formatLocaleDate } = useI18n()

const props = defineProps({
  trainingPrograms: {
    type: Array,
    default: () => []
  },
  viewMode: {
    type: String,
    default: 'list'
  },
  selectedProgramId: {
    type: [Number, String],
    default: undefined
  }
})

const emit = defineEmits(['open-class-create', 'open-class-detail', 'update:viewMode', 'update:selectedProgramId'])

// Sub-View Modes: 'list' | 'create' | 'detail' | 'edit'
const internalViewMode = ref('list')
const programViewMode = computed({
  get: () => props.viewMode !== undefined && props.viewMode !== null ? props.viewMode : internalViewMode.value,
  set: (val) => {
    internalViewMode.value = val
    emit('update:viewMode', val)
  }
})
const internalProgramId = ref(null)
const activeProgramId = computed({
  get: () => props.selectedProgramId !== undefined ? props.selectedProgramId : internalProgramId.value,
  set: (val) => {
    internalProgramId.value = val
    emit('update:selectedProgramId', val)
  }
})
const postCreateSuccessMessage = ref('')

watch(
  () => props.viewMode,
  (newMode) => {
    if (newMode === 'create') {
      activeProgramId.value = null
      postCreateSuccessMessage.value = ''
    }
  }
)

const loading = ref(false)
const programs = ref([])
const stats = ref({
  total_programs: 0,
  total_budget: 0,
  total_realization: 0,
  total_participants: 0,
  mandatory_count: 0,
  approved_count: 0
})

// Filters matching Excel wireframe (Year 20XX, Process, Search)
const selectedYear = ref('ALL')
const selectedProcess = ref('ALL')
const searchQuery = ref('')

const flashSuccess = ref('')
const flashError = ref('')
const deleteModalOpen = ref(false)
const targetDeleteProgram = ref(null)
const deleteModalError = ref('')
const deleting = ref(false)

const deleteBlockingReasons = computed(() => {
  const p = targetDeleteProgram.value
  if (!p) return []
  const reasons = []
  if (Number(p.classes_count || 0) > 0) {
    reasons.push(l(`${p.classes_count} Class Batch(es)`, `${p.classes_count} Kelas / Batch`))
  }
  if (Number(p.employee_budgets_count || 0) > 0) {
    reasons.push(l(`${p.employee_budgets_count} Employee Budget Allocation(s)`, `${p.employee_budgets_count} Alokasi Budget Karyawan`))
  }
  if (Number(p.financial_transactions_count || 0) > 0) {
    reasons.push(l(`${p.financial_transactions_count} Financial Transaction(s)`, `${p.financial_transactions_count} Transaksi Keuangan`))
  }
  if (Number(p.competency_histories_count || 0) > 0) {
    reasons.push(l(`${p.competency_histories_count} Employee Competency Record(s)`, `${p.competency_histories_count} Riwayat Kompetensi Karyawan`))
  }
  return reasons
})

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

function formatDateDisplay(d) {
  if (!d) return '-'
  return formatLocaleDate(d, {
    day: '2-digit',
    month: 'short',
    year: '2-digit'
  }).replace(/[\s,]+/g, '-')
}

async function fetchPrograms() {
  loading.value = true
  try {
    const params = {}
    if (selectedYear.value !== 'ALL') params.year = selectedYear.value
    if (selectedProcess.value !== 'ALL') params.process = selectedProcess.value
    if (searchQuery.value) params.search = searchQuery.value

    const { data } = await apiClient.get('/programs', { params })
    programs.value = data.programs || []
    stats.value = data.stats || stats.value
  } catch (err) {
    console.error('Failed to fetch programs:', err)
  } finally {
    loading.value = false
  }
}

const listLoaded = ref(false)

async function ensureProgramsLoaded() {
  if (listLoaded.value) return
  listLoaded.value = true
  await fetchPrograms()
}

watch(programViewMode, (mode) => {
  if (mode === 'list') {
    ensureProgramsLoaded()
  }
})

onMounted(() => {
  if (programViewMode.value === 'list') {
    ensureProgramsLoaded()
  }
})

const availableYears = computed(() => {
  const years = new Set([2026, 2024, 2023, 2022, 2021, 2020])
  programs.value.forEach(p => {
    if (p.year) years.add(p.year)
  })
  return Array.from(years).sort((a, b) => b - a)
})

const yearOptions = computed(() => [
  { value: 'ALL', label: l('All Years', 'Semua Tahun') },
  ...availableYears.value.map(yr => ({ value: yr, label: l(`Year ${yr}`, `Tahun ${yr}`) }))
])

const processOptions = computed(() => [
  { value: 'ALL', label: l('All Statuses', 'Semua Status') },
  { value: 'APPROVED', label: l('Final Approved', 'Disetujui Final') },
  { value: 'SUBMITTED', label: l('Pending Review', 'Menunggu Peninjauan') },
  { value: 'DRAFT', label: l('Draft', 'Draf') }
])

const programColumns = computed(() => [
  { key: 'program_code', label: l('Program ID', 'Kode Program'), sortable: true, align: 'center', width: '120px' },
  { key: 'title', label: l('Training Program & Category', 'Program Pelatihan & Kategori'), sortable: true },
  { key: 'start_date', label: l('Schedule', 'Jadwal Diklat'), sortable: true, width: '160px', align: 'center' },
  { key: 'location', label: l('Location / Room', 'Lokasi / Ruang'), sortable: true, width: '140px' },
  { key: 'facilitator', label: l('Facilitator', 'Fasilitator'), sortable: true, width: '150px' },
  {
    key: 'total_budget',
    label: l('Budget Ceiling', 'Pagu Anggaran'),
    sortable: true,
    align: 'right',
    width: '130px',
    format: val => (val > 0 ? formatRupiah(val) : '-')
  },
  {
    key: 'realization_amount',
    label: l('Realization', 'Realisasi'),
    sortable: true,
    align: 'right',
    width: '130px',
    format: val => (val > 0 ? formatRupiah(val) : '-')
  }
])

function openCreate() {
  postCreateSuccessMessage.value = ''
  activeProgramId.value = null
  programViewMode.value = 'create'
}

function openDetail(id) {
  postCreateSuccessMessage.value = ''
  activeProgramId.value = id
  programViewMode.value = 'detail'
}

function openEdit(id) {
  postCreateSuccessMessage.value = ''
  activeProgramId.value = id
  programViewMode.value = 'edit'
}

function handleProgramCreated(payload) {
  const newId = typeof payload === 'object' ? payload?.program?.id || payload?.id : null
  const msg =
    (typeof payload === 'object' ? payload?.message : payload) ||
    l('Work program has been saved.', 'Program kerja berhasil disimpan.')

  if (newId) {
    postCreateSuccessMessage.value = msg
    activeProgramId.value = Number(newId)
    programViewMode.value = 'edit'
  } else {
    flashSuccess.value = msg
    programViewMode.value = 'list'
    setTimeout(() => {
      flashSuccess.value = ''
    }, 5000)
  }
  fetchPrograms()
}

function confirmDelete(program) {
  targetDeleteProgram.value = program
  deleteModalError.value = ''
  deleteModalOpen.value = true
}

async function executeDelete() {
  if (!targetDeleteProgram.value || deleteBlockingReasons.value.length > 0) return
  deleting.value = true
  deleteModalError.value = ''
  try {
    await apiClient.delete(`/programs/${targetDeleteProgram.value.id}`)
    flashSuccess.value = l(
      `Program ${targetDeleteProgram.value.program_code} has been deleted.`,
      `Program ${targetDeleteProgram.value.program_code} berhasil dihapus.`
    )
    deleteModalOpen.value = false
    targetDeleteProgram.value = null
    await fetchPrograms()
    setTimeout(() => {
      flashSuccess.value = ''
    }, 5000)
  } catch (err) {
    const msg = err.response?.data?.message || l('Failed to delete work program.', 'Gagal menghapus program kerja.')
    deleteModalError.value = msg
    flashError.value = msg
    setTimeout(() => {
      flashError.value = ''
    }, 5000)
  } finally {
    deleting.value = false
  }
}

defineExpose({
  openCreate,
  openDetail,
  openEdit,
  fetchPrograms
})
</script>

<template>
  <div>
    <!-- Sub-View: Create or Edit Page -->
    <ProgramCreatePage
      v-if="programViewMode === 'create' || programViewMode === 'edit'"
      :key="programViewMode === 'edit' ? `edit-${activeProgramId || 'new'}` : 'create'"
      :edit-program-id="programViewMode === 'edit' ? activeProgramId : null"
      :initial-success-message="programViewMode === 'edit' ? postCreateSuccessMessage : ''"
      @back="postCreateSuccessMessage = ''; activeProgramId = null; programViewMode = 'list'"
      @created="handleProgramCreated"
      @open-class-detail="(id) => emit('open-class-detail', id)"
    />

    <!-- Sub-View: Detail Page -->
    <ProgramDetailPage
      v-else-if="programViewMode === 'detail' && activeProgramId"
      :program-id="activeProgramId"
      @back="activeProgramId = null; programViewMode = 'list'"
      @edit="openEdit"
      @open-class-create="(id) => emit('open-class-create', id)"
      @open-class-detail="(id) => emit('open-class-detail', id)"
    />

    <!-- Sub-View: Main Program List Table (Matching Excel Wireframe) -->
    <div v-else class="flex flex-col gap-6">

      <!-- Success / Error Banners -->
      <div
        v-if="flashSuccess"
        class="p-4 rounded-xl text-xs font-semibold bg-emerald-50 text-emerald-800 border border-emerald-200 flex items-center justify-between shadow-xs animate-fadeIn"
      >
        <div class="flex items-center gap-2">
          <CheckCircle2 class="w-4 h-4 text-emerald-600" />
          <span>{{ flashSuccess }}</span>
        </div>
        <button @click="flashSuccess = ''" class="hover:opacity-75">
          <X class="w-4 h-4" />
        </button>
      </div>

      <div
        v-if="flashError"
        class="p-4 rounded-xl text-xs font-semibold bg-rose-50 text-rose-800 border border-rose-200 flex items-center justify-between shadow-xs animate-fadeIn"
      >
        <div class="flex items-center gap-2">
          <AlertTriangle class="w-4 h-4 text-rose-600" />
          <span>{{ flashError }}</span>
        </div>
        <button @click="flashError = ''" class="hover:opacity-75">
          <X class="w-4 h-4" />
        </button>
      </div>

      <!-- Standard BWS LIS DataTable for Training Programs -->
      <DataTable
        :data="programs"
        :columns="programColumns"
        date-key="start_date"
        export-filename="program_kerja_diklat_bws_2026"
        :default-per-page="10"
      >
        <!-- Custom Filters: Year & Process -->
        <template #filters>
          <!-- 1. Year Filter (20XX) -->
          <div class="w-36">
            <AppSearchableSelect
              v-model="selectedYear"
              :options="yearOptions"
              :placeholder="$l('All Years', 'Semua Tahun')"
              :search-placeholder="$l('Search year...', 'Cari tahun...')"
              input-class="bg-white rounded-full py-1.5 px-3 border-gray-200 text-xs shadow-2xs"
              @change="fetchPrograms"
            />
          </div>

          <!-- 2. Process / Status Filter -->
          <div class="w-44">
            <AppSearchableSelect
              v-model="selectedProcess"
              :options="processOptions"
              :placeholder="$l('All Statuses', 'Semua Status')"
              :search-placeholder="$l('Search status...', 'Cari status...')"
              input-class="bg-white rounded-full py-1.5 px-3 border-gray-200 text-xs shadow-2xs"
              @change="fetchPrograms"
            />
          </div>
        </template>

        <!-- Custom Cell: Program ID -->
        <template #cell-program_code="{ row }">
          <span class="font-bold font-mono text-[#0067AC]">{{ row.program_code }}</span>
        </template>

        <!-- Custom Cell: Title & Category -->
        <template #cell-title="{ row }">
          <div class="flex flex-col cursor-pointer max-w-[260px]" @click="openDetail(row.id)">
            <span class="font-bold text-gray-900 hover:text-[#0067AC] transition leading-tight truncate">
              {{ row.title }}
            </span>
            <span class="text-[10px] text-gray-400 mt-0.5 truncate flex items-center gap-1.5">
              <span
                class="px-1.5 py-0.2 rounded font-bold border shrink-0"
                :class="row.execution_type === 'OPEN_FOR_ALL' ? 'bg-indigo-50 text-indigo-700 border-indigo-200' : 'bg-blue-50 text-[#0067AC] border-blue-200'"
              >
                {{ row.execution_type === 'OPEN_FOR_ALL' ? 'Open for All' : 'Batch' }}
              </span>
              <span class="truncate">{{ row.bi_category || row.category }} • {{ row.program_type || 'In-House' }}</span>
            </span>
          </div>
        </template>

        <!-- Custom Cell: Schedule -->
        <template #cell-start_date="{ row }">
          <div class="flex flex-col items-center">
            <span class="font-mono text-gray-800 font-semibold text-xs">{{ formatDateDisplay(row.start_date) }}</span>
            <span class="text-[10px] text-gray-400 font-mono">{{ $l('to', 's/d') }} {{ formatDateDisplay(row.end_date) }}</span>
          </div>
        </template>

        <!-- Custom Cell: Location -->
        <template #cell-location="{ row }">
          <span class="inline-flex items-center gap-1 font-medium text-gray-700">
            <MapPin class="w-3.5 h-3.5 text-[#0067AC] shrink-0" />
            <span class="truncate max-w-[130px]">{{ row.location || 'BWS LC' }}</span>
          </span>
        </template>

        <!-- Custom Cell: Facilitator -->
        <template #cell-facilitator="{ row }">
          <span class="text-gray-700 font-medium block truncate max-w-[180px]">{{ row.facilitator || '-' }}</span>
        </template>

        <!-- Custom Cell: Budget -->
        <template #cell-total_budget="{ row }">
          <span class="font-mono font-bold text-gray-900">{{ row.total_budget > 0 ? formatRupiah(row.total_budget) : '-' }}</span>
        </template>

        <!-- Custom Cell: Realization -->
        <template #cell-realization_amount="{ row }">
          <span class="font-mono font-bold text-emerald-700">{{ row.realization_amount > 0 ? formatRupiah(row.realization_amount) : '-' }}</span>
        </template>

        <!-- Action Column -->
        <template #action="{ row }">
          <div class="inline-flex items-center gap-1 justify-center bg-gray-50 p-1 rounded-xl border border-gray-200">
            <!-- View -->
            <button
              @click="openDetail(row.id)"
              class="px-2.5 py-1 rounded-lg text-xs font-bold text-[#0067AC] hover:bg-[#0067AC] hover:text-white transition flex items-center gap-1 cursor-pointer"
              :title="$l('View Program', 'Lihat Program')"
            >
              <Eye class="w-3.5 h-3.5" />
              <span>{{ $t('common.detail') }}</span>
            </button>
            <span class="text-gray-300">|</span>
            <!-- Edit -->
            <button
              @click="openEdit(row.id)"
              class="px-2.5 py-1 rounded-lg text-xs font-bold text-amber-700 hover:bg-amber-600 hover:text-white transition flex items-center gap-1 cursor-pointer"
              :title="$l('Edit Program', 'Ubah Program')"
            >
              <Edit3 class="w-3.5 h-3.5" />
              <span>{{ $t('common.edit') }}</span>
            </button>
            <span class="text-gray-300">|</span>
            <!-- Delete -->
            <button
              @click="confirmDelete(row)"
              class="px-2.5 py-1 rounded-lg text-xs font-bold text-rose-600 hover:bg-rose-600 hover:text-white transition flex items-center gap-1 cursor-pointer"
              :title="$l('Delete Program', 'Hapus Program')"
            >
              <Trash2 class="w-3.5 h-3.5" />
              <span>{{ $t('common.delete') }}</span>
            </button>
          </div>
        </template>
      </DataTable>

      <AuditTrailPanel entity-types="TrainingProgram" />

    </div>

    <!-- Delete Program Modal -->
    <div
      v-if="deleteModalOpen"
      class="fixed inset-0 z-50 bg-black/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl max-w-md w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 animate-scaleUp">
        <div class="flex items-center gap-3">
          <div class="w-12 h-12 rounded-2xl bg-rose-50 text-rose-600 flex items-center justify-center font-bold shrink-0">
            <Trash2 class="w-6 h-6" />
          </div>
          <div>
            <h3 class="text-base font-extrabold text-gray-900">{{ $l('Delete Training Program', 'Hapus Program Pelatihan') }}</h3>
            <p class="text-xs text-gray-500">{{ $l('Program Deletion Confirmation', 'Konfirmasi Penghapusan Program') }}</p>
          </div>
        </div>

        <div
          v-if="deleteBlockingReasons.length > 0 || deleteModalError"
          class="bg-rose-50 p-4 rounded-2xl border border-rose-200 text-xs text-rose-800 leading-relaxed space-y-2"
        >
          <p class="font-extrabold flex items-center gap-1.5 text-rose-900">
            <AlertTriangle class="w-4 h-4 text-rose-600 shrink-0" />
            <span>{{ $l('Program Cannot Be Deleted', 'Program Tidak Dapat Dihapus') }}</span>
          </p>
          <p v-if="deleteModalError">{{ deleteModalError }}</p>
          <template v-else>
            <p>
              {{ $l(
                `Program ${targetDeleteProgram?.program_code} still has active class batches or dependent records:`,
                `Program ${targetDeleteProgram?.program_code} masih memiliki kelas atau data turunan aktif:`
              ) }}
            </p>
            <ul class="list-disc pl-5 font-bold space-y-0.5 text-rose-900">
              <li v-for="reason in deleteBlockingReasons" :key="reason">{{ reason }}</li>
            </ul>
            <p class="text-[11px] text-rose-700 pt-1">
              {{ $l(
                'Please delete the related classes and dependent records first before deleting this program.',
                'Silakan hapus kelas dan data turunan terkait terlebih dahulu sebelum menghapus program ini.'
              ) }}
            </p>
          </template>
        </div>

        <div v-else class="bg-rose-50/70 p-3.5 rounded-2xl border border-rose-100 text-xs text-rose-800 leading-relaxed">
          <template v-if="$locale === 'en'">
            Are you sure you want to delete program <strong>{{ targetDeleteProgram?.program_code }} - {{ targetDeleteProgram?.title }}</strong>?
            <br><br>
            <span class="font-bold">Warning:</span> All budget breakdown items (RAB) for this program will also be deleted.
          </template>
          <template v-else>
            Apakah Anda yakin ingin menghapus program <strong>{{ targetDeleteProgram?.program_code }} - {{ targetDeleteProgram?.title }}</strong>?
            <br><br>
            <span class="font-bold">Peringatan:</span> Seluruh data rincian anggaran (RAB) program ini akan ikut terhapus.
          </template>
        </div>

        <div class="flex items-center justify-end gap-2.5 pt-2">
          <button
            @click="deleteModalOpen = false; targetDeleteProgram = null; deleteModalError = ''"
            class="px-4 py-2 rounded-xl text-xs font-bold text-gray-600 hover:bg-gray-100 transition cursor-pointer"
          >
            {{ deleteBlockingReasons.length > 0 ? $l('Close', 'Tutup') : $t('common.cancel') }}
          </button>
          <button
            @click="executeDelete"
            :disabled="deleting || deleteBlockingReasons.length > 0"
            class="px-4 py-2 rounded-xl text-xs font-bold bg-rose-600 hover:bg-rose-700 text-white shadow-sm transition flex items-center gap-1.5 cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed"
          >
            <Trash2 class="w-3.5 h-3.5" />
            <span>{{ deleting ? $l('Deleting...', 'Menghapus...') : $l('Yes, Delete Now', 'Ya, Hapus Sekarang') }}</span>
          </button>
        </div>
      </div>
    </div>

  </div>
</template>
