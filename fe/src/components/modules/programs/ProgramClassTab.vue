<script setup>
import { ref, computed, onMounted } from 'vue'
import {
  Plus,
  Calendar,
  Clock,
  Users,
  MapPin,
  CheckCircle2,
  AlertCircle,
  X,
  Save,
  Eye,
  GraduationCap,
  Search,
  Briefcase,
  Award,
  CheckSquare,
  UserCheck,
  Edit2,
  Download,
  Upload,
  FileSpreadsheet,
  AlertTriangle
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'

const { l, locale } = useI18n()
const { confirmAction } = useConfirm()

const props = defineProps({
  program: {
    type: Object,
    required: true
  }
})

const emit = defineEmits(['refresh-program', 'open-class-detail'])

const classes = computed(() => props.program?.classes || [])

const isOpenForAll = computed(() => (props.program?.execution_type || 'BATCH') === 'OPEN_FOR_ALL')

const totalQuota = computed(() =>
  classes.value.reduce((acc, c) => acc + Number(c.max_quota || 0), 0)
)
const totalEnrolled = computed(() =>
  classes.value.reduce((acc, c) => acc + Number(c.enrollments_count ?? c.enrolled_count ?? 0), 0)
)

const showCreateForm = ref(false)
const isSubmitting = ref(false)
const feedback = ref({ type: '', message: '' })

// Optional master karyawan list for initial student selection
const karyawans = ref([])
const loadingKaryawan = ref(false)
const studentSearch = ref('')
const selectedParticipantNiks = ref([])

// Locations & Facilitators options from masters
const masterLocations = ref([])
const masterFacilitators = ref([])

// Master Pengguna (Users) for Class PIC (multiple allowed)
const masterUsers = ref([])
const loadingUsers = ref(false)
const picSearch = ref('')
const showPicModal = ref(false)
const picEditTarget = ref(null)
const picEditIds = ref([])
const picEditSearch = ref('')
const savingPic = ref(false)

const methodOptions = [
  { value: 'In-Classroom', label: 'In-Classroom (Tatap Muka)' },
  { value: 'Virtual', label: 'Virtual (Live Webinar / Zoom)' },
  { value: 'Hybrid', label: 'Hybrid (ELAPSE + In-Classroom)' },
  { value: 'E-Learning', label: 'E-Learning (Self-Paced ELAPSE)' }
]

const form = ref({
  batch_name: '',
  class_code: '',
  method: 'In-Classroom',
  start_date: '',
  end_date: '',
  daily_schedule: '08:30 - 16:30 WIB',
  location_or_url: '',
  trainer_name: '',
  pic_user_ids: [],
  max_quota: 25,
  passing_grade: 70,
  notes: ''
})

const programPeriodStart = computed(() =>
  props.program?.start_date ? String(props.program.start_date).substring(0, 10) : ''
)
const programPeriodEnd = computed(() =>
  props.program?.end_date ? String(props.program.end_date).substring(0, 10) : ''
)

const datePeriodViolation = computed(() => {
  const s = form.value.start_date ? String(form.value.start_date).substring(0, 10) : ''
  const e = form.value.end_date ? String(form.value.end_date).substring(0, 10) : ''
  if (s && e && e < s) {
    return {
      en: 'End Date cannot be earlier than Start Date.',
      id: 'Tanggal Selesai kelas tidak boleh lebih awal dari Tanggal Mulai.'
    }
  }
  const ps = programPeriodStart.value
  const pe = programPeriodEnd.value
  if ((ps && s && s < ps) || (pe && e && e > pe) || (ps && e && e < ps) || (pe && s && s > pe)) {
    const label = formatScheduleRange(ps || pe, pe || ps)
    return {
      en: `Hard Warning: Class schedule dates must fall within the Program Date Period (${label}).`,
      id: `Peringatan Keras: Tanggal pelaksanaan kelas wajib masuk dalam Date Period Program (${label}).`
    }
  }
  return null
})

function buildDefaultBatchForm() {
  const progTitle = props.program?.title || 'Program Pelatihan'
  const startDate = programPeriodStart.value || new Date().toISOString().substring(0, 10)
  const endDate = programPeriodEnd.value || startDate

  form.value = {
    batch_name: progTitle,
    class_code: '',
    method: props.program?.method || 'In-Classroom',
    start_date: startDate,
    end_date: endDate,
    daily_schedule: '08:30 - 16:30 WIB',
    location_or_url: props.program?.location || 'BWS Corporate Learning Center',
    trainer_name: props.program?.facilitator || 'Tim Fasilitator BWS',
    pic_user_ids: [],
    max_quota: isOpenForAll.value ? null : Number(props.program?.target_participants_count || 25),
    is_unlimited: isOpenForAll.value,
    passing_grade: Number(props.program?.passing_grade || 70),
    notes: ''
  }
  selectedParticipantNiks.value = []
  studentSearch.value = ''
}

function onBatchDatesChange() {
  form.value.duration_days = calcInclusiveDays(form.value.start_date, form.value.end_date)
}

async function ensureMasterUsersLoaded() {
  if (masterUsers.value.length > 0) return
  loadingUsers.value = true
  try {
    const resUsers = await apiClient.get('/users').catch(() => ({ data: { users: [] } }))
    masterUsers.value = (resUsers.data?.users || []).filter(u => u.is_active !== false)
  } finally {
    loadingUsers.value = false
  }
}

async function openCreatePanel() {
  buildDefaultBatchForm()
  picSearch.value = ''
  showCreateForm.value = true
  feedback.value = { type: '', message: '' }

  ensureMasterUsersLoaded()

  if (karyawans.value.length === 0) {
    loadingKaryawan.value = true
    try {
      const [resKar, resLoc, resFac] = await Promise.all([
        apiClient.get('/karyawan').catch(() => ({ data: { karyawans: [] } })),
        apiClient.get('/training-locations').catch(() => ({ data: { locations: [] } })),
        apiClient.get('/facilitators').catch(() => ({ data: { facilitators: [] } }))
      ])
      karyawans.value = (resKar.data?.karyawans || []).filter(k => k.is_active !== false && k.st_kerja !== 'NONAKTIF')
      masterLocations.value = resLoc.data?.locations || []
      masterFacilitators.value = resFac.data?.facilitators || []
    } finally {
      loadingKaryawan.value = false
    }
  }
}

const targetPositions = computed(() =>
  Array.isArray(props.program?.target_positions) ? props.program.target_positions : []
)

const targetCompetencies = computed(() =>
  Array.isArray(props.program?.competencies) ? props.program.competencies : []
)

const enrolledInProgramMap = computed(() => {
  const byNik = new Map()
  const byName = new Map()
  for (const cls of classes.value) {
    const batchLabel = cls.batch_name || cls.class_code || l('Existing Batch', 'Kelas Lain')
    const enrolls = Array.isArray(cls.enrollments) ? cls.enrollments : []
    for (const enr of enrolls) {
      if (enr?.nik) {
        byNik.set(String(enr.nik).trim().toLowerCase(), batchLabel)
      }
      if (enr?.participant_name) {
        byName.set(String(enr.participant_name).trim().toLowerCase(), batchLabel)
      }
    }
  }
  return { byNik, byName }
})

function getAlreadyEnrolledBatch(emp) {
  if (!emp || isOpenForAll.value) return null
  const nikKey = emp.nik ? String(emp.nik).trim().toLowerCase() : ''
  if (nikKey && enrolledInProgramMap.value.byNik.has(nikKey)) {
    return enrolledInProgramMap.value.byNik.get(nikKey)
  }
  const nameKey = emp.nama ? String(emp.nama).trim().toLowerCase() : ''
  if (nameKey && enrolledInProgramMap.value.byName.has(nameKey)) {
    return enrolledInProgramMap.value.byName.get(nameKey)
  }
  return null
}

const alreadyEnrolledCount = computed(() =>
  karyawans.value.filter(k => Boolean(getAlreadyEnrolledBatch(k))).length
)

const matchingTargetKaryawans = computed(() => {
  if (targetPositions.value.length === 0) return []
  return karyawans.value.filter(
    k => targetPositions.value.includes(k.jabatan) && !getAlreadyEnrolledBatch(k)
  )
})

const filteredKaryawans = computed(() => {
  const q = studentSearch.value.trim().toLowerCase()

  let list = karyawans.value
  if (q) {
    list = list.filter(k =>
      k.nama?.toLowerCase().includes(q) ||
      k.nik?.toLowerCase().includes(q) ||
      k.jabatan?.toLowerCase().includes(q) ||
      k.departemen?.toLowerCase().includes(q)
    )
  }

  // Sort: available matching target jabatan first -> available others -> already enrolled in another batch (disabled)
  return [...list].sort((a, b) => {
    const aDisabled = getAlreadyEnrolledBatch(a) ? 1 : 0
    const bDisabled = getAlreadyEnrolledBatch(b) ? 1 : 0
    if (aDisabled !== bDisabled) return aDisabled - bDisabled
    if (targetPositions.value.length > 0) {
      const aMatch = targetPositions.value.includes(a.jabatan) ? 0 : 1
      const bMatch = targetPositions.value.includes(b.jabatan) ? 0 : 1
      return aMatch - bMatch
    }
    return 0
  })
})

const availableFilteredKaryawans = computed(() =>
  filteredKaryawans.value.filter(k => !getAlreadyEnrolledBatch(k))
)

function competencyLevelBadgeClass(level) {
  switch (Number(level)) {
    case 1: return 'bg-sky-50 text-sky-700 border-sky-200'
    case 2: return 'bg-emerald-50 text-emerald-700 border-emerald-200'
    case 3: return 'bg-amber-50 text-amber-800 border-amber-200'
    case 4: return 'bg-purple-50 text-purple-800 border-purple-200'
    default: return 'bg-gray-50 text-gray-700 border-gray-200'
  }
}

function selectAllKaryawan() {
  const niks = availableFilteredKaryawans.value.map(k => k.nik).filter(Boolean)
  const merged = Array.from(new Set([...selectedParticipantNiks.value, ...niks]))
  if (isOpenForAll.value || form.value.is_unlimited) {
    selectedParticipantNiks.value = merged
    return
  }
  if (merged.length > Number(form.value.max_quota || 0)) {
    form.value.max_quota = Math.min(5000, merged.length)
  }
  selectedParticipantNiks.value = merged.slice(0, Number(form.value.max_quota || 5000))
}

function selectAllByTargetJabatan() {
  const niks = matchingTargetKaryawans.value.map(k => k.nik).filter(Boolean)
  if (niks.length === 0) return
  const merged = Array.from(new Set([...selectedParticipantNiks.value, ...niks]))
  if (isOpenForAll.value || form.value.is_unlimited) {
    selectedParticipantNiks.value = merged
    return
  }
  if (merged.length > Number(form.value.max_quota || 0)) {
    form.value.max_quota = Math.min(5000, merged.length)
  }
  selectedParticipantNiks.value = merged.slice(0, Number(form.value.max_quota || 5000))
}

function clearSelectedParticipants() {
  selectedParticipantNiks.value = []
}

function toggleParticipant(emp) {
  if (!emp || getAlreadyEnrolledBatch(emp)) return
  const nik = emp.nik
  const idx = selectedParticipantNiks.value.indexOf(nik)
  if (idx >= 0) {
    selectedParticipantNiks.value.splice(idx, 1)
  } else {
    if (!isOpenForAll.value && !form.value.is_unlimited && selectedParticipantNiks.value.length >= Number(form.value.max_quota || 25)) {
      feedback.value = {
        type: 'error',
        message: l(
          `Selected participants exceed student quota (${form.value.max_quota}). Increase quota first.`,
          `Jumlah peserta terpilih melebihi kuota murid (${form.value.max_quota}). Tambah kuota murid terlebih dahulu.`
        )
      }
      return
    }
    selectedParticipantNiks.value.push(nik)
  }
}

const selectedPicUsers = computed(() =>
  form.value.pic_user_ids
    .map(id => masterUsers.value.find(u => Number(u.id) === Number(id)))
    .filter(Boolean)
)

const filteredMasterUsers = computed(() => {
  const q = picSearch.value.trim().toLowerCase()
  if (!q) return masterUsers.value
  return masterUsers.value.filter(u =>
    u.name?.toLowerCase().includes(q) ||
    u.nik?.toLowerCase().includes(q) ||
    u.department?.toLowerCase().includes(q) ||
    u.email?.toLowerCase().includes(q) ||
    u.level?.level_name?.toLowerCase().includes(q)
  )
})

const filteredEditPicUsers = computed(() => {
  const q = picEditSearch.value.trim().toLowerCase()
  if (!q) return masterUsers.value
  return masterUsers.value.filter(u =>
    u.name?.toLowerCase().includes(q) ||
    u.nik?.toLowerCase().includes(q) ||
    u.department?.toLowerCase().includes(q) ||
    u.email?.toLowerCase().includes(q) ||
    u.level?.level_name?.toLowerCase().includes(q)
  )
})

function togglePicUser(userId) {
  const numId = Number(userId)
  const idx = form.value.pic_user_ids.findIndex(id => Number(id) === numId)
  if (idx >= 0) {
    form.value.pic_user_ids.splice(idx, 1)
  } else {
    form.value.pic_user_ids.push(numId)
  }
}

function toggleEditPicUser(userId) {
  const numId = Number(userId)
  const idx = picEditIds.value.findIndex(id => Number(id) === numId)
  if (idx >= 0) {
    picEditIds.value.splice(idx, 1)
  } else {
    picEditIds.value.push(numId)
  }
}

async function openEditPicModal(cls) {
  picEditTarget.value = cls
  const existingIds = Array.isArray(cls.pic_user_ids) && cls.pic_user_ids.length > 0
    ? cls.pic_user_ids.map(Number)
    : (Array.isArray(cls.pic_users) ? cls.pic_users.map(u => Number(u.id)) : [])
  picEditIds.value = Array.from(new Set(existingIds.filter(Boolean)))
  picEditSearch.value = ''
  showPicModal.value = true
  await ensureMasterUsersLoaded()
}

async function saveClassPics() {
  if (!picEditTarget.value) return
  const ok = await confirmAction({
    title: l('Update Person in Charge?', 'Perbarui Penanggung Jawab?'),
    message: l('Are you sure you want to save the selected Person in Charge?', 'Apakah Anda yakin ingin menyimpan daftar Penanggung Jawab ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan'),
    variant: 'primary'
  })
  if (!ok) return

  savingPic.value = true
  try {
    await apiClient.put(`/classes/${picEditTarget.value.id}`, {
      pic_user_ids: picEditIds.value
    })
    feedback.value = {
      type: 'success',
      message: l('Person in Charge updated successfully.', 'Penanggung Jawab berhasil diperbarui.')
    }
    showPicModal.value = false
    picEditTarget.value = null
    emit('refresh-program')
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to update Person in Charge.', 'Gagal memperbarui Penanggung Jawab.')
    }
  } finally {
    savingPic.value = false
  }
}

async function submitNewClass() {
  if (!form.value.batch_name?.trim()) {
    feedback.value = { type: 'error', message: l('Batch / Class name is required.', 'Nama batch / kelas wajib diisi.') }
    return
  }
  const ok = await confirmAction({
    title: l('Save Class Batch?', 'Simpan Angkatan Kelas?'),
    message: l('Are you sure you want to save this class batch?', 'Apakah Anda yakin ingin menyimpan angkatan kelas ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  if (!form.value.start_date || !form.value.end_date) {
    feedback.value = { type: 'error', message: l('Start date and end date are required.', 'Tanggal mulai dan selesai wajib diisi.') }
    return
  }
  if (datePeriodViolation.value) {
    feedback.value = { type: 'error', message: l(datePeriodViolation.value.en, datePeriodViolation.value.id) }
    return
  }
  if (!form.value.location_or_url?.trim()) {
    feedback.value = { type: 'error', message: l('Location or virtual URL is required.', 'Lokasi atau tautan kelas wajib diisi.') }
    return
  }
  const quota = (isOpenForAll.value || form.value.is_unlimited) ? null : parseInt(String(form.value.max_quota || 0), 10)
  if (!isOpenForAll.value && !form.value.is_unlimited && (!quota || quota < 1)) {
    feedback.value = { type: 'error', message: l('Student count / quota must be at least 1.', 'Jumlah murid / kuota minimal 1 orang.') }
    return
  }

  isSubmitting.value = true
  feedback.value = { type: '', message: '' }

  try {
    const enrolledParticipants = selectedParticipantNiks.value
      .map(nik => karyawans.value.find(k => k.nik === nik))
      .filter(Boolean)
      .map(k => ({
        nik: k.nik,
        name: k.nama,
        department: k.departemen,
        branch: k.kantor_cabang,
        position: k.jabatan,
        email: k.email
      }))

    const sessions = Array.isArray(props.program?.materials)
      ? props.program.materials.map((m, idx) => ({
          training_material_id: m.training_material_id || null,
          topic: m.material_name || m.material_code || `Sesi ${idx + 1}`,
          day: Math.max(1, parseInt(m.day ?? 1, 10) || 1),
          trainer_name: m.trainer_name || form.value.trainer_name || null
        }))
      : []

    const payload = {
      program_id: props.program.id,
      tna_proposal_id: props.program.tna_proposal_id || null,
      class_code: form.value.class_code?.trim() || null,
      batch_name: form.value.batch_name.trim(),
      method: form.value.method,
      start_date: form.value.start_date,
      end_date: form.value.end_date,
      daily_schedule: form.value.daily_schedule?.trim() || '08:30 - 16:30 WIB',
      location_or_url: form.value.location_or_url.trim(),
      trainer_name: form.value.trainer_name?.trim() || null,
      pic_user_ids: form.value.pic_user_ids,
      max_quota: quota,
      is_unlimited: Boolean(isOpenForAll.value || form.value.is_unlimited),
      passing_grade: Number(form.value.passing_grade || 70),
      notes: form.value.notes?.trim() || null,
      sessions,
      enrolled_participants: enrolledParticipants
    }

    const { data } = await apiClient.post('/classes', payload)
    feedback.value = {
      type: 'success',
      message: data.message || l('Class batch created successfully.', 'Angkatan kelas baru berhasil dibuat.')
    }
    showCreateForm.value = false
    emit('refresh-program')
  } catch (err) {
    feedback.value = {
      type: 'error',
      message: err.response?.data?.message || l('Failed to create class batch.', 'Gagal membuat angkatan kelas.')
    }
  } finally {
    isSubmitting.value = false
  }
}

function formatScheduleRange(start, end) {
  if (!start) return '-'
  try {
    const s = new Date(start)
    if (isNaN(s.getTime())) return String(start).substring(0, 10)
    const months = locale.value === 'en'
      ? ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']
      : ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des']

    const sd = String(s.getDate()).padStart(2, '0')
    if (!end || String(start).substring(0, 10) === String(end).substring(0, 10)) {
      return `${sd} ${months[s.getMonth()]} ${s.getFullYear()}`
    }
    const e = new Date(end)
    if (isNaN(e.getTime())) return `${String(start).substring(0, 10)} - ${String(end).substring(0, 10)}`
    const ed = String(e.getDate()).padStart(2, '0')
    if (s.getMonth() === e.getMonth() && s.getFullYear() === e.getFullYear()) {
      return `${sd} - ${ed} ${months[s.getMonth()]} ${s.getFullYear()}`
    }
    return `${sd} ${months[s.getMonth()]} - ${ed} ${months[e.getMonth()]} ${e.getFullYear()}`
  } catch {
    return `${start} - ${end}`
  }
}

// =========================================================================
// IMPORT #1: EXCEL IMPORT FOR CLASSES + PARTICIPANTS (WITH PREVIEW & YES/NO)
// =========================================================================
const classImportInputRef = ref(null)
const showClassImportModal = ref(false)
const classImportLoading = ref(false)
const classImportCommitting = ref(false)
const classImportFileName = ref('')
const classImportError = ref('')
const classImportRawRows = ref([])
const classImportPreview = ref(null) // { summary, classes_preview, rows_preview }
const classImportFilter = ref('ALL') // 'ALL' | 'VALID' | 'REJECTED'

function normExcelCol(key) {
  return String(key || '').toLowerCase().replace(/[^a-z0-9]/g, '')
}

function excelDateToIso(val) {
  if (val === null || val === undefined || val === '') return ''
  if (typeof val === 'number' && val > 25000 && val < 90000) {
    const dt = new Date(Math.round((val - 25569) * 86400 * 1000))
    return Number.isNaN(dt.getTime()) ? '' : dt.toISOString().substring(0, 10)
  }
  return String(val).trim().substring(0, 10)
}

async function downloadClassTemplateXlsx() {
  const XLSX = await import('xlsx')
  let masterList = karyawans.value
  if (masterList.length === 0) {
    try {
      const resKar = await apiClient.get('/karyawan')
      masterList = (resKar.data?.karyawans || []).filter(k => k.is_active !== false && k.st_kerja !== 'NONAKTIF')
      karyawans.value = masterList
    } catch {
      masterList = []
    }
  }

  const progTitle = props.program?.title || 'Program Pelatihan'
  const nextBatchNo = (classes.value?.length || 0) + 1
  const sDate = programPeriodStart.value || '2026-06-01'
  const eDate = programPeriodEnd.value || sDate
  const defMethod = props.program?.method || 'In-Classroom'
  const defLoc = props.program?.location || 'Ruang 1 - BWS Learning Center'
  const defFac = props.program?.facilitator || 'Tim Fasilitator BWS'

  const wb = XLSX.utils.book_new()

  // SHEET 1: Vertical General Class Info (1 Excel = 1 Class)
  const sheet1Rows = [
    ['Field', 'Value', 'Keterangan / Panduan'],
    ['Class ID', '', 'Opsional — kosongkan untuk buat kelas baru, atau isi Class Code untuk update'],
    ['Batch Name', `${progTitle} - Batch ${nextBatchNo}`, 'Wajib — Nama Angkatan / Kelas'],
    ['Method', defMethod, 'Pilihan: In-Classroom / Virtual / Hybrid / E-Learning'],
    ['Start Date', sDate, `Format YYYY-MM-DD (Periode Program: ${sDate} s/d ${eDate})`],
    ['End Date', eDate, `Format YYYY-MM-DD (Periode Program: ${sDate} s/d ${eDate})`],
    ['Daily Schedule', '08:30 - 16:30 WIB', 'Jam pelaksanaan harian'],
    ['Location / Room', defLoc, 'Ruangan kelas / link meeting'],
    ['Facilitator', defFac, 'Nama fasilitator / pengajar utama'],
    ['Max Quota', isOpenForAll.value ? 'Unlimited' : String(props.program?.target_participants_count || 25), isOpenForAll.value ? 'Mode Open for All otomatis Unlimited' : 'Kapasitas maksimal peserta (angka)'],
    ['Passing Grade', String(props.program?.passing_grade || 70), 'Nilai kelulusan (0 - 100)'],
    ['Notes', '', 'Catatan tambahan kelas (opsional)']
  ]
  const wsInfo = XLSX.utils.aoa_to_sheet(sheet1Rows)
  wsInfo['!cols'] = [{ wch: 20 }, { wch: 40 }, { wch: 58 }]
  XLSX.utils.book_append_sheet(wb, wsInfo, 'Class Info')

  // SHEET 2: Materials (Flexible per class for Open for All, synced for Batch)
  const progMats = Array.isArray(props.program?.materials) ? props.program.materials : []
  const matHeader = ['Material Code', 'Material Name', 'Day', 'Session Date', 'Hours', 'Facilitator']
  const matRows = progMats.length > 0
    ? progMats.map((m, idx) => [
        m.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
        m.material_name || '',
        Number(m.day || 1),
        sDate,
        2,
        m.trainer_name || defFac
      ])
    : [
        ['MAT-001', `Pengantar ${progTitle}`, 1, sDate, 4, defFac],
        ['MAT-002', `Studi Kasus ${progTitle}`, 2, eDate, 4, defFac]
      ]
  const wsMat = XLSX.utils.aoa_to_sheet([matHeader, ...matRows])
  wsMat['!cols'] = [{ wch: 16 }, { wch: 36 }, { wch: 8 }, { wch: 14 }, { wch: 10 }, { wch: 28 }]
  XLSX.utils.book_append_sheet(wb, wsMat, 'Materials')

  // SHEET 3: Participants (Strictly checked against Master Karyawan)
  const partHeader = ['NIK', 'Name', 'Position', 'Department', 'Placement']
  const availableSample = masterList.filter(k => !getAlreadyEnrolledBatch(k)).slice(0, 3)
  const partRows = availableSample.length > 0
    ? availableSample.map(emp => [
        emp.nik || '',
        emp.nama || '',
        emp.jabatan || '',
        emp.departemen || '',
        emp.kantor_cabang || ''
      ])
    : [['BWS-2024-001', 'Contoh Pegawai 1', 'Staff', 'Operasional', 'KC Jakarta']]
  const wsPart = XLSX.utils.aoa_to_sheet([partHeader, ...partRows])
  wsPart['!cols'] = [{ wch: 18 }, { wch: 28 }, { wch: 24 }, { wch: 22 }, { wch: 24 }]
  XLSX.utils.book_append_sheet(wb, wsPart, 'Participants')

  // SHEET 4: Master Karyawan Reference
  if (masterList.length > 0) {
    const refRows = [
      ['NIK', 'Nama', 'Jabatan', 'Departemen', 'Placement / Kantor Cabang', 'Grade'],
      ...masterList.map(k => [k.nik, k.nama, k.jabatan || '', k.departemen || '', k.kantor_cabang || '', k.golongan || ''])
    ]
    const wsRef = XLSX.utils.aoa_to_sheet(refRows)
    wsRef['!cols'] = [{ wch: 16 }, { wch: 26 }, { wch: 22 }, { wch: 22 }, { wch: 24 }, { wch: 10 }]
    XLSX.utils.book_append_sheet(wb, wsRef, 'Master Karyawan')
  }

  XLSX.writeFile(wb, `Template_Import_Class_${props.program?.program_code || 'Program'}.xlsx`)
}

const classImportStructuredPayload = ref(null) // { class_info, materials, participants } | null

function findSheetByNames(wb, candidates) {
  for (const cand of candidates) {
    const found = wb.SheetNames.find(n => normExcelCol(n) === normExcelCol(cand))
    if (found) return wb.Sheets[found]
  }
  return null
}

async function handleClassImportFileChange(e) {
  const file = e.target?.files?.[0]
  if (!file) return
  classImportFileName.value = file.name
  classImportError.value = ''
  classImportPreview.value = null
  classImportRawRows.value = []
  classImportStructuredPayload.value = null
  classImportFilter.value = 'ALL'
  showClassImportModal.value = true
  classImportLoading.value = true

  try {
    const XLSX = await import('xlsx')
    const buf = await file.arrayBuffer()
    const wb = XLSX.read(buf, { type: 'array' })

    const infoSheet = findSheetByNames(wb, ['Class Info', 'Info Kelas', 'General Info', 'Class']) || wb.Sheets[wb.SheetNames[0]]
    const infoAoa = XLSX.utils.sheet_to_json(infoSheet, { header: 1, defval: '' })
    const firstHeaderNorm = normExcelCol(infoAoa[0]?.[0] || '')

    const isVerticalInfoSheet =
      firstHeaderNorm === 'field' ||
      firstHeaderNorm === 'kolom' ||
      firstHeaderNorm === 'classid' && String(infoAoa[1]?.[0] || '').trim() !== '' && normExcelCol(infoAoa[0]?.[1] || '') === 'value' ||
      Boolean(findSheetByNames(wb, ['Materials', 'Materi']) && findSheetByNames(wb, ['Participants', 'Peserta']))

    if (isVerticalInfoSheet) {
      const infoMap = {}
      infoAoa.forEach(r => {
        const k = normExcelCol(r[0])
        if (k && k !== 'field' && k !== 'kolom') {
          infoMap[k] = r[1]
        }
      })

      const maxQuotaRaw = infoMap.maxquota ?? infoMap.quota ?? infoMap.kuota ?? ''
      const maxQuotaNum = String(maxQuotaRaw).toLowerCase().includes('unlimited') ? null : (parseInt(maxQuotaRaw, 10) || null)

      const classInfo = {
        class_code: String(infoMap.classid ?? infoMap.classcode ?? infoMap.kodekelas ?? '').trim(),
        batch_name: String(infoMap.batchname ?? infoMap.namabatch ?? infoMap.namakelas ?? infoMap.classname ?? '').trim(),
        method: String(infoMap.method ?? infoMap.metode ?? '').trim(),
        start_date: excelDateToIso(infoMap.startdate ?? infoMap.tanggalmulai ?? infoMap.tglmulai),
        end_date: excelDateToIso(infoMap.enddate ?? infoMap.tanggalselesai ?? infoMap.tglselesai),
        daily_schedule: String(infoMap.dailyschedule ?? infoMap.jadwal ?? infoMap.jam ?? '').trim(),
        location_or_url: String(infoMap.locationorurl ?? infoMap.locationroom ?? infoMap.location ?? infoMap.lokasi ?? '').trim(),
        trainer_name: String(infoMap.facilitator ?? infoMap.fasilitator ?? infoMap.trainername ?? '').trim(),
        max_quota: maxQuotaNum,
        passing_grade: parseInt(infoMap.passinggrade ?? infoMap.kkm ?? '70', 10) || 70,
        notes: String(infoMap.notes ?? infoMap.catatan ?? '').trim()
      }

      // Sheet 2: Materials
      const matSheet = findSheetByNames(wb, ['Materials', 'Materi']) || (wb.SheetNames.length > 1 ? wb.Sheets[wb.SheetNames[1]] : null)
      const materials = []
      if (matSheet) {
        const matObjs = XLSX.utils.sheet_to_json(matSheet, { defval: '' })
        matObjs.forEach((raw, idx) => {
          const n = {}
          Object.entries(raw).forEach(([k, v]) => {
            n[normExcelCol(k)] = v
          })
          const mName = String(n.materialname ?? n.materi ?? n.topic ?? n.sessionname ?? n.namamateri ?? '').trim()
          const mCode = String(n.materialcode ?? n.kodemateri ?? '').trim()
          if (!mName && !mCode) return
          materials.push({
            row_no: idx + 2,
            material_code: mCode,
            material_name: mName,
            day: Math.max(1, parseInt(n.day ?? n.hari ?? '1', 10) || 1),
            session_date: excelDateToIso(n.sessiondate ?? n.tanggal ?? n.tgl),
            duration_hours: parseFloat(n.hours ?? n.durationhours ?? n.jam ?? '2') || 2,
            trainer_name: String(n.facilitator ?? n.fasilitator ?? n.trainername ?? '').trim()
          })
        })
      }

      // Sheet 3: Participants
      const partSheet = findSheetByNames(wb, ['Participants', 'Peserta']) || (wb.SheetNames.length > 2 ? wb.Sheets[wb.SheetNames[2]] : null)
      const participants = []
      if (partSheet) {
        const partObjs = XLSX.utils.sheet_to_json(partSheet, { defval: '' })
        partObjs.forEach((raw, idx) => {
          const n = {}
          Object.entries(raw).forEach(([k, v]) => {
            n[normExcelCol(k)] = v
          })
          const nik = String(n.nik ?? n.nip ?? n.employeeid ?? '').trim()
          const name = String(n.name ?? n.nama ?? n.namapeserta ?? n.namakaryawan ?? '').trim()
          if (!nik && !name) return
          participants.push({
            row_no: idx + 2,
            nik,
            name,
            position: String(n.position ?? n.jabatan ?? '').trim(),
            department: String(n.department ?? n.departemen ?? n.unitkerja ?? '').trim(),
            placement: String(n.placement ?? n.kantorcabang ?? n.branch ?? n.penempatan ?? '').trim()
          })
        })
      }

      classImportStructuredPayload.value = { class_info: classInfo, materials, participants }
      const { data } = await apiClient.post(`/programs/${props.program.id}/import-classes`, {
        mode: 'preview',
        class_info: classInfo,
        materials,
        participants
      })
      classImportPreview.value = data
      return
    }

    // Legacy single-sheet fallback
    const rawObjects = XLSX.utils.sheet_to_json(infoSheet, { defval: '' })
    const parsed = []
    rawObjects.forEach((raw, idx) => {
      const norm = {}
      Object.entries(raw).forEach(([k, v]) => {
        norm[normExcelCol(k)] = v
      })
      const classCode = String(norm.classid ?? norm.classcode ?? norm.kodekelas ?? '').trim()
      const batchName = String(norm.batchname ?? norm.namabatch ?? norm.namakelas ?? norm.classname ?? norm.batch ?? '').trim()
      const nik = String(norm.nik ?? norm.nip ?? norm.employeeid ?? '').trim()
      const name = String(norm.name ?? norm.nama ?? norm.namapeserta ?? norm.namakaryawan ?? '').trim()

      if (!classCode && !batchName && !nik && !name) return

      parsed.push({
        row_no: idx + 2,
        class_code: classCode,
        batch_name: batchName,
        method: String(norm.method ?? norm.metode ?? '').trim(),
        start_date: excelDateToIso(norm.startdate ?? norm.tanggalmulai ?? norm.tglmulai),
        end_date: excelDateToIso(norm.enddate ?? norm.tanggalselesai ?? norm.tglselesai),
        daily_schedule: String(norm.dailyschedule ?? norm.jadwal ?? norm.jam ?? '').trim(),
        location_or_url: String(norm.locationorurl ?? norm.location ?? norm.room ?? norm.lokasi ?? norm.ruangan ?? '').trim(),
        trainer_name: String(norm.facilitator ?? norm.trainername ?? norm.fasilitator ?? norm.pengajar ?? '').trim(),
        max_quota: norm.maxquota ?? norm.quota ?? norm.kuota ?? null,
        passing_grade: norm.passinggrade ?? norm.kkm ?? null,
        nik,
        name,
        position: String(norm.position ?? norm.jabatan ?? '').trim(),
        department: String(norm.department ?? norm.departemen ?? norm.unitkerja ?? '').trim(),
        placement: String(norm.placement ?? norm.kantorcabang ?? norm.branch ?? norm.penempatan ?? '').trim()
      })
    })

    if (parsed.length === 0) {
      classImportError.value = l(
        'No valid rows found in Excel file. Use the 3-sheet Class Import template.',
        'Tidak ditemukan data yang valid di file Excel. Gunakan templat 3-sheet Import Class.'
      )
      return
    }

    classImportRawRows.value = parsed
    const { data } = await apiClient.post(`/programs/${props.program.id}/import-classes`, {
      mode: 'preview',
      rows: parsed
    })
    classImportPreview.value = data
  } catch (err) {
    classImportError.value = err.response?.data?.message || err.message || l(
      'Failed to parse Class & Participants Excel.',
      'Gagal membaca file Excel Class & Peserta.'
    )
  } finally {
    classImportLoading.value = false
    if (e.target) e.target.value = ''
  }
}

const filteredClassImportRows = computed(() => {
  const rows = classImportPreview.value?.rows_preview || []
  if (classImportFilter.value === 'VALID') {
    return rows.filter(r => r.status === 'VALID' || r.status === 'CLASS_ONLY')
  }
  if (classImportFilter.value === 'REJECTED') {
    return rows.filter(r => r.status === 'REJECTED')
  }
  return rows
})

async function commitClassImport() {
  if (!classImportPreview.value) return
  if (!classImportStructuredPayload.value && classImportRawRows.value.length === 0) return

  const s = classImportPreview.value.summary || {}
  if ((s.classes_count || 0) === 0 || ((s.valid_rows || 0) === 0 && (s.class_only_rows || 0) === 0 && (s.materials_count || 0) === 0)) {
    classImportError.value = l(
      'No valid class/participant data available to import. Please check the errors above.',
      'Tidak ada data kelas/peserta yang valid untuk di-import. Perbaiki data yang ditolak terlebih dahulu.'
    )
    return
  }

  const hasRejected = Number(s.rejected_rows || 0) > 0
  const ok = await confirmAction({
    title: hasRejected
      ? l('Proceed with Partial Import?', 'Lanjutkan Import? (Sebagian Ditolak)')
      : l('Confirm Import Class, Materials & Participants?', 'Konfirmasi Import Class, Materi & Peserta?'),
    message: hasRejected
      ? l(
          `Found ${s.rejected_rows} invalid employee row(s) (not in Master Karyawan / batch conflict) that will be REJECTED. Proceed importing ${s.valid_rows} valid participant(s) and ${s.materials_count || 0} material(s)?`,
          `Ditemukan ${s.rejected_rows} baris peserta tidak sesuai ketentuan (tidak di Master Karyawan / bentrok batch) yang akan DITOLAK. Lanjutkan import ${s.valid_rows} peserta valid & ${s.materials_count || 0} materi?`
        )
      : l(
          `Import class with ${s.materials_count || 0} material(s) and ${s.valid_rows} valid participant(s)?`,
          `Import kelas beserta ${s.materials_count || 0} materi dan ${s.valid_rows} peserta valid?`
        ),
    confirmText: hasRejected ? l('Yes, Reject Invalid & Import Valid', 'Ya, Tolak yg Tidak Sesuai & Import Valid') : l('Yes, Import Now', 'Ya, Import Sekarang'),
    cancelText: l('No, Cancel', 'Tidak, Batal')
  })
  if (!ok) return

  classImportCommitting.value = true
  classImportError.value = ''
  try {
    const body = classImportStructuredPayload.value
      ? { mode: 'commit', ...classImportStructuredPayload.value }
      : { mode: 'commit', rows: classImportRawRows.value }

    const { data } = await apiClient.post(`/programs/${props.program.id}/import-classes`, body)
    showClassImportModal.value = false
    feedback.value = {
      type: 'success',
      message: data.message || l('Class, materials & participants imported successfully.', 'Class, materi & peserta berhasil di-import.')
    }
    emit('refresh-program')
  } catch (err) {
    classImportError.value = err.response?.data?.message || l('Failed to commit class import.', 'Gagal menyimpan hasil import kelas.')
  } finally {
    classImportCommitting.value = false
  }
}

onMounted(() => {
  buildDefaultBatchForm()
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
      <button type="button" @click="feedback = { type: '', message: '' }" class="hover:opacity-75 cursor-pointer">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Summary Header & Create Button -->
    <div class="bg-white rounded-3xl p-6 border border-gray-200/80 shadow-2xs space-y-4">
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div class="flex items-start gap-3">
          <div class="w-10 h-10 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center shrink-0">
            <GraduationCap class="w-5 h-5" />
          </div>
          <div>
            <h3 class="text-sm font-bold text-gray-900 flex items-center gap-2 flex-wrap">
              <span>{{ $l('Program Classes & Student Quotas', 'Daftar Kelas & Jumlah Murid Program') }}</span>
              <span
                class="px-2 py-0.5 rounded-full text-[10px] font-bold border"
                :class="isOpenForAll ? 'bg-indigo-50 text-indigo-700 border-indigo-200' : 'bg-blue-50 text-[#0067AC] border-blue-200'"
              >
                {{ isOpenForAll ? 'Open for All' : 'Batch' }}
              </span>
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">
              {{ isOpenForAll
                ? $l(
                  'Open for All: You can add multiple classes manually, participants are unlocked (unlimited quota & cross-class allowed), and each class can have different materials.',
                  'Open for All: Anda tetap bisa menambah banyak kelas secara manual, peserta tidak dikunci (kuota tanpa batas & bebas lintas kelas), dan materi bisa berbeda per kelas.'
                )
                : $l(
                  'Create multiple class batches directly from this program and configure student capacity (quota). The Class module is reserved for batch detailing.',
                  'Buat beberapa angkatan kelas (multiple class) langsung dari program ini beserta jumlah muridnya. Modul Class hanya digunakan untuk detailing kelas.'
                )
              }}
            </p>
            <div class="flex flex-wrap items-center gap-3 mt-2 text-[11px] font-bold">
              <span class="px-2.5 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-200 font-mono">
                {{ classes.length }} {{ $l('Classes', 'Kelas') }}
              </span>
              <span class="px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-mono">
                <template v-if="isOpenForAll">
                  {{ $l('Enrolled:', 'Terdaftar:') }} {{ totalEnrolled }} • {{ $l('Quota: Unlimited', 'Kuota: Tanpa Batas (Unlimited)') }}
                </template>
                <template v-else>
                  {{ $l('Total Capacity:', 'Total Kuota Murid:') }} {{ totalEnrolled }} / {{ totalQuota }} {{ $l('Students', 'Murid') }}
                </template>
              </span>
            </div>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0 self-start sm:self-center">
          <button
            type="button"
            @click="downloadClassTemplateXlsx"
            class="px-3.5 py-2.5 rounded-full bg-white hover:bg-gray-50 border border-gray-300 text-gray-700 text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
          >
            <Download class="w-3.5 h-3.5 text-[#0067AC]" />
            <span>{{ $l('Template Excel', 'Templat Excel') }}</span>
          </button>

          <button
            type="button"
            @click="classImportInputRef?.click()"
            class="px-3.5 py-2.5 rounded-full bg-emerald-50 hover:bg-emerald-100 border border-emerald-200 text-emerald-800 text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
          >
            <Upload class="w-3.5 h-3.5" />
            <span>{{ $l('Import Class & Students', 'Import Class & Peserta') }}</span>
          </button>
          <input
            ref="classImportInputRef"
            type="file"
            accept=".xlsx,.xls,.csv"
            class="hidden"
            @change="handleClassImportFileChange"
          />

          <button
            type="button"
            @click="showCreateForm ? (showCreateForm = false) : openCreatePanel()"
            class="px-4 py-2.5 rounded-full bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1.5 shadow-xs transition cursor-pointer"
          >
            <Plus v-if="!showCreateForm" class="w-4 h-4" />
            <X v-else class="w-4 h-4" />
            <span>{{ showCreateForm ? $l('Close Form', 'Tutup Form') : (isOpenForAll ? $l('Create New Class', 'Tambah Class Baru') : $l('Create Class Batch', 'Buat Class Baru')) }}</span>
          </button>
        </div>
      </div>

      <!-- Picked Target Jabatan & Competencies from Tab 1 -->
      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 pt-4 border-t border-gray-100 text-xs">
        <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200/70 space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-700 flex items-center gap-1.5">
              <Briefcase class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Selected Target Job Positions', 'Sasaran Jabatan Terpilih') }}</span>
            </span>
            <span class="text-[10px] font-mono font-bold text-gray-500">{{ targetPositions.length }}</span>
          </div>
          <div v-if="targetPositions.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="pos in targetPositions"
              :key="pos"
              class="px-2.5 py-1 rounded-full bg-[#EBF4FC] text-[#002855] border border-blue-200 text-[11px] font-bold"
            >
              {{ pos }}
            </span>
          </div>
          <p v-else class="text-[11px] text-gray-400 italic">
            {{ $l('No target job positions specified on Program info tab.', 'Belum ada sasaran jabatan dipilih pada tab informasi program.') }}
          </p>
        </div>

        <div class="p-3.5 rounded-2xl bg-[#F8FAFC] border border-gray-200/70 space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-[11px] font-extrabold uppercase tracking-wider text-gray-700 flex items-center gap-1.5">
              <Award class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Selected Target Competencies', 'Kompetensi Target Terpilih') }}</span>
            </span>
            <span class="text-[10px] font-mono font-bold text-gray-500">{{ targetCompetencies.length }}</span>
          </div>
          <div v-if="targetCompetencies.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="(comp, idx) in targetCompetencies"
              :key="comp.id || comp.code || idx"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white border border-gray-200 text-[11px] font-bold text-gray-800"
            >
              <span v-if="comp.code" class="font-mono text-[#0067AC]">{{ comp.code }}</span>
              <span class="truncate max-w-[160px]">{{ comp.name }}</span>
              <span class="px-1.5 py-0.5 rounded-full text-[9px] border" :class="competencyLevelBadgeClass(comp.level)">
                Lv.{{ comp.level }}
              </span>
            </span>
          </div>
          <p v-else class="text-[11px] text-gray-400 italic">
            {{ $l('No competencies selected on Program info tab.', 'Belum ada kompetensi dipilih pada tab informasi program.') }}
          </p>
        </div>
      </div>
    </div>

    <!-- Create Class Form Panel (Supports creating multiple batches sequentially) -->
    <div v-if="showCreateForm" class="bg-white rounded-3xl p-6 sm:p-7 border-2 border-[#0067AC]/25 shadow-sm space-y-5">
      <div class="flex items-center justify-between border-b border-gray-100 pb-3">
        <div class="flex items-center gap-2">
          <Calendar class="w-4 h-4 text-[#0067AC]" />
          <h4 class="text-sm font-extrabold text-gray-900">
            {{ $l(`New Class Batch for ${program.program_code}`, `Tambah Class Baru — ${program.program_code}`) }}
          </h4>
        </div>
        <span class="text-[11px] font-mono font-semibold text-gray-500">
          {{ $l('Batch #', 'Angkatan ke-') }}{{ classes.length + 1 }}
        </span>
      </div>

      <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 text-xs">
        <div class="md:col-span-2">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Class / Batch Name', 'Nama Kelas / Angkatan') }} *</label>
          <input
            v-model="form.batch_name"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
            :placeholder="$l('e.g. Executive Cyber Security', 'mis. Executive Cyber Security & Cloud Defense')"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Student Quota (Jumlah Murid)', 'Jumlah Murid / Kuota') }} *</label>
          <div
            v-if="isOpenForAll || form.is_unlimited"
            class="w-full px-3.5 py-2.5 rounded-xl border border-emerald-200 bg-emerald-50 font-bold text-emerald-700 text-xs"
          >
            {{ $l('Unlimited (Open for All)', 'Tanpa Batas / Unlimited (Open for All)') }}
          </div>
          <input
            v-else
            v-model.number="form.max_quota"
            type="number"
            min="1"
            max="5000"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-extrabold text-[#0067AC] focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Class Code (Optional Auto)', 'Kode Kelas (Opsional Auto)') }}</label>
          <input
            v-model="form.class_code"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
            :placeholder="$l('Auto-generated if blank', 'Otomatis jika dikosongkan')"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Delivery Method', 'Metode Pelaksanaan') }} *</label>
          <select
            v-model="form.method"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          >
            <option v-for="m in methodOptions" :key="m.value" :value="m.value">{{ m.label }}</option>
          </select>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Daily Schedule', 'Jam Pelaksanaan') }}</label>
          <input
            v-model="form.daily_schedule"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-semibold text-gray-800 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Start Date', 'Tanggal Mulai') }} *</label>
          <input
            v-model="form.start_date"
            :min="programPeriodStart || undefined"
            :max="programPeriodEnd || undefined"
            type="date"
            class="w-full px-3.5 py-2.5 rounded-xl border font-semibold focus:border-[#0067AC] focus:outline-none transition"
            :class="datePeriodViolation ? 'border-rose-500 bg-rose-50/40 text-rose-900' : 'border-gray-300 text-gray-900'"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('End Date', 'Tanggal Selesai') }} *</label>
          <input
            v-model="form.end_date"
            :min="form.start_date || programPeriodStart || undefined"
            :max="programPeriodEnd || undefined"
            type="date"
            class="w-full px-3.5 py-2.5 rounded-xl border font-semibold focus:border-[#0067AC] focus:outline-none transition"
            :class="datePeriodViolation ? 'border-rose-500 bg-rose-50/40 text-rose-900' : 'border-gray-300 text-gray-900'"
          />
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Passing Grade', 'Nilai Kelulusan Minimal') }}</label>
          <input
            v-model.number="form.passing_grade"
            type="number"
            min="0"
            max="100"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div
          v-if="programPeriodStart || programPeriodEnd || datePeriodViolation"
          class="md:col-span-2 lg:col-span-3 rounded-2xl px-3.5 py-2.5 border text-[11px] flex items-center gap-2"
          :class="datePeriodViolation ? 'bg-rose-50 border-rose-300 text-rose-800 font-bold' : 'bg-[#EBF4FC]/70 border-blue-200/80 text-[#002855] font-semibold'"
        >
          <AlertCircle class="w-4 h-4 shrink-0" :class="datePeriodViolation ? 'text-rose-600' : 'text-[#0067AC]'" />
          <span v-if="datePeriodViolation">{{ $l(datePeriodViolation.en, datePeriodViolation.id) }}</span>
          <span v-else>
            {{ $l(
              `Allowed Program Date Period: ${formatScheduleRange(programPeriodStart || programPeriodEnd, programPeriodEnd || programPeriodStart)} (${program.duration_hours || 8} Hrs / ${program.duration_days || 1} Days from Program Tab).`,
              `Batas Date Period Program: ${formatScheduleRange(programPeriodStart || programPeriodEnd, programPeriodEnd || programPeriodStart)} (${program.duration_hours || 8} Jam / ${program.duration_days || 1} Hari mengikuti Tab Program).`
            ) }}
          </span>
        </div>

        <div class="md:col-span-2">
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Room / Location / Meeting URL', 'Ruangan / Lokasi / Tautan Virtual') }} *</label>
          <input
            v-model="form.location_or_url"
            list="program-class-locations"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
          <datalist id="program-class-locations">
            <option v-for="loc in masterLocations" :key="loc.id" :value="loc.name" />
          </datalist>
        </div>

        <div>
          <label class="block font-bold text-gray-700 mb-1.5">{{ $l('Facilitator / Instructor', 'Fasilitator / Pengajar') }}</label>
          <input
            v-model="form.trainer_name"
            list="program-class-facilitators"
            type="text"
            class="w-full px-3.5 py-2.5 rounded-xl border border-gray-300 font-semibold text-gray-900 focus:border-[#0067AC] focus:outline-none"
          />
          <datalist id="program-class-facilitators">
            <option v-for="fac in masterFacilitators" :key="fac.id" :value="fac.name" />
          </datalist>
        </div>

        <!-- Class PIC (Multiple from Master Pengguna) -->
        <div class="md:col-span-3 bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200 space-y-3">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
              <label class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                <UserCheck class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Person in Charge (Linked to User Master)', 'Penanggung Jawab (Terhubung ke Master Pengguna)') }}</span>
              </label>
              <p class="text-[11px] text-gray-500">
                {{ $l('Select one or more users responsible as Person in Charge for this class.', 'Pilih satu atau lebih pengguna sebagai Penanggung Jawab untuk kelas ini.') }}
              </p>
            </div>
            <span class="px-2.5 py-1 rounded-full bg-[#EBF4FC] text-[#0067AC] text-[11px] font-bold self-start sm:self-auto">
              {{ form.pic_user_ids.length }} {{ $l('Person in Charge Selected', 'Penanggung Jawab Terpilih') }}
            </span>
          </div>

          <div v-if="selectedPicUsers.length > 0" class="flex flex-wrap gap-1.5">
            <span
              v-for="u in selectedPicUsers"
              :key="u.id"
              class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-white border border-[#0067AC]/30 text-[#002855] text-[11px] font-bold shadow-2xs"
            >
              <span>{{ u.name }}</span>
              <span v-if="u.nik" class="font-mono text-[10px] text-gray-400">({{ u.nik }})</span>
              <button
                type="button"
                @click="togglePicUser(u.id)"
                class="text-gray-400 hover:text-rose-600 cursor-pointer"
                :title="$l('Remove Person in Charge', 'Hapus Penanggung Jawab')"
              >
                <X class="w-3 h-3" />
              </button>
            </span>
          </div>

          <div class="relative">
            <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
            <input
              v-model="picSearch"
              type="text"
              :placeholder="$l('Search user name, NIK, department, or role...', 'Cari nama pengguna, NIK, departemen, atau role...')"
              class="w-full pl-9 pr-3.5 py-2 rounded-xl border border-gray-300 bg-white text-xs font-medium text-gray-800 focus:border-[#0067AC] focus:outline-none"
            />
          </div>

          <div v-if="loadingUsers" class="py-4 text-center text-xs text-gray-400">
            {{ $l('Loading Master Pengguna...', 'Memuat data Master Pengguna...') }}
          </div>
          <div v-else-if="filteredMasterUsers.length === 0" class="py-3 text-center text-xs text-gray-400">
            {{ $l('No matching users found in Master Pengguna.', 'Tidak ada pengguna yang sesuai di Master Pengguna.') }}
          </div>
          <div v-else class="max-h-40 overflow-y-auto grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-2 pr-1">
            <button
              v-for="u in filteredMasterUsers"
              :key="u.id"
              type="button"
              @click="togglePicUser(u.id)"
              class="p-2.5 rounded-xl border text-left transition flex items-start justify-between gap-2 cursor-pointer"
              :class="form.pic_user_ids.includes(Number(u.id)) ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855]' : 'bg-white border-gray-200 hover:border-gray-300'"
            >
              <div class="min-w-0">
                <p class="font-bold text-gray-900 truncate">{{ u.name }}</p>
                <p class="text-[10px] text-gray-500 truncate">
                  {{ u.nik || '-' }} • {{ u.department || u.level?.level_name || 'User' }}
                </p>
              </div>
              <CheckCircle2 v-if="form.pic_user_ids.includes(Number(u.id))" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
            </button>
          </div>
        </div>
      </div>

      <!-- Optional Initial Student / Employee Enrollment -->
      <div class="bg-[#F8FAFC] p-4 rounded-2xl border border-gray-200 space-y-3">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-2.5">
          <div>
            <p class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
              <Users class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l('Enroll Students Now (Optional)', 'Masukkan Daftar Murid Awal (Opsional)') }}</span>
            </p>
            <p class="text-[11px] text-gray-500">
              {{ (isOpenForAll || form.is_unlimited)
                ? $l(
                  `Selected ${selectedParticipantNiks.length} participants (Unlimited quota). You can also enroll/adjust later in Class Detail.`,
                  `Terpilih ${selectedParticipantNiks.length} peserta (Kuota Tanpa Batas). Peserta juga bisa dikelola nanti di detail kelas.`
                )
                : $l(
                  `Selected ${selectedParticipantNiks.length} of ${form.max_quota} quota. You can also enroll/adjust students later in the Class Detail module.`,
                  `Terpilih ${selectedParticipantNiks.length} dari kuota ${form.max_quota} murid. Peserta juga bisa dikelola nanti di detailing modul Class.`
                )
              }}
              <span v-if="alreadyEnrolledCount > 0" class="text-amber-700 font-semibold">
                • {{ $l(`${alreadyEnrolledCount} already in other batches (disabled).`, `${alreadyEnrolledCount} sudah masuk batch lain (dinonaktifkan).`) }}
              </span>
            </p>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <button
              type="button"
              @click="selectAllKaryawan"
              :disabled="availableFilteredKaryawans.length === 0"
              class="px-2.5 py-1.5 rounded-xl bg-white border border-gray-300 hover:border-[#0067AC] hover:text-[#0067AC] text-[11px] font-bold text-gray-700 transition flex items-center gap-1 cursor-pointer disabled:opacity-40"
            >
              <CheckSquare class="w-3.5 h-3.5 text-[#0067AC]" />
              <span>{{ $l(`Select All (${availableFilteredKaryawans.length})`, `Select All Karyawan (${availableFilteredKaryawans.length})`) }}</span>
            </button>

            <button
              type="button"
              @click="selectAllByTargetJabatan"
              :disabled="matchingTargetKaryawans.length === 0"
              class="px-2.5 py-1.5 rounded-xl bg-[#EBF4FC] border border-blue-200 hover:bg-[#d5e9f8] text-[11px] font-bold text-[#0067AC] transition flex items-center gap-1 cursor-pointer disabled:opacity-40"
              :title="$l('Select all employees whose position matches Tab 1 target positions', 'Pilih semua karyawan sesuai jabatan target pada tab depan')"
            >
              <Briefcase class="w-3.5 h-3.5" />
              <span>{{ $l(`Select by Jabatan (${matchingTargetKaryawans.length})`, `Select All by Jabatan (${matchingTargetKaryawans.length})`) }}</span>
            </button>

            <button
              v-if="selectedParticipantNiks.length > 0"
              type="button"
              @click="clearSelectedParticipants"
              class="px-2.5 py-1.5 rounded-xl bg-rose-50 border border-rose-200 hover:bg-rose-100 text-[11px] font-bold text-rose-700 transition cursor-pointer"
            >
              {{ $l('Clear', 'Kosongkan') }}
            </button>

            <div class="relative w-full sm:w-56">
              <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="studentSearch"
                type="text"
                :placeholder="$l('Search name, NIK, position...', 'Cari nama, NIK, jabatan...')"
                class="w-full pl-8 pr-3 py-1.5 rounded-xl bg-white border border-gray-300 text-xs focus:border-[#0067AC] focus:outline-none"
              />
            </div>
          </div>
        </div>

        <div v-if="loadingKaryawan" class="text-[11px] text-gray-500 py-2">
          {{ $l('Loading employee master list...', 'Memuat daftar pegawai...') }}
        </div>
        <div v-else class="max-h-52 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
          <button
            v-for="emp in filteredKaryawans"
            :key="emp.nik"
            type="button"
            :disabled="Boolean(getAlreadyEnrolledBatch(emp))"
            @click="toggleParticipant(emp)"
            class="text-left px-3 py-2 rounded-xl border text-[11px] transition flex items-start justify-between gap-2"
            :class="getAlreadyEnrolledBatch(emp)
              ? 'bg-gray-100/80 border-gray-200 text-gray-400 opacity-65 cursor-not-allowed'
              : selectedParticipantNiks.includes(emp.nik)
                ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855] cursor-pointer'
                : 'bg-white border-gray-200 text-gray-700 hover:border-blue-200 cursor-pointer'"
          >
            <div class="min-w-0">
              <div class="flex items-center gap-1.5 flex-wrap">
                <p class="font-bold truncate">{{ emp.nama }}</p>
                <span
                  v-if="getAlreadyEnrolledBatch(emp)"
                  class="px-1.5 py-0.2 rounded-full bg-gray-200 text-gray-600 border border-gray-300 text-[9px] font-bold shrink-0 max-w-[140px] truncate"
                  :title="getAlreadyEnrolledBatch(emp)"
                >
                  {{ $l('Enrolled:', 'Terdaftar:') }} {{ getAlreadyEnrolledBatch(emp) }}
                </span>
                <span
                  v-else-if="targetPositions.includes(emp.jabatan)"
                  class="px-1.5 py-0.2 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[9px] font-bold shrink-0"
                >
                  {{ $l('Match', 'Sesuai') }}
                </span>
              </div>
              <p class="text-[10px] text-gray-500 truncate">{{ emp.nik }} • {{ emp.jabatan }}</p>
            </div>
            <CheckCircle2 v-if="!getAlreadyEnrolledBatch(emp) && selectedParticipantNiks.includes(emp.nik)" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
          </button>
        </div>
      </div>

      <div class="flex items-center justify-end gap-2.5 pt-2 border-t border-gray-100">
        <button
          type="button"
          @click="showCreateForm = false"
          class="px-4 py-2 rounded-xl border border-gray-300 text-xs font-bold text-gray-600 hover:bg-gray-100 cursor-pointer"
        >
          {{ $l('Cancel', 'Batal') }}
        </button>
        <button
          type="button"
          :disabled="isSubmitting"
          @click="submitNewClass"
          class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
        >
          <Save class="w-4 h-4" />
          <span>{{ isSubmitting ? $l('Creating Class...', 'Menyimpan Class...') : $l('Save Class Batch', 'Simpan Class Baru') }}</span>
        </button>
      </div>
    </div>

    <!-- Existing Classes Table -->
    <div class="bg-white rounded-3xl border border-gray-200/80 shadow-2xs overflow-hidden">
      <div class="overflow-x-auto">
        <table class="w-full text-xs text-left border-collapse">
          <thead class="bg-[#F8FAFC] text-gray-700 font-bold border-b border-gray-200">
            <tr>
              <th class="py-3 px-4 w-12 text-center">No</th>
              <th class="py-3 px-4 min-w-[220px]">{{ $l('Class Code & Batch Name', 'Kode & Nama Angkatan') }}</th>
              <th class="py-3 px-4 min-w-[160px] whitespace-nowrap">{{ $l('Schedule', 'Jadwal') }}</th>
              <th class="py-3 px-4 min-w-[190px]">{{ $l('Method & Location', 'Metode & Lokasi') }}</th>
              <th class="py-3 px-4 min-w-[160px]">{{ $l('Instructor', 'Pengajar') }}</th>
              <th class="py-3 px-4 min-w-[220px]">{{ $l('Person in Charge', 'Penanggung Jawab') }}</th>
              <th class="py-3 px-4 w-36 text-center whitespace-nowrap">{{ $l('Students / Quota', 'Jumlah Murid / Kuota') }}</th>
              <th class="py-3 px-4 w-32 text-center">{{ $l('Status', 'Status') }}</th>
              <th class="py-3 px-4 w-28 text-center">{{ $l('Detail', 'Detailing') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="classes.length === 0">
              <td colspan="9" class="py-10 text-center text-gray-400 font-medium">
                {{ $l('No class batches have been created for this program yet. Click "Create Class Batch" above.', 'Belum ada kelas untuk program ini. Klik tombol "Buat Class Baru" di atas.') }}
              </td>
            </tr>
            <tr v-for="(cls, idx) in classes" :key="cls.id" class="hover:bg-blue-50/20 transition">
              <td class="py-3.5 px-4 text-center font-mono font-bold text-gray-400">{{ idx + 1 }}</td>
              <td class="py-3.5 px-4">
                <div class="max-w-[240px]">
                  <p class="font-bold text-gray-900 truncate">{{ cls.batch_name }}</p>
                  <p class="font-mono text-[11px] font-semibold text-[#0067AC] mt-0.5 truncate">{{ cls.class_code }}</p>
                </div>
              </td>
              <td class="py-3.5 px-4 whitespace-nowrap">
                <p class="font-bold text-gray-900">{{ formatScheduleRange(cls.start_date, cls.end_date) }}</p>
                <p class="text-[11px] text-gray-500 font-mono flex items-center gap-1 mt-0.5">
                  <Clock class="w-3 h-3 text-gray-400" />
                  <span>{{ cls.daily_schedule || '08:30 - 16:30 WIB' }}</span>
                </p>
                <p v-if="cls.duration_days || cls.duration_hours" class="text-[10px] font-bold text-[#0067AC] font-mono mt-0.5">
                  {{ cls.duration_days || 1 }} {{ $l('Days', 'Hari') }} • {{ cls.duration_hours || 8 }} {{ $l('Hours', 'Jam') }}
                </p>
              </td>
              <td class="py-3.5 px-4">
                <span class="inline-block text-[10px] font-bold px-2 py-0.5 rounded-full bg-blue-50 text-[#0067AC] border border-blue-100 mb-1">
                  {{ cls.method || 'In-Classroom' }}
                </span>
                <p class="text-[11px] text-gray-600 flex items-center gap-1 max-w-[200px]">
                  <MapPin class="w-3 h-3 text-gray-400 shrink-0" />
                  <span class="truncate">{{ cls.location_or_url || '-' }}</span>
                </p>
              </td>
              <td class="py-3.5 px-4 font-semibold text-gray-800">
                <span class="block truncate max-w-[180px]">{{ cls.trainer_name || '-' }}</span>
              </td>
              <td class="py-3.5 px-4">
                <div class="flex items-start justify-between gap-2">
                  <div class="flex flex-col items-start gap-1 min-w-0">
                    <template v-if="Array.isArray(cls.pic_users) && cls.pic_users.length > 0">
                      <span
                        v-for="pic in cls.pic_users"
                        :key="pic.id"
                        class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-semibold bg-[#EBF4FC] text-[#0067AC] border border-blue-200/70 whitespace-nowrap"
                      >
                        {{ pic.name }}
                      </span>
                    </template>
                    <span
                      v-else-if="cls.pic_name"
                      class="inline-flex items-center px-2.5 py-0.5 rounded-lg text-[11px] font-semibold bg-gray-100 text-gray-700 border border-gray-200/80 whitespace-nowrap"
                    >
                      {{ cls.pic_name }}
                    </span>
                    <span v-else class="text-[11px] text-gray-400">-</span>
                  </div>
                  <button
                    type="button"
                    @click="openEditPicModal(cls)"
                    class="p-1.5 rounded-lg text-gray-400 hover:text-[#0067AC] hover:bg-blue-50 transition cursor-pointer shrink-0"
                    :title="$l('Edit Person in Charge', 'Atur Penanggung Jawab')"
                  >
                    <Edit2 class="w-3.5 h-3.5" />
                  </button>
                </div>
              </td>
              <td class="py-3.5 px-4 text-center whitespace-nowrap">
                <span class="font-mono font-bold text-[#0067AC]">{{ cls.enrollments_count ?? cls.enrolled_count ?? 0 }}</span>
                <span v-if="cls.is_unlimited || isOpenForAll" class="text-emerald-600 font-bold"> / {{ $l('Unlimited', 'Tanpa Batas') }}</span>
                <span v-else class="text-gray-400 font-mono"> / {{ cls.max_quota || 25 }}</span>
                <span class="block text-[10px] text-gray-500 font-medium">{{ $l('Students', 'Murid') }}</span>
              </td>
              <td class="py-3.5 px-4 text-center whitespace-nowrap">
                <span
                  class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border"
                  :class="cls.dual_control_status === 'APPROVED' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-amber-50 text-amber-700 border-amber-200'"
                >
                  {{ cls.dual_control_status === 'APPROVED' ? $l('Approved', 'Disetujui') : $l('Pending Checker', 'Menunggu Checker') }}
                </span>
              </td>
              <td class="py-3.5 px-4 text-center">
                <button
                  type="button"
                  @click="emit('open-class-detail', cls.id)"
                  class="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-xl bg-[#EBF4FC] hover:bg-[#d5e9f8] text-[#0067AC] font-bold text-[11px] transition cursor-pointer"
                  :title="$l('Open Class Detail in Class Module', 'Buka Detailing Kelas di Modul Class')"
                >
                  <Eye class="w-3.5 h-3.5" />
                  <span>{{ $l('Detail', 'Detail') }}</span>
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Edit Class PIC Modal -->
    <div v-if="showPicModal" class="fixed inset-0 z-50 bg-black/40 backdrop-blur-xs flex items-center justify-center p-4">
      <div class="bg-white rounded-3xl border border-gray-100 shadow-2xl max-w-xl w-full p-6 space-y-4 text-xs">
        <div class="flex items-center justify-between pb-3 border-b border-gray-100">
          <div class="flex items-center gap-2.5">
            <div class="w-9 h-9 rounded-2xl bg-[#EBF4FC] text-[#0067AC] flex items-center justify-center">
              <UserCheck class="w-4 h-4" />
            </div>
            <div>
              <h3 class="text-sm font-extrabold text-[#002855]">
                {{ $l('Manage Person in Charge', 'Atur Penanggung Jawab') }}
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ picEditTarget?.batch_name }} ({{ picEditIds.length }} {{ $l('selected', 'terpilih') }})
              </p>
            </div>
          </div>
          <button type="button" @click="showPicModal = false" class="p-1 text-gray-400 hover:text-gray-600 cursor-pointer">
            <X class="w-4 h-4" />
          </button>
        </div>

        <div class="relative">
          <Search class="w-3.5 h-3.5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" />
          <input
            v-model="picEditSearch"
            type="text"
            :placeholder="$l('Search user name, NIK, department, or role...', 'Cari nama pengguna, NIK, departemen, atau role...')"
            class="w-full pl-9 pr-3.5 py-2 rounded-xl border border-gray-300 bg-white text-xs font-medium text-gray-800 focus:border-[#0067AC] focus:outline-none"
          />
        </div>

        <div v-if="loadingUsers" class="py-6 text-center text-gray-400">
          {{ $l('Loading Master Pengguna...', 'Memuat data Master Pengguna...') }}
        </div>
        <div v-else-if="filteredEditPicUsers.length === 0" class="py-6 text-center text-gray-400">
          {{ $l('No matching users found.', 'Tidak ada pengguna yang sesuai.') }}
        </div>
        <div v-else class="max-h-64 overflow-y-auto grid grid-cols-1 sm:grid-cols-2 gap-2 pr-1">
          <button
            v-for="u in filteredEditPicUsers"
            :key="u.id"
            type="button"
            @click="toggleEditPicUser(u.id)"
            class="p-2.5 rounded-xl border text-left transition flex items-start justify-between gap-2 cursor-pointer"
            :class="picEditIds.includes(Number(u.id)) ? 'bg-[#EBF4FC] border-[#0067AC] text-[#002855]' : 'bg-white border-gray-200 hover:border-gray-300'"
          >
            <div class="min-w-0">
              <p class="font-bold text-gray-900 truncate">{{ u.name }}</p>
              <p class="text-[10px] text-gray-500 truncate">
                {{ u.nik || '-' }} • {{ u.department || u.level?.level_name || 'User' }}
              </p>
            </div>
            <CheckCircle2 v-if="picEditIds.includes(Number(u.id))" class="w-4 h-4 text-[#0067AC] shrink-0 mt-0.5" />
          </button>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-gray-100">
          <button
            type="button"
            @click="showPicModal = false"
            class="px-4 py-2 rounded-xl border border-gray-200 text-gray-600 font-bold hover:bg-gray-50 cursor-pointer"
          >
            {{ $l('Cancel', 'Batal') }}
          </button>
          <button
            type="button"
            :disabled="savingPic"
            @click="saveClassPics"
            class="px-5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white font-bold flex items-center gap-1.5 cursor-pointer disabled:opacity-50"
          >
            <Save class="w-3.5 h-3.5" />
            <span>{{ savingPic ? $l('Saving...', 'Menyimpan...') : $l('Save Person in Charge', 'Simpan Penanggung Jawab') }}</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Modal Preview Import Class & Participants -->
    <div
      v-if="showClassImportModal"
      class="fixed inset-0 z-50 bg-slate-900/50 backdrop-blur-xs flex items-center justify-center p-4"
    >
      <div class="bg-white rounded-3xl w-full max-w-5xl max-h-[90vh] flex flex-col shadow-2xl border border-gray-200 overflow-hidden">
        <div class="px-6 py-4 bg-[#F8FAFC] border-b border-gray-200 flex items-center justify-between gap-3">
          <div class="flex items-center gap-3 min-w-0">
            <div class="w-10 h-10 rounded-2xl bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0 border border-emerald-200">
              <FileSpreadsheet class="w-5 h-5" />
            </div>
            <div class="min-w-0">
              <h4 class="text-sm font-extrabold text-gray-900">
                {{ $l('Preview Import Class & Participants', 'Pratinjau Import Class & Peserta') }}
              </h4>
              <p class="text-[11px] text-gray-500 font-mono truncate">
                {{ classImportFileName }} • Program {{ program?.program_code }}
              </p>
            </div>
          </div>
          <button type="button" @click="showClassImportModal = false" class="p-1.5 text-gray-400 hover:text-gray-700 cursor-pointer">
            <X class="w-5 h-5" />
          </button>
        </div>

        <div class="p-6 overflow-y-auto space-y-5 flex-1">
          <div v-if="classImportLoading" class="py-12 text-center space-y-3">
            <div class="w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full animate-spin mx-auto"></div>
            <p class="text-xs text-gray-500 font-semibold">
              {{ $l('Validating Excel rows against Master Karyawan & batch rules...', 'Memvalidasi data Excel dengan Master Karyawan & aturan batch...') }}
            </p>
          </div>

          <div v-else-if="classImportError" class="p-4 rounded-2xl bg-rose-50 border border-rose-200 text-rose-800 text-xs font-semibold flex items-center gap-2">
            <AlertCircle class="w-4 h-4 shrink-0" />
            <span>{{ classImportError }}</span>
          </div>

          <template v-else-if="classImportPreview">
            <!-- Summary KPIs -->
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
              <div class="p-3.5 rounded-2xl bg-slate-50 border border-gray-200">
                <span class="text-[10px] font-bold uppercase text-gray-500 block">{{ $l('Participants in Sheet', 'Peserta di Excel') }}</span>
                <span class="text-lg font-extrabold font-mono text-gray-900">{{ classImportPreview.summary?.total_rows || 0 }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-[#EBF4FC] border border-blue-200">
                <span class="text-[10px] font-bold uppercase text-[#0067AC] block">{{ $l('Materials (Sheet 2)', 'Materi (Sheet 2)') }}</span>
                <span class="text-lg font-extrabold font-mono text-[#0067AC]">{{ classImportPreview.summary?.materials_count || 0 }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-emerald-50 border border-emerald-200">
                <span class="text-[10px] font-bold uppercase text-emerald-700 block">{{ $l('Valid Employees', 'Peserta Valid') }}</span>
                <span class="text-lg font-extrabold font-mono text-emerald-700">{{ classImportPreview.summary?.valid_rows || 0 }}</span>
              </div>
              <div class="p-3.5 rounded-2xl bg-rose-50 border border-rose-200">
                <span class="text-[10px] font-bold uppercase text-rose-700 block">{{ $l('Rejected Rows', 'Ditolak / Tidak Sesuai') }}</span>
                <span class="text-lg font-extrabold font-mono text-rose-700">{{ classImportPreview.summary?.rejected_rows || 0 }}</span>
              </div>
            </div>

            <!-- Sheet 2 Materials Preview (when structured 3-sheet workbook is used) -->
            <div v-if="(classImportPreview.materials_preview || []).length > 0" class="space-y-2">
              <p class="text-[11px] font-extrabold uppercase tracking-wider text-gray-600">
                {{ $l('Sheet 2: Materials Included in This Class', 'Sheet 2: Materi Kelas') }} ({{ classImportPreview.materials_preview.length }})
              </p>
              <div class="overflow-x-auto rounded-2xl border border-gray-200">
                <table class="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr class="bg-gray-50 text-[10px] font-extrabold uppercase tracking-wider text-gray-600 border-b border-gray-200">
                      <th class="py-2 px-3 w-24">{{ $l('Code', 'Kode') }}</th>
                      <th class="py-2 px-3">{{ $l('Material Name', 'Nama Materi') }}</th>
                      <th class="py-2 px-3 w-16 text-center">{{ $l('Day', 'Hari') }}</th>
                      <th class="py-2 px-3 w-28">{{ $l('Date', 'Tanggal') }}</th>
                      <th class="py-2 px-3 w-16 text-center">{{ $l('Hours', 'Jam') }}</th>
                      <th class="py-2 px-3">{{ $l('Facilitator', 'Fasilitator') }}</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-100">
                    <tr v-for="(m, mIdx) in classImportPreview.materials_preview" :key="mIdx">
                      <td class="py-1.5 px-3 font-mono text-[#0067AC]">{{ m.material_code }}</td>
                      <td class="py-1.5 px-3 font-semibold text-gray-900">{{ m.topic }}</td>
                      <td class="py-1.5 px-3 text-center font-mono">{{ m.day }}</td>
                      <td class="py-1.5 px-3 font-mono text-gray-600">{{ m.session_date }}</td>
                      <td class="py-1.5 px-3 text-center font-mono">{{ m.duration_hours }}j</td>
                      <td class="py-1.5 px-3 text-gray-600">{{ m.trainer_name }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>

            <!-- Warning Banner when Rejected rows exist -->
            <div
              v-if="(classImportPreview.summary?.rejected_rows || 0) > 0"
              class="p-3.5 rounded-2xl bg-amber-50 border border-amber-200 text-amber-900 text-xs flex items-start gap-2.5"
            >
              <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
              <div class="space-y-1">
                <p class="font-bold">
                  {{ $l(
                    `${classImportPreview.summary.rejected_rows} row(s) do not meet Master Karyawan or Batch validation and will be REJECTED upon confirmation:`,
                    `${classImportPreview.summary.rejected_rows} baris tidak sesuai ketentuan dan akan DITOLAK saat konfirmasi:`
                  ) }}
                </p>
                <p class="text-[11px] font-mono">
                  • {{ $l('Not found in Master Karyawan:', 'Tidak ada di Master Karyawan:') }} {{ classImportPreview.summary.not_found_in_master_count || 0 }}
                  • {{ $l('Already in previous batch:', 'Sudah di batch sebelumnya:') }} {{ classImportPreview.summary.already_in_other_batch_count || 0 }}
                  • {{ $l('Duplicates / Already in class:', 'Duplikat / Sudah terdaftar:') }} {{ classImportPreview.summary.duplicate_count || 0 }}
                  • {{ $l('Invalid class dates:', 'Tanggal kelas di luar periode:') }} {{ classImportPreview.summary.invalid_date_count || 0 }}
                </p>
              </div>
            </div>

            <!-- Class Summary Pills -->
            <div class="space-y-2">
              <p class="text-[11px] font-extrabold uppercase tracking-wider text-gray-600">
                {{ $l('Target Class Batches', 'Ringkasan Kelas Tujuan') }}
              </p>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-2.5">
                <div
                  v-for="cls in classImportPreview.classes_preview"
                  :key="cls.target_key"
                  class="p-3 rounded-2xl border text-xs flex items-center justify-between gap-2"
                  :class="cls.date_error ? 'bg-rose-50 border-rose-200' : 'bg-white border-gray-200'"
                >
                  <div class="min-w-0">
                    <div class="flex items-center gap-1.5 flex-wrap">
                      <span class="px-2 py-0.5 rounded bg-[#EBF4FC] text-[#0067AC] font-mono text-[10px] font-bold">
                        {{ cls.class_code || (cls.existing_class_id ? '#' + cls.existing_class_id : $l('NEW CLASS', 'KELAS BARU')) }}
                      </span>
                      <span class="font-bold text-gray-900 truncate">{{ cls.batch_name }}</span>
                    </div>
                    <p class="text-[10px] text-gray-500 font-mono mt-1">
                      {{ cls.method }} • {{ cls.start_date }} ~ {{ cls.end_date }}
                    </p>
                    <p v-if="cls.date_error" class="text-[10px] text-rose-700 font-bold mt-0.5">{{ cls.date_error }}</p>
                  </div>
                  <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 font-mono text-[11px] font-bold shrink-0">
                    +{{ cls.valid_count }} {{ $l('Valid', 'Valid') }}
                  </span>
                </div>
              </div>
            </div>

            <!-- Filter & Rows Preview Table -->
            <div class="space-y-2">
              <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-[11px] font-extrabold uppercase tracking-wider text-gray-600">
                  {{ $l('Employee Validation Details', 'Rincian Validasi Peserta') }}
                </p>
                <div class="flex items-center gap-1.5 text-[11px] font-bold">
                  <button
                    type="button"
                    @click="classImportFilter = 'ALL'"
                    class="px-2.5 py-1 rounded-lg cursor-pointer"
                    :class="classImportFilter === 'ALL' ? 'bg-[#0067AC] text-white' : 'bg-gray-100 text-gray-600'"
                  >
                    {{ $l('All', 'Semua') }} ({{ classImportPreview.summary?.total_rows || 0 }})
                  </button>
                  <button
                    type="button"
                    @click="classImportFilter = 'VALID'"
                    class="px-2.5 py-1 rounded-lg cursor-pointer"
                    :class="classImportFilter === 'VALID' ? 'bg-emerald-600 text-white' : 'bg-gray-100 text-gray-600'"
                  >
                    {{ $l('Valid', 'Valid') }} ({{ (classImportPreview.summary?.valid_rows || 0) + (classImportPreview.summary?.class_only_rows || 0) }})
                  </button>
                  <button
                    type="button"
                    @click="classImportFilter = 'REJECTED'"
                    class="px-2.5 py-1 rounded-lg cursor-pointer"
                    :class="classImportFilter === 'REJECTED' ? 'bg-rose-600 text-white' : 'bg-gray-100 text-gray-600'"
                  >
                    {{ $l('Rejected', 'Ditolak') }} ({{ classImportPreview.summary?.rejected_rows || 0 }})
                  </button>
                </div>
              </div>

              <div class="overflow-x-auto rounded-2xl border border-gray-200">
                <table class="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr class="bg-gray-50 text-[10px] font-extrabold uppercase tracking-wider text-gray-600 border-b border-gray-200">
                      <th class="py-2.5 px-3 w-12 text-center">{{ $l('Row', 'Br') }}</th>
                      <th class="py-2.5 px-3">{{ $l('Target Class', 'Kelas Tujuan') }}</th>
                      <th class="py-2.5 px-3">NIK &amp; {{ $l('Name', 'Nama') }}</th>
                      <th class="py-2.5 px-3">{{ $l('Position / Placement', 'Jabatan / Penempatan') }}</th>
                      <th class="py-2.5 px-3 w-28 text-center">{{ $l('Status', 'Status') }}</th>
                      <th class="py-2.5 px-3">{{ $l('Validation Note', 'Keterangan Validasi') }}</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-100">
                    <tr
                      v-for="(row, rIdx) in filteredClassImportRows"
                      :key="rIdx"
                      :class="row.status === 'REJECTED' ? 'bg-rose-50/40' : 'hover:bg-gray-50/60'"
                    >
                      <td class="py-2 px-3 text-center font-mono text-gray-400">{{ row.row_no }}</td>
                      <td class="py-2 px-3 font-semibold text-gray-800">{{ row.class_label }}</td>
                      <td class="py-2 px-3">
                        <p class="font-bold text-gray-900">{{ row.name }}</p>
                        <p class="text-[10px] font-mono text-gray-500">{{ row.nik }}</p>
                      </td>
                      <td class="py-2 px-3 text-[11px] text-gray-600">
                        <p>{{ row.position }}</p>
                        <p class="text-[10px] text-gray-400">{{ row.department }} • {{ row.placement }}</p>
                      </td>
                      <td class="py-2 px-3 text-center">
                        <span
                          class="px-2 py-0.5 rounded-full text-[10px] font-extrabold border"
                          :class="row.status === 'REJECTED'
                            ? 'bg-rose-100 text-rose-800 border-rose-200'
                            : row.status === 'CLASS_ONLY'
                              ? 'bg-blue-50 text-[#0067AC] border-blue-200'
                              : 'bg-emerald-50 text-emerald-700 border-emerald-200'"
                        >
                          {{ row.status === 'REJECTED' ? $l('REJECTED', 'DITOLAK') : row.status === 'CLASS_ONLY' ? $l('CLASS', 'KELAS') : $l('VALID', 'VALID') }}
                        </span>
                      </td>
                      <td class="py-2 px-3 text-[11px]" :class="row.status === 'REJECTED' ? 'text-rose-700 font-semibold' : 'text-gray-600'">
                        {{ row.reason }}
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </template>
        </div>

        <div class="px-6 py-4 bg-gray-50 border-t border-gray-200 flex flex-wrap items-center justify-between gap-3">
          <span class="text-[11px] text-gray-500">
            {{ $l('Only VALID rows matching Master Karyawan & batch rules will be imported.', 'Hanya baris VALID yang sesuai Master Karyawan & aturan batch yang akan disimpan.') }}
          </span>
          <div class="flex items-center gap-2">
            <button
              type="button"
              @click="showClassImportModal = false"
              class="px-4 py-2 rounded-xl border border-gray-300 bg-white text-gray-700 text-xs font-bold hover:bg-gray-100 cursor-pointer"
            >
              {{ $l('Cancel', 'Batal') }}
            </button>
            <button
              v-if="classImportPreview"
              type="button"
              :disabled="classImportCommitting || (classImportPreview.summary?.classes_count || 0) === 0 || ((classImportPreview.summary?.valid_rows || 0) === 0 && (classImportPreview.summary?.class_only_rows || 0) === 0 && (classImportPreview.summary?.materials_count || 0) === 0)"
              @click="commitClassImport"
              class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold flex items-center gap-1.5 shadow-sm disabled:opacity-50 cursor-pointer"
            >
              <CheckCircle2 class="w-4 h-4" />
              <span>{{ classImportCommitting ? $l('Importing...', 'Mengimport...') : $l('Confirm & Import Valid Rows', 'Konfirmasi & Import Data Valid') }}</span>
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
