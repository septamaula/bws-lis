<script setup>
import { computed, ref } from 'vue'
import {
  FileText,
  UploadCloud,
  CheckCircle,
  Clock,
  AlertCircle,
  FileCheck,
  Plus,
  Download
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import DataTable from '@/components/DataTable.vue'
import TaskCreatePage from './tasks/TaskCreatePage.vue'
import TaskMemoMonitoringModule from './tasks/TaskMemoMonitoringModule.vue'
import { useI18n } from '@/i18n'

const { l } = useI18n()

const props = defineProps({
  trainingClasses: {
    type: Array,
    default: () => []
  },
  enrollments: {
    type: Array,
    default: () => []
  },
  tasks: {
    type: Array,
    default: () => []
  },
  viewMode: {
    type: String,
    default: 'list'
  }
})

const emit = defineEmits(['update:viewMode', 'refresh-list', 'open-memos'])

const internalViewMode = ref('list')
const taskViewMode = computed({
  get: () => props.viewMode !== undefined && props.viewMode !== null ? props.viewMode : internalViewMode.value,
  set: (val) => {
    internalViewMode.value = val
    emit('update:viewMode', val)
  }
})

const selectedTaskRow = ref(null)
const formMode = ref('submit')
const flashSuccess = ref('')

function openCreateTask() {
  selectedTaskRow.value = null
  formMode.value = 'submit'
  flashSuccess.value = ''
  taskViewMode.value = 'create'
}

function openGradeOrReview(row) {
  selectedTaskRow.value = row
  formMode.value = 'grade'
  flashSuccess.value = ''
  taskViewMode.value = 'create'
}

function handleSaved(msg) {
  flashSuccess.value = msg || l('Task saved successfully.', 'Tugas berhasil disimpan.')
  taskViewMode.value = 'list'
  emit('refresh-list')
}

async function downloadTaskAttachment(row) {
  if (!row.taskId || !row.hasStoredFile) return
  const res = await apiClient.get(`/tasks/${row.taskId}/file`, { responseType: 'blob' })
  const blob = new Blob([res.data], { type: res.headers['content-type'] || 'application/octet-stream' })
  const url = window.URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.setAttribute('download', row.file || `${row.code}_document`)
  document.body.appendChild(link)
  link.click()
  link.parentNode.removeChild(link)
  window.URL.revokeObjectURL(url)
}

// Build combined tasks from training_tasks table + any legacy enrollment submissions
const taskData = computed(() => {
  const fromTasks = (props.tasks || []).map(t => ({
    id: `task_${t.id}`,
    taskId: t.id,
    enrollmentId: t.class_enrollment_id || null,
    trainingClassId: t.training_class_id || null,
    karyawanId: t.karyawan_id || null,
    code: t.task_code,
    title: t.title,
    notes: t.notes || '',
    classTitle: t.training_class
      ? `${t.training_class.class_code || ''} — ${t.training_class.batch_name || ''}`.trim()
      : l('Without Class (Standalone)', 'Tanpa Kelas (Mandiri)'),
    isStandalone: !t.training_class_id,
    participant: t.participant_name || '-',
    nik: t.participant_nik || '-',
    file: t.file_name || (t.file_path ? String(t.file_path).split('/').pop() : (t.notes ? l('Notes Only', 'Catatan Saja') : '-')),
    hasStoredFile: Boolean(t.file_path),
    grade: t.score !== null && t.score !== undefined ? Number(t.score) : null,
    feedback: t.feedback || '',
    status: t.status || (t.score !== null && t.score !== undefined ? 'GRADED' : 'SUBMITTED'),
    deadline: t.deadline ? String(t.deadline).substring(0, 10) : (t.training_class?.end_date ? String(t.training_class.end_date).substring(0, 10) : '-'),
    date: t.created_at ? String(t.created_at).substring(0, 10) : '-'
  }))

  const coveredEnrollIds = new Set(fromTasks.map(r => r.enrollmentId).filter(Boolean))

  const legacyFromEnrollments = (props.enrollments || [])
    .filter(e => !coveredEnrollIds.has(e.id) && (Boolean(e.task_submission_url) || e.task_score !== null))
    .map(e => {
      const status = e.task_score !== null && e.task_score !== undefined
        ? 'GRADED'
        : (e.task_submission_url ? 'SUBMITTED' : 'PENDING')
      const fileLabel = e.task_submission_url
        ? String(e.task_submission_url).split('/').pop()
        : '-'
      const programTitle = e.training_class?.program?.title || l('Training Assignment', 'Penugasan Pelatihan')
      return {
        id: `enroll_${e.id}`,
        taskId: null,
        enrollmentId: e.id,
        trainingClassId: e.training_class_id || null,
        karyawanId: null,
        code: e.participant_code || `#TSK-${e.id}`,
        title: `Action Learning Plan: ${programTitle}`,
        notes: e.task_feedback || '',
        classTitle: e.training_class?.batch_name || e.training_class?.class_code || '-',
        isStandalone: false,
        participant: e.participant_name || e.user?.name || '-',
        nik: e.nik || e.user?.nik || '-',
        file: fileLabel,
        hasStoredFile: false,
        grade: e.task_score !== null && e.task_score !== undefined ? Number(e.task_score) : null,
        feedback: e.task_feedback || '',
        status,
        deadline: e.training_class?.end_date ? String(e.training_class.end_date).substring(0, 10) : '-',
        date: e.updated_at ? String(e.updated_at).substring(0, 10) : '-'
      }
    })

  return [...fromTasks, ...legacyFromEnrollments]
})

const submittedCount = computed(() => taskData.value.length)
const gradedCount = computed(() => taskData.value.filter(t => t.status === 'GRADED').length)
const pendingCount = computed(() => taskData.value.filter(t => t.status === 'SUBMITTED').length)
const averageScore = computed(() => {
  const graded = taskData.value.filter(t => t.grade !== null)
  if (!graded.length) return '-'
  const sum = graded.reduce((acc, t) => acc + Number(t.grade), 0)
  return (sum / graded.length).toFixed(1)
})

const taskColumns = computed(() => [
  { key: 'code', label: l('Task ID', 'ID Tugas'), sortable: true },
  { key: 'title', label: l('Assignment / Action Plan Title', 'Judul Penugasan / Rencana Aksi'), sortable: true },
  { key: 'participant', label: l('Participant & NIK', 'Peserta & NIK'), sortable: true },
  { key: 'file', label: l('Attached Document', 'Dokumen Terlampir'), sortable: true },
  { key: 'grade', label: l('Score / Grade', 'Nilai'), sortable: true, align: 'center', format: (val) => val ? `${val} / 100` : '-' },
  { key: 'status', label: l('Grading Status', 'Status Penilaian'), sortable: true, align: 'center' },
  { key: 'deadline', label: l('Submission Deadline', 'Batas Pengumpulan'), sortable: true, format: (val) => val ? val.substring(0, 10) : '-' }
])
</script>

<template>
  <TaskMemoMonitoringModule
    v-if="taskViewMode === 'monitoring'"
    :tasks="tasks"
    :training-classes="trainingClasses"
    @open-tasks="taskViewMode = 'list'"
    @open-memos="emit('open-memos')"
  />

  <TaskCreatePage
    v-else-if="taskViewMode === 'create'"
    :training-classes="trainingClasses"
    :enrollments="enrollments"
    :initial-task="selectedTaskRow"
    :initial-mode="formMode"
    @back="taskViewMode = 'list'"
    @saved="handleSaved"
  />

  <div v-else class="flex flex-col gap-5">
    <div
      v-if="flashSuccess"
      class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-xs font-semibold flex items-center gap-2"
    >
      <CheckCircle class="w-4 h-4 shrink-0" />
      <span>{{ flashSuccess }}</span>
    </div>
    
    <!-- Top Summary Statistics Cards (Standard BWS Strip) -->
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
          <FileText class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Submitted', 'Terkumpul') }}</p>
          <p class="text-xl font-extrabold text-gray-900">{{ submittedCount }} {{ $l('Documents', 'Dokumen') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
          <CheckCircle class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Graded', 'Sudah Dinilai') }}</p>
          <p class="text-xl font-extrabold text-[#0067AC]">{{ gradedCount }} {{ $l('Tasks', 'Tugas') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
          <Clock class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Pending Grading', 'Menunggu Penilaian') }}</p>
          <p class="text-xl font-extrabold text-amber-600">{{ pendingCount }} {{ $l('Documents', 'Dokumen') }}</p>
        </div>
      </div>

      <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
        <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
          <FileCheck class="w-5 h-5" />
        </div>
        <div>
          <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Score', 'Rata-rata Nilai') }}</p>
          <p class="text-xl font-extrabold text-purple-700 font-mono">{{ averageScore }} <span class="text-xs text-gray-400 font-normal">/ 100</span></p>
        </div>
      </div>
    </div>

    <!-- Grid Action Toolbar -->
    <div class="flex items-center justify-between gap-3 bg-white rounded-2xl px-4 py-3 border border-gray-100 shadow-2xs">
      <div class="text-xs text-gray-600 font-medium">
        {{ $l('Participant Action Learning & Post-Training Assignments', 'Daftar Tugas & Rencana Aksi Pasca Pelatihan Peserta') }}
      </div>
      <button
        type="button"
        @click="openCreateTask"
        class="px-4 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer shrink-0"
      >
        <Plus class="w-3.5 h-3.5" />
        <span>{{ $l('Create Task / Submit Work', 'Buat Tugas / Unggah Hasil') }}</span>
      </button>
    </div>

    <!-- Task Standard Table Component -->
    <DataTable
      :data="taskData"
      :columns="taskColumns"
      date-key="date"
      export-filename="bws_participant_assignments"
      :default-per-page="10"
    >
      <!-- Custom Cell: Code -->
      <template #cell-code="{ row }">
        <div class="max-w-[200px]">
          <span class="font-mono text-xs font-bold text-[#0067AC] block">{{ row.code }}</span>
          <span class="text-[10px] text-gray-400 block truncate">{{ row.classTitle }}</span>
        </div>
      </template>

      <!-- Custom Cell: Title -->
      <template #cell-title="{ row }">
        <p class="font-bold text-xs text-gray-900 leading-tight truncate max-w-[240px]">{{ row.title }}</p>
      </template>

      <!-- Custom Cell: Participant -->
      <template #cell-participant="{ row }">
        <div class="max-w-[190px]">
          <p class="font-semibold text-xs text-gray-800 truncate">{{ row.participant }}</p>
          <p class="font-mono text-[10px] text-gray-400 truncate">{{ row.nik }}</p>
        </div>
      </template>

      <!-- Custom Cell: File -->
      <template #cell-file="{ row }">
        <button
          v-if="row.hasStoredFile"
          type="button"
          @click="downloadTaskAttachment(row)"
          class="inline-flex items-center gap-1.5 text-xs text-emerald-700 font-semibold hover:underline cursor-pointer"
        >
          <Download class="w-3.5 h-3.5 text-emerald-700 shrink-0" />
          <span class="truncate max-w-[170px]">{{ row.file }}</span>
        </button>
        <span v-else class="inline-flex items-center gap-1.5 text-xs text-[#0067AC] font-semibold">
          <FileText class="w-3.5 h-3.5 text-[#0067AC] shrink-0" />
          <span class="truncate max-w-[170px]">{{ row.file }}</span>
        </span>
      </template>

      <!-- Custom Cell: Grade -->
      <template #cell-grade="{ row }">
        <span v-if="row.grade" class="font-mono font-bold text-xs text-[#0067AC] bg-emerald-50 px-2.5 py-1 rounded-full">
          {{ row.grade }} / 100
        </span>
        <span v-else class="text-gray-400 text-xs">-</span>
      </template>

      <!-- Custom Cell: Status -->
      <template #cell-status="{ row }">
        <span
          class="inline-flex items-center gap-1.5 text-xs font-semibold px-3 py-1 rounded-full whitespace-nowrap"
          :class="row.status === 'GRADED' ? 'bg-emerald-50 text-[#0067AC]' : row.status === 'SUBMITTED' ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-700'"
        >
          <span
            class="w-1.5 h-1.5 rounded-full shrink-0"
            :class="row.status === 'GRADED' ? 'bg-[#0067AC]' : row.status === 'SUBMITTED' ? 'bg-blue-600' : 'bg-gray-400'"
          ></span>
          {{ row.status === 'GRADED' ? $l('Graded', 'Selesai Dinilai') : row.status === 'SUBMITTED' ? $l('Pending Grading', 'Menunggu Penilaian') : $l('Not Uploaded', 'Belum Diunggah') }}
        </span>
      </template>

      <!-- Action Column Slot -->
      <template #action="{ row }">
        <button
          v-if="row.status === 'SUBMITTED'"
          type="button"
          @click="openGradeOrReview(row)"
          class="px-3 py-1.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-semibold transition cursor-pointer"
          :title="$l('Grade This Assignment', 'Beri Nilai Tugas Ini')"
        >
          {{ $l('Grade', 'Beri Nilai') }}
        </button>
        <button
          v-else
          type="button"
          @click="openGradeOrReview(row)"
          class="px-3 py-1.5 rounded-full bg-[#f4f6f5] hover:bg-gray-200 text-gray-800 text-xs font-semibold transition cursor-pointer"
        >
          {{ $l('Review', 'Tinjau') }}
        </button>
      </template>
    </DataTable>

  </div>
</template>

