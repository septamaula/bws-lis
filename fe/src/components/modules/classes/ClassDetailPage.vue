<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue'
import {
  ArrowLeft,
  Calendar,
  Building2,
  Users,
  UserPlus,
  Send,
  Save,
  Plus,
  Trash2,
  MapPin,
  Clock,
  BookOpen,
  Award,
  Video,
  CheckCircle2,
  XCircle,
  AlertCircle,
  Sparkles,
  ChevronRight,
  ShieldCheck,
  Scale,
  FileCheck2,
  Printer,
  RotateCcw,
  Star,
  TrendingUp,
  Download,
  Check,
  Search,
  HelpCircle,
  Upload,
  FileSpreadsheet,
  X,
  Eye,
  FileText
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'
const AuditTrailPanel = defineAsyncComponent(() => import('@/components/AuditTrailPanel.vue'))
import { useConfirm } from '@/composables/useConfirm'

const { l, t, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  classId: {
    type: [Number, String],
    required: true
  }
})

const emit = defineEmits(['back', 'refresh-list', 'open-program-detail'])
const auth = useAuthStore()

const loading = ref(true)
const trainingClass = ref(null)
const classStats = ref({})
const availableNominations = ref([])

const isUnlimitedClass = computed(() =>
  Boolean(trainingClass.value?.is_unlimited || trainingClass.value?.program?.execution_type === 'OPEN_FOR_ALL')
)

// Active Sub-Tab: 'overview' | 'attendance' | 'evaluation' | 'roster'
const activeSubTab = ref('attendance')

// Feedback & Loading States
const actionFeedback = ref({ type: '', message: '' })
const isSavingAttendance = ref(false)
const isSavingScores = ref(false)
const isGeneratingCertificates = ref(false)

// Attendance Sub-Tab State
const selectedSessionId = ref(null)
const attendanceRecords = ref({}) // key: enrollment_id -> { status, check_in_time, notes }

// Evaluation Sub-Tab State
const scoreRecords = ref({}) // key: enrollment_id -> { pre_test_score, post_test_score, task_score, eval_instructor_rating, eval_notes }

// Add Participant Modal State
const showAddParticipantModal = ref(false)
const selectedNominationIds = ref([])

// Master Pegawai State & Selection
const masterPegawai = ref([])
const showPegawaiModal = ref(false)
const searchPegawai = ref('')
const filterPegawaiDept = ref('')
const selectedPegawaiIds = ref([])
const isEnrollingPegawai = ref(false)

function openPegawaiModal() {
  showPegawaiModal.value = true
  if (masterPegawai.value.length === 0) {
    fetchMasterPegawai()
  }
}

async function fetchMasterPegawai() {
  try {
    const { data } = await apiClient.get('/karyawan')
    masterPegawai.value = data.karyawans || []
  } catch (err) {
    console.error('Failed to load master pegawai:', err)
  }
}

const uniquePegawaiDepts = computed(() => {
  const set = new Set()
  masterPegawai.value.forEach(k => {
    if (k.departemen) set.add(k.departemen)
  })
  return Array.from(set).sort()
})

const deptFilterOptions = computed(() => [
  { value: '', label: l('-- All Work Units --', '-- Seluruh Unit Kerja --') },
  ...uniquePegawaiDepts.value.map(d => ({ value: d, label: d }))
])

const filteredMasterPegawai = computed(() => {
  let list = masterPegawai.value
  if (filterPegawaiDept.value) {
    list = list.filter(k => k.departemen === filterPegawaiDept.value)
  }
  if (searchPegawai.value) {
    const q = searchPegawai.value.toLowerCase()
    list = list.filter(k =>
      (k.nik && k.nik.toLowerCase().includes(q)) ||
      (k.nama && k.nama.toLowerCase().includes(q)) ||
      (k.departemen && k.departemen.toLowerCase().includes(q)) ||
      (k.jabatan && k.jabatan.toLowerCase().includes(q)) ||
      (k.kantor_cabang && k.kantor_cabang.toLowerCase().includes(q))
    )
  }
  return list
})

function isPegawaiEnrolledInDetail(k) {
  return trainingClass.value?.enrollments?.some(e =>
    (e.nik && k.nik && e.nik.toLowerCase() === k.nik.toLowerCase()) ||
    (e.participant_name && k.nama && e.participant_name.toLowerCase() === k.nama.toLowerCase())
  )
}

function toggleSelectPegawai(k) {
  if (isPegawaiEnrolledInDetail(k)) return
  const id = k.karyawan_id
  const idx = selectedPegawaiIds.value.indexOf(id)
  if (idx >= 0) {
    selectedPegawaiIds.value.splice(idx, 1)
  } else {
    selectedPegawaiIds.value.push(id)
  }
}

function selectAllFilteredPegawai() {
  const available = filteredMasterPegawai.value.filter(k => !isPegawaiEnrolledInDetail(k))
  const allSelected = available.length > 0 && available.every(k => selectedPegawaiIds.value.includes(k.karyawan_id))
  if (allSelected) {
    selectedPegawaiIds.value = []
  } else {
    selectedPegawaiIds.value = available.map(k => k.karyawan_id)
  }
}

async function handleEnrollSelectedPegawai() {
  if (!selectedPegawaiIds.value.length) return
  isEnrollingPegawai.value = true
  try {
    const selected = masterPegawai.value.filter(k => selectedPegawaiIds.value.includes(k.karyawan_id))
    const payload = {
      participants: selected.map(k => ({
        user_id: k.user?.id || k.karyawan_id,
        nik: k.nik,
        name: k.nama,
        department: k.departemen,
        branch: k.kantor_cabang || 'Kantor Pusat Sudirman',
        position: k.jabatan || 'Staff'
      }))
    }
    await apiClient.post(`/classes/${props.classId}/enroll`, payload)
    showPegawaiModal.value = false
    selectedPegawaiIds.value = []
    actionFeedback.value = {
      type: 'success',
      message: l(
        `${selected.length} participants from Employee Master have been enrolled in this class batch.`,
        `${selected.length} peserta dari Master Pegawai berhasil didaftarkan ke angkatan kelas ini.`
      )
    }
    fetchClassDetail()
  } catch (err) {
    console.error('Failed to enroll pegawai:', err)
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to enroll participants from employee master.', 'Gagal mendaftarkan peserta dari master pegawai.')
    }
  } finally {
    isEnrollingPegawai.value = false
  }
}

async function fetchClassDetail() {
  loading.value = true
  try {
    const { data } = await apiClient.get(`/classes/${props.classId}`)
    trainingClass.value = data.class
    classStats.value = data.stats || {}
    availableNominations.value = data.available_program_participants || []
    classL1Form.value = {
      instructor_rating: data.class_l1_evaluation?.instructor_rating ?? '',
      material_rating: data.class_l1_evaluation?.material_rating ?? '',
      committee_rating: data.class_l1_evaluation?.committee_rating ?? '',
      feedback_notes: data.class_l1_evaluation?.feedback_notes ?? ''
    }
    initClassL1QuestionRatings(data.class_l1_evaluation)

    // Select first session by default
    if (data.class?.sessions?.length && !selectedSessionId.value) {
      selectedSessionId.value = data.class.sessions[0].id
    }

    initAttendanceState()
    initScoreState()
  } catch (err) {
    console.error('Failed to load class detail:', err)
    actionFeedback.value = {
      type: 'error',
      message: l('Failed to load class batch details. Ensure the ID is valid.', 'Gagal memuat rincian angkatan kelas. Pastikan ID data valid.')
    }
  } finally {
    loading.value = false
  }
}

function initAttendanceState() {
  if (!trainingClass.value) return
  const currentSessId = selectedSessionId.value
  const records = {}

  trainingClass.value.enrollments?.forEach(e => {
    const existingAtt = currentSessId
      ? e.attendances?.find(a => a.class_session_id === currentSessId)
      : (e.attendances?.find(a => a.class_session_id === null) || e.attendances?.[0])
    records[e.id] = {
      status: existingAtt?.status || 'HADIR',
      check_in_time: existingAtt?.check_in_time || '08:15 WIB',
      notes: existingAtt?.notes || ''
    }
  })
  attendanceRecords.value = records
}

function initScoreState() {
  if (!trainingClass.value) return
  const records = {}
  trainingClass.value.enrollments?.forEach(e => {
    records[e.id] = {
      pre_test_score: e.pre_test_score !== null && e.pre_test_score !== undefined ? e.pre_test_score : '',
      post_test_score: e.post_test_score !== null && e.post_test_score !== undefined ? e.post_test_score : '',
      task_score: e.task_score !== null && e.task_score !== undefined ? e.task_score : '',
      eval_instructor_rating: e.eval_instructor_rating ?? '',
      eval_material_rating: e.eval_material_rating ?? '',
      eval_committee_rating: e.eval_committee_rating ?? '',
      eval_notes: e.eval_notes || ''
    }
  })
  scoreRecords.value = records
}

function formatSessionDate(dateStr) {
  if (!dateStr) return '-'
  const isoDay = String(dateStr).substring(0, 10)
  const parsed = new Date(`${isoDay}T00:00:00`)
  if (Number.isNaN(parsed.getTime())) return isoDay
  return new Intl.DateTimeFormat(locale.value === 'en' ? 'en-US' : 'id-ID', {
    day: '2-digit',
    month: 'short',
    year: 'numeric'
  }).format(parsed)
}

function onSessionChange(sessId) {
  selectedSessionId.value = sessId
  initAttendanceState()
}

const currentSession = computed(() => {
  return trainingClass.value?.sessions?.find(s => s.id === selectedSessionId.value)
})

const sessionSelectOptions = computed(() =>
  (trainingClass.value?.sessions || []).map(s => {
    const formattedDate = formatSessionDate(s.session_date)
    const titlePart = s.topic || s.session_name || l('Training Session', 'Sesi Pelatihan')
    return {
      value: s.id,
      label: `${l('Session', 'Sesi')} ${s.session_number} — ${titlePart} (${formattedDate})`,
      subLabel: `${formattedDate} • ${s.start_time || '08:30'} - ${s.end_time || '16:30'} WIB`
    }
  })
)

// Current Session Attendance Summary
const currentSessionStats = computed(() => {
  const records = Object.values(attendanceRecords.value)
  const total = records.length
  if (!total) return { total: 0, hadir: 0, izin: 0, sakit: 0, alpa: 0, pct: 0 }
  const hadir = records.filter(r => r.status === 'HADIR').length
  const izin = records.filter(r => r.status === 'IZIN').length
  const sakit = records.filter(r => r.status === 'SAKIT').length
  const alpa = records.filter(r => r.status === 'ALPA').length
  return {
    total,
    hadir,
    izin,
    sakit,
    alpa,
    pct: Math.round((hadir / total) * 100)
  }
})

function formatAttendanceShort(status) {
  if (status === 'HADIR') return l('PRS', 'HAD')
  if (status === 'IZIN') return l('EXC', 'IZN')
  if (status === 'SAKIT') return l('SCK', 'SKT')
  if (status === 'ALPA') return l('ABS', 'ALP')
  return status?.substring(0, 3) || '-'
}

// Quick Mark All Present for Class
async function handleQuickMarkAllPresent() {
  isSavingAttendance.value = true
  actionFeedback.value = { type: '', message: '' }
  try {
    await apiClient.post(`/classes/${props.classId}/attendance/quick-all`, {
      session_id: selectedSessionId.value || null
    })
    actionFeedback.value = { type: 'success', message: l('All participants in this class have been marked as present.', 'Seluruh peserta kelas ini berhasil ditandai hadir.') }
    // Update local state
    Object.keys(attendanceRecords.value).forEach(k => {
      attendanceRecords.value[k].status = 'HADIR'
      attendanceRecords.value[k].check_in_time = '08:15 WIB'
    })
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to mark all participants present.', 'Gagal menandai seluruh hadir.')
    }
  } finally {
    isSavingAttendance.value = false
  }
}

// Save Class Attendance
async function handleSaveAttendance() {
  const ok = await confirmAction({
    title: l('Save Attendance?', 'Simpan Presensi?'),
    message: l('Are you sure you want to save participant attendance records?', 'Apakah Anda yakin ingin menyimpan data kehadiran peserta?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  isSavingAttendance.value = true
  actionFeedback.value = { type: '', message: '' }
  try {
    const payload = {
      session_id: selectedSessionId.value || null,
      attendances: Object.entries(attendanceRecords.value).map(([enrollmentId, att]) => ({
        enrollment_id: parseInt(enrollmentId),
        status: att.status,
        check_in_time: att.check_in_time,
        notes: att.notes
      }))
    }
    await apiClient.post(`/classes/${props.classId}/attendance`, payload)
    actionFeedback.value = { type: 'success', message: l('Session attendance records have been saved.', 'Presensi sesi berhasil disimpan.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save attendance records.', 'Gagal menyimpan presensi.')
    }
  } finally {
    isSavingAttendance.value = false
  }
}

// Class-Level Kirkpatrick L1 Evaluation (DB Evaluasi: per Class ID + Per-Question 1-4 Scale)
const isSavingClassL1 = ref(false)
const classL1Form = ref({
  instructor_rating: '',
  material_rating: '',
  committee_rating: '',
  feedback_notes: ''
})
const classL1QuestionRatings = ref({})

function normalizeEvalBucket(category) {
  const c = String(category || '').trim().toLowerCase()
  if (c.includes('materi') || c.includes('material')) return 'material'
  if (c.includes('pengajar') || c.includes('trainer') || c.includes('instructor')) return 'instructor'
  return 'committee'
}

function initClassL1QuestionRatings(savedEval) {
  const cfg = trainingClass.value?.evaluation_config || []
  const ratings = {}
  const counters = { material: 0, instructor: 0, committee: 0 }

  cfg.forEach((item, idx) => {
    const key = item.id || idx
    const bucket = normalizeEvalBucket(item.category)
    const bIdx = counters[bucket]++

    let savedVal = null
    if (bucket === 'material' && Array.isArray(savedEval?.material_scores)) {
      savedVal = savedEval.material_scores[bIdx] ?? null
    } else if (bucket === 'instructor' && Array.isArray(savedEval?.instructor_scores)) {
      savedVal = savedEval.instructor_scores[bIdx] ?? null
    } else if (bucket === 'committee' && Array.isArray(savedEval?.committee_scores)) {
      savedVal = savedEval.committee_scores[bIdx] ?? null
    }

    ratings[key] = savedVal !== null && savedVal !== undefined ? Number(savedVal) : ''
  })

  classL1QuestionRatings.value = ratings
}

function onClassL1QuestionRated(key, val) {
  classL1QuestionRatings.value[key] = val
  const cfg = trainingClass.value?.evaluation_config || []
  const buckets = { material: [], instructor: [], committee: [] }

  cfg.forEach((item, idx) => {
    const k = item.id || idx
    const score = Number(classL1QuestionRatings.value[k])
    if (score >= 1 && score <= 4) {
      buckets[normalizeEvalBucket(item.category)].push(score)
    }
  })

  const avg = (arr) => arr.length ? Number((arr.reduce((a, b) => a + b, 0) / arr.length).toFixed(2)) : ''
  if (buckets.material.length) classL1Form.value.material_rating = avg(buckets.material)
  if (buckets.instructor.length) classL1Form.value.instructor_rating = avg(buckets.instructor)
  if (buckets.committee.length) classL1Form.value.committee_rating = avg(buckets.committee)
}

async function handleSaveClassL1() {
  const ok = await confirmAction({
    title: l('Save Class Evaluation?', 'Simpan Evaluasi Kelas?'),
    message: l('Are you sure you want to save this class L1 evaluation?', 'Apakah Anda yakin ingin menyimpan evaluasi L1 kelas ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  isSavingClassL1.value = true
  actionFeedback.value = { type: '', message: '' }
  try {
    const cfg = trainingClass.value?.evaluation_config || []
    const materialScores = []
    const instructorScores = []
    const committeeScores = []

    cfg.forEach((item, idx) => {
      const k = item.id || idx
      const val = Number(classL1QuestionRatings.value[k])
      if (val >= 1 && val <= 4) {
        const bucket = normalizeEvalBucket(item.category)
        if (bucket === 'material') materialScores.push(val)
        else if (bucket === 'instructor') instructorScores.push(val)
        else committeeScores.push(val)
      }
    })

    await apiClient.post(`/classes/${props.classId}/evaluation/class-l1`, {
      instructor_rating: classL1Form.value.instructor_rating !== '' ? Number(classL1Form.value.instructor_rating) : null,
      material_rating: classL1Form.value.material_rating !== '' ? Number(classL1Form.value.material_rating) : null,
      committee_rating: classL1Form.value.committee_rating !== '' ? Number(classL1Form.value.committee_rating) : null,
      material_scores: materialScores.length ? materialScores : null,
      instructor_scores: instructorScores.length ? instructorScores : null,
      committee_scores: committeeScores.length ? committeeScores : null,
      feedback_notes: classL1Form.value.feedback_notes || null
    })
    actionFeedback.value = { type: 'success', message: l('Class-level L1 evaluation (DB Evaluasi) has been saved.', 'Evaluasi L1 tingkat kelas (DB Evaluasi) berhasil disimpan.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save class L1 evaluation.', 'Gagal menyimpan evaluasi L1 kelas.')
    }
  } finally {
    isSavingClassL1.value = false
  }
}

// Save Exam Scores & Evaluation
async function handleSaveScores() {
  const ok = await confirmAction({
    title: l('Save Exam Scores?', 'Simpan Nilai Ujian?'),
    message: l('Are you sure you want to save participant exam scores and completion statuses?', 'Apakah Anda yakin ingin menyimpan nilai ujian dan status kelulusan peserta?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  isSavingScores.value = true
  actionFeedback.value = { type: '', message: '' }
  try {
    const payload = {
      scores: Object.entries(scoreRecords.value).map(([enrollmentId, s]) => ({
        enrollment_id: parseInt(enrollmentId),
        pre_test_score: s.pre_test_score !== '' && s.pre_test_score !== null ? parseFloat(s.pre_test_score) : null,
        post_test_score: s.post_test_score !== '' && s.post_test_score !== null ? parseFloat(s.post_test_score) : null,
        task_score: s.task_score !== '' && s.task_score !== null ? parseFloat(s.task_score) : null,
        eval_instructor_rating: s.eval_instructor_rating !== '' && s.eval_instructor_rating !== null ? Number(s.eval_instructor_rating) : null,
        eval_material_rating: s.eval_material_rating !== '' && s.eval_material_rating !== null ? Number(s.eval_material_rating) : null,
        eval_committee_rating: s.eval_committee_rating !== '' && s.eval_committee_rating !== null ? Number(s.eval_committee_rating) : null,
        eval_notes: s.eval_notes || null
      }))
    }
    await apiClient.post(`/classes/${props.classId}/evaluation/scores`, payload)
    actionFeedback.value = { type: 'success', message: l('Exam scores and evaluations have been saved.', 'Nilai evaluasi berhasil disimpan.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to save evaluation scores.', 'Gagal menyimpan nilai evaluasi.')
    }
  } finally {
    isSavingScores.value = false
  }
}

// Attendance CSV / Excel Import Modal (Download Template -> Upload & Parse -> Preview -> Apply & Save)
const showAttendanceImportModal = ref(false)
const attendanceImportFileName = ref('')
const attendanceImportError = ref('')
const attendanceImportPreview = ref([])
const attendanceImportUnmatched = ref([])

function openAttendanceImportModal() {
  attendanceImportFileName.value = ''
  attendanceImportError.value = ''
  attendanceImportPreview.value = []
  attendanceImportUnmatched.value = []
  showAttendanceImportModal.value = true
}

function normalizeAttendanceStatus(raw) {
  const s = String(raw || '').trim().toUpperCase()
  if (['HADIR', 'PRESENT', 'PRS', 'H', 'ATTEND', 'ATTENDED'].includes(s)) return 'HADIR'
  if (['IZIN', 'EXCUSED', 'EXC', 'I', 'DISPENSASI', 'PERMIT'].includes(s)) return 'IZIN'
  if (['SAKIT', 'SICK', 'SCK', 'S'].includes(s)) return 'SAKIT'
  if (['ALPA', 'ALPHA', 'ABSENT', 'ABS', 'A', 'TIDAK HADIR'].includes(s)) return 'ALPA'
  return ''
}

async function downloadAttendanceTemplate(format = 'xlsx') {
  const XLSX = await import('xlsx')
  const c = trainingClass.value
  const classCode = c?.class_code || 'CLS-2026-001'
  const sessionNum = currentSession.value?.session_number || 1
  const defaultTime = currentSession.value?.start_time ? `${currentSession.value.start_time} WIB` : '08:30 WIB'
  const enrollments = c?.enrollments || []

  const header = ['NIK', 'Participant Name', 'Status', 'Check-In Time', 'Notes']
  const rows = enrollments.length > 0
    ? enrollments.map(e => [
        e.nik || e.user?.nik || '',
        e.participant_name || e.user?.name || '',
        attendanceRecords.value[e.id]?.status || 'HADIR',
        attendanceRecords.value[e.id]?.check_in_time || defaultTime,
        attendanceRecords.value[e.id]?.notes || ''
      ])
    : [
        ['BWS-001', 'Contoh Peserta 1', 'HADIR', defaultTime, ''],
        ['BWS-002', 'Contoh Peserta 2', 'IZIN', '', 'Surat Tugas Cabang']
      ]

  const wb = XLSX.utils.book_new()
  const ws = XLSX.utils.aoa_to_sheet([header, ...rows])
  ws['!cols'] = [{ wch: 16 }, { wch: 30 }, { wch: 14 }, { wch: 16 }, { wch: 30 }]
  XLSX.utils.book_append_sheet(wb, ws, 'Attendance')

  const fileName = `Template_Presensi_${classCode}_Sesi${sessionNum}`
  if (format === 'csv') {
    const csv = XLSX.utils.sheet_to_csv(ws)
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${fileName}.csv`
    a.click()
    URL.revokeObjectURL(url)
    return
  }

  const wsRef = XLSX.utils.aoa_to_sheet([
    ['Status', 'Keterangan'],
    ['HADIR', 'Peserta hadir mengikuti sesi'],
    ['IZIN', 'Peserta izin / dispensasi tugas'],
    ['SAKIT', 'Peserta sakit'],
    ['ALPA', 'Peserta tidak hadir tanpa keterangan']
  ])
  wsRef['!cols'] = [{ wch: 14 }, { wch: 40 }]
  XLSX.utils.book_append_sheet(wb, wsRef, 'Allowed Status')
  XLSX.writeFile(wb, `${fileName}.xlsx`)
}

function handleAttendanceFileChange(event) {
  const file = event.target.files?.[0]
  if (!file) return
  attendanceImportFileName.value = file.name
  attendanceImportError.value = ''
  attendanceImportPreview.value = []
  attendanceImportUnmatched.value = []

  const reader = new FileReader()
  reader.onload = async (e) => {
    try {
      const XLSX = await import('xlsx')
      const data = new Uint8Array(e.target.result)
      const wb = XLSX.read(data, { type: 'array' })
      const sheetName = wb.SheetNames.find(n => n.toLowerCase().includes('attendance')) || wb.SheetNames[0]
      const ws = wb.Sheets[sheetName]
      const raw = XLSX.utils.sheet_to_json(ws, { defval: '' })

      if (!raw || raw.length === 0) {
        attendanceImportError.value = l('File is empty or has no attendance rows.', 'File kosong atau tidak memiliki baris presensi.')
        return
      }

      const enrollments = trainingClass.value?.enrollments || []
      const byNik = new Map()
      const byName = new Map()
      enrollments.forEach(enr => {
        const nik = String(enr.nik || enr.user?.nik || '').trim().toUpperCase()
        const name = String(enr.participant_name || enr.user?.name || '').trim().toUpperCase()
        if (nik) byNik.set(nik, enr)
        if (name) byName.set(name, enr)
      })

      const matched = []
      const unmatched = []

      raw.forEach((row, idx) => {
        const norm = {}
        Object.entries(row).forEach(([k, v]) => {
          norm[String(k).trim().toLowerCase().replace(/[^a-z0-9]/g, '')] = v
        })

        const nikVal = String(norm.nik || '').trim()
        const nameVal = String(norm.participantname || norm.nama || norm.name || '').trim()
        const rawStatus = norm.status || norm.statuspresensi || norm.kehadiran || ''
        const status = normalizeAttendanceStatus(rawStatus)
        const checkIn = String(norm.checkintime || norm.jammasuk || norm.checkin || '').trim()
        const notes = String(norm.notes || norm.catatan || norm.dispensasi || '').trim()

        if (!nikVal && !nameVal) return

        const enrollment = byNik.get(nikVal.toUpperCase()) || byName.get(nameVal.toUpperCase())
        if (!enrollment) {
          unmatched.push({ row: idx + 2, nik: nikVal || '-', name: nameVal || '-' })
          return
        }

        if (!status) {
          unmatched.push({
            row: idx + 2,
            nik: nikVal || enrollment.nik || '-',
            name: `${enrollment.participant_name || enrollment.user?.name} (${l('Invalid status', 'Status tidak valid')}: "${rawStatus}")`
          })
          return
        }

        matched.push({
          enrollment_id: enrollment.id,
          nik: enrollment.nik || enrollment.user?.nik || '-',
          name: enrollment.participant_name || enrollment.user?.name || '-',
          status,
          check_in_time: checkIn || (status === 'HADIR' ? (attendanceRecords.value[enrollment.id]?.check_in_time || '08:30 WIB') : ''),
          notes
        })
      })

      if (matched.length === 0 && unmatched.length === 0) {
        attendanceImportError.value = l('No valid attendance columns found (expected NIK, Status).', 'Kolom presensi tidak ditemukan (pastikan ada kolom NIK dan Status).')
        return
      }

      attendanceImportPreview.value = matched
      attendanceImportUnmatched.value = unmatched
    } catch (err) {
      attendanceImportError.value = err.message || l('Failed to parse attendance file.', 'Gagal membaca file presensi.')
    }
  }
  reader.readAsArrayBuffer(file)
}

async function applyAttendanceImport() {
  if (attendanceImportPreview.value.length === 0) return
  attendanceImportPreview.value.forEach(item => {
    if (!attendanceRecords.value[item.enrollment_id]) {
      attendanceRecords.value[item.enrollment_id] = { status: 'HADIR', check_in_time: '08:30 WIB', notes: '' }
    }
    attendanceRecords.value[item.enrollment_id].status = item.status
    attendanceRecords.value[item.enrollment_id].check_in_time = item.check_in_time
    attendanceRecords.value[item.enrollment_id].notes = item.notes
  })
  showAttendanceImportModal.value = false
  await handleSaveAttendance()
}

// Excel LD Part Import (Download Template -> Parse -> Dry-Run Preview -> Submit)
const showExcelImportModal = ref(false)
const excelFileName = ref('')
const excelParseError = ref('')
const excelRawRows = ref([])
const excelPreviewData = ref(null)
const isPreviewingExcel = ref(false)
const isSubmittingExcel = ref(false)

// List Evl Detail Modal per Participant
const showEvalDetailModal = ref(false)
const selectedEvalDetailParticipant = ref(null)

function openParticipantEvalDetail(enrollment) {
  selectedEvalDetailParticipant.value = enrollment
  showEvalDetailModal.value = true
}

function openExcelImportModal() {
  excelFileName.value = ''
  excelParseError.value = ''
  excelRawRows.value = []
  excelPreviewData.value = null
  showExcelImportModal.value = true
}

async function downloadLdPartTemplate() {
  const XLSX = await import('xlsx')
  const c = trainingClass.value
  const classCode = c?.class_code || 'CLS-2026-001'
  const trainingTitle = c?.program?.title || 'Banking Training Program'

  const header = [
    'Class ID',
    'Attendence Remarks',
    'NIK',
    'Nama',
    'Position',
    'Working Unit',
    'Nama Training',
    'Pre Test',
    'Post Test'
  ]

  const rows = (c?.enrollments || []).map(e => [
    classCode,
    e.attendance_remark || (e.attendance_status === 'PRESENT' ? 'Present' : 'Present'),
    e.nik || e.user?.nik || '',
    e.participant_name || e.user?.name || '',
    e.position || 'Staff',
    e.department || 'Operations',
    trainingTitle,
    e.pre_test_score !== null && e.pre_test_score !== undefined ? Number(e.pre_test_score) : '',
    e.post_test_score !== null && e.post_test_score !== undefined ? Number(e.post_test_score) : ''
  ])

  if (rows.length === 0) {
    rows.push([
      classCode,
      'Present',
      'BWS-2024-0045',
      'Rina Kartika',
      'Teller',
      'Cabang Bandung',
      trainingTitle,
      60,
      85
    ])
  }

  const wsMain = XLSX.utils.aoa_to_sheet([header, ...rows])
  wsMain['!cols'] = [
    { wch: 20 },
    { wch: 20 },
    { wch: 16 },
    { wch: 26 },
    { wch: 22 },
    { wch: 24 },
    { wch: 36 },
    { wch: 10 },
    { wch: 10 }
  ]

  const wsParam = XLSX.utils.aoa_to_sheet([
    ['Attendence Remarks', 'Invitation Point', 'Point Add', 'Notes'],
    ['Present', 1, 1, 'Attended class session'],
    ['Absent', 1, 0, 'Unexcused absence'],
    ['Absent - Busy', 1, 0, 'Busy / Unapproved absence'],
    ['Absent - Sick', 0, 0, 'With medical / sick note'],
    ['Absent - Maternity', 0, 0, 'Confirmed maternity leave'],
    ['Absent - Business', 0, 0, 'Confirmed official business duty']
  ])
  wsParam['!cols'] = [{ wch: 22 }, { wch: 18 }, { wch: 12 }, { wch: 32 }]

  const wb = XLSX.utils.book_new()
  XLSX.utils.book_append_sheet(wb, wsMain, 'LD Part')
  XLSX.utils.book_append_sheet(wb, wsParam, 'Parameter')
  XLSX.writeFile(wb, `LD_Part_${classCode}.xlsx`)
}

async function downloadLdPartCsvTemplate() {
  const XLSX = await import('xlsx')
  const c = trainingClass.value
  const classCode = c?.class_code || 'CLS-2026-001'
  const trainingTitle = c?.program?.title || 'Banking Training Program'
  const header = ['Class ID', 'Attendence Remarks', 'NIK', 'Nama', 'Position', 'Working Unit', 'Nama Training', 'Pre Test', 'Post Test']
  const rows = (c?.enrollments || []).map(e => [
    classCode,
    e.attendance_remark || (e.attendance_status === 'PRESENT' ? 'Present' : 'Present'),
    e.nik || e.user?.nik || '',
    e.participant_name || e.user?.name || '',
    e.position || 'Staff',
    e.department || 'Operations',
    trainingTitle,
    e.pre_test_score !== null && e.pre_test_score !== undefined ? Number(e.pre_test_score) : '',
    e.post_test_score !== null && e.post_test_score !== undefined ? Number(e.post_test_score) : ''
  ])
  if (rows.length === 0) {
    rows.push([classCode, 'Present', 'BWS-2024-0045', 'Rina Kartika', 'Teller', 'Cabang Bandung', trainingTitle, 60, 85])
  }
  const ws = XLSX.utils.aoa_to_sheet([header, ...rows])
  const csvContent = XLSX.utils.sheet_to_csv(ws)
  const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `LD_Part_${classCode}.csv`
  document.body.appendChild(link)
  link.click()
  document.body.removeChild(link)
  URL.revokeObjectURL(url)
}

function normalizeHeaderKey(key) {
  return String(key || '').toLowerCase().replace(/[^a-z0-9]/g, '')
}

async function handleExcelFileUpload(event) {
  const file = event?.target?.files?.[0]
  if (!file) return

  excelFileName.value = file.name
  excelParseError.value = ''
  excelRawRows.value = []
  excelPreviewData.value = null
  isPreviewingExcel.value = true

  try {
    const XLSX = await import('xlsx')
    const buffer = await file.arrayBuffer()
    const wb = XLSX.read(buffer, { type: 'array' })
    const preferredSheet = wb.SheetNames.find(n => n.toLowerCase().includes('ld part')) || wb.SheetNames[0]
    const sheet = wb.Sheets[preferredSheet]
    const rawObjects = XLSX.utils.sheet_to_json(sheet, { defval: '' })

    const mappedRows = []
    for (const raw of rawObjects) {
      const normalized = {}
      Object.entries(raw).forEach(([k, v]) => {
        normalized[normalizeHeaderKey(k)] = v
      })

      const nik = String(normalized.nik ?? normalized.nip ?? '').trim()
      if (!nik) continue

      const rawPre = normalized.pretest ?? normalized.tesawal ?? normalized.prescore
      const rawPost = normalized.posttest ?? normalized.tesakhir ?? normalized.postscore

      const preVal = rawPre === '' || rawPre === null || rawPre === undefined ? null : Number(rawPre)
      const postVal = rawPost === '' || rawPost === null || rawPost === undefined ? null : Number(rawPost)

      if ((preVal !== null && Number.isNaN(preVal)) || (postVal !== null && Number.isNaN(postVal))) {
        throw new Error(l(`Invalid test score number for NIK ${nik}.`, `Format nilai tes tidak valid pada NIK ${nik}.`))
      }

      mappedRows.push({
        nik,
        name: String(normalized.nama ?? normalized.name ?? normalized.namalengkap ?? '').trim(),
        position: String(normalized.position ?? normalized.jabatan ?? '').trim(),
        working_unit: String(normalized.workingunit ?? normalized.unitkerja ?? normalized.department ?? normalized.divisi ?? '').trim(),
        attendance_remark: String(normalized.attendenceremarks ?? normalized.attendanceremarks ?? normalized.kehadiran ?? 'Present').trim(),
        pre_test_score: preVal,
        post_test_score: postVal
      })
    }

    if (mappedRows.length === 0) {
      excelParseError.value = l('No valid rows containing NIK were found in the uploaded sheet.', 'Tidak ada baris valid berisi NIK pada file yang diunggah.')
      return
    }

    excelRawRows.value = mappedRows
    const { data } = await apiClient.post(`/classes/${props.classId}/import-participants`, {
      dry_run: true,
      rows: mappedRows
    })
    excelPreviewData.value = data
  } catch (err) {
    excelParseError.value = err.response?.data?.message || err.message || l('Failed to parse or preview uploaded Excel file.', 'Gagal membaca atau mempratinjau file Excel.')
  } finally {
    isPreviewingExcel.value = false
  }
}

async function handleConfirmExcelImport() {
  if (!excelRawRows.value.length) return
  isSubmittingExcel.value = true
  excelParseError.value = ''
  try {
    const { data } = await apiClient.post(`/classes/${props.classId}/import-participants`, {
      dry_run: false,
      rows: excelRawRows.value
    })
    showExcelImportModal.value = false
    actionFeedback.value = {
      type: 'success',
      message: l(
        `Excel import completed: ${data.summary?.created || 0} added, ${data.summary?.updated || 0} updated.`,
        `Impor Excel berhasil: ${data.summary?.created || 0} ditambahkan, ${data.summary?.updated || 0} diperbarui.`
      )
    }
    await fetchClassDetail()
  } catch (err) {
    excelParseError.value = err.response?.data?.message || l('Failed to import participant records.', 'Gagal mengimpor data peserta.')
  } finally {
    isSubmittingExcel.value = false
  }
}

// Generate Certificates for Eligible Participants
async function handleGenerateCertificates() {
  isGeneratingCertificates.value = true
  actionFeedback.value = { type: '', message: '' }
  try {
    await apiClient.post(`/classes/${props.classId}/certificates/generate`)
    actionFeedback.value = { type: 'success', message: l('Eligible participant e-certificates have been issued.', 'E-sertifikat peserta yang memenuhi syarat berhasil diterbitkan.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to issue certificates.', 'Gagal menerbitkan sertifikat.')
    }
  } finally {
    isGeneratingCertificates.value = false
  }
}

// Checker Approval
async function handleCheckerDecision(decision) {
  const isApprove = decision === 'APPROVE'
  const ok = await confirmAction({
    title: isApprove ? l('Approve Class Batch?', 'Setujui Angkatan Kelas?') : l('Reject / Revise Class Batch?', 'Tolak / Revisi Angkatan Kelas?'),
    message: l('Are you sure you want to submit this class authorization decision?', 'Apakah Anda yakin ingin mengirimkan keputusan otorisasi kelas ini?'),
    confirmText: l('Yes, Submit', 'Ya, Kirim'),
    variant: isApprove ? 'primary' : 'danger'
  })
  if (!ok) return

  try {
    await apiClient.post(`/classes/${props.classId}/approve`, {
      decision: decision,
      checker_notes: l(
        `Authorized by Checker: ${auth.user?.name || 'HC Learning Head'}`,
        `Disetujui oleh Verifikator: ${auth.user?.name || 'HC Learning Head'}`
      )
    })
    actionFeedback.value = { type: 'success', message: l('Class batch authorization decision has been processed.', 'Keputusan otorisasi angkatan kelas berhasil diproses.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to process class batch authorization.', 'Gagal memproses otorisasi angkatan kelas.')
    }
  }
}

// Enroll Selected Nominations
async function handleEnrollSelectedNominations() {
  if (!selectedNominationIds.value.length) return
  const participantsToEnroll = availableNominations.value
    .filter(n => selectedNominationIds.value.includes(n.id))
    .map(n => ({
      nik: n.nik,
      name: n.name,
      department: n.department,
      branch: n.branch,
      position: n.position
    }))

  try {
    await apiClient.post(`/classes/${props.classId}/enroll`, {
      participants: participantsToEnroll
    })
    actionFeedback.value = { type: 'success', message: l('Selected nominations have been enrolled into this class batch.', 'Peserta nominasi terpilih berhasil ditambahkan ke angkatan kelas.') }
    showAddParticipantModal.value = false
    selectedNominationIds.value = []
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to enroll participants.', 'Gagal menambahkan peserta.')
    }
  }
}

// Remove Participant
async function handleRemoveParticipant(enrollmentId) {
  const ok = await confirmAction({
    title: l('Remove Participant?', 'Hapus Peserta?'),
    message: l('Are you sure you want to remove this participant from the class batch?', 'Apakah Anda yakin ingin menghapus peserta ini dari angkatan kelas?'),
    confirmText: l('Yes, Remove', 'Ya, Hapus'),
    variant: 'danger'
  })
  if (!ok) return
  try {
    await apiClient.delete(`/classes/${props.classId}/enroll/${enrollmentId}`)
    actionFeedback.value = { type: 'success', message: l('Participant has been removed from this batch.', 'Peserta berhasil dihapus dari angkatan.') }
    await fetchClassDetail()
  } catch (err) {
    actionFeedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to remove participant.', 'Gagal menghapus peserta.')
    }
  }
}

onMounted(() => {
  fetchClassDetail()
})
</script>

<template>
  <div class="flex flex-col gap-6 w-full pb-16">

    <!-- Loading State -->
    <div v-if="loading" class="bg-white rounded-3xl p-12 text-center border border-gray-100 shadow-2xs">
      <div class="inline-block animate-spin w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full mb-3"></div>
      <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading class batch operational data...', 'Memuat data operasional angkatan kelas...') }}</p>
    </div>

    <template v-else-if="trainingClass">
      
      <!-- Standard Subpage Header (Navigation & Actions) -->
      <SubpageHeader
        :back-label="$l('Back to Class List', 'Kembali ke Daftar Kelas')"
        :title="trainingClass.batch_name"
        :subtitle="$l(`Program: ${trainingClass.program?.title || ''} • ${trainingClass.program?.category || ''} • Method: ${trainingClass.method || ''}`, `Program: ${trainingClass.program?.title || ''} • ${trainingClass.program?.category || ''} • Metode: ${trainingClass.method || ''}`)"
        :badge="trainingClass.class_code"
        :status-badge="trainingClass.dual_control_status === 'APPROVED' ? $l('Authorized by Checker', 'Terotorisasi Verifikator') : trainingClass.dual_control_status === 'PENDING_CHECKER' ? $l('Pending Checker Authorization', 'Menunggu Otorisasi Verifikator') : trainingClass.dual_control_status"
        :status-class="trainingClass.dual_control_status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
        @back="emit('back')"
      >
        <template #actions>
          <div v-if="trainingClass.dual_control_status === 'PENDING_CHECKER'" class="flex items-center gap-2">
            <button
              @click="handleCheckerDecision('APPROVED')"
              class="px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer"
            >
              <Check class="w-3.5 h-3.5" />
              <span>{{ $l('Authorize (Approve)', 'Otorisasi (Setujui)') }}</span>
            </button>
            <button
              @click="handleCheckerDecision('REJECTED')"
              class="px-3.5 py-2 rounded-full bg-rose-50 hover:bg-rose-100 text-rose-700 text-xs font-bold transition cursor-pointer"
            >
              {{ $l('Reject', 'Tolak') }}
            </button>
          </div>

          <button
            @click="fetchClassDetail"
            class="w-9 h-9 rounded-full bg-white hover:bg-gray-100 text-gray-600 flex items-center justify-center transition border border-gray-200 cursor-pointer shadow-2xs"
            :title="$l('Refresh Data', 'Segarkan Data')"
          >
            <RotateCcw class="w-4 h-4" />
          </button>
        </template>
      </SubpageHeader>

      <!-- KPI Ribbon & Navigation Tabs Card -->
      <div class="bg-white p-5 rounded-3xl border border-gray-100 shadow-2xs space-y-4">

        <!-- Metric KPI Ribbon Strip -->
        <div class="grid grid-cols-2 md:grid-cols-5 gap-3 pt-3 border-t border-gray-100 text-xs">
          <div class="bg-blue-50/50 p-3 rounded-2xl border border-blue-100/60">
            <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Participant Capacity', 'Kapasitas Peserta') }}</span>
            <span class="text-base font-extrabold text-[#002855]">
              {{ trainingClass.enrollments?.length || 0 }} / {{ isUnlimitedClass ? $l('Unlimited', 'Tanpa Batas') : `${trainingClass.max_quota} ${$l('Seats', 'Kursi')}` }}
            </span>
          </div>

          <div class="bg-purple-50/50 p-3 rounded-2xl border border-purple-100/60">
            <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Delivery Method', 'Metode Pelaksanaan') }}</span>
            <span class="text-base font-extrabold text-purple-800">
              {{ trainingClass.method || 'OFFLINE' }}
            </span>
          </div>

          <div class="bg-emerald-50/50 p-3 rounded-2xl border border-emerald-100/60">
            <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Average Attendance', 'Rata-rata Kehadiran') }}</span>
            <span class="text-base font-extrabold text-emerald-700 font-mono">
              {{ classStats.avg_attendance_pct || 0 }}%
            </span>
          </div>

          <div class="bg-amber-50/50 p-3 rounded-2xl border border-amber-100/60">
            <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Skill Gain (Δ%)', 'Peningkatan Kompetensi (Δ%)') }}</span>
            <span class="text-base font-extrabold text-amber-700 font-mono">
              +{{ classStats.competency_gain_pct || 0 }}%
            </span>
          </div>

          <div class="bg-teal-50/50 p-3 rounded-2xl border border-teal-100/60">
            <span class="text-[10px] text-gray-500 block font-medium">{{ $l('Participant Pass Rate', 'Kelulusan Peserta') }}</span>
            <span class="text-base font-extrabold text-teal-800 font-mono">
              {{ classStats.passed_count || 0 }} {{ $l('Passed', 'Lulus') }} ({{ classStats.pass_rate_pct || 0 }}%)
            </span>
          </div>
        </div>

        <!-- Sub-Tab Navigation Header -->
        <div class="flex items-center gap-2 pt-2 border-t border-gray-100 overflow-x-auto">
          <button
            @click="activeSubTab = 'attendance'"
            class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
            :class="activeSubTab === 'attendance' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
          >
            <Clock class="w-3.5 h-3.5" />
            <span>{{ $l('Attendance Module', 'Modul Kehadiran') }}</span>
          </button>

          <button
            @click="activeSubTab = 'evaluation'"
            class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
            :class="activeSubTab === 'evaluation' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
          >
            <Award class="w-3.5 h-3.5" />
            <span>{{ $l('Class Evaluation & Exams', 'Evaluasi Hasil Kelas & Ujian') }}</span>
            <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeSubTab === 'evaluation' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
              {{ $l('Pass:', 'Lulus:') }} {{ trainingClass.passing_grade || 70 }}
            </span>
          </button>

          <button
            @click="activeSubTab = 'overview'"
            class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
            :class="activeSubTab === 'overview' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
          >
            <BookOpen class="w-3.5 h-3.5" />
            <span>{{ $l('Overview', 'Ikhtisar Kelas') }}</span>
          </button>

          <button
            @click="activeSubTab = 'roster'"
            class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 shrink-0 cursor-pointer"
            :class="activeSubTab === 'roster' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-100'"
          >
            <Users class="w-3.5 h-3.5" />
            <span>{{ $l('Participant Roster', 'Daftar Peserta') }}</span>
            <span class="px-1.5 py-0.2 rounded-full text-[10px]" :class="activeSubTab === 'roster' ? 'bg-white/20 text-white' : 'bg-gray-200 text-gray-700'">
              {{ trainingClass.enrollments?.length || 0 }}
            </span>
          </button>
        </div>

      </div>

      <!-- Action Feedback Alert -->
      <div v-if="actionFeedback.message" class="p-4 rounded-2xl text-xs font-semibold flex items-center justify-between shadow-2xs"
        :class="actionFeedback.type === 'error' ? 'bg-rose-50 border border-rose-200 text-rose-700' : 'bg-emerald-50 border border-emerald-200 text-emerald-800'">
        <div class="flex items-center gap-2.5">
          <AlertCircle v-if="actionFeedback.type === 'error'" class="w-4 h-4 shrink-0" />
          <CheckCircle2 v-else class="w-4 h-4 shrink-0" />
          <span>{{ actionFeedback.message }}</span>
        </div>
        <button @click="actionFeedback.message = ''" class="font-bold text-sm cursor-pointer">&times;</button>
      </div>

      <!-- ============================================================== -->
      <!-- TAB 1: MODUL KEHADIRAN (ATTENDANCE TRACKING) -->
      <!-- ============================================================== -->
      <div v-if="activeSubTab === 'attendance'" class="flex flex-col gap-5">
        
        <!-- Class Attendance Action Bar & Stats -->
        <div class="bg-white p-4 rounded-3xl border border-gray-100 shadow-2xs flex flex-col md:flex-row items-stretch md:items-center justify-between gap-4">
          <div class="flex items-center gap-2 flex-wrap">
            <span class="px-3 py-1 rounded-xl bg-emerald-50 text-emerald-700 text-xs font-extrabold">
              {{ currentSessionStats.hadir }} {{ $l('Present', 'Hadir') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-amber-50 text-amber-700 text-xs font-extrabold">
              {{ currentSessionStats.izin }} {{ $l('Excused', 'Izin') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-blue-50 text-blue-700 text-xs font-extrabold">
              {{ currentSessionStats.sakit }} {{ $l('Sick', 'Sakit') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-rose-50 text-rose-700 text-xs font-extrabold">
              {{ currentSessionStats.alpa }} {{ $l('Absent', 'Alpa') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-purple-50 text-purple-700 text-xs font-black font-mono">
              {{ currentSessionStats.pct }}%
            </span>
          </div>

          <!-- Quick Actions -->
          <div class="flex items-center gap-2 shrink-0 w-full md:w-auto justify-end flex-wrap">
            <button
              type="button"
              :disabled="isSavingAttendance"
              @click="openAttendanceImportModal"
              class="px-3.5 py-2 rounded-full bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer disabled:opacity-50"
            >
              <FileSpreadsheet class="w-3.5 h-3.5" />
              <span>{{ $l('Import CSV / Excel', 'Impor CSV / Excel') }}</span>
            </button>

            <button
              type="button"
              :disabled="isSavingAttendance"
              @click="handleQuickMarkAllPresent"
              class="px-3.5 py-2 rounded-full bg-emerald-50 hover:bg-emerald-100 text-emerald-800 text-xs font-bold transition flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
            >
              <CheckCircle2 class="w-3.5 h-3.5" />
              <span>{{ $l('Mark All Present', 'Tandai Semua Hadir') }}</span>
            </button>

            <button
              type="button"
              :disabled="isSavingAttendance"
              @click="handleSaveAttendance"
              class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer disabled:opacity-50"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isSavingAttendance ? $l('Saving...', 'Menyimpan...') : $l('Save Session Attendance', 'Simpan Presensi Sesi Ini') }}</span>
            </button>
          </div>
        </div>

        <!-- Selected Session Header Info & Stats -->
        <div v-if="currentSession" class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
          <div>
            <div class="flex items-center gap-2 text-xs">
              <span class="font-bold text-[#0067AC]">{{ $l('Session', 'Sesi') }} {{ currentSession.session_number }}</span>
              <span class="text-gray-300">•</span>
              <span class="text-gray-500">{{ formatSessionDate(currentSession.session_date) }}</span>
              <span class="text-gray-300">•</span>
              <span class="font-mono text-gray-600">{{ currentSession.start_time }} - {{ currentSession.end_time }} WIB</span>
            </div>
            <h3 class="text-base font-extrabold text-[#002855] mt-1">{{ currentSession.session_name }}</h3>
            <p class="text-xs text-gray-500 mt-0.5">{{ currentSession.topic || $l('BWS Training Material', 'Materi Pelatihan BWS') }}</p>
          </div>

          <!-- Session Breakdown Badges -->
          <div class="flex items-center gap-2 shrink-0">
            <span class="px-3 py-1 rounded-xl bg-emerald-50 text-emerald-700 text-xs font-extrabold">
              {{ currentSessionStats.hadir }} {{ $l('Present', 'Hadir') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-amber-50 text-amber-700 text-xs font-extrabold">
              {{ currentSessionStats.izin }} {{ $l('Excused', 'Izin') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-blue-50 text-blue-700 text-xs font-extrabold">
              {{ currentSessionStats.sakit }} {{ $l('Sick', 'Sakit') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-rose-50 text-rose-700 text-xs font-extrabold">
              {{ currentSessionStats.alpa }} {{ $l('Absent', 'Alpa') }}
            </span>
            <span class="px-3 py-1 rounded-xl bg-purple-50 text-purple-700 text-xs font-black font-mono">
              {{ currentSessionStats.pct }}%
            </span>
          </div>
        </div>

        <!-- Attendance Participant Input Table -->
        <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex items-center justify-between pb-2 border-b border-gray-100">
            <div>
              <h4 class="text-sm font-extrabold text-[#002855]">{{ $l('Participant Attendance Sheet', 'Daftar Presensi Peserta Diklat') }}</h4>
              <p class="text-[11px] text-gray-500">{{ $l('Select attendance status for participants in the active session.', 'Pilih status kehadiran peserta untuk sesi yang sedang aktif.') }}</p>
            </div>
            <span class="text-xs text-gray-400 font-medium">
              {{ $l('Total:', 'Total:') }} {{ trainingClass.enrollments?.length || 0 }} {{ $l('Participants', 'Peserta') }}
            </span>
          </div>

          <div class="overflow-x-auto border border-gray-100 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
                <tr>
                  <th class="py-2.5 px-3 w-10 text-center">No</th>
                  <th class="py-2.5 px-3">{{ $l('Employee Name & NIK', 'Nama Pegawai & NIK') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Division / Work Unit', 'Divisi / Unit Kerja') }}</th>
                  <th class="py-2.5 px-3 w-64 text-center">{{ $l('Attendance Status', 'Status Presensi') }}</th>
                  <th class="py-2.5 px-3 w-32">{{ $l('Check-In Time', 'Jam Masuk') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Notes / Dispensation', 'Catatan / Dispensasi') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 text-gray-700">
                <tr
                  v-for="(e, idx) in trainingClass.enrollments"
                  :key="e.id"
                  class="hover:bg-gray-50/50"
                  :class="attendanceRecords[e.id]?.status === 'HADIR' ? 'bg-emerald-50/15' : attendanceRecords[e.id]?.status === 'ALPA' ? 'bg-rose-50/20' : ''"
                >
                  <td class="py-2.5 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
                  <td class="py-2.5 px-3">
                    <p class="font-bold text-gray-900">{{ e.participant_name || e.user?.name || $l('BWS Participant', 'Peserta BWS') }}</p>
                    <p class="font-mono text-[10px] text-gray-400">{{ e.nik || e.user?.nik || '-' }}</p>
                  </td>
                  <td class="py-2.5 px-3 text-gray-600">
                    <p>{{ e.department || e.user?.department || 'Operations' }}</p>
                    <p class="text-[10px] text-gray-400">{{ e.position || e.user?.role_name || '-' }}</p>
                  </td>

                  <!-- Status Selector Buttons -->
                  <td class="py-2.5 px-3">
                    <div class="flex items-center justify-center gap-1">
                      <button
                        type="button"
                        @click="attendanceRecords[e.id].status = 'HADIR'"
                        class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                        :class="attendanceRecords[e.id]?.status === 'HADIR' ? 'bg-emerald-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-emerald-50'"
                      >
                        {{ $l('Present', 'Hadir') }}
                      </button>
                      <button
                        type="button"
                        @click="attendanceRecords[e.id].status = 'IZIN'"
                        class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                        :class="attendanceRecords[e.id]?.status === 'IZIN' ? 'bg-amber-500 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-amber-50'"
                      >
                        {{ $l('Excused', 'Izin') }}
                      </button>
                      <button
                        type="button"
                        @click="attendanceRecords[e.id].status = 'SAKIT'"
                        class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                        :class="attendanceRecords[e.id]?.status === 'SAKIT' ? 'bg-blue-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-blue-50'"
                      >
                        {{ $l('Sick', 'Sakit') }}
                      </button>
                      <button
                        type="button"
                        @click="attendanceRecords[e.id].status = 'ALPA'"
                        class="px-2.5 py-1 rounded-lg text-[11px] font-bold transition cursor-pointer"
                        :class="attendanceRecords[e.id]?.status === 'ALPA' ? 'bg-rose-600 text-white shadow-2xs' : 'bg-gray-100 text-gray-600 hover:bg-rose-50'"
                      >
                        {{ $l('Absent', 'Alpa') }}
                      </button>
                    </div>
                  </td>

                  <td class="py-2.5 px-3">
                    <input
                      type="text"
                      v-model="attendanceRecords[e.id].check_in_time"
                      placeholder="08:15 WIB"
                      class="w-full bg-white border border-gray-200 rounded-xl px-2 py-1 text-xs text-center font-mono text-gray-800 focus:outline-none focus:border-[#0067AC]"
                    />
                  </td>

                  <td class="py-2.5 px-3">
                    <input
                      type="text"
                      v-model="attendanceRecords[e.id].notes"
                      :placeholder="$l('Notes / assignment letter...', 'Catatan / surat tugas...')"
                      class="w-full bg-white border border-gray-200 rounded-xl px-2.5 py-1 text-xs text-gray-800 focus:outline-none focus:border-[#0067AC]"
                    />
                  </td>
                </tr>
                <tr v-if="!trainingClass.enrollments?.length">
                  <td colspan="6" class="py-8 text-center text-gray-400">
                    {{ $l('No participants enrolled in this batch yet. Open the "Participant Roster" tab to enroll participants.', 'Belum ada peserta terdaftar dalam angkatan ini. Buka tab "Daftar Peserta" untuk mendaftarkan peserta.') }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Attendance Summary Table -->
        <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-3">
          <div class="flex items-center justify-between pb-2 border-b border-gray-100">
            <div>
              <h4 class="text-sm font-extrabold text-[#002855]">{{ $l('Class Attendance Summary', 'Rekapitulasi Kehadiran Peserta') }}</h4>
              <p class="text-[11px] text-gray-500">{{ $l('Minimum attendance requirement for certification is ≥ 80%.', 'Syarat minimal kelulusan sertifikasi adalah kehadiran ≥ 80%.') }}</p>
            </div>
            <span class="text-xs font-bold text-[#0067AC]">
              {{ classStats.eligible_for_cert_count || 0 }} / {{ trainingClass.enrollments?.length || 0 }} {{ $l('Eligible ≥ 80%', 'Memenuhi Syarat ≥ 80%') }}
            </span>
          </div>

          <div class="overflow-x-auto border border-gray-100 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
                <tr>
                  <th class="py-2.5 px-3 w-10 text-center whitespace-nowrap">No</th>
                  <th class="py-2.5 px-3 min-w-[220px] whitespace-nowrap">{{ $l('Employee Name', 'Nama Pegawai') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Status', 'Status') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Attendance', 'Kehadiran') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Eligibility Status', 'Status Kelayakan') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 text-gray-700">
                <tr v-for="(e, idx) in trainingClass.enrollments" :key="e.id" class="hover:bg-gray-50/50">
                  <td class="py-2.5 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
                  <td class="py-2.5 px-3 font-bold text-gray-900 whitespace-nowrap">{{ e.participant_name || e.user?.name }}</td>
                  <td class="py-2.5 px-3 text-center whitespace-nowrap">
                    <span
                      class="inline-block px-2 py-0.5 rounded text-[10px] font-bold"
                      :class="e.attendances?.[0]?.status === 'HADIR' ? 'bg-emerald-100 text-emerald-800' : e.attendances?.[0]?.status === 'IZIN' ? 'bg-amber-100 text-amber-800' : e.attendances?.[0]?.status === 'SAKIT' ? 'bg-blue-100 text-blue-800' : 'bg-gray-100 text-gray-500'"
                    >
                      {{ formatAttendanceShort(e.attendances?.[0]?.status) }}
                    </span>
                  </td>
                  <td class="py-2.5 px-3 text-center font-mono font-black text-[#0067AC] whitespace-nowrap">
                    {{ e.attendance_percentage || 0 }}%
                  </td>
                  <td class="py-2.5 px-3 text-center whitespace-nowrap">
                    <span
                      class="inline-block px-2.5 py-0.5 rounded-full text-[10px] font-bold whitespace-nowrap"
                      :class="e.attendance_percentage >= 80 ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-rose-50 text-rose-700 border border-rose-200'"
                    >
                      {{ e.attendance_percentage >= 80 ? $l('Eligible', 'Memenuhi Syarat') : $l('Not Eligible', 'Belum Memenuhi') }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

      </div>

      <!-- ============================================================== -->
      <!-- TAB 2: EVALUASI HASIL KELAS & UJIAN (EVALUATION MODULE) -->
      <!-- ============================================================== -->
      <div v-if="activeSubTab === 'evaluation'" class="flex flex-col gap-5">
        
        <!-- Evaluation Top Banner & Controls -->
        <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
          <div>
            <div class="flex items-center gap-2">
              <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-[#EBF4FC] text-[#0067AC] uppercase tracking-wider">
                {{ $l('Kirkpatrick Model L1 & L2', 'Model Kirkpatrick L1 & L2') }}
              </span>
              <span class="text-xs text-gray-400">• {{ $l('BWS Evaluation Standard', 'Standar Evaluasi BWS') }}</span>
            </div>
            <h3 class="text-base font-extrabold text-[#002855] mt-1">
              {{ $l('Learning Outcome Evaluation & Pass Certification', 'Evaluasi Hasil Belajar & Pengesahan Kelulusan') }}
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">
              <template v-if="$locale === 'en'">
                Minimum passing grade: <strong class="text-emerald-700">{{ trainingClass.passing_grade || 70 }} points</strong> (Post-Test &ge; {{ trainingClass.passing_grade || 70 }} Pass). Kirkpatrick L1 scale: 1–4.
              </template>
              <template v-else>
                Batas nilai kelulusan: <strong class="text-emerald-700">{{ trainingClass.passing_grade || 70 }} poin</strong> (Tes Akhir &ge; {{ trainingClass.passing_grade || 70 }} Lulus). Skala evaluasi L1: 1–4.
              </template>
            </p>
          </div>

          <div class="flex items-center gap-2 flex-wrap shrink-0">
            <button
              type="button"
              @click="openExcelImportModal"
              class="px-4 py-2 rounded-full bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer"
            >
              <FileSpreadsheet class="w-3.5 h-3.5" />
              <span>{{ $l('Import CSV / Excel', 'Impor CSV / Excel') }}</span>
            </button>

            <button
              type="button"
              :disabled="isGeneratingCertificates"
              @click="handleGenerateCertificates"
              class="px-4 py-2 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer disabled:opacity-50"
            >
              <Award class="w-3.5 h-3.5" />
              <span>{{ isGeneratingCertificates ? $l('Issuing...', 'Menerbitkan...') : $l('Issue E-Certificates', 'Terbitkan E-Sertifikat') }}</span>
            </button>

            <button
              type="button"
              :disabled="isSavingScores"
              @click="handleSaveScores"
              class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition flex items-center gap-1.5 shadow-sm cursor-pointer disabled:opacity-50"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isSavingScores ? $l('Saving...', 'Menyimpan...') : $l('Save Evaluation Scores', 'Simpan Nilai Evaluasi') }}</span>
            </button>
          </div>
        </div>

        <!-- Evaluation Statistics Ribbon -->
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-amber-50 text-amber-700 flex items-center justify-center font-bold">
              <HelpCircle class="w-5 h-5" />
            </div>
            <div>
              <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Pre-Test', 'Rata-rata Tes Awal') }}</p>
              <p class="text-xl font-extrabold text-gray-900 font-mono">{{ classStats.avg_pre_test || 0 }} <span class="text-xs text-gray-400 font-normal">/ 100</span></p>
            </div>
          </div>

          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
              <CheckCircle2 class="w-5 h-5" />
            </div>
            <div>
              <p class="text-[11px] text-gray-400 font-medium">{{ $l('Average Post-Test', 'Rata-rata Tes Akhir') }}</p>
              <p class="text-xl font-extrabold text-emerald-700 font-mono">{{ classStats.avg_post_test || 0 }} <span class="text-xs text-gray-400 font-normal">/ 100</span></p>
            </div>
          </div>

          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold">
              <TrendingUp class="w-5 h-5" />
            </div>
            <div>
              <p class="text-[11px] text-gray-400 font-medium">{{ $l('Competency Gain', 'Peningkatan Kompetensi') }}</p>
              <p class="text-xl font-extrabold text-[#0067AC] font-mono">+{{ classStats.competency_gain_pct || 0 }}%</p>
            </div>
          </div>

          <div class="bg-white rounded-2xl p-4 shadow-sm border border-gray-100 flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-purple-50 text-purple-700 flex items-center justify-center font-bold">
              <Star class="w-5 h-5" />
            </div>
            <div>
              <p class="text-[11px] text-gray-400 font-medium">{{ $l('L1 Evaluation Rating', 'Rating Evaluasi L1') }}</p>
              <p class="text-xl font-extrabold text-purple-700 font-mono">{{ classStats.avg_instructor_rating ?? '-' }} <span class="text-xs text-gray-400 font-normal">/ 4.0</span></p>
              <p v-if="classStats.avg_material_rating !== null || classStats.avg_committee_rating !== null" class="text-[10px] text-gray-400">
                M: {{ classStats.avg_material_rating ?? '-' }} &bull; KP: {{ classStats.avg_committee_rating ?? '-' }}
              </p>
            </div>
          </div>
        </div>

        <!-- Class-Level L1 Evaluation (DB Evaluasi - Scale 1-4) -->
        <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 pb-3 border-b border-gray-100">
            <div>
              <div class="flex items-center gap-2">
                <span class="text-[10px] font-bold px-2 py-0.5 rounded-full bg-purple-50 text-purple-700 uppercase tracking-wider">
                  DB Evaluasi • {{ $l('Class-Level L1', 'Evaluasi L1 Kelas') }}
                </span>
                <span class="font-mono text-[11px] font-bold text-[#0067AC]">{{ trainingClass.class_code }}</span>
              </div>
              <h4 class="text-sm font-extrabold text-[#002855] mt-1">
                {{ $l('Class Delivery Evaluation (Trainer, Material & Committee — Scale 1–4)', 'Evaluasi Penyelenggaraan Kelas (Pengajar, Materi & Panitia — Skala 1–4)') }}
              </h4>
              <p class="text-[11px] text-gray-500">
                {{ $l('Evaluated at Class Batch level in accordance with DB Evaluasi (averages combine admin entry and learner PWA responses).', 'Dinilai pada level Angkatan Kelas sesuai sheet DB Evaluasi (rata-rata menggabungkan input admin dan responden peserta PWA).') }}
              </p>
            </div>

            <button
              type="button"
              :disabled="isSavingClassL1"
              @click="handleSaveClassL1"
              class="px-4 py-2 rounded-full bg-purple-600 hover:bg-purple-700 text-white text-xs font-bold transition flex items-center gap-1.5 shadow-xs cursor-pointer disabled:opacity-50 shrink-0"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isSavingClassL1 ? $l('Saving...', 'Menyimpan...') : $l('Save Class L1 Evaluation', 'Simpan Evaluasi L1 Kelas') }}</span>
            </button>
          </div>

          <!-- Per-Question 1-4 Rating Scale (from Class Evaluation Config) -->
          <div v-if="trainingClass.evaluation_config?.length" class="space-y-2.5 pt-1">
            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] font-bold text-gray-500">
              <span>{{ $l('Questionnaire Items (Scale 1–4)', 'Daftar Pertanyaan Evaluasi (Skala 1–4)') }}</span>
              <span>{{ $l('Rating Scale: 1 (Poor) • 2 (Fair) • 3 (Good) • 4 (Excellent)', 'Skala Penilaian: 1 (Kurang) • 2 (Cukup) • 3 (Baik) • 4 (Sangat Baik)') }}</span>
            </div>

            <div class="space-y-2 divide-y divide-gray-100 text-xs border border-gray-100 rounded-2xl p-3 bg-[#f8fafc]/60">
              <div
                v-for="(q, idx) in trainingClass.evaluation_config"
                :key="q.id || idx"
                class="pt-2.5 first:pt-0 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3"
              >
                <div class="flex items-center gap-2.5 flex-1">
                  <span
                    class="px-2 py-0.5 rounded-md font-bold text-[10px] uppercase border shrink-0"
                    :class="normalizeEvalBucket(q.category) === 'material' ? 'bg-blue-50 text-[#0067AC] border-blue-200' : normalizeEvalBucket(q.category) === 'instructor' ? 'bg-amber-50 text-amber-700 border-amber-200' : 'bg-purple-50 text-purple-700 border-purple-200'"
                  >
                    {{ q.category }}
                  </span>
                  <span class="font-semibold text-gray-800">{{ $l(q.question_en || q.question, q.question_id || q.question) }}</span>
                </div>

                <div class="flex items-center gap-3 bg-white px-3 py-1.5 rounded-xl border border-gray-200 shrink-0">
                  <label
                    v-for="val in [1, 2, 3, 4]"
                    :key="val"
                    class="flex items-center gap-1 font-bold text-xs cursor-pointer"
                    :class="classL1QuestionRatings[q.id || idx] === val ? 'text-[#0067AC]' : 'text-gray-500'"
                  >
                    <input
                      type="radio"
                      :name="`class-l1-q-${q.id || idx}`"
                      :value="val"
                      :checked="classL1QuestionRatings[q.id || idx] === val"
                      @change="onClassL1QuestionRated(q.id || idx, val)"
                      class="w-3.5 h-3.5 text-[#0067AC] focus:ring-[#0067AC] cursor-pointer"
                    />
                    <span>{{ val }}</span>
                  </label>
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- Participant Score Input Table -->
        <div class="bg-white rounded-3xl p-5 border border-gray-100 shadow-2xs space-y-4">
          <div class="flex items-center justify-between pb-2 border-b border-gray-100">
            <div>
              <h4 class="text-sm font-extrabold text-[#002855]">{{ $l('Exam Scores & Completion Status Entry Table', 'Tabel Pengisian Nilai Ujian & Status Kelulusan') }}</h4>
              <p class="text-[11px] text-gray-500">{{ $l('Enter Pre-Test and Post-Test scores or import directly via LD Part Excel template.', 'Masukkan nilai Tes Awal dan Tes Akhir atau impor langsung melalui templat Excel LD Part.') }}</p>
            </div>
            <span class="text-xs font-bold text-emerald-700">
              {{ classStats.passed_count || 0 }} {{ $l('PASSED', 'LULUS') }} • {{ classStats.failed_count || 0 }} {{ $l('NOT PASSED', 'BELUM LULUS') }}
            </span>
          </div>

          <div class="overflow-x-auto border border-gray-100 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
                <tr>
                  <th class="py-2.5 px-3 w-10 text-center whitespace-nowrap">No</th>
                  <th class="py-2.5 px-3 min-w-[220px] whitespace-nowrap">{{ $l('Employee Name & NIK', 'Nama Pegawai & NIK') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Present (%)', 'Hadir (%)') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Pre-Test', 'Tes Awal') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Post-Test', 'Tes Akhir') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Final Score', 'Nilai Akhir') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Delta (Δ%)', 'Selisih (Δ%)') }}</th>
                  <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Completion Status', 'Status Kelulusan') }}</th>
                  <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('E-Certificate', 'E-Sertifikat') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 text-gray-700">
                <tr v-for="(e, idx) in trainingClass.enrollments" :key="e.id" class="hover:bg-gray-50/50">
                  <td class="py-2.5 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
                  <td class="py-2.5 px-3 min-w-[220px]">
                    <p class="font-bold text-gray-900 whitespace-nowrap">{{ e.participant_name || e.user?.name }}</p>
                    <p class="font-mono text-[10px] text-gray-400 whitespace-nowrap">
                      {{ e.nik || e.user?.nik || '-' }}<span v-if="e.participant_code"> • {{ e.participant_code }}</span>
                    </p>
                  </td>
                  <td class="py-2 px-3 text-center font-mono font-bold"
                    :class="e.attendance_percentage >= 80 ? 'text-emerald-700' : 'text-rose-600'">
                    {{ e.attendance_percentage || 0 }}%
                  </td>

                  <!-- Input Pre-Test -->
                  <td class="py-2 px-3 text-center">
                    <input
                      type="number"
                      min="0"
                      max="100"
                      v-model="scoreRecords[e.id].pre_test_score"
                      placeholder="-"
                      class="w-16 bg-white border border-gray-200 rounded-xl px-2 py-1 text-center font-mono text-xs font-bold text-gray-800 focus:outline-none focus:border-[#0067AC]"
                    />
                  </td>

                  <!-- Input Post-Test -->
                  <td class="py-2 px-3 text-center">
                    <input
                      type="number"
                      min="0"
                      max="100"
                      v-model="scoreRecords[e.id].post_test_score"
                      placeholder="-"
                      class="w-16 bg-white border border-gray-200 rounded-xl px-2 py-1 text-center font-mono text-xs font-bold text-[#0067AC] focus:outline-none focus:border-[#0067AC]"
                    />
                  </td>

                  <!-- Calculated Final Score -->
                  <td class="py-2 px-3 text-center font-mono font-black text-gray-900">
                    {{ e.final_score !== null ? e.final_score : '-' }}
                  </td>

                  <!-- Delta Gain % -->
                  <td class="py-2 px-3 text-center font-mono font-bold">
                    <span v-if="e.pre_test_score && e.post_test_score"
                      :class="Number(e.post_test_score) >= Number(e.pre_test_score) ? 'text-emerald-700' : 'text-rose-600'">
                      {{ Number(e.post_test_score) >= Number(e.pre_test_score) ? '+' : '' }}{{ Math.round(((Number(e.post_test_score) - Number(e.pre_test_score)) / Number(e.pre_test_score)) * 100) }}%
                    </span>
                    <span v-else class="text-gray-300">-</span>
                  </td>

                  <!-- Status Kelulusan Badge -->
                  <td class="py-2 px-3 text-center">
                    <span
                      class="px-2.5 py-1 rounded-full text-[10px] font-extrabold whitespace-nowrap"
                      :class="e.completion_status === 'PASSED' ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : e.completion_status === 'FAILED' ? 'bg-rose-50 text-rose-700 border border-rose-200' : 'bg-gray-100 text-gray-600'"
                    >
                      {{ e.completion_status === 'PASSED' ? $l('PASSED', 'LULUS') + ' (' + (e.grade || 'C') + ')' : e.completion_status === 'FAILED' ? $l('FAILED', 'TIDAK LULUS') : $l('Pending Exam', 'Belum Ujian') }}
                    </span>
                  </td>

                  <!-- Certificate Number & Evaluation Breakdown -->
                  <td class="py-2 px-3">
                    <div class="flex items-center justify-between gap-1.5">
                      <div v-if="e.certificate_number" class="flex items-center gap-1.5 text-[11px] font-mono text-emerald-700 font-bold">
                        <FileCheck2 class="w-3.5 h-3.5 shrink-0" />
                        <span class="truncate">{{ e.certificate_number }}</span>
                      </div>
                      <span v-else class="text-[10px] text-gray-400 italic whitespace-nowrap">{{ $l('Not issued yet', 'Belum terbit') }}</span>

                      <button
                        v-if="e.evaluation"
                        type="button"
                        @click="openParticipantEvalDetail(e)"
                        class="p-1 rounded-lg bg-purple-50 hover:bg-purple-600 text-purple-700 hover:text-white transition cursor-pointer shrink-0"
                        :title="$l('View List Evl Breakdown', 'Lihat Rincian List Evl')"
                      >
                        <Eye class="w-3.5 h-3.5" />
                      </button>
                    </div>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

      </div>

      <!-- ============================================================== -->
      <!-- TAB 3: IKHTISAR & JADWAL SESI (OVERVIEW) -->
      <!-- ============================================================== -->
      <div v-if="activeSubTab === 'overview'" class="grid grid-cols-1 md:grid-cols-3 gap-5">
        
        <!-- Left: Class Details & Schedule -->
        <div class="md:col-span-2 space-y-5">
          <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
            <h3 class="text-sm font-extrabold text-[#002855] pb-3 border-b border-gray-100">
              {{ $l('Batch Execution Details', 'Informasi Pelaksanaan Angkatan') }}
            </h3>

            <div class="grid grid-cols-2 gap-4 text-xs">
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Delivery Method', 'Metode Pelaksanaan') }}</span>
                <span class="font-bold text-gray-800 text-sm">{{ trainingClass.method }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Location / Room', 'Lokasi / Ruangan') }}</span>
                <span class="font-bold text-gray-800 text-sm">{{ trainingClass.location_or_url }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Schedule Dates', 'Jadwal Tanggal') }}</span>
                <span class="font-bold text-gray-800 text-sm">
                  {{ trainingClass.start_date?.substring(0, 10) }} {{ $l('to', 's/d') }} {{ trainingClass.end_date?.substring(0, 10) }}
                </span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Daily Schedule Hours', 'Jam Pelaksanaan Harian') }}</span>
                <span class="font-bold text-gray-800 text-sm">{{ trainingClass.daily_schedule || '08:30 - 16:30 WIB' }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Duration (Hours)', 'Durasi (Jam)') }}</span>
                <span class="font-bold text-[#0067AC] font-mono text-sm">{{ trainingClass.duration_hours ?? trainingClass.program?.duration_hours ?? 8 }} {{ $l('Hours', 'Jam') }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Total Days', 'Jumlah Hari (Day)') }}</span>
                <span class="font-bold text-gray-800 font-mono text-sm">{{ trainingClass.duration_days ?? 1 }} {{ $l('Days', 'Hari') }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Instructor / Trainer', 'Pengajar / Instruktur') }}</span>
                <span class="font-bold text-[#0067AC] text-sm">{{ trainingClass.trainer_name || $l('BWS Trainer Team', 'Tim Pengajar BWS') }}</span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Minimum Passing Grade', 'Nilai Minimum Kelulusan') }}</span>
                <span class="font-bold text-emerald-700 text-sm">{{ trainingClass.passing_grade || 70 }} {{ $l('Points Min.', 'Poin Minimal') }}</span>
              </div>
            </div>

            <div v-if="trainingClass.description" class="pt-3 border-t border-gray-100 text-xs">
              <span class="text-gray-400 block font-medium mb-1">{{ $l('Batch Syllabus Description:', 'Deskripsi Silabus Angkatan:') }}</span>
              <p class="text-gray-700 leading-relaxed">{{ trainingClass.description }}</p>
            </div>
          </div>

          <!-- Training Materials List -->
          <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
            <h3 class="text-sm font-extrabold text-[#002855] pb-3 border-b border-gray-100 flex items-center justify-between flex-wrap gap-2">
              <span class="flex items-center gap-2">
                <span>{{ $l('Training Materials', 'Daftar Materi Pelatihan') }}</span>
                <span
                  v-if="isUnlimitedClass"
                  class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-200 text-[10px] font-bold"
                >
                  {{ $l('Synced from Program (Open for All)', 'Sinkron dari Program (Open for All)') }}
                </span>
              </span>
              <span class="text-xs font-bold text-[#0067AC]">{{ trainingClass.sessions?.length || 0 }} {{ $l('Materials', 'Materi') }}</span>
            </h3>

            <div v-if="!trainingClass.sessions?.length" class="py-6 text-center text-xs text-gray-400 font-medium">
              {{ $l('No training materials have been added to this class yet.', 'Belum ada materi pelatihan yang ditambahkan untuk kelas ini.') }}
            </div>

            <div v-else class="divide-y divide-gray-100">
              <div
                v-for="(m, idx) in trainingClass.sessions"
                :key="m.id || idx"
                class="py-3 first:pt-0 last:pb-0 flex items-start justify-between gap-3 text-xs"
              >
                <div class="flex items-start gap-3">
                  <div class="w-8 h-8 rounded-xl bg-blue-50 text-[#0067AC] flex items-center justify-center font-bold font-mono shrink-0">
                    #{{ idx + 1 }}
                  </div>
                  <div>
                    <h4 class="font-bold text-gray-900 text-sm">{{ m.topic || m.session_name }}</h4>
                    <p class="text-gray-500 mt-0.5">
                      <span v-if="m.session_date">{{ $l('Date:', 'Tanggal:') }} {{ m.session_date.substring(0, 10) }} &bull; </span>
                      {{ $l('Facilitator:', 'Fasilitator:') }} {{ m.trainer_name || trainingClass.trainer_name || '-' }}
                    </p>
                  </div>
                </div>
                <a
                  v-if="m.location_or_url && m.location_or_url.includes('attachments')"
                  :href="m.location_or_url"
                  target="_blank"
                  rel="noopener"
                  class="px-3 py-1.5 rounded-xl bg-blue-50 hover:bg-blue-100 text-[#0067AC] text-[11px] font-bold transition shrink-0"
                >
                  {{ $l('View Module', 'Lihat Modul') }}
                </a>
              </div>
            </div>
          </div>
        </div>

        <!-- Right: Maker-Checker & Program Card -->
        <div class="space-y-5">
          <!-- Dual Control Card -->
          <div class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-3 text-xs">
            <h3 class="font-extrabold text-[#002855] pb-2 border-b border-gray-100 flex items-center gap-2">
              <Scale class="w-4 h-4 text-amber-600" />
              <span>{{ $l('Banking Dual-Control Authorization', 'Otorisasi Kontrol Ganda Perbankan') }}</span>
            </h3>

            <div class="space-y-2.5">
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Dual-Control Status', 'Status Kontrol Ganda') }}</span>
                <span class="font-bold text-sm" :class="trainingClass.dual_control_status === 'APPROVED' ? 'text-emerald-700' : 'text-amber-600'">
                  {{ trainingClass.dual_control_status === 'APPROVED' ? $l('APPROVED', 'DISETUJUI') : trainingClass.dual_control_status === 'PENDING_CHECKER' ? $l('PENDING CHECKER', 'MENUNGGU VERIFIKATOR') : trainingClass.dual_control_status }}
                </span>
              </div>
              <div>
                <span class="text-gray-400 block font-medium">{{ $l('Created by (Maker)', 'Dibuat oleh (Pembuat)') }}</span>
                <span class="font-semibold text-gray-800">{{ trainingClass.maker?.name || $l('HC Training Officer', 'Petugas Pelatihan HC') }}</span>
              </div>
              <div v-if="trainingClass.checker">
                <span class="text-gray-400 block font-medium">{{ $l('Approved by (Checker)', 'Disetujui oleh (Verifikator)') }}</span>
                <span class="font-semibold text-gray-800">{{ trainingClass.checker?.name }}</span>
              </div>
              <div v-if="trainingClass.checker_notes" class="p-3 rounded-xl bg-gray-50 border border-gray-100 text-[11px] text-gray-600">
                <strong>{{ $l('Checker Notes:', 'Catatan Verifikator:') }}</strong> {{ trainingClass.checker_notes }}
              </div>
            </div>
          </div>

          <!-- Program Parent Card -->
          <div v-if="trainingClass.program" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-3 text-xs">
            <h3 class="font-extrabold text-[#002855] pb-2 border-b border-gray-100 flex items-center gap-2">
              <BookOpen class="w-4 h-4 text-[#0067AC]" />
              <span>{{ $l('Parent Work Program', 'Program Kerja Induk') }}</span>
            </h3>

            <div>
              <span class="font-mono text-[#0067AC] font-bold">{{ trainingClass.program.program_code }}</span>
              <h4 class="font-bold text-gray-900 text-sm mt-0.5">{{ trainingClass.program.title }}</h4>
              <p class="text-gray-500 mt-1">{{ trainingClass.program.target_audience }}</p>
            </div>
          </div>
        </div>

      </div>

      <!-- ============================================================== -->
      <!-- TAB 4: DAFTAR PESERTA (ROSTER) -->
      <!-- ============================================================== -->
      <div v-if="activeSubTab === 'roster'" class="bg-white rounded-3xl p-6 border border-gray-100 shadow-2xs space-y-4">
        <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 pb-3 border-b border-gray-100">
          <div>
            <h3 class="text-sm font-extrabold text-[#002855]">{{ $l('Enrolled Participants (Batch Roster)', 'Daftar Peserta Terdaftar (Anggota Angkatan)') }}</h3>
            <p class="text-[11px] text-gray-500">
              {{ $l('Currently enrolled participants:', 'Total peserta terdaftar saat ini:') }}
              <strong>{{ trainingClass.enrollments?.length || 0 }}</strong>
              <template v-if="isUnlimitedClass">
                • <span class="font-bold text-emerald-700">{{ $l('Open for All — Unlimited Quota', 'Open for All — Kuota Tanpa Batas (Unlimited)') }}</span>
              </template>
              <template v-else>
                {{ $l('of quota', 'dari kuota') }} {{ trainingClass.max_quota }} {{ $l('seats.', 'kursi.') }}
              </template>
            </p>
          </div>

          <div class="flex items-center gap-2 flex-wrap">
            <button
              type="button"
              @click="openExcelImportModal"
              class="px-4 py-2 bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] rounded-xl text-xs font-bold transition flex items-center gap-1.5 shadow-2xs cursor-pointer"
            >
              <FileSpreadsheet class="w-3.5 h-3.5" />
              <span>{{ $l('Import CSV / Excel', 'Impor CSV / Excel') }}</span>
            </button>
            <button
              type="button"
              @click="openPegawaiModal"
              class="px-4 py-2 bg-[#0067AC] hover:bg-[#00528c] text-white rounded-xl text-xs font-bold transition flex items-center gap-1.5 shadow-xs cursor-pointer"
            >
              <UserPlus class="w-3.5 h-3.5" />
              <span>{{ $l('Add Participant', 'Tambah Peserta') }}</span>
            </button>
            <AppButton
              v-if="availableNominations.length"
              type="button"
              variant="outline"
              pill
              icon="plus"
              @click="showAddParticipantModal = true"
            >
              {{ $l('Add Nomination', 'Tambah Nominasi') }} ({{ availableNominations.length }})
            </AppButton>
          </div>
        </div>

        <div class="overflow-x-auto border border-gray-100 rounded-2xl">
          <table class="w-full text-left text-xs">
            <thead class="bg-gray-50/80 text-gray-600 font-bold border-b border-gray-100">
              <tr>
                <th class="py-2.5 px-3 w-10 text-center whitespace-nowrap">No</th>
                <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('NIK & Code', 'NIK & Kode') }}</th>
                <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Full Name & Position', 'Nama Lengkap & Jabatan') }}</th>
                <th class="py-2.5 px-3 whitespace-nowrap">{{ $l('Division / Work Unit', 'Divisi / Unit Kerja') }}</th>
                <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Attendance & Points', 'Kehadiran & Poin') }}</th>
                <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('E-Commitment', 'E-Komitmen') }}</th>
                <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Final Score', 'Nilai Akhir') }}</th>
                <th class="py-2.5 px-3 text-center whitespace-nowrap">{{ $l('Completion Status', 'Status Kelulusan') }}</th>
                <th class="py-2.5 px-3 w-16 text-center whitespace-nowrap">{{ $l('Action', 'Aksi') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 text-gray-700">
              <tr v-for="(e, idx) in trainingClass.enrollments" :key="e.id" class="hover:bg-gray-50/50">
                <td class="py-2 px-3 text-center text-gray-400">{{ idx + 1 }}</td>
                <td class="py-2 px-3">
                  <p class="font-mono font-bold text-[#0067AC]">{{ e.nik || e.user?.nik || '-' }}</p>
                  <p v-if="e.participant_code" class="font-mono text-[10px] text-gray-400">{{ e.participant_code }}</p>
                </td>
                <td class="py-2 px-3">
                  <p class="font-bold text-gray-900">{{ e.participant_name || e.user?.name }}</p>
                  <p class="text-[10px] text-gray-400">{{ e.position || e.user?.role_name || '-' }}</p>
                </td>
                <td class="py-2 px-3 text-gray-600">{{ e.department || e.user?.department || 'Operations' }}</td>
                <td class="py-2 px-3 text-center">
                  <p class="font-mono font-bold" :class="e.attendance_percentage >= 80 ? 'text-emerald-700' : 'text-rose-600'">
                    {{ e.attendance_percentage || 0 }}%
                  </p>
                  <p class="text-[10px] text-gray-500">
                    {{ e.attendance_remark || e.attendance_status || '-' }}
                    ({{ $l('Inv', 'Und') }}:{{ e.invitation_point ?? 1 }}/{{ $l('Add', 'Had') }}:{{ e.point_add ?? 0 }})
                  </p>
                  <div v-if="e.leave_status" class="mt-0.5 inline-flex items-center gap-1 px-1.5 py-0.5 rounded bg-amber-50 text-amber-800 border border-amber-200 text-[9px] font-bold">
                    <span>{{ e.leave_status }}</span>
                    <a
                      v-if="e.leave_attachment_url"
                      :href="e.leave_attachment_url"
                      target="_blank"
                      rel="noopener"
                      class="underline text-[#0067AC]"
                    >{{ $l('Doc', 'Surat') }}</a>
                  </div>
                </td>
                <td class="py-2 px-3 text-center">
                  <span
                    v-if="e.commitment_signed_at"
                    class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200"
                  >
                    {{ $l('Signed', 'Ditandatangani') }}
                  </span>
                  <span v-else class="text-[10px] text-gray-400">{{ $l('Pending', 'Menunggu') }}</span>
                </td>
                <td class="py-2 px-3 text-center font-mono font-black text-gray-900">
                  {{ e.final_score !== null ? e.final_score : '-' }}
                </td>
                <td class="py-2 px-3 text-center">
                  <span
                    class="px-2.5 py-0.5 rounded-full text-[10px] font-bold"
                    :class="e.completion_status === 'PASSED' ? 'bg-emerald-50 text-emerald-800' : e.completion_status === 'FAILED' ? 'bg-rose-50 text-rose-700' : 'bg-gray-100 text-gray-600'"
                  >
                    {{ e.completion_status === 'PASSED' ? $l('PASSED', 'LULUS') : e.completion_status === 'FAILED' ? $l('FAILED', 'TIDAK LULUS') : $l('In Progress', 'Sedang Berjalan') }}
                  </span>
                </td>
                <td class="py-2 px-3 text-center">
                  <button
                    type="button"
                    @click="handleRemoveParticipant(e.id)"
                    class="p-1 rounded-lg text-rose-500 hover:bg-rose-50 transition cursor-pointer"
                    :title="$l('Remove from Batch', 'Hapus dari Angkatan')"
                  >
                    <Trash2 class="w-3.5 h-3.5" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Modal: Import Presensi Kehadiran (CSV / Excel) -->
      <div v-if="showAttendanceImportModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity" @click="showAttendanceImportModal = false"></div>
        <div class="relative bg-white rounded-3xl max-w-3xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[90vh]">
          <div class="flex items-center justify-between pb-3 border-b border-gray-100 shrink-0">
            <div class="flex items-center gap-3">
              <div class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
                <FileSpreadsheet class="w-4 h-4" />
              </div>
              <div>
                <h3 class="font-extrabold text-sm text-[#002855]">
                  {{ $l('Import Session Attendance (CSV / Excel)', 'Impor Presensi Kehadiran Sesi (CSV / Excel)') }}
                </h3>
                <p class="text-[11px] text-gray-500">
                  {{ currentSession ? `${$l('Active Session:', 'Sesi Aktif:')} ${$l('Session', 'Sesi')} ${currentSession.session_number} — ${currentSession.session_name}` : '' }}
                </p>
              </div>
            </div>
            <button @click="showAttendanceImportModal = false" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer">
              <X class="w-4 h-4" />
            </button>
          </div>

          <!-- Step 1: Download Template -->
          <div class="bg-[#f8fafc] rounded-2xl p-4 border border-gray-200 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
            <div>
              <p class="text-xs font-extrabold text-[#002855]">
                {{ $l('Step 1: Download Attendance Template', 'Langkah 1: Unduh Templat Presensi') }}
              </p>
              <p class="text-[11px] text-gray-500">
                {{ $l('Template is pre-filled with enrolled participants. Allowed Status: HADIR, IZIN, SAKIT, ALPA.', 'Templat sudah berisi daftar peserta terdaftar. Status valid: HADIR, IZIN, SAKIT, ALPA.') }}
              </p>
            </div>
            <div class="flex items-center gap-2 shrink-0">
              <button
                type="button"
                @click="downloadAttendanceTemplate('xlsx')"
                class="px-3.5 py-2 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] text-[#0067AC] text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ $l('Template .xlsx', 'Templat .xlsx') }}</span>
              </button>
              <button
                type="button"
                @click="downloadAttendanceTemplate('csv')"
                class="px-3.5 py-2 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] text-gray-700 hover:text-[#0067AC] text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ $l('Template .csv', 'Templat .csv') }}</span>
              </button>
            </div>
          </div>

          <!-- Step 2: Upload File -->
          <label class="border-2 border-dashed border-gray-300 hover:border-[#0067AC] rounded-2xl p-5 flex flex-col items-center justify-center gap-2 cursor-pointer transition bg-gray-50/50">
            <Upload class="w-6 h-6 text-[#0067AC]" />
            <span class="text-xs font-bold text-gray-800">
              {{ attendanceImportFileName || $l('Step 2: Select .xlsx, .xls, or .csv attendance file', 'Langkah 2: Pilih file presensi .xlsx, .xls, atau .csv') }}
            </span>
            <span class="text-[10px] text-gray-400">
              {{ $l('Columns: NIK, Participant Name, Status (HADIR/IZIN/SAKIT/ALPA), Check-In Time, Notes', 'Kolom: NIK, Participant Name, Status (HADIR/IZIN/SAKIT/ALPA), Check-In Time, Notes') }}
            </span>
            <input type="file" accept=".xlsx,.xls,.csv" class="hidden" @change="handleAttendanceFileChange" />
          </label>

          <div v-if="attendanceImportError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2">
            <AlertCircle class="w-4 h-4 shrink-0" />
            <span>{{ attendanceImportError }}</span>
          </div>

          <div v-if="attendanceImportPreview.length > 0 || attendanceImportUnmatched.length > 0" class="flex-1 overflow-auto space-y-3">
            <div class="flex flex-wrap items-center gap-2 text-xs">
              <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 font-bold border border-emerald-200">
                {{ attendanceImportPreview.length }} {{ $l('Matched Participants', 'Peserta Cocok') }}
              </span>
              <span v-if="attendanceImportUnmatched.length > 0" class="px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 font-bold border border-amber-200">
                {{ attendanceImportUnmatched.length }} {{ $l('Skipped / Unmatched', 'Dilewati / Tidak Cocok') }}
              </span>
            </div>

            <div v-if="attendanceImportPreview.length > 0" class="border border-gray-200 rounded-2xl overflow-auto max-h-56">
              <table class="w-full text-left text-xs">
                <thead class="bg-gray-50 text-gray-600 font-bold border-b border-gray-200 sticky top-0">
                  <tr>
                    <th class="py-2 px-3 whitespace-nowrap">NIK</th>
                    <th class="py-2 px-3 whitespace-nowrap">{{ $l('Participant Name', 'Nama Peserta') }}</th>
                    <th class="py-2 px-3 text-center whitespace-nowrap">Status</th>
                    <th class="py-2 px-3 whitespace-nowrap">{{ $l('Check-In', 'Jam Masuk') }}</th>
                    <th class="py-2 px-3 whitespace-nowrap">{{ $l('Notes', 'Catatan') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-for="item in attendanceImportPreview" :key="item.enrollment_id">
                    <td class="py-2 px-3 font-mono text-[#0067AC] whitespace-nowrap">{{ item.nik }}</td>
                    <td class="py-2 px-3 font-bold text-gray-900 whitespace-nowrap">{{ item.name }}</td>
                    <td class="py-2 px-3 text-center whitespace-nowrap">
                      <span
                        class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                        :class="item.status === 'HADIR' ? 'bg-emerald-100 text-emerald-800' : item.status === 'IZIN' ? 'bg-amber-100 text-amber-800' : item.status === 'SAKIT' ? 'bg-blue-100 text-blue-800' : 'bg-rose-100 text-rose-800'"
                      >
                        {{ item.status }}
                      </span>
                    </td>
                    <td class="py-2 px-3 font-mono text-gray-600 whitespace-nowrap">{{ item.check_in_time || '-' }}</td>
                    <td class="py-2 px-3 text-gray-600">{{ item.notes || '-' }}</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div v-if="attendanceImportUnmatched.length > 0" class="p-3 rounded-xl bg-amber-50/70 border border-amber-200 text-[11px] text-amber-900 space-y-1">
              <p class="font-bold">{{ $l('Unmatched / Invalid Rows (will be skipped):', 'Baris Tidak Cocok / Tidak Valid (akan dilewati):') }}</p>
              <ul class="list-disc pl-4 space-y-0.5">
                <li v-for="(u, i) in attendanceImportUnmatched.slice(0, 5)" :key="i">
                  {{ $l('Row', 'Baris') }} {{ u.row }}: {{ u.nik }} — {{ u.name }}
                </li>
              </ul>
            </div>
          </div>

          <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100 shrink-0">
            <button
              type="button"
              @click="showAttendanceImportModal = false"
              class="px-4 py-2 rounded-full border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 cursor-pointer"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              type="button"
              :disabled="attendanceImportPreview.length === 0 || isSavingAttendance"
              @click="applyAttendanceImport"
              class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-40 flex items-center gap-1.5"
            >
              <Save class="w-3.5 h-3.5" />
              <span>{{ isSavingAttendance ? $l('Saving...', 'Menyimpan...') : $l('Apply & Save Attendance', 'Terapkan & Simpan Presensi') }}</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Modal: Excel LD Part Import & Pre/Post-Test Preview -->
      <div v-if="showExcelImportModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity" @click="showExcelImportModal = false"></div>
        <div class="relative bg-white rounded-3xl max-w-4xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[90vh]">
          <div class="flex items-center justify-between pb-3 border-b border-gray-100 shrink-0">
            <div class="flex items-center gap-3">
              <div class="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center font-bold">
                <FileSpreadsheet class="w-5 h-5" />
              </div>
              <div>
                <h3 class="font-extrabold text-sm text-[#002855]">
                  {{ $l('Import Participants & Pre/Post-Test (CSV / Excel)', 'Impor Peserta & Nilai Tes Awal/Akhir (CSV / Excel)') }}
                </h3>
                <p class="text-[11px] text-gray-500">
                  {{ $l('Download the standard LD Part template (.xlsx or .csv), fill participant scores & attendance remarks, then upload to preview before saving.', 'Unduh templat standar LD Part (.xlsx atau .csv), lengkapi nilai & keterangan kehadiran peserta, lalu unggah untuk pratinjau sebelum disimpan.') }}
                </p>
              </div>
            </div>
            <button @click="showExcelImportModal = false" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer">
              <X class="w-4 h-4" />
            </button>
          </div>

          <div class="flex flex-wrap items-center justify-between gap-3 bg-[#f8fafc] p-4 rounded-2xl border border-gray-200 text-xs shrink-0">
            <div>
              <p class="font-bold text-gray-800">{{ $l('Step 1: Download Batch Template (.xlsx / .csv)', 'Langkah 1: Unduh Templat Angkatan (.xlsx / .csv)') }}</p>
              <p class="text-[11px] text-gray-500 mt-0.5">{{ $l('Includes current class roster and valid Parameter attendance remark rules.', 'Sudah memuat daftar peserta kelas saat ini beserta aturan keterangan kehadiran.') }}</p>
            </div>
            <div class="flex items-center gap-2 flex-wrap">
              <button
                type="button"
                @click="downloadLdPartTemplate"
                class="px-3.5 py-2 rounded-xl bg-white hover:bg-blue-50 border border-[#0067AC]/30 text-[#0067AC] font-bold flex items-center gap-1.5 transition cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ $l('Download .xlsx', 'Unduh .xlsx') }}</span>
              </button>
              <button
                type="button"
                @click="downloadLdPartCsvTemplate"
                class="px-3.5 py-2 rounded-xl bg-white hover:bg-emerald-50 border border-emerald-200 text-emerald-700 font-bold flex items-center gap-1.5 transition cursor-pointer"
              >
                <Download class="w-3.5 h-3.5" />
                <span>{{ $l('Download .csv', 'Unduh .csv') }}</span>
              </button>
            </div>
          </div>

          <div class="border-2 border-dashed border-gray-300 hover:border-[#0067AC] rounded-2xl p-5 text-center transition shrink-0">
            <label class="cursor-pointer flex flex-col items-center gap-2">
              <Upload class="w-7 h-7 text-[#0067AC]" />
              <span class="text-xs font-bold text-gray-800">
                {{ excelFileName ? excelFileName : $l('Step 2: Select filled .xlsx / .xls / .csv file to preview', 'Langkah 2: Pilih file .xlsx / .xls / .csv yang telah diisi untuk pratinjau') }}
              </span>
              <span class="text-[11px] text-gray-400">
                {{ $l('Required column: NIK. Optional: Attendence Remarks, Nama, Position, Working Unit, Pre Test, Post Test.', 'Kolom wajib: NIK. Opsional: Attendence Remarks, Nama, Position, Working Unit, Pre Test, Post Test.') }}
              </span>
              <input
                type="file"
                accept=".xlsx,.xls,.csv"
                class="hidden"
                @change="handleExcelFileUpload"
              />
            </label>
          </div>

          <div v-if="excelParseError" class="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-center gap-2 shrink-0">
            <AlertCircle class="w-4 h-4 shrink-0" />
            <span>{{ excelParseError }}</span>
          </div>

          <div v-if="isPreviewingExcel" class="py-6 text-center text-xs text-gray-500 font-semibold">
            {{ $l('Validating uploaded rows against master employee database...', 'Memvalidasi baris unggahan terhadap data induk pegawai...') }}
          </div>

          <div v-if="excelPreviewData" class="flex-1 overflow-auto space-y-3">
            <div class="flex flex-wrap items-center gap-2 text-xs">
              <span class="px-2.5 py-1 rounded-full bg-blue-50 text-[#0067AC] font-bold">
                {{ $l('Total Rows:', 'Total Baris:') }} {{ excelPreviewData.summary?.total_rows || 0 }}
              </span>
              <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 font-bold">
                {{ $l('New:', 'Baru:') }} {{ excelPreviewData.summary?.created || 0 }} &bull; {{ $l('Update:', 'Perbarui:') }} {{ excelPreviewData.summary?.updated || 0 }}
              </span>
              <span class="px-2.5 py-1 rounded-full bg-amber-50 text-amber-800 font-bold">
                {{ $l('Pass:', 'Lulus:') }} {{ excelPreviewData.summary?.passed || 0 }} &bull; {{ $l('Fail:', 'Tidak Lulus:') }} {{ excelPreviewData.summary?.failed || 0 }}
              </span>
              <span v-if="excelPreviewData.summary?.unmatched_niks?.length" class="px-2.5 py-1 rounded-full bg-rose-50 text-rose-700 font-bold">
                {{ $l('Unmatched NIKs:', 'NIK Belum Terdaftar:') }} {{ excelPreviewData.summary.unmatched_niks.length }}
              </span>
            </div>

            <div class="overflow-x-auto border border-gray-200 rounded-2xl">
              <table class="w-full text-left text-[11px]">
                <thead class="bg-gray-50 text-gray-600 font-bold border-b border-gray-200">
                  <tr>
                    <th class="py-2 px-2.5">{{ $l('Mode', 'Aksi') }}</th>
                    <th class="py-2 px-2.5">NIK & {{ $l('Name', 'Nama') }}</th>
                    <th class="py-2 px-2.5">{{ $l('Attendance Remark', 'Keterangan Hadir') }}</th>
                    <th class="py-2 px-2.5 text-center">{{ $l('Inv/Add', 'Und/Had') }}</th>
                    <th class="py-2 px-2.5 text-center">Pre</th>
                    <th class="py-2 px-2.5 text-center">Post</th>
                    <th class="py-2 px-2.5 text-center">{{ $l('Result', 'Hasil') }}</th>
                  </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                  <tr v-for="(r, idx) in excelPreviewData.preview_rows" :key="idx">
                    <td class="py-1.5 px-2.5">
                      <span class="px-2 py-0.5 rounded-full text-[10px] font-bold" :class="r.action === 'CREATE' ? 'bg-emerald-50 text-emerald-700' : 'bg-blue-50 text-[#0067AC]'">
                        {{ r.action === 'CREATE' ? $l('New', 'Baru') : $l('Update', 'Ubah') }}
                      </span>
                    </td>
                    <td class="py-1.5 px-2.5">
                      <p class="font-bold text-gray-900">{{ r.name }}</p>
                      <p class="font-mono text-[10px] text-gray-400">
                        {{ r.nik }}
                        <span v-if="!r.matched_system_user" class="text-amber-600 font-semibold">({{ $l('External / Unmatched', 'Eksternal / Baru') }})</span>
                      </p>
                    </td>
                    <td class="py-1.5 px-2.5 text-gray-700">{{ r.attendance_remark }}</td>
                    <td class="py-1.5 px-2.5 text-center font-mono">{{ r.invitation_point }} / {{ r.point_add }}</td>
                    <td class="py-1.5 px-2.5 text-center font-mono">{{ r.pre_test_score ?? '-' }}</td>
                    <td class="py-1.5 px-2.5 text-center font-mono font-bold text-[#0067AC]">{{ r.post_test_score ?? '-' }}</td>
                    <td class="py-1.5 px-2.5 text-center">
                      <span
                        class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                        :class="r.completion_status === 'PASSED' ? 'bg-emerald-50 text-emerald-700' : r.completion_status === 'FAILED' ? 'bg-rose-50 text-rose-700' : 'bg-gray-100 text-gray-600'"
                      >
                        {{ r.completion_status === 'PASSED' ? $l('PASSED', 'LULUS') : r.completion_status === 'FAILED' ? $l('FAILED', 'TIDAK LULUS') : $l('Ongoing', 'Berjalan') }}
                      </span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>

          <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100 shrink-0">
            <button
              type="button"
              @click="showExcelImportModal = false"
              class="px-4 py-2 rounded-full border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 cursor-pointer"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              type="button"
              :disabled="!excelPreviewData || isSubmittingExcel"
              @click="handleConfirmExcelImport"
              class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-40 flex items-center gap-1.5"
            >
              <Check class="w-3.5 h-3.5" />
              <span>{{ isSubmittingExcel ? $l('Importing...', 'Mengimpor...') : $l('Confirm & Submit Import', 'Konfirmasi & Simpan Impor') }}</span>
            </button>
          </div>
        </div>
      </div>

      <!-- Modal: List Evl Detail Breakdown per Participant -->
      <div v-if="showEvalDetailModal && selectedEvalDetailParticipant?.evaluation" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs" @click="showEvalDetailModal = false"></div>
        <div class="relative bg-white rounded-3xl max-w-2xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 max-h-[85vh] overflow-y-auto">
          <div class="flex items-center justify-between pb-3 border-b border-gray-100">
            <div>
              <p class="text-[10px] font-bold uppercase tracking-wider text-[#0067AC]">
                {{ selectedEvalDetailParticipant.evaluation.evaluation_code || 'LIST EVL' }}
              </p>
              <h3 class="text-sm font-extrabold text-[#002855]">
                {{ $l('Course Evaluation Breakdown (1–4 Scale)', 'Rincian Evaluasi Pelatihan (Skala 1–4)') }}
              </h3>
              <p class="text-xs text-gray-500">
                {{ selectedEvalDetailParticipant.participant_name || selectedEvalDetailParticipant.user?.name }} ({{ selectedEvalDetailParticipant.nik }})
              </p>
            </div>
            <button @click="showEvalDetailModal = false" class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center cursor-pointer">
              <X class="w-4 h-4" />
            </button>
          </div>

          <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center text-xs">
            <div class="p-3 rounded-2xl bg-blue-50/60 border border-blue-100">
              <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Material Avg', 'Rata-rata Materi') }}</p>
              <p class="text-lg font-extrabold text-[#0067AC] font-mono">{{ selectedEvalDetailParticipant.evaluation.material_avg ?? '-' }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-amber-50/60 border border-amber-100">
              <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Instructor Avg', 'Rata-rata Pengajar') }}</p>
              <p class="text-lg font-extrabold text-amber-700 font-mono">{{ selectedEvalDetailParticipant.evaluation.instructor_avg ?? '-' }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-emerald-50/60 border border-emerald-100">
              <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Committee Avg', 'Rata-rata Panitia') }}</p>
              <p class="text-lg font-extrabold text-emerald-700 font-mono">{{ selectedEvalDetailParticipant.evaluation.committee_avg ?? '-' }}</p>
            </div>
            <div class="p-3 rounded-2xl bg-purple-50/60 border border-purple-100">
              <p class="text-[10px] text-gray-500 font-semibold">{{ $l('Overall Avg', 'Rata-rata Total') }}</p>
              <p class="text-lg font-extrabold text-purple-700 font-mono">{{ selectedEvalDetailParticipant.evaluation.overall_avg ?? '-' }}</p>
            </div>
          </div>

          <div class="space-y-3 text-xs">
            <div class="p-3 rounded-2xl bg-gray-50 border border-gray-100">
              <p class="font-bold text-gray-700 mb-1.5">{{ $l('Training Material Items (M1–M3)', 'Penilaian Materi (M1–M3)') }}</p>
              <div class="flex gap-2 font-mono">
                <span v-for="(sc, idx) in selectedEvalDetailParticipant.evaluation.material_scores || []" :key="idx" class="px-2.5 py-1 rounded-lg bg-white border border-gray-200 font-bold text-[#0067AC]">
                  M{{ idx + 1 }}: {{ sc }} / 4
                </span>
              </div>
            </div>

            <div class="p-3 rounded-2xl bg-gray-50 border border-gray-100 space-y-2">
              <p class="font-bold text-gray-700">{{ $l('Instructors (P1–P15)', 'Pengajar / Instruktur (P1–P15)') }}</p>
              <div v-for="(inst, idx) in selectedEvalDetailParticipant.evaluation.instructor_scores || []" :key="idx" class="flex flex-wrap items-center justify-between gap-2 bg-white p-2.5 rounded-xl border border-gray-200">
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
                <span v-for="(sc, idx) in selectedEvalDetailParticipant.evaluation.committee_scores || []" :key="idx" class="px-2.5 py-1 rounded-lg bg-white border border-gray-200 font-bold text-emerald-700">
                  KP{{ idx + 1 }}: {{ sc }} / 4
                </span>
              </div>
            </div>

            <div v-if="selectedEvalDetailParticipant.evaluation.feedback_notes" class="p-3 rounded-2xl bg-blue-50/40 border border-blue-100">
              <p class="font-bold text-gray-700 mb-1">{{ $l('Participant Feedback', 'Saran & Masukan Peserta') }}</p>
              <p class="text-gray-600">{{ selectedEvalDetailParticipant.evaluation.feedback_notes }}</p>
            </div>
          </div>
        </div>
      </div>

      <!-- Modal: Add Participant from Program Nominations -->
      <div v-if="showAddParticipantModal" class="fixed inset-0 z-50 overflow-y-auto flex items-center justify-center p-4">
        <div class="fixed inset-0 bg-slate-950/70 backdrop-blur-xs transition-opacity" @click="showAddParticipantModal = false"></div>
        <div class="relative bg-white rounded-3xl max-w-lg w-full p-6 shadow-2xl border border-gray-100 flex flex-col gap-4 z-10 animate-scaleIn">
          <div class="flex items-center justify-between pb-3 border-b border-gray-100">
            <div>
              <h3 class="font-extrabold text-sm text-[#002855]">{{ $l('Enroll Participants from Program Nominations', 'Daftarkan Peserta dari Nominasi Program') }}</h3>
              <p class="text-xs text-gray-400">{{ $l('Select employees to add to this class batch.', 'Pilih pegawai yang akan dimasukkan ke dalam angkatan kelas ini.') }}</p>
            </div>
            <button @click="showAddParticipantModal = false" class="text-gray-400 hover:text-gray-600 font-bold text-lg cursor-pointer">&times;</button>
          </div>

          <div class="max-h-64 overflow-y-auto space-y-2 text-xs">
            <div
              v-for="p in availableNominations"
              :key="p.id"
              class="p-3 rounded-2xl border border-gray-200 flex items-center justify-between gap-2 hover:bg-gray-50 cursor-pointer"
              @click="selectedNominationIds.includes(p.id) ? selectedNominationIds = selectedNominationIds.filter(id => id !== p.id) : selectedNominationIds.push(p.id)"
            >
              <div>
                <p class="font-bold text-gray-900">{{ p.name }}</p>
                <p class="text-[10px] text-gray-400">{{ p.nik }} • {{ p.department }}</p>
              </div>
              <input
                type="checkbox"
                :checked="selectedNominationIds.includes(p.id)"
                class="w-4 h-4 text-[#0067AC] rounded cursor-pointer"
              />
            </div>
          </div>

          <div class="flex items-center justify-end gap-2 pt-3 border-t border-gray-100">
            <button
              @click="showAddParticipantModal = false"
              class="px-4 py-2 rounded-full border border-gray-200 text-xs font-bold text-gray-600 hover:bg-gray-50 transition cursor-pointer"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              @click="handleEnrollSelectedNominations"
              :disabled="!selectedNominationIds.length"
              class="px-5 py-2 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-50"
            >
              {{ $l('Enroll', 'Daftarkan') }} ({{ selectedNominationIds.length }})
            </button>
          </div>
        </div>
      </div>

      <!-- Modal Tambah Peserta dari Master Pegawai -->
      <div
        v-if="showPegawaiModal"
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-xs transition-opacity"
      >
        <div class="bg-white rounded-3xl max-w-3xl w-full p-6 shadow-2xl border border-gray-100 flex flex-col max-h-[90vh]">
          
          <!-- Header -->
          <div class="flex items-center justify-between pb-4 border-b border-gray-100">
            <div class="flex items-center gap-3">
              <div class="w-10 h-10 rounded-2xl bg-blue-50 text-[#0067AC] flex items-center justify-center">
                <Users class="w-5 h-5" />
              </div>
              <div>
                <h3 class="font-extrabold text-base text-gray-900">{{ $l('Add Participants', 'Tambah Peserta') }}</h3>
                <p class="text-xs text-gray-500">
                  {{ $l('Select Bank Woori Saudara employees to enroll directly into this class batch', 'Pilih pegawai Bank Woori Saudara untuk didaftarkan langsung ke angkatan kelas ini') }}
                </p>
              </div>
            </div>
            <button
              type="button"
              @click="showPegawaiModal = false; selectedPegawaiIds = []"
              class="w-8 h-8 rounded-full bg-gray-100 hover:bg-gray-200 text-gray-500 flex items-center justify-center transition cursor-pointer"
            >
              ✕
            </button>
          </div>

          <!-- Filter & Search Toolbar -->
          <div class="grid grid-cols-1 sm:grid-cols-12 gap-2.5 pt-4 pb-2 text-xs items-center">
            <div class="sm:col-span-6 relative">
              <input
                v-model="searchPegawai"
                type="text"
                :placeholder="$l('Search NIK, Employee Name, Position, or Branch...', 'Cari NIK, Nama Pegawai, Jabatan, atau Cabang...')"
                class="w-full pl-9 pr-3 py-2 bg-gray-50 border border-gray-200 rounded-xl text-xs text-gray-800 placeholder-gray-400 focus:outline-none focus:border-[#0067AC]"
              />
              <Search class="w-4 h-4 text-gray-400 absolute left-3 top-2.5" />
            </div>

            <div class="sm:col-span-4 w-full">
              <AppSearchableSelect
                v-model="filterPegawaiDept"
                :options="deptFilterOptions"
                :placeholder="$l('-- All Work Units --', '-- Seluruh Unit Kerja --')"
                :search-placeholder="$l('Search work unit...', 'Cari unit kerja...')"
                input-class="bg-gray-50 border-gray-200 text-gray-700 py-2"
              />
            </div>

            <div class="sm:col-span-2 flex justify-end">
              <button
                type="button"
                @click="selectAllFilteredPegawai"
                :disabled="filteredMasterPegawai.filter(k => !isPegawaiEnrolledInDetail(k)).length === 0"
                class="w-full px-3 py-2 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] border border-blue-200 font-bold text-[11px] transition cursor-pointer disabled:opacity-40 whitespace-nowrap"
              >
                {{
                  filteredMasterPegawai.filter(k => !isPegawaiEnrolledInDetail(k)).length > 0 &&
                  filteredMasterPegawai.filter(k => !isPegawaiEnrolledInDetail(k)).every(k => selectedPegawaiIds.includes(k.karyawan_id))
                    ? $l('Unselect All', 'Batal Pilih Semua')
                    : $l('Select All', 'Pilih Semua')
                }}
              </button>
            </div>
          </div>

          <!-- Table List of Pegawai -->
          <div class="overflow-y-auto flex-1 my-3 border border-gray-100 rounded-2xl">
            <table class="w-full text-left text-xs">
              <thead class="bg-gray-50 text-gray-600 font-bold sticky top-0 border-b border-gray-100">
                <tr>
                  <th class="py-3 px-3 w-10 text-center">
                    <input
                      type="checkbox"
                      @change="selectAllFilteredPegawai"
                      :checked="filteredMasterPegawai.length > 0 && filteredMasterPegawai.filter(k => !isPegawaiEnrolledInDetail(k)).every(k => selectedPegawaiIds.includes(k.karyawan_id))"
                      class="rounded text-[#0067AC] cursor-pointer"
                    />
                  </th>
                  <th class="py-3 px-3">NIK</th>
                  <th class="py-3 px-3">{{ $l('Employee Name', 'Nama Pegawai') }}</th>
                  <th class="py-3 px-3">{{ $l('Department & Position', 'Departemen & Jabatan') }}</th>
                  <th class="py-3 px-3">{{ $l('Branch Office', 'Kantor Cabang') }}</th>
                  <th class="py-3 px-3 text-center">{{ $l('Status', 'Status') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="filteredMasterPegawai.length === 0">
                  <td colspan="6" class="py-8 text-center text-gray-400">
                    {{ $l('No employees match your search criteria.', 'Tidak ada data pegawai yang sesuai dengan pencarian.') }}
                  </td>
                </tr>
                <tr
                  v-for="k in filteredMasterPegawai"
                  :key="k.karyawan_id"
                  @click="toggleSelectPegawai(k)"
                  class="hover:bg-blue-50/30 transition cursor-pointer"
                  :class="isPegawaiEnrolledInDetail(k) ? 'bg-gray-50/70 opacity-60 cursor-not-allowed' : selectedPegawaiIds.includes(k.karyawan_id) ? 'bg-blue-50/50' : ''"
                >
                  <td class="py-2.5 px-3 text-center" @click.stop>
                    <input
                      v-if="!isPegawaiEnrolledInDetail(k)"
                      type="checkbox"
                      :checked="selectedPegawaiIds.includes(k.karyawan_id)"
                      @change="toggleSelectPegawai(k)"
                      class="rounded text-[#0067AC] cursor-pointer"
                    />
                    <Check v-else class="w-4 h-4 text-emerald-600 mx-auto" />
                  </td>
                  <td class="py-2.5 px-3 font-mono font-bold text-[#0067AC]">{{ k.nik }}</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">{{ k.nama }}</td>
                  <td class="py-2.5 px-3 text-gray-600">
                    <p class="font-medium text-gray-800">{{ k.departemen }}</p>
                    <p class="text-[10px] text-gray-400">{{ k.jabatan }}</p>
                  </td>
                  <td class="py-2.5 px-3 text-gray-600">{{ k.kantor_cabang || $l('Sudirman Head Office', 'Kantor Pusat Sudirman') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span
                      v-if="isPegawaiEnrolledInDetail(k)"
                      class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-100 text-gray-600 border border-gray-200"
                    >
                      {{ $l('Already Enrolled', 'Sudah Terdaftar') }}
                    </span>
                    <span
                      v-else
                      class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-100"
                    >
                      {{ k.st_kerja === 'Aktif' || !k.st_kerja ? $l('Active', 'Aktif') : k.st_kerja }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Footer Actions -->
          <div class="flex items-center justify-between pt-3 border-t border-gray-100">
            <p class="text-xs text-gray-500">
              {{ $l('Selected:', 'Terpilih:') }} <strong class="text-[#0067AC]">{{ selectedPegawaiIds.length }} {{ $l('Employees', 'Pegawai') }}</strong>
            </p>
            <div class="flex items-center gap-2">
              <button
                type="button"
                @click="showPegawaiModal = false; selectedPegawaiIds = []"
                :disabled="isEnrollingPegawai"
                class="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 hover:bg-gray-100 transition cursor-pointer"
              >
                {{ $t('common.cancel') }}
              </button>
              <button
                type="button"
                @click="handleEnrollSelectedPegawai"
                :disabled="selectedPegawaiIds.length === 0 || isEnrollingPegawai"
                class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold transition cursor-pointer disabled:opacity-40 flex items-center gap-1.5"
              >
                <span>{{ isEnrollingPegawai ? $l('Enrolling...', 'Mendaftarkan...') : `${$l('Enroll to Class', 'Daftarkan ke Kelas')} (${selectedPegawaiIds.length})` }}</span>
              </button>
            </div>
          </div>

        </div>
      </div>

    </template>

    <AuditTrailPanel v-if="trainingClass" entity-types="TrainingClass" :entity-id="classId" />

  </div>
</template>
