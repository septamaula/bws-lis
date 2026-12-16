<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import {
  FileText,
  UploadCloud,
  Paperclip,
  FileUp,
  CheckCircle2,
  AlertCircle,
  Users,
  GraduationCap,
  Award,
  X,
  Send,
  BookOpen
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import AppSearchableSelect from '@/components/AppSearchableSelect.vue'
import SubpageHeader from '@/components/SubpageHeader.vue'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'

const { l } = useI18n()
const auth = useAuthStore()

const props = defineProps({
  trainingClasses: {
    type: Array,
    default: () => []
  },
  enrollments: {
    type: Array,
    default: () => []
  },
  initialTask: {
    type: Object,
    default: null
  },
  initialMode: {
    type: String,
    default: 'submit' // 'submit' | 'grade'
  }
})

const emit = defineEmits(['back', 'saved'])

// Scope mode: 'WITH_CLASS' | 'WITHOUT_CLASS'
const taskScope = ref('WITH_CLASS')
const selectedClassId = ref(null)
const selectedEnrollmentId = ref(null)

// Without-class participant picker (from Master Karyawan or custom text)
const masterKaryawans = ref([])
const selectedKaryawanId = ref(null)
const manualParticipantName = ref('')
const manualParticipantNik = ref('')

// Common task fields
const taskTitle = ref('')
const deadline = ref('')
const notes = ref('')
const uploadFile = ref(null)

// Optional Grading fields (when reviewing/grading an existing task)
const postTestScore = ref(80)
const taskScore = ref(80)
const taskFeedback = ref('')

const submitting = ref(false)
const grading = ref(false)
const feedback = ref({ type: '', message: '' })

onMounted(async () => {
  try {
    const { data } = await apiClient.get('/karyawan')
    masterKaryawans.value = data.karyawans || []
  } catch {
    // fallback non-fatal
  }
})

const selectedEnrollment = computed(() =>
  (props.enrollments || []).find(e => Number(e.id) === Number(selectedEnrollmentId.value)) || null
)

const isEditingExistingTask = computed(() => Boolean(props.initialTask && (props.initialTask.taskId || props.initialTask.enrollmentId)))

watch(
  () => props.initialTask,
  (t) => {
    if (!t) {
      taskScope.value = 'WITH_CLASS'
      selectedClassId.value = null
      selectedEnrollmentId.value = null
      selectedKaryawanId.value = null
      manualParticipantName.value = ''
      manualParticipantNik.value = ''
      taskTitle.value = ''
      deadline.value = ''
      notes.value = ''
      uploadFile.value = null
      return
    }

    taskScope.value = t.trainingClassId ? 'WITH_CLASS' : 'WITHOUT_CLASS'
    selectedClassId.value = t.trainingClassId || null
    selectedEnrollmentId.value = t.enrollmentId || null
    selectedKaryawanId.value = t.karyawanId || null
    manualParticipantName.value = t.participant || ''
    manualParticipantNik.value = t.nik && t.nik !== '-' ? t.nik : ''
    taskTitle.value = t.title || ''
    deadline.value = t.deadline && t.deadline !== '-' ? String(t.deadline).substring(0, 10) : ''
    notes.value = t.notes || ''
    taskScore.value = t.grade !== null && t.grade !== undefined ? Number(t.grade) : 80
    taskFeedback.value = t.feedback || ''
    if (selectedEnrollment.value) {
      postTestScore.value = selectedEnrollment.value.post_test_score !== null && selectedEnrollment.value.post_test_score !== undefined
        ? Number(selectedEnrollment.value.post_test_score)
        : 80
    }
  },
  { immediate: true }
)

const classOptions = computed(() =>
  (props.trainingClasses || []).map(c => ({
    value: c.id,
    label: `${c.class_code || `#CLS-${c.id}`} — ${c.batch_name}`,
    subLabel: `${c.program?.title || ''} • ${c.enrollments_count || 0} ${l('Students', 'Peserta')}`
  }))
)

const filteredEnrollments = computed(() => {
  const all = props.enrollments || []
  if (!selectedClassId.value) return all
  return all.filter(e => Number(e.training_class_id) === Number(selectedClassId.value))
})

const enrollmentOptions = computed(() =>
  filteredEnrollments.value.map(e => ({
    value: e.id,
    label: `${e.participant_name || e.user?.name || 'Peserta'} (${e.nik || e.user?.nik || '-'})`,
    subLabel: `${e.training_class?.class_code || ''} — ${e.training_class?.batch_name || ''}`
  }))
)

const karyawanOptions = computed(() =>
  (masterKaryawans.value || []).map(k => ({
    value: k.karyawan_id,
    label: `${k.nama} (${k.nik || '-'})`,
    subLabel: `${k.jabatan || '-'} • ${k.departemen || '-'}`
  }))
)

watch(selectedClassId, (clsId) => {
  if (selectedEnrollmentId.value) {
    const stillValid = filteredEnrollments.value.some(e => Number(e.id) === Number(selectedEnrollmentId.value))
    if (!stillValid) {
      selectedEnrollmentId.value = null
    }
  }
  const cls = (props.trainingClasses || []).find(c => Number(c.id) === Number(clsId))
  if (cls && !deadline.value && cls.end_date) {
    deadline.value = String(cls.end_date).substring(0, 10)
  }
})

watch(selectedKaryawanId, (kId) => {
  const k = (masterKaryawans.value || []).find(item => Number(item.karyawan_id) === Number(kId))
  if (k) {
    manualParticipantName.value = k.nama || ''
    manualParticipantNik.value = k.nik || ''
  }
})

const canGradeRole = computed(() =>
  ['Super Admin', 'HC Learning Head (Checker)', 'Facilitator / Trainer', 'HC Training (Maker)'].includes(auth.user?.role_name || '')
)

function onFileChange(e) {
  const f = e.target?.files?.[0]
  if (f) {
    uploadFile.value = f
    feedback.value = { type: '', message: '' }
  }
}

async function submitTask() {
  feedback.value = { type: '', message: '' }

  if (taskScope.value === 'WITH_CLASS' && !selectedClassId.value && !selectedEnrollmentId.value) {
    feedback.value = {
      type: 'error',
      message: l('Please select a class batch (or switch to Without Class mode).', 'Silakan pilih batch kelas (atau pilih mode Tanpa Kelas).')
    }
    return
  }

  if (taskScope.value === 'WITHOUT_CLASS' && !selectedKaryawanId.value && !manualParticipantName.value.trim()) {
    feedback.value = {
      type: 'error',
      message: l('Please select an employee or enter participant name.', 'Silakan pilih karyawan atau masukkan nama pelaksana tugas.')
    }
    return
  }

  if (!uploadFile.value && !notes.value.trim()) {
    feedback.value = {
      type: 'error',
      message: l('Please upload a task file or enter implementation notes.', 'Silakan unggah dokumen tugas atau isi catatan rencana aksi.')
    }
    return
  }

  submitting.value = true
  try {
    const formData = new FormData()
    if (taskTitle.value.trim()) formData.append('title', taskTitle.value.trim())
    if (deadline.value) formData.append('deadline', deadline.value)
    if (notes.value.trim()) formData.append('notes', notes.value.trim())
    if (uploadFile.value) formData.append('file', uploadFile.value)

    if (taskScope.value === 'WITH_CLASS') {
      if (selectedClassId.value) formData.append('training_class_id', String(selectedClassId.value))
      if (selectedEnrollmentId.value) formData.append('class_enrollment_id', String(selectedEnrollmentId.value))
    } else {
      if (selectedKaryawanId.value) formData.append('karyawan_id', String(selectedKaryawanId.value))
      if (manualParticipantName.value.trim()) formData.append('participant_name', manualParticipantName.value.trim())
      if (manualParticipantNik.value.trim()) formData.append('participant_nik', manualParticipantNik.value.trim())
    }

    const { data } = await apiClient.post('/tasks', formData, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })

    emit('saved', data.message || l('Task saved successfully.', 'Tugas berhasil disimpan.'))
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to submit task.', 'Gagal mengumpulkan tugas.')
    }
  } finally {
    submitting.value = false
  }
}

async function submitGrade() {
  if (!props.initialTask) return
  grading.value = true
  feedback.value = { type: '', message: '' }
  try {
    let res
    if (props.initialTask.taskId) {
      res = await apiClient.post(`/tasks/${props.initialTask.taskId}/grade`, {
        task_score: Number(taskScore.value || 0),
        post_test_score: props.initialTask.enrollmentId ? Number(postTestScore.value || 0) : null,
        task_feedback: taskFeedback.value.trim() || null
      })
    } else if (props.initialTask.enrollmentId) {
      res = await apiClient.post(`/enrollments/${props.initialTask.enrollmentId}/grade`, {
        post_test_score: Number(postTestScore.value || 0),
        task_score: Number(taskScore.value || 0),
        task_feedback: taskFeedback.value.trim() || null
      })
    }
    emit('saved', res?.data?.message || l('Task score saved successfully.', 'Nilai tugas berhasil disimpan.'))
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save grade.', 'Gagal menyimpan penilaian tugas.')
    }
  } finally {
    grading.value = false
  }
}
</script>

<template>
  <div class="space-y-6">
    <SubpageHeader
      :back-label="$l('Back to Task Monitoring', 'Kembali ke Daftar Penugasan')"
      :title="initialMode === 'grade' ? $l('Review & Grade Assignment', 'Tinjau & Beri Nilai Tugas') : $l('Create Task / Submit Action Learning Work', 'Buat Tugas / Unggah Hasil Rencana Aksi')"
      :badge="$l('Task Management', 'Manajemen Penugasan')"
      :subtitle="$l('Create or submit assignments either linked to a Class Batch or independently without a Class.', 'Buat atau kumpulkan tugas baik terkait Batch Kelas maupun penugasan mandiri tanpa kelas.')"
      @back="emit('back')"
    />

    <div
      v-if="feedback.message"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center gap-2.5 border shadow-2xs"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border-rose-200' : 'bg-emerald-50 text-emerald-800 border-emerald-200'"
    >
      <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 shrink-0" />
      <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
      <span>{{ feedback.message }}</span>
    </div>

    <!-- SECTION 1: TASK SCOPE (WITH CLASS vs WITHOUT CLASS) & PARTICIPANT -->
    <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-5">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-gray-100">
        <div class="flex items-center gap-2.5">
          <div class="w-9 h-9 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center">
            <Users class="w-4 h-4" />
          </div>
          <div>
            <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Task Type & Participant / Assignee', 'Jenis Tugas & Peserta / Pelaksana') }}</h3>
            <p class="text-[11px] text-gray-500">{{ $l('Choose whether this task belongs to a Training Class or is a standalone task without a Class.', 'Pilih apakah tugas ini terhubung ke Kelas Pelatihan atau tugas mandiri tanpa kelas.') }}</p>
          </div>
        </div>

        <!-- Mode Toggle: Dengan Kelas vs Tanpa Kelas -->
        <div class="grid grid-cols-2 gap-1.5 p-1 bg-gray-100 rounded-xl text-xs shrink-0">
          <button
            type="button"
            @click="taskScope = 'WITH_CLASS'"
            class="px-3.5 py-2 rounded-lg font-bold transition flex items-center justify-center gap-1.5 cursor-pointer"
            :class="taskScope === 'WITH_CLASS' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
          >
            <GraduationCap class="w-3.5 h-3.5" />
            <span>{{ $l('With Class', 'Dengan Kelas') }}</span>
          </button>
          <button
            type="button"
            @click="taskScope = 'WITHOUT_CLASS'"
            class="px-3.5 py-2 rounded-lg font-bold transition flex items-center justify-center gap-1.5 cursor-pointer"
            :class="taskScope === 'WITHOUT_CLASS' ? 'bg-[#0067AC] text-white shadow-2xs' : 'text-gray-600 hover:text-gray-900'"
          >
            <BookOpen class="w-3.5 h-3.5" />
            <span>{{ $l('Without Class', 'Tanpa Kelas') }}</span>
          </button>
        </div>
      </div>

      <!-- WITH CLASS PICKERS -->
      <div v-if="taskScope === 'WITH_CLASS'" class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Class Batch', 'Pilih Batch Kelas') }} *</label>
          <AppSearchableSelect
            v-model="selectedClassId"
            :options="classOptions"
            :placeholder="$l('-- Select Class Batch --', '-- Pilih Batch Kelas --')"
            :search-placeholder="$l('Search class code or batch name...', 'Cari kode kelas atau nama batch...')"
            input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-transparent font-semibold text-gray-900"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Enrolled Participant (Optional)', 'Peserta Kelas (Opsional)') }}</label>
          <AppSearchableSelect
            v-model="selectedEnrollmentId"
            :options="enrollmentOptions"
            :placeholder="$l('-- Select Enrolled Participant (or leave blank) --', '-- Pilih Peserta Kelas (atau kosongkan) --')"
            :search-placeholder="$l('Search participant name or NIK...', 'Cari nama peserta atau NIK...')"
            input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-transparent font-semibold text-gray-900"
          />
        </div>
      </div>

      <!-- WITHOUT CLASS PICKERS -->
      <div v-else class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs">
        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Pick Employee (Master Karyawan)', 'Pilih Karyawan (Master)') }}</label>
          <AppSearchableSelect
            v-model="selectedKaryawanId"
            :options="karyawanOptions"
            :placeholder="$l('-- Select Employee (or type manually) --', '-- Pilih Karyawan (atau isi manual) --')"
            :search-placeholder="$l('Search name or NIK...', 'Cari nama atau NIK...')"
            input-class="bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border-transparent font-semibold text-gray-900"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Participant / Assignee Name', 'Nama Pelaksana Tugas') }} *</label>
          <input
            v-model="manualParticipantName"
            type="text"
            :placeholder="$l('e.g. Budi Pratama', 'mis. Budi Pratama')"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-semibold text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('NIK (Optional)', 'NIK (Opsional)') }}</label>
          <input
            v-model="manualParticipantNik"
            type="text"
            :placeholder="$l('e.g. BWS-001', 'mis. BWS-001')"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-mono text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>
      </div>

      <!-- Task Title & Deadline -->
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs pt-2 border-t border-gray-100">
        <div class="md:col-span-2">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Assignment / Task Title', 'Judul Penugasan / Action Plan') }}</label>
          <input
            v-model="taskTitle"
            type="text"
            :placeholder="$l('Auto-filled if blank, or enter custom assignment title...', 'Otomatis terisi jika kosong, atau ketik judul tugas...')"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-semibold text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Submission Deadline (Optional)', 'Batas Pengumpulan (Opsional)') }}</label>
          <input
            v-model="deadline"
            type="date"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-semibold text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>
      </div>
    </div>

    <!-- SECTION 2: UPLOAD WORK / ACTION PLAN FORM -->
    <form @submit.prevent="submitTask" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-5">
      <div class="flex items-center gap-2.5 pb-3 border-b border-gray-100">
        <div class="w-9 h-9 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
          <UploadCloud class="w-4 h-4" />
        </div>
        <div>
          <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Upload Assignment Document & Notes', 'Unggah Dokumen Tugas & Catatan') }}</h3>
          <p class="text-[11px] text-gray-500">{{ $l('Supported files: PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX, JPG, PNG (max 10 MB).', 'Format didukung: PDF, DOC, DOCX, XLS, XLSX, PPT, PPTX, JPG, PNG (maks 10 MB).') }}</p>
        </div>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 gap-5 text-xs">
        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Implementation Notes / Action Plan Summary', 'Catatan Implementasi / Ringkasan Tugas') }}</label>
          <textarea
            v-model="notes"
            rows="4"
            :placeholder="$l('Describe the assignment, key deliverables, or remarks...', 'Jelaskan detail tugas, hasil kerja, atau catatan rencana aksi...')"
            class="w-full bg-[#f4f6f5] rounded-2xl px-4 py-3 border border-gray-200 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          ></textarea>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Upload Assignment Document', 'Unggah File Tugas / Lampiran') }}</label>
          <div class="p-4 rounded-2xl bg-[#f4f6f5] border border-dashed border-gray-300 flex flex-col justify-between gap-3 h-[116px]">
            <div class="flex items-center gap-2 min-w-0">
              <Paperclip class="w-4 h-4 text-[#0067AC] shrink-0" />
              <span class="truncate font-semibold" :class="uploadFile ? 'text-gray-900' : 'text-gray-400'">
                {{ uploadFile ? uploadFile.name : $l('No document chosen yet', 'Belum ada file dipilih') }}
              </span>
              <button
                v-if="uploadFile"
                type="button"
                @click="uploadFile = null"
                class="p-1 text-gray-400 hover:text-rose-600 cursor-pointer shrink-0"
              >
                <X class="w-3.5 h-3.5" />
              </button>
            </div>
            <label class="px-4 py-2 rounded-xl bg-white hover:bg-gray-50 border border-gray-300 font-bold text-gray-700 inline-flex items-center gap-1.5 w-fit cursor-pointer shadow-2xs">
              <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Choose File', 'Pilih File') }}</span>
              <input
                type="file"
                accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png"
                class="hidden"
                @change="onFileChange"
              />
            </label>
          </div>
        </div>
      </div>

      <div class="flex items-center justify-between pt-3 border-t border-gray-100">
        <button
          type="button"
          @click="emit('back')"
          class="px-5 py-2.5 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-700 font-bold text-xs transition cursor-pointer"
        >
          {{ $t('common.cancel') }}
        </button>

        <button
          type="submit"
          :disabled="submitting"
          class="px-6 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white font-extrabold text-xs shadow-sm transition flex items-center gap-2 disabled:opacity-50 cursor-pointer"
        >
          <Send class="w-3.5 h-3.5" />
          <span>{{ submitting ? $l('Saving...', 'Menyimpan...') : $l('Save & Submit Task', 'Simpan & Kirim Tugas') }}</span>
        </button>
      </div>
    </form>

    <!-- SECTION 3: FACILITATOR GRADING (WHEN REVIEWING AN EXISTING TASK) -->
    <div v-if="isEditingExistingTask && canGradeRole" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
      <div class="flex items-center gap-2.5 pb-3 border-b border-gray-100">
        <div class="w-9 h-9 rounded-2xl bg-purple-50 text-purple-700 flex items-center justify-center">
          <Award class="w-4 h-4" />
        </div>
        <div>
          <h3 class="text-sm font-extrabold text-gray-900">{{ $l('Facilitator Grading & Evaluation', 'Penilaian Tugas oleh Fasilitator / Admin') }}</h3>
          <p class="text-[11px] text-gray-500">{{ $l('Grade task performance and feedback.', 'Input nilai tugas dan catatan penilai.') }}</p>
        </div>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-4 gap-4 text-xs">
        <div v-if="initialTask?.enrollmentId">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Post-Test Score (0-100)', 'Nilai Post-Test (0-100)') }}</label>
          <input
            v-model.number="postTestScore"
            type="number"
            min="0"
            max="100"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-mono font-bold text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>
        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Task Score (0-100)', 'Nilai Tugas (0-100)') }}</label>
          <input
            v-model.number="taskScore"
            type="number"
            min="0"
            max="100"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 font-mono font-bold text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>
        <div :class="initialTask?.enrollmentId ? 'md:col-span-2' : 'md:col-span-3'">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Facilitator Feedback', 'Catatan Penilai') }}</label>
          <input
            v-model="taskFeedback"
            type="text"
            :placeholder="$l('Optional grading remarks...', 'Catatan evaluasi opsional...')"
            class="w-full bg-[#f4f6f5] rounded-xl px-3.5 py-2.5 border border-gray-200 text-gray-900 focus:bg-white focus:border-[#0067AC] focus:outline-none"
          />
        </div>
      </div>

      <div class="flex justify-end">
        <button
          type="button"
          @click="submitGrade"
          :disabled="grading"
          class="px-5 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs transition disabled:opacity-50 cursor-pointer"
        >
          {{ grading ? $l('Saving...', 'Menyimpan...') : $l('Save Grade', 'Simpan Nilai') }}
        </button>
      </div>
    </div>
  </div>
</template>
