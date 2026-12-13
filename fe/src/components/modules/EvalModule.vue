<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  ArrowLeft,
  TrendingUp,
  Users,
  Award,
  CheckCircle2,
  HelpCircle,
  FileCheck,
  Star,
  BookOpen,
  Calendar,
  Filter,
  RotateCcw,
  Edit2,
  Eye,
  Check,
  Download,
  Plus,
  X,
  Save,
  Search,
  AlertCircle
} from 'lucide-vue-next'
import DataTable from '@/components/DataTable.vue'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, t } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  enrollments: {
    type: Array,
    default: () => []
  }
})

const loading = ref(false)
const evaluationRecords = ref([])
const classL1Summaries = ref([])
const programs = ref([])
const classes = ref([])
const stats = ref({
  avg_pre_test: 0,
  avg_post_test: 0,
  competency_gain_pct: 0,
  pass_rate_pct: 0,
  avg_material_rating: null,
  avg_instructor_rating: null,
  avg_committee_rating: null,
  avg_overall_rating: null,
  total_evaluated: 0
})

// Filters
const filterProgramId = ref('')
const filterClassId = ref('')
const filterStatus = ref('')
const flashSuccess = ref('')

// Add / Edit Evaluation Modal State
const showEvalModal = ref(false)
const modalClassId = ref('')
const modalLoading = ref(false)
const modalSaving = ref(false)
const modalError = ref('')
const modalClassInfo = ref(null)
const modalParticipants = ref([])
const modalSearchParticipant = ref('')
const scoreRecords = ref({})
const classL1Form = ref({
  instructor_rating: '',
  material_rating: '',
  committee_rating: '',
  feedback_notes: ''
})

// Detail Breakdown Modal (List Evl 1-4)
const showDetailModal = ref(false)
const detailRow = ref(null)

function openEvalDetail(row) {
  detailRow.value = row
  showDetailModal.value = true
}

async function fetchEvaluations() {
  loading.value = true
  try {
    const params = {}
    if (filterProgramId.value) params.program_id = filterProgramId.value
    if (filterClassId.value) params.class_id = filterClassId.value
    if (filterStatus.value) params.completion_status = filterStatus.value

    const { data } = await apiClient.get('/evaluations/overview', { params })
    evaluationRecords.value = data.evaluation_records || []
    classL1Summaries.value = data.class_l1_summaries || []
    stats.value = data.stats || stats.value
    programs.value = data.programs || []
    classes.value = data.classes || []
  } catch (err) {
    console.error('Failed to fetch evaluations:', err)
  } finally {
    loading.value = false
  }
}

const filteredClasses = computed(() => {
  if (!filterProgramId.value) return classes.value
  return classes.value.filter(c => c.program_id === parseInt(filterProgramId.value))
})

const programFilterOptions = computed(() => [
  { value: '', label: l('-- All Training Programs --', '-- Seluruh Program Pelatihan --') },
  ...programs.value.map(p => ({
    value: p.id,
    label: `[${p.program_code}] ${p.title}`
  }))
])

const classFilterOptions = computed(() => [
  { value: '', label: l('-- All Class Batches --', '-- Seluruh Angkatan Kelas --') },
  ...filteredClasses.value.map(c => ({
    value: c.id,
    label: `[${c.class_code}] ${c.batch_name}`
  }))
])

const statusFilterOptions = computed(() => [
  { value: '', label: l('-- All Completion Statuses --', '-- Seluruh Status Kelulusan --') },
  { value: 'PASSED', label: l('Passed', 'Lulus') },
  { value: 'FAILED', label: l('Failed', 'Tidak Lulus') },
  { value: 'ONGOING', label: l('In Progress / Pending Exam', 'Dalam Proses / Belum Ujian') }
])

const evalColumns = computed(() => [
  { key: 'name', label: l('Participant & NIK', 'Peserta & NIK'), sortable: true },
  { key: 'program_title', label: l('Program & Class Batch', 'Program & Angkatan Kelas'), sortable: true },
  { key: 'department', label: l('Unit / Division', 'Unit / Divisi'), sortable: true, width: '150px' },
  {
    key: 'attendance_pct',
    label: l('Attendance', 'Presensi'),
    sortable: true,
    align: 'center',
    width: '90px',
    format: (val) => `${val ?? 0}%`
  },
  {
    key: 'pre_score',
    label: l('Pre-Test', 'Tes Awal'),
    sortable: true,
    align: 'center',
    width: '90px',
    format: (val) => val !== null && val !== undefined ? `${val} / 100` : '-'
  },
  {
    key: 'post_score',
    label: l('Post-Test', 'Tes Akhir'),
    sortable: true,
    align: 'center',
    width: '90px',
    format: (val) => val !== null && val !== undefined ? `${val} / 100` : '-'
  },
  {
    key: 'delta_pct',
    label: l('Gain (Δ%)', 'Peningkatan (Δ%)'),
    sortable: true,
    align: 'center',
    width: '95px'
  },
  { key: 'status', label: l('Completion Result', 'Hasil Kelulusan'), sortable: true, align: 'center', width: '125px' },
  { key: 'certificate_number', label: l('E-Certificate', 'E-Sertifikat'), sortable: true, width: '155px' },
  { key: 'actions', label: l('Action', 'Aksi'), sortable: false, align: 'center', width: '120px' }
])

const modalClassOptions = computed(() =>
  classes.value.map(c => {
    const prog = programs.value.find(p => p.id === c.program_id)
    return {
      value: c.id,
      label: `[${c.class_code}] ${c.batch_name}`,
      subLabel: prog ? `${prog.program_code} • ${prog.title}` : ''
    }
  })
)

const ratingSelectOptions = computed(() => [
  { value: '', label: '-' },
  { value: 4, label: l('4 ★ (Excellent)', '4 ★ (Sangat Baik)') },
  { value: 3, label: l('3 ★ (Good)', '3 ★ (Baik)') },
  { value: 2, label: l('2 ★ (Fair)', '2 ★ (Cukup)') },
  { value: 1, label: l('1 ★ (Poor)', '1 ★ (Kurang)') }
])

const filteredModalParticipants = computed(() => {
  if (!modalSearchParticipant.value.trim()) return modalParticipants.value
  const q = modalSearchParticipant.value.toLowerCase()
  return modalParticipants.value.filter(p =>
    p.name?.toLowerCase().includes(q) ||
    p.nik?.toLowerCase().includes(q) ||
    p.department?.toLowerCase().includes(q)
  )
})

async function openAddEvalModal(preselectedClassId = '', searchParticipantNik = '') {
  showEvalModal.value = true
  modalError.value = ''
  modalSearchParticipant.value = searchParticipantNik || ''
  const targetId = preselectedClassId || filterClassId.value || (classes.value[0]?.id ?? '')
  modalClassId.value = targetId
  if (targetId) {
    await loadClassEvaluation(targetId)
  } else {
    modalClassInfo.value = null
    modalParticipants.value = []
    scoreRecords.value = {}
  }
}

async function loadClassEvaluation(classId) {
  if (!classId) {
    modalClassInfo.value = null
    modalParticipants.value = []
    scoreRecords.value = {}
    return
  }
  modalLoading.value = true
  modalError.value = ''
  try {
    const { data } = await apiClient.get(`/classes/${classId}/evaluation`)
    modalClassInfo.value = {
      class_id: data.class_id,
      class_code: data.class_code,
      batch_name: data.batch_name,
      program_title: data.program_title,
      passing_grade: data.passing_grade ?? 70
    }
    classL1Form.value = {
      instructor_rating: data.class_l1_evaluation?.instructor_rating ?? '',
      material_rating: data.class_l1_evaluation?.material_rating ?? '',
      committee_rating: data.class_l1_evaluation?.committee_rating ?? '',
      feedback_notes: data.class_l1_evaluation?.feedback_notes ?? ''
    }
    modalParticipants.value = data.participants || []
    const map = {}
    modalParticipants.value.forEach(p => {
      map[p.id] = {
        enrollment_id: p.id,
        pre_test_score: p.pre_test_score !== null && p.pre_test_score !== undefined ? p.pre_test_score : '',
        post_test_score: p.post_test_score !== null && p.post_test_score !== undefined ? p.post_test_score : '',
        task_score: p.task_score !== null && p.task_score !== undefined ? p.task_score : '',
        eval_notes: p.eval_notes ?? ''
      }
    })
    scoreRecords.value = map
  } catch (err) {
    modalError.value = err.response?.data?.message || l('Failed to load class evaluation participants.', 'Gagal memuat daftar peserta evaluasi kelas.')
  } finally {
    modalLoading.value = false
  }
}

async function saveEvaluationScores() {
  if (!modalClassId.value) return
  const ok = await confirmAction({
    title: l('Save Evaluation Scores?', 'Simpan Nilai Evaluasi?'),
    message: l('Are you sure you want to save these evaluation scores?', 'Apakah Anda yakin ingin menyimpan nilai evaluasi ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  modalSaving.value = true
  modalError.value = ''
  try {
    const hasClassL1 =
      classL1Form.value.instructor_rating !== '' ||
      classL1Form.value.material_rating !== '' ||
      classL1Form.value.committee_rating !== '' ||
      (classL1Form.value.feedback_notes || '').trim() !== ''

    if (hasClassL1) {
      await apiClient.post(`/classes/${modalClassId.value}/evaluation/class-l1`, {
        instructor_rating: classL1Form.value.instructor_rating !== '' ? Number(classL1Form.value.instructor_rating) : null,
        material_rating: classL1Form.value.material_rating !== '' ? Number(classL1Form.value.material_rating) : null,
        committee_rating: classL1Form.value.committee_rating !== '' ? Number(classL1Form.value.committee_rating) : null,
        feedback_notes: classL1Form.value.feedback_notes || null
      })
    }

    if (modalParticipants.value.length > 0) {
      const scoresPayload = Object.values(scoreRecords.value).map(r => ({
        enrollment_id: r.enrollment_id,
        pre_test_score: r.pre_test_score === '' || r.pre_test_score === null ? null : Number(r.pre_test_score),
        post_test_score: r.post_test_score === '' || r.post_test_score === null ? null : Number(r.post_test_score),
        task_score: r.task_score === '' || r.task_score === null ? null : Number(r.task_score),
        eval_notes: r.eval_notes || null
      }))
      await apiClient.post(`/classes/${modalClassId.value}/evaluation/scores`, {
        scores: scoresPayload
      })
    }

    flashSuccess.value = l('Class L1 evaluation and participant scores have been saved.', 'Evaluasi L1 kelas dan nilai peserta berhasil disimpan.')
    showEvalModal.value = false
    await fetchEvaluations()
  } catch (err) {
    modalError.value = err.response?.data?.message || l('Failed to save participant evaluation data.', 'Gagal menyimpan data evaluasi peserta.')
  } finally {
    modalSaving.value = false
  }
}

onMounted(() => {
  fetchEvaluations()
})
</script>

<template>
  <div v-if="!showEvalModal" class="flex flex-col gap-5">
    
    <!-- Top Summary Statistics Cards (Standard BWS Strip) -->
    <div class="grid grid-cols-2 md:grid-cols-5 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <HelpCircle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Pre-Test', 'Rata-rata Tes Awal') }}</p>
          <p class="text-xl font-extrabold text-gray-900 font-mono">{{ stats.avg_pre_test }} <span class="text-xs text-gray-400 font-normal">/ 100</span></p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle2 class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Post-Test', 'Rata-rata Tes Akhir') }}</p>
          <p class="text-xl font-extrabold text-emerald-700 font-mono">{{ stats.avg_post_test }} <span class="text-xs text-gray-400 font-normal">/ 100</span></p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <TrendingUp class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Competency Gain', 'Peningkatan Kompetensi') }}</p>
          <p class="text-xl font-extrabold text-[#0067AC] font-mono">+{{ stats.competency_gain_pct }}%</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-teal-50 text-teal-700 flex items-center justify-center font-bold">
          <Award class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Pass Rate', 'Tingkat Kelulusan') }}</p>
          <p class="text-xl font-extrabold text-teal-800 font-mono">{{ stats.pass_rate_pct }}%</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <Star class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Kirkpatrick L1 Rating', 'Penilaian Kirkpatrick L1') }}</p>
          <p class="text-xl font-extrabold text-purple-700 font-mono">
            {{ stats.avg_instructor_rating ?? '-' }}
            <span class="text-xs text-gray-400 font-normal">/ 4.0</span>
          </p>
          <p v-if="stats.avg_material_rating !== null || stats.avg_committee_rating !== null" class="text-[10px] text-gray-400 font-medium">
            M: {{ stats.avg_material_rating ?? '-' }} &bull; KP: {{ stats.avg_committee_rating ?? '-' }}
          </p>
        </div>
      </div>
    </div>

    <!-- Flash Success Banner -->
    <div
      v-if="flashSuccess"
      class="bg-emerald-50 border border-emerald-200 text-emerald-800 px-4 py-3 rounded-2xl flex items-center justify-between text-xs font-semibold"
    >
      <div class="flex items-center gap-2">
        <CheckCircle2 class="w-4 h-4 text-emerald-600 shrink-0" />
        <span>{{ flashSuccess }}</span>
      </div>
      <button @click="flashSuccess = ''" class="text-emerald-600 hover:text-emerald-800 cursor-pointer">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Header & Interactive Filter Bar -->
    <div class="bg-white p-5 rounded-3xl border border-gray-100 shadow-2xs space-y-4">
      <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
        <div>
          <div class="flex items-center gap-2">
            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC] uppercase tracking-wider">
              {{ $l('Learning Assessment & Growth Analytics', 'Evaluasi Pembelajaran & Analisis Kompetensi') }}
            </span>
            <span class="text-xs text-gray-400">• {{ $l('BWS LIS Competency Matrix', 'Matriks Kompetensi BWS LIS') }}</span>
          </div>
          <h2 class="text-lg font-extrabold text-[#002855] mt-1">
            {{ $l('Pre-Test, Post-Test & Delivery Evaluation Summary', 'Rekapitulasi Nilai Tes Awal, Tes Akhir & Evaluasi Penyelenggaraan') }}
          </h2>
          <p class="text-xs text-gray-500 mt-0.5">
            {{ $l('Monitoring banking training effectiveness under Kirkpatrick Level 1 (Reaction/Rating 1–4) & Level 2 (Learning Gain).', 'Pemantauan efektivitas pelatihan perbankan berdasarkan model evaluasi Kirkpatrick Tingkat 1 (Skala 1–4) & Tingkat 2 (Peningkatan Kompetensi).') }}
          </p>
        </div>

        <div class="flex items-center gap-2 shrink-0">
          <button
            @click="openAddEvalModal()"
            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold shadow-xs transition cursor-pointer"
          >
            <Plus class="w-3.5 h-3.5" />
            <span>{{ $l('Add Evaluation', 'Tambah Evaluasi') }}</span>
          </button>

          <button
            @click="fetchEvaluations"
            class="w-9 h-9 rounded-full bg-gray-50 hover:bg-gray-100 text-gray-600 flex items-center justify-center transition border border-gray-200 cursor-pointer"
            :title="$l('Refresh Data', 'Segarkan Data')"
          >
            <RotateCcw class="w-4 h-4" />
          </button>
        </div>
      </div>

      <!-- Filters -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-3 border-t border-gray-100 text-xs">
        <div>
          <label class="block text-[11px] font-bold text-gray-500 mb-1">{{ $l('Training Program Filter', 'Filter Program Pelatihan') }}</label>
          <AppSearchableSelect
            v-model="filterProgramId"
            :options="programFilterOptions"
            :placeholder="$l('-- All Training Programs --', '-- Seluruh Program Pelatihan --')"
            :search-placeholder="$l('Search program code or title...', 'Cari kode atau judul program...')"
            input-class="bg-[#f8fafc] border-gray-200 text-gray-700"
            @change="filterClassId = ''; fetchEvaluations()"
          />
        </div>

        <div>
          <label class="block text-[11px] font-bold text-gray-500 mb-1">{{ $l('Class Batch Filter', 'Filter Angkatan Kelas') }}</label>
          <AppSearchableSelect
            v-model="filterClassId"
            :options="classFilterOptions"
            :placeholder="$l('-- All Class Batches --', '-- Seluruh Angkatan Kelas --')"
            :search-placeholder="$l('Search class code or batch...', 'Cari kode kelas atau angkatan...')"
            input-class="bg-[#f8fafc] border-gray-200 text-gray-700"
            @change="fetchEvaluations"
          />
        </div>

        <div>
          <label class="block text-[11px] font-bold text-gray-500 mb-1">{{ $l('Completion Status', 'Status Kelulusan') }}</label>
          <AppSearchableSelect
            v-model="filterStatus"
            :options="statusFilterOptions"
            :placeholder="$l('-- All Completion Statuses --', '-- Seluruh Status Kelulusan --')"
            :search-placeholder="$l('Search completion status...', 'Cari status kelulusan...')"
            input-class="bg-[#f8fafc] border-gray-200 text-gray-700"
            @change="fetchEvaluations"
          />
        </div>
      </div>
    </div>

    <!-- Class-Level L1 Evaluation Summary (DB Evaluasi) -->
    <div v-if="classL1Summaries.length > 0" class="bg-white p-5 rounded-3xl border border-gray-100 shadow-2xs space-y-3">
      <div class="flex items-center justify-between">
        <div>
          <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-purple-50 text-purple-700 uppercase tracking-wider">
            DB Evaluasi • {{ $l('Class-Level L1', 'Evaluasi L1 Kelas') }}
          </span>
          <h3 class="text-sm font-extrabold text-[#002855] mt-1">
            {{ $l('Class Delivery Rating Summary (Trainer, Material, Committee — Scale 1–4)', 'Rekap Evaluasi Penyelenggaraan per Kelas (Pengajar, Materi, Panitia — Skala 1–4)') }}
          </h3>
        </div>
      </div>

      <div class="overflow-x-auto border border-gray-100 rounded-2xl">
        <table class="w-full text-left text-xs">
          <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
            <tr>
              <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Class Batch', 'Angkatan Kelas') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Trainer (1–4)', 'Pengajar (1–4)') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Material (1–4)', 'Materi (1–4)') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Committee (1–4)', 'Panitia (1–4)') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Overall', 'Rata-rata') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Responses', 'Responden') }}</th>
              <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Action', 'Aksi') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-for="c in classL1Summaries" :key="c.class_id" class="hover:bg-gray-50/50">
              <td class="py-2.5 px-3">
                <p class="font-bold text-gray-900">{{ c.program_title }}</p>
                <p class="font-mono text-[10px] text-[#0067AC]">{{ c.class_code }} • {{ c.batch_name }}</p>
              </td>
              <td class="py-2.5 px-3 text-center font-mono font-bold text-amber-600">{{ c.instructor_rating ?? '-' }}</td>
              <td class="py-2.5 px-3 text-center font-mono font-bold text-amber-600">{{ c.material_rating ?? '-' }}</td>
              <td class="py-2.5 px-3 text-center font-mono font-bold text-amber-600">{{ c.committee_rating ?? '-' }}</td>
              <td class="py-2.5 px-3 text-center font-mono font-extrabold text-purple-700">{{ c.overall_rating ?? '-' }}</td>
              <td class="py-2.5 px-3 text-center font-mono text-gray-500">{{ c.response_count }}</td>
              <td class="py-2.5 px-3 text-center">
                <button
                  type="button"
                  @click="openAddEvalModal(c.class_id)"
                  class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-purple-50 hover:bg-purple-600 text-purple-700 hover:text-white text-[11px] font-bold transition cursor-pointer"
                >
                  <Edit2 class="w-3 h-3" />
                  <span>{{ $l('Edit', 'Ubah') }}</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Data Table -->
    <DataTable
      :data="evaluationRecords"
      :columns="evalColumns"
      date-key="date"
      export-filename="bws_training_evaluations_summary"
      :default-per-page="10"
    >
      <!-- Custom Cell: Name & NIK -->
      <template #cell-name="{ row }">
        <div class="max-w-[200px]">
          <p class="font-bold text-xs text-gray-900 leading-tight truncate">{{ row.name }}</p>
          <p class="font-mono text-[10px] text-gray-400 mt-0.5 truncate">{{ row.nik }}<span v-if="row.participant_code"> • {{ row.participant_code }}</span></p>
        </div>
      </template>

      <!-- Custom Cell: Program & Batch -->
      <template #cell-program_title="{ row }">
        <div class="max-w-[250px]">
          <p class="font-bold text-xs text-[#002855] leading-tight truncate">{{ row.program_title }}</p>
          <div class="flex items-center gap-1.5 mt-0.5 min-w-0">
            <span class="font-mono text-[10px] text-[#0067AC] font-bold shrink-0">{{ row.class_code }}</span>
            <span class="text-gray-300 shrink-0">•</span>
            <span class="text-[10px] text-gray-500 font-semibold truncate">{{ row.batch_name }}</span>
          </div>
        </div>
      </template>

      <!-- Custom Cell: Presensi % -->
      <template #cell-attendance_pct="{ row }">
        <span
          class="font-mono text-xs font-bold"
          :class="row.attendance_pct >= 80 ? 'text-emerald-700' : 'text-rose-600'"
        >
          {{ row.attendance_pct }}%
        </span>
      </template>

      <!-- Custom Cell: Delta Gain % -->
      <template #cell-delta_pct="{ row }">
        <span
          v-if="row.post_score !== null && row.pre_score !== null && row.delta_pct !== null"
          class="font-mono text-xs font-black inline-flex items-center gap-0.5"
          :class="row.post_score >= row.pre_score ? 'text-emerald-700' : 'text-rose-600'"
        >
          {{ row.post_score >= row.pre_score ? '+' : '' }}{{ row.delta_pct }}%
        </span>
        <span v-else class="text-gray-300">-</span>
      </template>

      <!-- Custom Cell: Status Kelulusan -->
      <template #cell-status="{ row }">
        <span
          class="px-2.5 py-0.5 rounded-full text-[10px] font-extrabold whitespace-nowrap"
          :class="row.status === 'PASSED' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : row.status === 'FAILED' ? 'bg-rose-50 text-rose-700 border border-rose-200' : 'bg-gray-100 text-gray-600'"
        >
          {{ row.status === 'PASSED' ? $l('PASSED', 'LULUS') + ' (' + (row.grade || 'C') + ')' : row.status === 'FAILED' ? $l('FAILED', 'TIDAK LULUS') : $l('In Progress', 'Dalam Proses') }}
        </span>
      </template>

      <!-- Custom Cell: E-Sertifikat -->
      <template #cell-certificate_number="{ row }">
        <div v-if="row.certificate_number" class="flex items-center gap-1.5 text-[11px] font-mono text-emerald-700 font-bold">
          <FileCheck class="w-3.5 h-3.5 shrink-0" />
          <span class="truncate" :title="row.certificate_number">{{ row.certificate_number }}</span>
        </div>
        <span v-else class="text-[10px] text-gray-400 italic">{{ $l('Not issued yet', 'Belum terbit') }}</span>
      </template>

      <!-- Custom Cell: Aksi -->
      <template #cell-actions="{ row }">
        <div class="flex items-center justify-center gap-1">
          <button
            v-if="row.evaluation_detail"
            @click="openEvalDetail(row)"
            class="p-1.5 rounded-full bg-purple-50 hover:bg-purple-600 text-purple-700 hover:text-white transition cursor-pointer"
            :title="$l('View 1–4 Evaluation Breakdown', 'Lihat Rincian Evaluasi 1–4')"
          >
            <Eye class="w-3 h-3" />
          </button>
          <button
            @click="openAddEvalModal(row.class_id, row.nik !== '-' ? row.nik : row.name)"
            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-[#EBF4FC] hover:bg-[#0067AC] text-[#0067AC] hover:text-white text-[11px] font-bold transition cursor-pointer"
            :title="$l('Enter / Edit Evaluation Scores', 'Isi / Ubah Nilai Evaluasi')"
          >
            <Edit2 class="w-3 h-3" />
            <span>{{ $l('Score', 'Nilai') }}</span>
          </button>
        </div>
      </template>
    </DataTable>

    <!-- Modal: Structured List Evl Breakdown (1-4 Scale) -->
    <div
      v-if="showDetailModal && detailRow"
      class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4"
    >
      <div class="fixed inset-0 bg-slate-950/60 backdrop-blur-xs" @click="showDetailModal = false"></div>
      <div class="relative bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[85vh] overflow-y-auto">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div>
            <p class="text-[10px] font-bold uppercase tracking-wider text-[#0067AC]">
              {{ detailRow.evaluation_detail?.evaluation_code || 'LIST EVL' }}
            </p>
            <h3 class="text-sm font-extrabold text-[#002855]">
              {{ $l('Course Evaluation Breakdown (1–4 Scale)', 'Rincian Evaluasi Pelatihan (Skala 1–4)') }}
            </h3>
            <p class="text-xs text-gray-500">{{ detailRow.name }} ({{ detailRow.nik }}) &bull; {{ detailRow.program_title }}</p>
          </div>
          <button @click="showDetailModal = false" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center text-xs">
          <div class="p-3 rounded-2xl bg-blue-50/60 border border-blue-100">
            <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Material Avg', 'Rata-rata Materi') }}</p>
            <p class="text-lg font-extrabold text-[#0067AC] font-mono">{{ detailRow.evaluation_detail?.material_avg ?? '-' }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-amber-50/60 border border-amber-100">
            <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Instructor Avg', 'Rata-rata Pengajar') }}</p>
            <p class="text-lg font-extrabold text-amber-700 font-mono">{{ detailRow.evaluation_detail?.instructor_avg ?? '-' }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-emerald-50/60 border border-emerald-100">
            <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Committee Avg', 'Rata-rata Panitia') }}</p>
            <p class="text-lg font-extrabold text-emerald-700 font-mono">{{ detailRow.evaluation_detail?.committee_avg ?? '-' }}</p>
          </div>
          <div class="p-3 rounded-2xl bg-purple-50/60 border border-purple-100">
            <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Overall Avg', 'Rata-rata Total') }}</p>
            <p class="text-lg font-extrabold text-purple-700 font-mono">{{ detailRow.evaluation_detail?.overall_avg ?? '-' }}</p>
          </div>
        </div>

        <div class="space-y-3 text-xs">
          <div class="p-3 rounded-2xl bg-gray-50 border border-gray-100">
            <p class="font-bold text-gray-700 mb-1.5">{{ $l('Training Material Items (M1–M3)', 'Penilaian Materi (M1–M3)') }}</p>
            <div class="flex gap-2 font-mono">
              <span v-for="(score, idx) in detailRow.evaluation_detail?.material_scores || []" :key="idx" class="px-2.5 py-1 rounded-lg bg-white border border-gray-200 font-bold text-[#0067AC]">
                M{{ idx + 1 }}: {{ score }} / 4
              </span>
            </div>
          </div>

          <div class="p-3 rounded-2xl bg-gray-50 border border-gray-100 space-y-2">
            <p class="font-bold text-gray-700">{{ $l('Instructors (P1–P15)', 'Pengajar / Instruktur (P1–P15)') }}</p>
            <div v-for="(inst, i) in detailRow.evaluation_detail?.instructor_scores || []" :key="i" class="flex flex-wrap items-center justify-between gap-2 bg-white p-2.5 rounded-xl border border-gray-200">
              <div>
                <span class="font-mono text-[10px] font-bold text-[#0067AC] mr-1.5">{{ inst.slot }}</span>
                <span class="font-semibold text-gray-800">{{ inst.name }}</span>
              </div>
              <div class="flex items-center gap-1.5 font-mono text-[11px]">
                <span v-for="(sc, k) in inst.scores" :key="k" class="px-2 py-0.5 rounded bg-amber-50 text-amber-800">{{ sc }}</span>
                <span class="font-extrabold text-[#002855] ml-1">({{ inst.avg }})</span>
              </div>
            </div>
          </div>

          <div class="p-3 rounded-2xl bg-gray-50 border border-gray-100">
            <p class="font-bold text-gray-700 mb-1.5">{{ $l('Committee Support Items (KP1–KP3)', 'Penilaian Kepanitiaan (KP1–KP3)') }}</p>
            <div class="flex gap-2 font-mono">
              <span v-for="(score, idx) in detailRow.evaluation_detail?.committee_scores || []" :key="idx" class="px-2.5 py-1 rounded-lg bg-white border border-gray-200 font-bold text-emerald-700">
                KP{{ idx + 1 }}: {{ score }} / 4
              </span>
            </div>
          </div>

          <div v-if="detailRow.evaluation_detail?.feedback_notes" class="p-3 rounded-2xl bg-blue-50/40 border border-blue-100">
            <p class="font-bold text-gray-700 mb-1">{{ $l('Participant Feedback', 'Saran & Masukan Peserta') }}</p>
            <p class="text-gray-600">{{ detailRow.evaluation_detail.feedback_notes }}</p>
          </div>
        </div>
      </div>
    </div>

  </div>

  <!-- Full-Page Form: Input / Update Evaluation Scores -->
  <div v-else class="flex flex-col gap-5">
    <!-- Top Form Header -->
    <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-col sm:flex-row sm:items-center justify-between gap-4">
      <div class="flex items-start gap-3">
        <button
          type="button"
          @click="showEvalModal = false"
          class="mt-0.5 w-9 h-9 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-600 flex items-center justify-center transition cursor-pointer shrink-0"
          :title="$l('Back to Evaluation Summary', 'Kembali ke Rekap Evaluasi')"
        >
          <ArrowLeft class="w-4 h-4" />
        </button>
        <div>
          <div class="flex items-center gap-2">
            <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC] uppercase tracking-wider">
              {{ $l('Evaluation Form', 'Formulir Evaluasi') }}
            </span>
            <span class="text-xs text-gray-400">• {{ $l('Kirkpatrick Level 1 & Level 2', 'Kirkpatrick Tingkat 1 & 2') }}</span>
          </div>
          <h2 class="text-lg font-extrabold text-[#002855] mt-1">
            {{ $l('Enter & Update Training Evaluation Scores', 'Pengisian & Pembaruan Nilai Evaluasi Pelatihan') }}
          </h2>
          <p class="text-xs text-gray-500 mt-0.5">
            {{ $l('Select a class batch then enter Pre-Test, Post-Test, Assignment scores, and Evaluation Ratings (1–4 scale).', 'Pilih angkatan kelas lalu isi nilai Tes Awal, Tes Akhir, Tugas, dan Penilaian Evaluasi (Skala 1–4).') }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <button
          type="button"
          @click="showEvalModal = false"
          class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-semibold transition cursor-pointer"
        >
          {{ $t('common.cancel') }}
        </button>
        <button
          type="button"
          :disabled="modalSaving || modalParticipants.length === 0"
          @click="saveEvaluationScores"
          class="inline-flex items-center gap-1.5 px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold shadow-xs transition disabled:opacity-50 cursor-pointer"
        >
          <Save class="w-3.5 h-3.5" />
          <span>{{ modalSaving ? $l('Saving...', 'Menyimpan...') : $l('Save Evaluation', 'Simpan Evaluasi') }}</span>
        </button>
      </div>
    </div>

    <!-- Section 1: Class Batch & Participant Filter -->
    <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
        <div>
          <label class="block text-[11px] font-bold text-gray-600 mb-1.5">{{ $l('Select Class Batch *', 'Pilih Angkatan Kelas *') }}</label>
          <AppSearchableSelect
            v-model="modalClassId"
            :options="modalClassOptions"
            :placeholder="$l('-- Select Class Batch --', '-- Pilih Angkatan Kelas --')"
            :search-placeholder="$l('Search class code, batch, or program...', 'Cari kode kelas, angkatan, atau program...')"
            input-class="bg-[#f8fafc] border-gray-200 text-gray-800 font-semibold"
            @change="loadClassEvaluation"
          />
        </div>

        <div>
          <label class="block text-[11px] font-bold text-gray-600 mb-1.5">{{ $l('Search Participant in This Class', 'Cari Peserta di Kelas Ini') }}</label>
          <div class="relative">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3.5 top-2.5 pointer-events-none" />
            <input
              v-model="modalSearchParticipant"
              type="text"
              :placeholder="$l('Type participant name, NIK, or division...', 'Ketik nama, NIK, atau divisi peserta...')"
              class="w-full bg-[#f8fafc] focus:bg-white border border-gray-200 rounded-xl pl-9 pr-3 py-2 text-xs text-gray-800 focus:outline-none focus:border-[#0067AC]"
            />
          </div>
        </div>
      </div>

      <div v-if="modalClassInfo" class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-gray-100 text-xs">
        <div class="flex items-center gap-2">
          <span class="font-bold text-[#002855]">{{ modalClassInfo.program_title }}</span>
          <span class="text-gray-300">•</span>
          <span class="font-mono text-[#0067AC] font-bold">{{ modalClassInfo.class_code }}</span>
        </div>
        <div class="flex items-center gap-2">
          <span class="px-2.5 py-0.5 rounded-full bg-amber-50 border border-amber-200 text-amber-800 text-[11px] font-bold">
            {{ $l('Passing Grade:', 'Nilai Minimum Lulus:') }} {{ modalClassInfo.passing_grade }}
          </span>
          <span class="text-[11px] text-gray-500 font-medium">
            {{ modalParticipants.length }} {{ $l('Registered Participants', 'Peserta Terdaftar') }}
          </span>
        </div>
      </div>
    </div>

    <!-- Error Alert -->
    <div v-if="modalError" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
      <AlertCircle class="w-4 h-4 shrink-0" />
      <span>{{ modalError }}</span>
    </div>

    <!-- Section 1B: Class-Level L1 Evaluation (DB Evaluasi) -->
    <div v-if="modalClassId" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
      <div class="flex items-center justify-between pb-3 border-b border-gray-100">
        <div class="flex items-center gap-2.5">
          <div class="w-9 h-9 rounded-2xl bg-purple-50 text-purple-700 flex items-center justify-center">
            <Star class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ $l('Class-Level L1 Evaluation (DB Evaluasi)', 'Evaluasi L1 Tingkat Kelas (DB Evaluasi)') }}</h3>
            <p class="text-[11px] text-gray-500">{{ $l('Rate Trainer, Material, and Committee (scale 1–4) for the selected class batch.', 'Nilai Pengajar, Materi, dan Panitia (skala 1–4) untuk angkatan kelas yang dipilih.') }}</p>
          </div>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
        <div>
          <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Trainer (1–4)', 'Pengajar (1–4)') }}</label>
          <AppSearchableSelect
            v-model="classL1Form.instructor_rating"
            :options="ratingSelectOptions"
            placeholder="-"
            :search-placeholder="$t('common.search')"
            input-class="bg-[#f8fafc] border-gray-200 rounded-xl px-2.5 py-2 text-amber-600 font-bold"
          />
        </div>

        <div>
          <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Material (1–4)', 'Materi (1–4)') }}</label>
          <AppSearchableSelect
            v-model="classL1Form.material_rating"
            :options="ratingSelectOptions"
            placeholder="-"
            :search-placeholder="$t('common.search')"
            input-class="bg-[#f8fafc] border-gray-200 rounded-xl px-2.5 py-2 text-amber-600 font-bold"
          />
        </div>

        <div>
          <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Committee (1–4)', 'Panitia (1–4)') }}</label>
          <AppSearchableSelect
            v-model="classL1Form.committee_rating"
            :options="ratingSelectOptions"
            placeholder="-"
            :search-placeholder="$t('common.search')"
            input-class="bg-[#f8fafc] border-gray-200 rounded-xl px-2.5 py-2 text-amber-600 font-bold"
          />
        </div>
      </div>

      <div class="text-xs">
        <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Class Evaluation Notes', 'Catatan Evaluasi Kelas') }}</label>
        <input
          v-model="classL1Form.feedback_notes"
          type="text"
          :placeholder="$l('Brief class delivery notes...', 'Catatan singkat penyelenggaraan kelas...')"
          class="w-full bg-[#f8fafc] focus:bg-white border border-gray-200 rounded-xl px-3 py-2 focus:border-[#0067AC] focus:outline-none"
        />
      </div>
    </div>

    <!-- Section 2: Participant Evaluation Form Cards -->
    <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
      <div class="flex items-center justify-between pb-3 border-b border-gray-100">
        <div class="flex items-center gap-2.5">
          <div class="w-9 h-9 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center">
            <Users class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ $l('Participant Evaluation Scores', 'Formulir Nilai & Evaluasi Peserta') }}</h3>
            <p class="text-[11px] text-gray-500">{{ $l('Enter assessment scores (0–100) and Kirkpatrick L1 ratings (1–4) for each participant.', 'Isi nilai ujian (0–100) dan penilaian Kirkpatrick L1 (skala 1–4) untuk setiap peserta.') }}</p>
          </div>
        </div>
      </div>

      <div v-if="modalLoading" class="py-12 text-center text-xs text-gray-400">
        {{ $l('Loading class participants...', 'Memuat daftar peserta kelas...') }}
      </div>
      <div v-else-if="!modalClassId" class="py-12 text-center text-xs text-gray-400">
        {{ $l('Please select a class batch first.', 'Silakan pilih angkatan kelas terlebih dahulu.') }}
      </div>
      <div v-else-if="filteredModalParticipants.length === 0" class="py-12 text-center text-xs text-gray-400">
        {{ $l('No participants enrolled in this class batch yet (enroll participants via Class Schedule / Participants menu).', 'Belum ada peserta terdaftar di angkatan kelas ini (tambahkan peserta melalui menu Jadwal Kelas / Peserta).') }}
      </div>

      <div v-else class="space-y-4">
        <div
          v-for="(p, idx) in filteredModalParticipants"
          :key="p.id"
          class="p-4 rounded-2xl bg-[#f8fafc] border border-gray-200/80 space-y-3"
        >
          <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5 border-b border-gray-200/70">
            <div class="flex items-center gap-2.5">
              <span class="w-6 h-6 rounded-full bg-[#0067AC] text-white text-[11px] font-bold flex items-center justify-center">
                {{ idx + 1 }}
              </span>
              <div>
                <p class="text-xs font-extrabold text-gray-900">{{ p.name }}</p>
                <p class="font-mono text-[10px] text-gray-500">{{ p.nik }} • {{ p.department || '-' }}</p>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
            <div>
              <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Pre-Test', 'Tes Awal') }}</label>
              <input
                v-model="scoreRecords[p.id].pre_test_score"
                type="number"
                min="0"
                max="100"
                step="0.5"
                placeholder="0-100"
                class="w-full bg-white border border-gray-200 rounded-xl px-3 py-2 font-mono focus:border-[#0067AC] focus:outline-none"
              />
            </div>

            <div>
              <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Post-Test', 'Tes Akhir') }}</label>
              <input
                v-model="scoreRecords[p.id].post_test_score"
                type="number"
                min="0"
                max="100"
                step="0.5"
                placeholder="0-100"
                class="w-full bg-white border border-gray-200 rounded-xl px-3 py-2 font-mono font-bold text-[#0067AC] focus:border-[#0067AC] focus:outline-none"
              />
            </div>

            <div>
              <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Assignment', 'Tugas') }}</label>
              <input
                v-model="scoreRecords[p.id].task_score"
                type="number"
                min="0"
                max="100"
                step="0.5"
                placeholder="0-100"
                class="w-full bg-white border border-gray-200 rounded-xl px-3 py-2 font-mono focus:border-[#0067AC] focus:outline-none"
              />
            </div>
          </div>

          <div class="text-xs">
            <label class="block text-[11px] font-bold text-gray-600 mb-1">{{ $l('Evaluation Notes', 'Catatan Evaluasi') }}</label>
            <input
              v-model="scoreRecords[p.id].eval_notes"
              type="text"
              :placeholder="$l('Brief evaluation notes...', 'Catatan singkat evaluasi...')"
              class="w-full bg-white border border-gray-200 rounded-xl px-3 py-2 focus:border-[#0067AC] focus:outline-none"
            />
          </div>
        </div>
      </div>

      <!-- Bottom Form Footer -->
      <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
        <button
          type="button"
          @click="showEvalModal = false"
          class="px-4 py-2 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 text-xs font-semibold transition cursor-pointer"
        >
          {{ $t('common.cancel') }}
        </button>
        <button
          type="button"
          :disabled="modalSaving || modalParticipants.length === 0"
          @click="saveEvaluationScores"
          class="inline-flex items-center gap-1.5 px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold shadow-xs transition disabled:opacity-50 cursor-pointer"
        >
          <Save class="w-3.5 h-3.5" />
          <span>{{ modalSaving ? $l('Saving...', 'Menyimpan...') : $l('Save Evaluation', 'Simpan Evaluasi') }}</span>
        </button>
      </div>
    </div>
  </div>
</template>
