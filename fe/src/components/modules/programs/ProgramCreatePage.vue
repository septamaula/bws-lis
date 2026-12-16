<script setup>
import { ref, computed, onMounted, defineAsyncComponent } from 'vue'
import {
  ArrowLeft,
  Plus,
  Trash2,
  Calendar,
  Wallet,
  Users,
  Send,
  Save,
  AlertCircle,
  CheckCircle2,
  ChevronRight,
  FileUp,
  FileCheck2,
  Paperclip,
  X,
  FileText,
  Layers,
  MapPin,
  Clock,
  ShieldCheck,
  Building2,
  HelpCircle,
  ChevronDown,
  BookOpen,
  Award,
  Briefcase,
  GraduationCap,
  Upload,
  Download
} from 'lucide-vue-next'
import apiClient from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { useI18n } from '@/i18n'
import { useConfirm } from '@/composables/useConfirm'
import { downloadClassAttachment } from '@/utils/classAttachment'
const ProgramClassTab = defineAsyncComponent(() => import('./ProgramClassTab.vue'))
const ProgramEmployeeBudgetTab = defineAsyncComponent(() => import('./ProgramEmployeeBudgetTab.vue'))

const { confirmAction } = useConfirm()

let cachedFormOptions = null
let cachedFormOptionsAt = 0
const FORM_OPTIONS_TTL_MS = 60000

const { l, t } = useI18n()

const props = defineProps({
  editProgramId: {
    type: [Number, String],
    default: null
  },
  initialSuccessMessage: {
    type: String,
    default: ''
  }
})

const emit = defineEmits(['back', 'created', 'open-class-detail'])
const auth = useAuthStore()

const isEditMode = computed(() => !!props.editProgramId)
const activeEditTab = ref('info') // 'info' | 'class' | 'employee_budget'
const loadedProgram = ref(null)
const employeeBudgetSummary = ref({
  bulky_total: 0,
  employee_total: 0,
  grand_total: 0,
  per_key: {}
})
const employeeBudgetRefreshKey = ref(0)
const loadingInit = ref(true)
const isSubmitting = ref(false)
const feedback = ref({
  type: props.initialSuccessMessage ? 'success' : '',
  message: props.initialSuccessMessage || ''
})

// Master data
const tnaProposals = ref([])
const categories = ref([])

// Form state matching Excel wireframe
const form = ref({
  tna_proposal_id: null,
  tna_item_id: null,
  program_code: '',
  title: '',
  category: 'Operasional & Layanan Perbankan',
  location: 'Ruang 1 - BWS Learning Center',
  facilitator: 'PT Mitra Konsultan Perbankan',
  duration_hours: 16,
  duration_days: 2,
  duration_text: '2 Hari (16 Jam)',
  start_date: '2026-03-10',
  end_date: '2026-03-11',
  program_type: 'In-House Training',
  execution_type: 'BATCH',
  unit_initiator: 'Divisi Operasional & Layanan',
  activity_type: 'Pelatihan',
  bi_category: 'Operasional Perbankan & Sistem Pembayaran',
  year: 2026,
  notes: '',
  approval_scenario: 'WITH_BUDGET', // 'WITHOUT_BUDGET' | 'WITH_BUDGET' | 'WITH_APPROVAL_DOC'

  // 10 Budget breakdown items (start at 0 on Create so user inputs manually)
  budget_fee_facilitator: 0,
  budget_meals: 0,
  budget_hotel: 0,
  budget_meeting_package: 0,
  budget_transportation: 0,
  budget_business_trip: 0,
  budget_reward: 0,
  budget_material: 0,
  budget_internet: 0,
  budget_miscellaneous: 0,

  doc1_remarks: 'RAB & Kerangka Acuan Kerja (TOR)',
  approval_doc_signer: 'Learning & Development Div. Head'
})

// File uploads
const doc1File = ref(null)
const doc2File = ref(null)
const approvalDocFile = ref(null)
const existingDoc1 = ref(null)
const existingDoc2 = ref(null)

const doc1InputRef = ref(null)
const doc2InputRef = ref(null)
const approvalDocInputRef = ref(null)

function calcInclusiveDays(start, end) {
  if (!start || !end) return 1
  const s = new Date(`${String(start).substring(0, 10)}T00:00:00`)
  const e = new Date(`${String(end).substring(0, 10)}T00:00:00`)
  if (Number.isNaN(s.getTime()) || Number.isNaN(e.getTime()) || e < s) return 1
  return Math.max(1, Math.round((e - s) / 86400000) + 1)
}

function onProgramDatesChange() {
  form.value.duration_days = calcInclusiveDays(form.value.start_date, form.value.end_date)
}

const programDateViolation = computed(() => {
  const s = form.value.start_date ? String(form.value.start_date).substring(0, 10) : ''
  const e = form.value.end_date ? String(form.value.end_date).substring(0, 10) : ''
  if (s && e && e < s) {
    return {
      en: 'Hard Warning: Program End Date cannot be earlier than Start Date.',
      id: 'Peringatan Keras: Tanggal selesai program tidak boleh lebih awal dari tanggal mulai.'
    }
  }
  return null
})

function formatRupiah(num) {
  if (num === null || num === undefined) return 'Rp 0'
  return new Intl.NumberFormat('id-ID', {
    style: 'currency',
    currency: 'IDR',
    maximumFractionDigits: 0
  }).format(num)
}

// Custom Additional Budget Items (Fleksibel)
const customBudgetItems = ref([])

// Master Jabatan (from Master Karyawan) & Multiple Selected Jabatan
const masterKaryawan = ref([])
const selectedPositions = ref([])
const positionPicker = ref('')
const manualPositionInput = ref('')

const masterPositionOptions = computed(() => {
  const unique = new Set()
  masterKaryawan.value.forEach(k => {
    if (k.jabatan && k.st_kerja !== 'NONAKTIF' && k.is_active !== false) {
      unique.add(String(k.jabatan).trim())
    }
  })
  return Array.from(unique)
    .sort((a, b) => a.localeCompare(b))
    .map(pos => ({ value: pos, label: pos }))
})

function addPositionValue(raw) {
  const clean = String(raw || '').trim()
  if (!clean) return
  if (!selectedPositions.value.some(p => p.toLowerCase() === clean.toLowerCase())) {
    selectedPositions.value.push(clean)
  }
}

function onPositionSelected(val) {
  if (!val) return
  addPositionValue(val)
  positionPicker.value = ''
}

function addManualPosition() {
  if (!manualPositionInput.value.trim()) return
  addPositionValue(manualPositionInput.value)
  manualPositionInput.value = ''
}

function removeSelectedPosition(idx) {
  selectedPositions.value.splice(idx, 1)
}

// Master Kompetensi (with Levels) & Multiple Selected Kompetensi
const masterCompetencies = ref([])
const selectedCompetencies = ref([])
const competencyPicker = ref('')

const competencySelectOptions = computed(() =>
  masterCompetencies.value
    .filter(c => c.is_active !== false)
    .map(c => ({
      value: c.id,
      label: `[${c.code}] ${c.name} — ${c.level_label || 'Level ' + c.level}`
    }))
)

function onCompetencySelected(id) {
  if (!id) return
  const comp = masterCompetencies.value.find(c => Number(c.id) === Number(id))
  if (!comp) return
  if (!selectedCompetencies.value.some(sc => Number(sc.id) === Number(comp.id))) {
    selectedCompetencies.value.push({
      id: comp.id,
      code: comp.code,
      name: comp.name,
      level: comp.level,
      level_label: comp.level_label || `Level ${comp.level}`,
      cluster: comp.cluster || null,
      weight: 100
    })
  }
  competencyPicker.value = ''
}

function removeSelectedCompetency(idx) {
  selectedCompetencies.value.splice(idx, 1)
}

function competencyLevelBadgeClass(level) {
  switch (Number(level)) {
    case 1: return 'bg-sky-50 text-sky-700 border-sky-200'
    case 2: return 'bg-emerald-50 text-emerald-700 border-emerald-200'
    case 3: return 'bg-amber-50 text-amber-800 border-amber-200'
    case 4: return 'bg-purple-50 text-purple-800 border-purple-200'
    default: return 'bg-gray-50 text-gray-700 border-gray-200'
  }
}

async function refreshLoadedProgram() {
  if (!props.editProgramId) return
  try {
    const { data } = await apiClient.get(`/programs/${props.editProgramId}`)
    loadedProgram.value = data.program || null
    hydrateOpenClassMaterials(data.program)
    if (data.employee_budget_summary) {
      employeeBudgetSummary.value = data.employee_budget_summary
    }
    employeeBudgetRefreshKey.value++
  } catch {
    // non-fatal
  }
}

// Split Materials per Class for OPEN_FOR_ALL edit mode
const openClassMaterialGroups = ref([])
const savingClassMaterialsId = ref(null)
const uploadingClassMaterialKey = ref(null)

function isStoredClassAttachment(loc) {
  const s = String(loc || '').trim()
  return Boolean(s && (s.includes('class-attachments/') || s.startsWith('/storage/') || s.startsWith('class-attachments')))
}

function hydrateOpenClassMaterials(programObj) {
  if (!programObj || !Array.isArray(programObj.classes)) {
    openClassMaterialGroups.value = []
    return
  }
  const sortedClasses = [...programObj.classes].sort((a, b) => Number(a.id) - Number(b.id))
  openClassMaterialGroups.value = sortedClasses.map((cls) => {
    const clsStartDate = cls.start_date ? String(cls.start_date).substring(0, 10) : (form.value.start_date || '')
    const clsTrainer = cls.trainer_name || form.value.facilitator || ''
    const rawSessions = Array.isArray(cls.sessions) ? [...cls.sessions].sort((a, b) => Number(a.session_number || 0) - Number(b.session_number || 0)) : []
    return {
      id: cls.id,
      class_code: cls.class_code || `CLS-${cls.id}`,
      batch_name: cls.batch_name || `Class #${cls.id}`,
      start_date: clsStartDate,
      end_date: cls.end_date ? String(cls.end_date).substring(0, 10) : '',
      trainer_name: clsTrainer,
      feedbackType: '',
      feedbackMessage: '',
      sessions: rawSessions.map((s, idx) => {
        const hasFile = isStoredClassAttachment(s.location_or_url)
        return {
          id: s.id || null,
          training_material_id: s.training_material_id || '',
          material_code: s.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
          topic: s.topic || s.session_name || '',
          day: Math.max(1, parseInt(s.day ?? 1, 10) || 1),
          session_date: s.session_date ? String(s.session_date).substring(0, 10) : clsStartDate,
          duration_hours: Number(s.duration_hours ?? 2),
          trainer_name: s.trainer_name || clsTrainer,
          location_or_url: hasFile ? s.location_or_url : '',
          material_file_name: s.material_file_name || (hasFile ? String(s.location_or_url).split('/').pop() : '')
        }
      })
    }
  })
}

function addSplitClassMaterialRow(clsGroup) {
  const nextIdx = clsGroup.sessions.length + 1
  clsGroup.sessions.push({
    id: null,
    training_material_id: '',
    material_code: `MAT-${String(nextIdx).padStart(3, '0')}`,
    topic: '',
    day: 1,
    session_date: clsGroup.start_date || form.value.start_date || '',
    duration_hours: 2,
    trainer_name: clsGroup.trainer_name || form.value.facilitator || '',
    location_or_url: '',
    material_file_name: ''
  })
}

function removeSplitClassMaterialRow(clsGroup, idx) {
  clsGroup.sessions.splice(idx, 1)
}

async function onSplitClassMaterialSelected(row, val) {
  if (val === '' || val === null || val === undefined) {
    row.training_material_id = ''
    row.topic = ''
    return
  }
  const mat = masterMaterials.value.find(m => String(m.id) === String(val))
  if (mat) {
    row.training_material_id = mat.id
    row.material_code = mat.code || row.material_code
    row.topic = mat.name
    return
  }
  const customName = String(val).trim()
  if (!customName) {
    row.training_material_id = ''
    row.topic = ''
    return
  }
  const existingByName = masterMaterials.value.find(
    m => String(m.name || '').trim().toLowerCase() === customName.toLowerCase()
  )
  if (existingByName) {
    row.training_material_id = existingByName.id
    row.material_code = existingByName.code || row.material_code
    row.topic = existingByName.name
    return
  }
  row.training_material_id = ''
  row.topic = customName
  try {
    const codeCandidate = String(row.material_code || '').trim()
    const codeAlreadyUsed = codeCandidate
      ? masterMaterials.value.some(m => String(m.code || '').trim().toLowerCase() === codeCandidate.toLowerCase())
      : false
    const { data } = await apiClient.post('/training-materials', {
      code: (!codeCandidate || codeAlreadyUsed) ? null : codeCandidate,
      name: customName,
      is_active: true
    })
    if (data?.material) {
      masterMaterials.value.push(data.material)
      row.training_material_id = data.material.id
      row.material_code = data.material.code || row.material_code
      row.topic = data.material.name
    }
  } catch (err) {
    console.error('Failed to auto-register material to Master Materi:', err)
  }
}

async function uploadSplitClassMaterialFile(clsGroup, idx, event) {
  const file = event.target?.files?.[0]
  if (!file) return
  uploadingClassMaterialKey.value = `${clsGroup.id}-${idx}`
  clsGroup.feedbackType = ''
  clsGroup.feedbackMessage = ''
  try {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('type', 'material')
    const { data } = await apiClient.post('/classes/upload-attachment', fd, {
      headers: { 'Content-Type': 'multipart/form-data' }
    })
    clsGroup.sessions[idx].location_or_url = data.file_path
    clsGroup.sessions[idx].material_file_name = data.file_name || file.name
    clsGroup.feedbackType = 'success'
    clsGroup.feedbackMessage = l(
      'Module file uploaded. Click Save Class Materials to apply.',
      'File modul berhasil diunggah. Klik Simpan Materi Kelas untuk menyimpan.'
    )
  } catch (err) {
    clsGroup.feedbackType = 'error'
    clsGroup.feedbackMessage = err.response?.data?.message || l('Failed to upload module file.', 'Gagal mengunggah file modul.')
  } finally {
    uploadingClassMaterialKey.value = null
    if (event.target) event.target.value = ''
  }
}

function clearSplitClassMaterialFile(row) {
  row.location_or_url = ''
  row.material_file_name = ''
}

async function saveSplitClassMaterials(clsGroup) {
  const validRows = clsGroup.sessions.filter(r => String(r.topic || '').trim() !== '')
  if (validRows.length === 0 && clsGroup.sessions.length > 0) {
    clsGroup.feedbackType = 'error'
    clsGroup.feedbackMessage = l('Material title cannot be empty.', 'Judul materi tidak boleh kosong.')
    return
  }
  savingClassMaterialsId.value = clsGroup.id
  clsGroup.feedbackType = ''
  clsGroup.feedbackMessage = ''
  try {
    const sessionsPayload = validRows.map((r, idx) => ({
      id: r.id || undefined,
      training_material_id: r.training_material_id || null,
      material_code: r.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
      session_name: r.topic,
      topic: r.topic,
      day: Math.max(1, parseInt(r.day ?? 1, 10) || 1),
      session_date: r.session_date || clsGroup.start_date || form.value.start_date || null,
      duration_hours: Number(r.duration_hours || 2),
      trainer_name: r.trainer_name || clsGroup.trainer_name || form.value.facilitator || null,
      location_or_url: r.location_or_url || null,
      material_file_name: r.material_file_name || null
    }))
    await apiClient.put(`/classes/${clsGroup.id}`, { sessions: sessionsPayload })
    await refreshLoadedProgram()
    const updatedGroup = openClassMaterialGroups.value.find(g => Number(g.id) === Number(clsGroup.id))
    if (updatedGroup) {
      updatedGroup.feedbackType = 'success'
      updatedGroup.feedbackMessage = l('Class materials saved independently for this class.', 'Materi kelas berhasil disimpan untuk kelas ini.')
    }
  } catch (err) {
    clsGroup.feedbackType = 'error'
    clsGroup.feedbackMessage = err.response?.data?.message || l('Failed to save class materials.', 'Gagal menyimpan materi kelas.')
  } finally {
    savingClassMaterialsId.value = null
  }
}

function onEmployeeBudgetUpdated(payload) {
  if (payload?.program) {
    loadedProgram.value = payload.program
    const bb = payload.program.bulky_budgets || {}
    standardBudgetComponents.forEach(c => {
      if (bb[c.key] !== undefined) {
        form.value[c.key] = Number(bb[c.key] ?? 0)
      }
    })
    if (Array.isArray(payload.program.budget_items)) {
      customBudgetItems.value = payload.program.budget_items
        .filter(bi => bi.item_type === 'OTHER' || !bi.item_type)
        .map(bi => ({
          id: bi.id || Date.now() + Math.random(),
          dbId: bi.id || null,
          name: bi.description || '',
          amount: Number(bi.bulky_amount ?? bi.subtotal ?? (bi.quantity * bi.unit_price) ?? 0),
          notes: bi.notes || ''
        }))
    }
  }
  if (payload?.summary) {
    employeeBudgetSummary.value = payload.summary
  }
}

function empAmountForKey(key) {
  return Number(employeeBudgetSummary.value?.per_key?.[key]?.employee || 0)
}

// Program Materials (Kode Materi auto-filled & editable, Materi dropdown, Hari numeric integer)
const masterMaterials = ref([])
const programMaterials = ref([])

const programMaterialSelectOptions = computed(() =>
  masterMaterials.value
    .filter(m => m.is_active !== false)
    .map(m => ({
      value: m.id,
      label: m.name
    }))
)

function addProgramMaterialRow() {
  const nextIdx = programMaterials.value.length + 1
  programMaterials.value.push({
    training_material_id: '',
    material_code: `MAT-${String(nextIdx).padStart(3, '0')}`,
    material_name: '',
    day: 1
  })
}

function removeProgramMaterialRow(idx) {
  programMaterials.value.splice(idx, 1)
}

async function onProgramMaterialSelected(row, val) {
  if (val === '' || val === null || val === undefined) {
    row.training_material_id = ''
    row.material_name = ''
    return
  }
  const mat = masterMaterials.value.find(m => String(m.id) === String(val))
  if (mat) {
    row.training_material_id = mat.id
    row.material_code = mat.code || row.material_code
    row.material_name = mat.name
    return
  }

  const customName = String(val).trim()
  if (!customName) {
    row.training_material_id = ''
    row.material_name = ''
    return
  }

  const existingByName = masterMaterials.value.find(
    m => String(m.name || '').trim().toLowerCase() === customName.toLowerCase()
  )
  if (existingByName) {
    row.training_material_id = existingByName.id
    row.material_code = existingByName.code || row.material_code
    row.material_name = existingByName.name
    return
  }

  row.training_material_id = ''
  row.material_name = customName

  try {
    const codeCandidate = String(row.material_code || '').trim()
    const codeAlreadyUsed = codeCandidate
      ? masterMaterials.value.some(m => String(m.code || '').trim().toLowerCase() === codeCandidate.toLowerCase())
      : false
    const { data } = await apiClient.post('/training-materials', {
      code: (!codeCandidate || codeAlreadyUsed) ? null : codeCandidate,
      name: customName,
      is_active: true
    })
    if (data?.material) {
      masterMaterials.value.push(data.material)
      row.training_material_id = data.material.id
      row.material_code = data.material.code || row.material_code
      row.material_name = data.material.name
    }
  } catch (err) {
    console.error('Failed to auto-register material to Master Materi:', err)
  }
}

function sanitizeDayKeydown(e) {
  if (['.', ',', 'e', 'E', '-', '+'].includes(e.key)) {
    e.preventDefault()
  }
}

function normalizeDayValue(row) {
  const n = parseInt(String(row.day ?? '').replace(/[^0-9]/g, ''), 10)
  row.day = Number.isNaN(n) || n < 1 ? 1 : n
}

function addCustomBudgetItem() {
  customBudgetItems.value.push({
    id: Date.now() + Math.random(),
    dbId: null,
    name: '',
    amount: 0,
    notes: ''
  })
}

function removeCustomBudgetItem(idx) {
  customBudgetItems.value.splice(idx, 1)
}

const standardBudgetComponents = [
  { key: 'budget_fee_facilitator', en: 'Facilitator Fee', id: 'Honorarium Fasilitator' },
  { key: 'budget_meals', en: 'Meals & Refreshments', id: 'Konsumsi & Hidangan' },
  { key: 'budget_hotel', en: 'Hotel / Accommodation', id: 'Penginapan / Hotel' },
  { key: 'budget_meeting_package', en: 'Meeting Package', id: 'Paket Ruang Pertemuan' },
  { key: 'budget_transportation', en: 'Transportation', id: 'Transportasi' },
  { key: 'budget_business_trip', en: 'Business Trip Allowance', id: 'Uang Harian Perjalanan Dinas' },
  { key: 'budget_reward', en: 'Reward / Appreciation', id: 'Apresiasi & Penghargaan' },
  { key: 'budget_material', en: 'Training Materials', id: 'Modul & Perlengkapan Materi' },
  { key: 'budget_internet', en: 'Internet & Connectivity', id: 'Koneksi Internet' },
  { key: 'budget_miscellaneous', en: 'Miscellaneous', id: 'Biaya Lain-Lain' }
]

// 10 Standard Budget Sum (Bulky on Tab 1)
const standard10BudgetSum = computed(() => {
  return standardBudgetComponents.reduce((sum, comp) => sum + Number(form.value[comp.key] || 0), 0)
})

const standard10EmployeeSum = computed(() => {
  return standardBudgetComponents.reduce((sum, comp) => sum + empAmountForKey(comp.key), 0)
})

const standard10CombinedSum = computed(() => {
  return standard10BudgetSum.value + standard10EmployeeSum.value
})

// Custom Additional Budget Sum (Bulky on Tab 1)
const customBudgetSum = computed(() => {
  return customBudgetItems.value.reduce((acc, item) => acc + Number(item.amount || 0), 0)
})

// Bulky Subtotal on Tab 1
const totalBudgetCalculated = computed(() => {
  return standard10BudgetSum.value + customBudgetSum.value
})

// Per-Employee Budget Sum from Tab 3
const totalEmployeeBudgetSum = computed(() => {
  return Number(employeeBudgetSummary.value?.employee_total || 0)
})

// Combined Grand Total (Tab 1 Bulky + Tab 3 Per-Employee)
const grandTotalBudgetSummary = computed(() => {
  return totalBudgetCalculated.value + totalEmployeeBudgetSum.value
})

// Options list
const unitOptions = [
  'Divisi Operasional & Layanan',
  'Divisi Kredit Komersial & SME',
  'Divisi Manajemen Risiko & Kepatuhan',
  'Divisi Teknologi Informasi',
  'Divisi Human Capital & Learning',
  'Divisi Treasury & Perbankan Internasional',
  'Divisi Digital Banking & Produk'
]

const programTypeOptions = [
  'In-House Training',
  'Public Training / External Vendor',
  'Program Sertifikasi Profesi',
  'Workshop / FGD Spesialis',
  'E-Learning & Virtual Webinar'
]

const activityTypeOptions = [
  'Pelatihan',
  'Workshop',
  'Sertifikasi',
  'Seminar / Konferensi',
  'Coaching & Mentoring'
]

const biCategoryOptions = [
  'Operasional Perbankan & Sistem Pembayaran (SKNBI/FAST)',
  'Kredit, Pembiayaan Komersial & Analisis Risiko',
  'Manajemen Risiko Perbankan (BSMR)',
  'Anti Pencucian Uang & Pencegahan Terorisme (APU-PPT)',
  'Teknologi Informasi, Keamanan Siber & POJK 29/2022',
  'Kepatuhan, Regulasi OJK & Perlindungan Konsumen',
  'Kepemimpinan, Budaya Kerja & Human Capital'
]

function onDoc1Change(e) {
  const f = e.target.files[0]
  if (f) doc1File.value = f
}

function onDoc2Change(e) {
  const f = e.target.files[0]
  if (f) doc2File.value = f
}

function onApprovalDocChange(e) {
  const f = e.target.files[0]
  if (f) approvalDocFile.value = f
}

// Active TNA Proposals (Filtered by tna_status === 'Aktif')
const activeTnaList = computed(() => {
  return tnaProposals.value.filter(t => t.tna_status === 'Aktif')
})

// Displayed TNA Proposals in select: active TNAs + current selected TNA (if any)
const displayedTnaList = computed(() => {
  const list = [...activeTnaList.value]
  if (form.value.tna_proposal_id) {
    const current = tnaProposals.value.find(t => Number(t.id) === Number(form.value.tna_proposal_id))
    if (current && !list.some(t => Number(t.id) === Number(current.id))) {
      list.unshift(current)
    }
  }
  return list
})

// Master data lists for Facilitator, Location, & BI Category
const masterFacilitators = ref([])
const masterLocations = ref([])
const masterBiCategories = ref([])

const tnaSelectOptions = computed(() => [
  { value: null, label: l('-- Select Active TNA Document --', '-- Pilih Dokumen TNA Aktif --') },
  ...displayedTnaList.value.map(tna => ({
    value: tna.id,
    label: `${tna.proposal_code || 'TNA-' + tna.year} (${l('Year', 'Tahun')} ${tna.year}) • ${tna.tna_status === 'Closed' ? l('Closed', 'Ditutup') : l('Active', 'Aktif')}`
  }))
])

const categorySelectOptions = computed(() => [
  { value: '', label: l('-- Select Category from Active TNA --', '-- Pilih Kategori dari TNA Aktif --') },
  ...availableCategories.value.map(cat => ({ value: cat, label: cat }))
])

const tnaItemSelectOptions = computed(() => [
  { value: null, label: l('-- New Program (Type Manually) --', '-- Program Baru (Ketik Sendiri) --') },
  ...tnaItemsForCategory.value.map(item => ({
    value: item.id,
    label: item.recommended_program || item.sub_category_name || `Item #${item.id}`,
    subLabel: `${l('Ceiling:', 'Pagu:')} ${formatRupiah(item.budget || item.estimated_cost)}`
  }))
])

const locationSelectOptions = computed(() => {
  return masterLocations.value.map(loc => ({
    value: loc.name,
    label: loc.name,
    subLabel: `[${loc.code}] ${loc.building || '-'} (${loc.floor || '-'}) • ${l('Capacity:', 'Kapasitas:')} ${loc.capacity || '-'} ${l('seats', 'orang')}`
  }))
})

const facilitatorSelectOptions = computed(() => {
  return masterFacilitators.value.map(fac => ({
    value: fac.name,
    label: fac.name,
    subLabel: `[${fac.code}] ${fac.type}${fac.specialization ? ' • ' + fac.specialization : ''}`
  }))
})

const programTypeSelectOptions = computed(() => [
  { value: 'In-House Training', label: l('In-House Training', 'Pelatihan Internal (In-House)') },
  { value: 'Public Training / External Vendor', label: l('Public Training / External Vendor', 'Pelatihan Publik / Rekanan Eksternal') },
  { value: 'Program Sertifikasi Profesi', label: l('Professional Certification Program', 'Program Sertifikasi Profesi') },
  { value: 'Workshop / FGD Spesialis', label: l('Specialist Workshop / FGD', 'Lokakarya / FGD Spesialis') },
  { value: 'E-Learning & Virtual Webinar', label: l('E-Learning & Virtual Webinar', 'Pembelajaran Daring & Webinar Virtual') }
])

const activityTypeSelectOptions = computed(() => [
  { value: 'Pelatihan', label: l('Training', 'Pelatihan') },
  { value: 'Workshop', label: l('Workshop', 'Lokakarya') },
  { value: 'Sertifikasi', label: l('Certification', 'Sertifikasi') },
  { value: 'Seminar / Konferensi', label: l('Seminar / Conference', 'Seminar / Konferensi') },
  { value: 'Coaching & Mentoring', label: l('Coaching & Mentoring', 'Pembinaan & Pendampingan') }
])

const biCategorySelectOptions = computed(() => [
  { value: '', label: l('-- Select BI Regulatory Category --', '-- Pilih Kategori Regulasi BI --') },
  ...masterBiCategories.value.map(bi => ({
    value: bi.name,
    label: bi.name,
    subLabel: `[${bi.code}] ${bi.regulation_reference || l('BI Regulation', 'Regulasi BI')}`
  }))
])

// Currently selected TNA Proposal
const selectedTna = computed(() => {
  if (!form.value.tna_proposal_id) return null
  return tnaProposals.value.find(t => Number(t.id) === Number(form.value.tna_proposal_id)) || null
})

// Categories dynamically derived from the selected active TNA's items
const availableCategories = computed(() => {
  if (!selectedTna.value || !selectedTna.value.items || selectedTna.value.items.length === 0) {
    return categories.value.map(c => c.name)
  }
  const catSet = new Set()
  selectedTna.value.items.forEach(it => {
    const cat = it.category_name || it.category?.name || it.job_family
    if (cat) catSet.add(cat)
  })
  const list = Array.from(catSet)
  return list.length > 0 ? list : categories.value.map(c => c.name)
})

// TNA items that belong to the currently selected category
const tnaItemsForCategory = computed(() => {
  if (!selectedTna.value || !selectedTna.value.items) return []
  return selectedTna.value.items.filter(it => {
    const cat = it.category_name || it.category?.name || it.job_family
    return cat === form.value.category
  })
})

async function onTnaChange() {
  if (selectedTna.value) {
    if (selectedTna.value.year) {
      form.value.year = selectedTna.value.year
      if (!isEditMode.value && /^D\d{2}_\d+$/.test(form.value.program_code || '')) {
        try {
          const resCode = await apiClient.get('/programs/next-code', {
            params: { year: form.value.year }
          })
          if (resCode.data?.program_code) {
            form.value.program_code = resCode.data.program_code
          }
        } catch {
          // keep current
        }
      }
    }
    if (selectedTna.value.department) form.value.unit_initiator = selectedTna.value.department
  }
  // If current category is not in available categories of this TNA, switch to first available
  const cats = availableCategories.value
  if (!cats.includes(form.value.category)) {
    form.value.category = cats[0] || ''
  }
  form.value.tna_item_id = null
}

function onCategoryChange() {
  form.value.tna_item_id = null
}

function onTnaItemSelect() {
  if (!form.value.tna_item_id) return
  const item = selectedTna.value?.items?.find(it => Number(it.id) === Number(form.value.tna_item_id))
  if (item) {
    if (!form.value.title || form.value.title.startsWith('D26_') || form.value.title.startsWith('Program') || form.value.title.startsWith('PRG')) {
      form.value.title = item.recommended_program || item.sub_category_name || form.value.title
    }
  }
}

async function loadData() {
  loadingInit.value = true
  try {
    const now = Date.now()
    const hasFreshCache = cachedFormOptions && (now - cachedFormOptionsAt) < FORM_OPTIONS_TTL_MS

    const [resOptions, resProgDetail] = await Promise.all([
      hasFreshCache
        ? Promise.resolve({ data: cachedFormOptions })
        : apiClient.get('/programs/form-options').then(res => {
            cachedFormOptions = res.data
            cachedFormOptionsAt = Date.now()
            return res
          }).catch(() => ({ data: {} })),
      isEditMode.value ? apiClient.get(`/programs/${props.editProgramId}`) : Promise.resolve(null)
    ])

    const opts = resOptions.data || {}
    categories.value = opts.categories || []
    tnaProposals.value = opts.tna_proposals || []
    masterFacilitators.value = opts.facilitators || []
    masterBiCategories.value = opts.bi_categories || []
    masterLocations.value = opts.locations || []
    masterMaterials.value = opts.materials || []
    masterKaryawan.value = opts.karyawans || []
    masterCompetencies.value = opts.competencies || []

    if (isEditMode.value && resProgDetail?.data) {
      const { data } = resProgDetail
      const p = data.program
      loadedProgram.value = p
      if (data.employee_budget_summary) {
        employeeBudgetSummary.value = data.employee_budget_summary
      }
      form.value.tna_proposal_id = p.tna_proposal_id || null
      form.value.tna_item_id = p.tna_item_id || null
      form.value.program_code = p.program_code || ''
      form.value.title = p.title || ''
      form.value.category = p.category || (availableCategories.value[0] || 'Operasional & Layanan Perbankan')
      form.value.location = p.location || 'Ruang 1'
      form.value.facilitator = p.facilitator || ''
      form.value.start_date = p.start_date ? p.start_date.substring(0, 10) : ''
      form.value.end_date = p.end_date ? p.end_date.substring(0, 10) : ''
      form.value.duration_hours = Number(p.duration_hours ?? 8)
      form.value.duration_days = Number(p.duration_days ?? calcInclusiveDays(form.value.start_date, form.value.end_date))
      form.value.duration_text = p.duration_text || `${form.value.duration_days} Hari (${form.value.duration_hours} Jam)`
      form.value.program_type = p.program_type || 'In-House Training'
      form.value.execution_type = p.execution_type || 'BATCH'
      form.value.unit_initiator = p.unit_initiator || p.department || 'Divisi Operasional & Layanan'
      form.value.activity_type = p.activity_type || 'Pelatihan'
      form.value.bi_category = p.bi_category || (masterBiCategories.value[0]?.name || 'Operasional Perbankan & Sistem Pembayaran')
      form.value.year = p.year || 2026
      form.value.notes = p.notes || ''
      form.value.approval_scenario = p.approval_scenario || (p.total_budget > 0 ? 'WITH_BUDGET' : 'WITHOUT_BUDGET')

      const bb = p.bulky_budgets || {}
      form.value.budget_fee_facilitator = Number(bb.budget_fee_facilitator ?? p.budget_fee_facilitator ?? 0)
      form.value.budget_meals = Number(bb.budget_meals ?? p.budget_meals ?? 0)
      form.value.budget_hotel = Number(bb.budget_hotel ?? p.budget_hotel ?? 0)
      form.value.budget_meeting_package = Number(bb.budget_meeting_package ?? p.budget_meeting_package ?? 0)
      form.value.budget_transportation = Number(bb.budget_transportation ?? p.budget_transportation ?? 0)
      form.value.budget_business_trip = Number(bb.budget_business_trip ?? p.budget_business_trip ?? 0)
      form.value.budget_reward = Number(bb.budget_reward ?? p.budget_reward ?? 0)
      form.value.budget_material = Number(bb.budget_material ?? p.budget_material ?? 0)
      form.value.budget_internet = Number(bb.budget_internet ?? p.budget_internet ?? 0)
      form.value.budget_miscellaneous = Number(bb.budget_miscellaneous ?? p.budget_miscellaneous ?? 0)

      if (p.doc1_name) existingDoc1.value = p.doc1_name
      if (p.doc2_name) existingDoc2.value = p.doc2_name

      if (p.budget_items && p.budget_items.length > 0) {
        customBudgetItems.value = p.budget_items
          .filter(bi => bi.item_type === 'OTHER' || !bi.item_type)
          .map(bi => ({
            id: bi.id || Date.now() + Math.random(),
            dbId: bi.id || null,
            name: bi.description || '',
            amount: Number(bi.bulky_amount ?? bi.subtotal ?? (bi.quantity * bi.unit_price) ?? 0),
            notes: bi.notes || ''
          }))
      }

      if (Array.isArray(p.materials) && p.materials.length > 0) {
        programMaterials.value = p.materials.map((m, idx) => ({
          training_material_id: m.training_material_id || masterMaterials.value.find(mm => mm.name && m.material_name && mm.name.toLowerCase() === m.material_name.toLowerCase())?.id || '',
          material_code: m.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
          material_name: m.material_name || '',
          day: Math.max(1, parseInt(m.day ?? 1, 10) || 1),
          trainer_name: m.trainer_name || null,
          location_or_url: m.location_or_url || '',
          material_file_name: m.material_file_name || ''
        }))
      }

      selectedPositions.value = Array.isArray(p.target_positions) ? [...p.target_positions] : []
      selectedCompetencies.value = Array.isArray(p.competencies) ? p.competencies.map(c => ({ ...c, weight: Number(c.weight ?? 100) })) : []
      hydrateOpenClassMaterials(p)
    } else {
      // Auto-select the first active TNA
      const activeTna = activeTnaList.value[0] || tnaProposals.value[0]
      if (activeTna) {
        form.value.tna_proposal_id = activeTna.id
        if (activeTna.year) form.value.year = activeTna.year
        if (activeTna.department) form.value.unit_initiator = activeTna.department
        
        // Auto select first available category from this TNA
        const firstCat = availableCategories.value[0]
        if (firstCat) {
          form.value.category = firstCat
        }
      }

      // Fetch next sequential Program ID from DB (format D{YY}_{NNN}, e.g. D26_002)
      try {
        const resCode = await apiClient.get('/programs/next-code', {
          params: { year: form.value.year }
        })
        form.value.program_code = resCode.data?.program_code || `D${String(form.value.year).slice(-2)}_001`
      } catch {
        form.value.program_code = `D${String(form.value.year).slice(-2)}_001`
      }

      if (masterBiCategories.value.length > 0) {
        form.value.bi_category = masterBiCategories.value[0].name
      }
      if (masterFacilitators.value.length > 0) {
        form.value.facilitator = masterFacilitators.value[0].name
      }
    }
  } catch (err) {
    feedback.value = { type: 'error', message: l('Failed to load program data.', 'Gagal memuat data program.') }
  } finally {
    loadingInit.value = false
  }
}

onMounted(() => {
  loadData()
})

async function submitProgram() {
  if (!form.value.tna_proposal_id) {
    feedback.value = { type: 'error', message: l('Please select an Active TNA Document first.', 'Silakan pilih Dokumen TNA Aktif terlebih dahulu.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  const ok = await confirmAction({
    title: isEditMode.value ? l('Save Program Changes?', 'Simpan Perubahan Program?') : l('Save New Program?', 'Simpan Program Baru?'),
    message: l('Are you sure you want to save this training work program?', 'Apakah Anda yakin ingin menyimpan data program pelatihan ini?'),
    confirmText: l('Yes, Save', 'Ya, Simpan')
  })
  if (!ok) return
  if (!form.value.category) {
    feedback.value = { type: 'error', message: l('TNA Category must be selected from the active TNA.', 'Kategori TNA wajib dipilih dari TNA aktif.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (!form.value.title?.trim()) {
    feedback.value = { type: 'error', message: l('Program Name is required.', 'Nama Program wajib diisi.') }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }
  if (programDateViolation.value) {
    feedback.value = { type: 'error', message: l(programDateViolation.value.en, programDateViolation.value.id) }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }

  // Validate Custom Additional Budget Items: disallow nameless rows that have positive amount
  const incompleteBudgetRow = customBudgetItems.value.find(
    item => Number(item.amount) > 0 && !String(item.name || '').trim()
  )
  if (incompleteBudgetRow) {
    feedback.value = {
      type: 'error',
      message: l(
        'Please enter a name/description for each additional cost item that has an amount.',
        'Mohon isi nama komponen biaya untuk setiap baris biaya tambahan yang memiliki nominal.'
      )
    }
    window.scrollTo({ top: 0, behavior: 'smooth' })
    return
  }

  isSubmitting.value = true
  feedback.value = { type: '', message: '' }

  try {
    const formData = new FormData()
    formData.append('tna_proposal_id', form.value.tna_proposal_id ?? '')
    formData.append('tna_item_id', form.value.tna_item_id ?? '')
    formData.append('program_code', form.value.program_code)
    formData.append('title', form.value.title)
    formData.append('category', form.value.category)
    formData.append('location', form.value.location)
    const resolvedHours = Number(form.value.duration_hours || 8)
    const resolvedDays = Math.max(1, parseInt(String(form.value.duration_days || 1), 10) || 1)
    formData.append('facilitator', form.value.facilitator || '')
    formData.append('duration_hours', String(resolvedHours))
    formData.append('duration_days', String(resolvedDays))
    formData.append('duration_text', `${resolvedDays} Hari (${resolvedHours} Jam)`)
    formData.append('start_date', form.value.start_date || '')
    formData.append('end_date', form.value.end_date || '')
    formData.append('program_type', form.value.program_type || '')
    formData.append('execution_type', form.value.execution_type || 'BATCH')
    formData.append('unit_initiator', form.value.unit_initiator || '')
    formData.append('activity_type', form.value.activity_type || '')
    formData.append('bi_category', form.value.bi_category || '')
    formData.append('year', form.value.year)
    formData.append('notes', form.value.notes || '')
    formData.append('approval_scenario', form.value.approval_scenario)
    formData.append('is_submit', '1')
    formData.append('has_custom_budget', '1')

    // 10 Budget items
    formData.append('budget_fee_facilitator', form.value.budget_fee_facilitator || 0)
    formData.append('budget_meals', form.value.budget_meals || 0)
    formData.append('budget_hotel', form.value.budget_hotel || 0)
    formData.append('budget_meeting_package', form.value.budget_meeting_package || 0)
    formData.append('budget_transportation', form.value.budget_transportation || 0)
    formData.append('budget_business_trip', form.value.budget_business_trip || 0)
    formData.append('budget_reward', form.value.budget_reward || 0)
    formData.append('budget_material', form.value.budget_material || 0)
    formData.append('budget_internet', form.value.budget_internet || 0)
    formData.append('budget_miscellaneous', form.value.budget_miscellaneous || 0)

    // Target Positions (Multiple Jabatan from Master Karyawan)
    formData.append('has_target_positions', '1')
    selectedPositions.value.forEach((pos, idx) => {
      formData.append(`target_positions[${idx}]`, pos)
    })

    // Target Competencies (Multiple Kompetensi + Level from Master Kompetensi)
    formData.append('has_competencies', '1')
    selectedCompetencies.value.forEach((c, idx) => {
      if (c.id) formData.append(`competencies[${idx}][id]`, c.id)
      if (c.code) formData.append(`competencies[${idx}][code]`, c.code)
      if (c.name) formData.append(`competencies[${idx}][name]`, c.name)
      formData.append(`competencies[${idx}][level]`, String(c.level || 1))
      if (c.level_label) formData.append(`competencies[${idx}][level_label]`, c.level_label)
      formData.append(`competencies[${idx}][weight]`, String(Math.max(1, Math.min(100, Number(c.weight ?? 100)))))
    })

    // Custom Additional Budget items (Fleksibel) - contiguous indices for valid rows
    const validCustomItems = customBudgetItems.value.filter(
      item => String(item.name || '').trim() !== '' && Number(item.amount) > 0
    )
    validCustomItems.forEach((item, idx) => {
      if (item.dbId) formData.append(`budget_items[${idx}][id]`, String(item.dbId))
      formData.append(`budget_items[${idx}][item_type]`, 'OTHER')
      formData.append(`budget_items[${idx}][description]`, String(item.name).trim())
      formData.append(`budget_items[${idx}][quantity]`, '1')
      formData.append(`budget_items[${idx}][unit]`, 'Paket')
      formData.append(`budget_items[${idx}][unit_price]`, String(Number(item.amount)))
      formData.append(`budget_items[${idx}][subtotal]`, String(Number(item.amount)))
      if (item.notes) formData.append(`budget_items[${idx}][notes]`, item.notes)
    })

    // Program Materials (skipped on OPEN_FOR_ALL because materials are managed per class)
    if (form.value.execution_type !== 'OPEN_FOR_ALL') {
      const validMaterials = programMaterials.value.filter(m => m.material_name || m.material_code)
      validMaterials.forEach((m, idx) => {
        if (m.training_material_id) formData.append(`materials[${idx}][training_material_id]`, m.training_material_id)
        formData.append(`materials[${idx}][material_code]`, m.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`)
        formData.append(`materials[${idx}][material_name]`, m.material_name || '')
        formData.append(`materials[${idx}][day]`, String(Math.max(1, parseInt(m.day ?? 1, 10) || 1)))
        if (m.trainer_name) formData.append(`materials[${idx}][trainer_name]`, m.trainer_name)
        if (m.location_or_url) formData.append(`materials[${idx}][location_or_url]`, m.location_or_url)
        if (m.material_file_name) formData.append(`materials[${idx}][material_file_name]`, m.material_file_name)
      })
    }

    if (doc1File.value) formData.append('doc1', doc1File.value)
    if (form.value.doc1_remarks) formData.append('doc1_remarks', form.value.doc1_remarks)
    if (doc2File.value) formData.append('doc2', doc2File.value)
    if (approvalDocFile.value) formData.append('document', approvalDocFile.value)

    let res
    if (isEditMode.value) {
      formData.append('_method', 'PUT')
      res = await apiClient.post(`/programs/${props.editProgramId}`, formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })

      // STAY ON EDIT PAGE - do not throw user to grid!
      feedback.value = {
        type: 'success',
        message: l('Work program changes have been saved.', 'Perubahan program kerja berhasil disimpan.')
      }

      // Update form with fresh returned data
      if (res.data.program) {
        const p = res.data.program
        loadedProgram.value = p
        if (res.data.employee_budget_summary) {
          employeeBudgetSummary.value = res.data.employee_budget_summary
        }
        employeeBudgetRefreshKey.value++

        form.value.tna_proposal_id = p.tna_proposal_id || null
        form.value.tna_item_id = p.tna_item_id || null
        form.value.program_code = p.program_code || form.value.program_code
        form.value.title = p.title || form.value.title
        form.value.category = p.category || form.value.category
        form.value.location = p.location || form.value.location
        form.value.facilitator = p.facilitator || form.value.facilitator
        form.value.start_date = p.start_date ? p.start_date.substring(0, 10) : ''
        form.value.end_date = p.end_date ? p.end_date.substring(0, 10) : ''
        form.value.duration_hours = Number(p.duration_hours ?? form.value.duration_hours ?? 8)
        form.value.duration_days = Number(p.duration_days ?? form.value.duration_days ?? 1)
        form.value.duration_text = p.duration_text || `${form.value.duration_days} Hari (${form.value.duration_hours} Jam)`
        form.value.program_type = p.program_type || form.value.program_type
        form.value.execution_type = p.execution_type || form.value.execution_type || 'BATCH'
        form.value.unit_initiator = p.unit_initiator || form.value.unit_initiator
        form.value.activity_type = p.activity_type || form.value.activity_type
        form.value.bi_category = p.bi_category || form.value.bi_category
        form.value.year = p.year || form.value.year
        form.value.notes = p.notes || ''
        form.value.approval_scenario = p.approval_scenario || form.value.approval_scenario

        const bb = p.bulky_budgets || {}
        form.value.budget_fee_facilitator = Number(bb.budget_fee_facilitator ?? p.budget_fee_facilitator ?? 0)
        form.value.budget_meals = Number(bb.budget_meals ?? p.budget_meals ?? 0)
        form.value.budget_hotel = Number(bb.budget_hotel ?? p.budget_hotel ?? 0)
        form.value.budget_meeting_package = Number(bb.budget_meeting_package ?? p.budget_meeting_package ?? 0)
        form.value.budget_transportation = Number(bb.budget_transportation ?? p.budget_transportation ?? 0)
        form.value.budget_business_trip = Number(bb.budget_business_trip ?? p.budget_business_trip ?? 0)
        form.value.budget_reward = Number(bb.budget_reward ?? p.budget_reward ?? 0)
        form.value.budget_material = Number(bb.budget_material ?? p.budget_material ?? 0)
        form.value.budget_internet = Number(bb.budget_internet ?? p.budget_internet ?? 0)
        form.value.budget_miscellaneous = Number(bb.budget_miscellaneous ?? p.budget_miscellaneous ?? 0)

        selectedPositions.value = Array.isArray(p.target_positions) ? [...p.target_positions] : []
        selectedCompetencies.value = Array.isArray(p.competencies) ? p.competencies.map(c => ({ ...c, weight: Number(c.weight ?? 100) })) : []
        hydrateOpenClassMaterials(p)
        if (Array.isArray(p.materials)) {
          programMaterials.value = p.materials.map((m, idx) => ({
            training_material_id: m.training_material_id || '',
            material_code: m.material_code || `MAT-${String(idx + 1).padStart(3, '0')}`,
            material_name: m.material_name || '',
            day: Math.max(1, parseInt(m.day ?? 1, 10) || 1),
            trainer_name: m.trainer_name || null,
            location_or_url: m.location_or_url || '',
            material_file_name: m.material_file_name || ''
          }))
        }

        if (Array.isArray(p.budget_items)) {
          customBudgetItems.value = p.budget_items
            .filter(bi => bi.item_type === 'OTHER' || !bi.item_type)
            .map(bi => ({
              id: bi.id || Date.now() + Math.random(),
              dbId: bi.id || null,
              name: bi.description || '',
              amount: Number(bi.bulky_amount ?? bi.subtotal ?? (bi.quantity * bi.unit_price) ?? 0),
              notes: bi.notes || ''
            }))
        }
      }

      window.scrollTo({ top: 0, behavior: 'smooth' })
    } else {
      res = await apiClient.post('/programs', formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
      })
      emit('created', {
        message: res.data?.message || l('Work program has been saved. Now in Edit mode to configure Classes & Employee Budgets.', 'Program kerja berhasil disimpan. Sekarang berada di Mode Ubah untuk mengelola Class & Budget per Karyawan.'),
        program: res.data?.program || null
      })
      window.scrollTo({ top: 0, behavior: 'smooth' })
    }
  } catch (err) {
    const firstFieldError = err.response?.data?.errors
      ? Object.values(err.response.data.errors).flat()[0]
      : null
    feedback.value = {
      type: 'error',
      message: firstFieldError || err.response?.data?.message || l('Failed to save work program.', 'Gagal menyimpan program kerja.')
    }
    window.scrollTo({ top: 0, behavior: 'smooth' })
  } finally {
    isSubmitting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6 w-full pb-16">

    <!-- Standard Subpage Header (Navigation) -->
    <SubpageHeader
      :back-label="$l('Back to Program List', 'Kembali ke Daftar Program')"
      :title="isEditMode ? $l(`Edit Program: ${form.program_code}`, `Ubah Program: ${form.program_code}`) : $l('New Training Program Proposal Form', 'Formulir Usulan Program Pelatihan Baru')"
      :subtitle="$l('Work program setup, curriculum, budget allocation, and authorization', 'Pengaturan program kerja, kurikulum, alokasi anggaran, dan otorisasi')"
      :badge="isEditMode ? $l('Edit Mode', 'Mode Ubah') : $l('New Work Program', 'Program Kerja Baru')"
      @back="emit('back')"
    />

    <!-- Alert / Feedback Banner -->
    <div
      v-if="feedback.message"
      class="p-4 rounded-2xl text-xs font-semibold flex items-center justify-between shadow-xs animate-fadeIn"
      :class="feedback.type === 'error' ? 'bg-rose-50 text-rose-800 border border-rose-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200'"
    >
      <div class="flex items-center gap-2">
        <AlertCircle v-if="feedback.type === 'error'" class="w-4 h-4 text-rose-600" />
        <CheckCircle2 v-else class="w-4 h-4 text-emerald-600" />
        <span>{{ feedback.message }}</span>
      </div>
      <button @click="feedback = { type: '', message: '' }" class="hover:opacity-75">
        <X class="w-4 h-4" />
      </button>
    </div>

    <!-- Loading Skeleton State (Prevents empty-form flicker) -->
    <div v-if="loadingInit" class="bg-white rounded-3xl p-12 text-center border border-gray-100 shadow-2xs">
      <div class="inline-block animate-spin w-8 h-8 border-4 border-[#0067AC] border-t-transparent rounded-full mb-3"></div>
      <p class="text-xs text-gray-500 font-semibold">{{ $l('Loading work program details and master data...', 'Memuat rincian program kerja dan data master...') }}</p>
    </div>

    <template v-else>
    <!-- Edit Mode Tabs: Program Info & Budget vs Class Management -->
    <div
      v-if="isEditMode"
      class="flex flex-wrap items-center gap-2 p-1.5 bg-white border border-gray-200 rounded-2xl shadow-2xs self-start"
    >
      <button
        type="button"
        @click="activeEditTab = 'info'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeEditTab === 'info' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <FileText class="w-3.5 h-3.5" />
        <span>{{ $l('Program Info, Competencies & RAB', 'Informasi Program, Kompetensi & RAB') }}</span>
      </button>

      <button
        type="button"
        @click="activeEditTab = 'class'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeEditTab === 'class' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <GraduationCap class="w-3.5 h-3.5" />
        <span>{{ $l('Class & Students', 'Class (Kelas Pelatihan)') }}</span>
        <span
          class="px-1.5 py-0.5 rounded-full text-[10px] font-mono"
          :class="activeEditTab === 'class' ? 'bg-white/20 text-white' : 'bg-[#EBF4FC] text-[#0067AC]'"
        >
          {{ loadedProgram?.classes?.length || 0 }}
        </span>
      </button>

      <button
        type="button"
        @click="activeEditTab = 'employee_budget'"
        class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2 cursor-pointer"
        :class="activeEditTab === 'employee_budget' ? 'bg-[#0067AC] text-white shadow-xs' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'"
      >
        <Wallet class="w-3.5 h-3.5" />
        <span>{{ $l('Budget & Excel Import', 'Budget & Import Excel') }}</span>
        <span
          v-if="grandTotalBudgetSummary > 0"
          class="px-1.5 py-0.5 rounded-full text-[10px] font-mono"
          :class="activeEditTab === 'employee_budget' ? 'bg-white/20 text-white' : 'bg-emerald-50 text-emerald-700'"
        >
          {{ formatRupiah(grandTotalBudgetSummary) }}
        </span>
      </button>
    </div>

    <!-- TAB 2 (Edit Mode): Class Management inside Program -->
    <ProgramClassTab
      v-if="isEditMode && activeEditTab === 'class' && loadedProgram"
      :program="loadedProgram"
      @refresh-program="refreshLoadedProgram"
      @open-class-detail="(id) => emit('open-class-detail', id)"
    />

    <!-- TAB 3 (Edit Mode): Per-Employee Budget inside Program -->
    <ProgramEmployeeBudgetTab
      v-else-if="isEditMode && activeEditTab === 'employee_budget' && loadedProgram"
      :program-id="editProgramId"
      :refresh-key="employeeBudgetRefreshKey"
      @budget-updated="onEmployeeBudgetUpdated"
    />

    <!-- MAIN FORM: Create/View/Edit Program -->
    <div v-show="!isEditMode || activeEditTab === 'info'" class="bg-white rounded-3xl border border-gray-200/90 shadow-sm overflow-hidden">

      <!-- Form Body -->
      <div class="p-6 md:p-8 flex flex-col gap-8">

        <!-- SECTION 1: PROGRAM INFORMATION (2 Columns matching Excel Mockup) -->
        <div>
          <h3 class="text-xs font-extrabold text-gray-900 uppercase tracking-wider mb-4 pb-2 border-b border-gray-100 flex items-center gap-2">
            <span class="w-2 h-2 rounded-full bg-[#0067AC]"></span>
            <span>{{ $l('Core Program Information', 'Informasi Pokok Program') }}</span>
          </h3>

          <!-- Step 1: Pilih Dokumen TNA Aktif (Mandatory Basis) -->
          <div class="mb-6 p-4 rounded-2xl bg-gradient-to-r from-blue-50/70 via-indigo-50/40 to-slate-50 border border-blue-200/80 flex flex-col md:flex-row md:items-center justify-between gap-4 shadow-2xs">
            <div class="flex items-center gap-3.5">
              <div class="w-11 h-11 rounded-2xl bg-[#0067AC] text-white flex items-center justify-center font-bold shrink-0 shadow-xs">
                <FileCheck2 class="w-5 h-5" />
              </div>
              <div>
                <div class="flex items-center gap-2 flex-wrap">
                  <label class="text-xs font-extrabold text-gray-900 uppercase tracking-wider">
                    {{ $l('Select Active TNA', 'Pilih TNA Aktif') }}
                  </label>
                  <span class="text-[10px] font-extrabold px-2.5 py-0.5 rounded-full bg-emerald-100 text-emerald-800 border border-emerald-300 flex items-center gap-1">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span>{{ $l('Active Status', 'Status Aktif') }}</span>
                  </span>
                </div>
                <p class="text-[11px] text-gray-600 mt-0.5">
                  {{ $l('Every training program proposal must reference an Active TNA document. Program categories below are loaded directly from this TNA.', 'Setiap usulan program diklat wajib merujuk pada dokumen TNA yang berstatus Aktif. Kategori program di bawah diambil langsung dari TNA ini.') }}
                </p>
              </div>
            </div>

            <div class="w-full md:w-88 shrink-0 flex flex-col gap-1">
              <AppSearchableSelect
                v-model="form.tna_proposal_id"
                :options="tnaSelectOptions"
                :placeholder="$l('-- Select Active TNA Document --', '-- Pilih Dokumen TNA Aktif --')"
                :search-placeholder="$l('Search TNA number or year...', 'Cari nomor atau tahun TNA...')"
                input-class="bg-white text-xs font-bold text-gray-900 py-2.5 border-2 border-blue-300 shadow-2xs"
                @change="onTnaChange"
              />
              <div v-if="selectedTna" class="flex items-center justify-between text-[10px] font-mono text-gray-500 px-1">
                <span>{{ $l('TNA Ceiling:', 'Pagu TNA:') }} {{ formatRupiah(selectedTna.total_budget_requested) }}</span>
                <span class="text-emerald-700 font-bold">{{ availableCategories.length }} {{ $l('Categories Available', 'Kategori Tersedia') }}</span>
              </div>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-4">
            
            <!-- Left Column: TNA Category, Program Name, Location, Facilitator, Duration -->
            <div class="flex flex-col gap-4">
              
              <!-- TNA Category (Populated from selected active TNA) -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('TNA Category', 'Kategori TNA') }}</span>
                  <span class="text-[10px] text-[#0067AC] font-bold">{{ $l('Loaded from Active TNA', 'Ditarik dari TNA Aktif') }}</span>
                </label>
                <AppSearchableSelect
                  v-model="form.category"
                  :options="categorySelectOptions"
                  :placeholder="$l('-- Select Category from Active TNA --', '-- Pilih Kategori dari TNA Aktif --')"
                  :search-placeholder="$l('Search training category...', 'Cari kategori diklat...')"
                  input-class="bg-white font-bold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                  @change="onCategoryChange"
                />
                <p v-if="!selectedTna" class="text-[10px] text-amber-600 mt-1">
                  {{ $l('* Please select an Active TNA document first.', '* Harap pilih dokumen TNA Aktif terlebih dahulu.') }}
                </p>
                <p v-else-if="availableCategories.length === 0" class="text-[10px] text-amber-600 mt-1">
                  {{ $l('* This TNA has no program category breakdown yet.', '* TNA ini belum memiliki rincian kategori program.') }}
                </p>
              </div>

              <!-- Rujukan Usulan Program TNA (Opsional) -->
              <div v-if="tnaItemsForCategory.length > 0">
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('TNA Program Proposal Reference', 'Rujukan Usulan Program TNA') }}</span>
                  <span class="text-[10px] text-gray-400 font-normal">{{ $l('Select to auto-fill title', 'Pilih untuk isi judul otomatis') }}</span>
                </label>
                <AppSearchableSelect
                  v-model="form.tna_item_id"
                  :options="tnaItemSelectOptions"
                  :placeholder="$l('-- New Program (Type Manually) --', '-- Program Baru (Ketik Sendiri) --')"
                  :search-placeholder="$l('Search proposal reference...', 'Cari rujukan usulan...')"
                  input-class="bg-blue-50/50 font-semibold text-gray-800 py-2 border-blue-200 shadow-2xs"
                  @change="onTnaItemSelect"
                />
              </div>

              <!-- Program Name -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('Program Name', 'Nama Program') }}</span>
                  <span class="text-[10px] text-[#0067AC] font-bold">{{ $l('Required', 'Wajib') }}</span>
                </label>
                <input
                  v-model="form.title"
                  type="text"
                  :placeholder="$l('Training Program Name (e.g. Service Excellence)', 'Nama Program Pelatihan (mis. Service Excellence)')"
                  class="w-full bg-white text-xs font-bold text-gray-900 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
                />
              </div>

              <!-- Location (Master Ruangan) -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('Location / Room', 'Lokasi / Ruangan') }}</span>
                  <span class="text-[10px] text-[#0067AC] font-medium font-mono">{{ $l('Room Master', 'Master Ruangan') }}</span>
                </label>
                <AppSearchableSelect
                  v-model="form.location"
                  :options="locationSelectOptions"
                  :placeholder="$l('-- Select Room / Location --', '-- Pilih Ruangan / Lokasi --')"
                  :search-placeholder="$l('Search room, code, building, or type...', 'Cari ruang, kode, gedung, atau tipe...')"
                  input-class="bg-white text-xs text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                />
              </div>

              <!-- Facilitator (Master Facilitator) -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('Facilitator / Institution', 'Fasilitator / Lembaga') }}</span>
                  <span class="text-[10px] text-[#0067AC] font-medium font-mono">{{ $l('Facilitator Master', 'Master Fasilitator') }}</span>
                </label>
                <AppSearchableSelect
                  v-model="form.facilitator"
                  :options="facilitatorSelectOptions"
                  :placeholder="$l('-- Select Partner / Facilitator --', '-- Pilih Rekanan / Fasilitator --')"
                  :search-placeholder="$l('Search name, code, type, or specialization...', 'Cari nama, kode, tipe, atau spesialisasi...')"
                  input-class="bg-white text-xs text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                />
              </div>

              <!-- Duration (Hours), Day, & Date Period -->
              <div class="grid grid-cols-1 sm:grid-cols-12 gap-3">
                <div class="sm:col-span-3">
                  <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    {{ $l('Duration', 'Durasi') }}
                  </label>
                  <div class="relative">
                    <input
                      v-model.number="form.duration_hours"
                      type="number"
                      min="0.5"
                      max="1000"
                      step="0.5"
                      placeholder="16"
                      class="w-full bg-white text-xs text-[#0067AC] font-bold rounded-xl pl-3 pr-12 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs font-mono"
                    />
                    <span class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-gray-400 pointer-events-none">{{ $l('Hrs', 'Jam') }}</span>
                  </div>
                </div>
                <div class="sm:col-span-3">
                  <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    {{ $l('Day', 'Hari (Day)') }}
                  </label>
                  <div class="relative">
                    <input
                      v-model.number="form.duration_days"
                      type="number"
                      min="1"
                      max="365"
                      step="1"
                      placeholder="2"
                      class="w-full bg-white text-xs text-gray-900 font-bold rounded-xl pl-3 pr-12 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs font-mono"
                    />
                    <span class="absolute right-3 top-1/2 -translate-y-1/2 text-[10px] font-bold text-gray-400 pointer-events-none">{{ $l('Days', 'Hari') }}</span>
                  </div>
                </div>
                <div class="sm:col-span-6">
                  <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                    {{ $l('Date Period', 'Periode Tanggal') }}
                  </label>
                  <div class="flex items-center gap-1">
                    <input
                      v-model="form.start_date"
                      @change="onProgramDatesChange"
                      type="date"
                      class="w-full bg-white text-[11px] font-mono text-gray-900 rounded-xl px-2 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none"
                    />
                    <span class="text-gray-400 text-[10px]">-</span>
                    <input
                      v-model="form.end_date"
                      :min="form.start_date || undefined"
                      @change="onProgramDatesChange"
                      type="date"
                      class="w-full bg-white text-[11px] font-mono rounded-xl px-2 py-2.5 border focus:border-[#0067AC] focus:outline-none"
                      :class="programDateViolation ? 'border-rose-500 bg-rose-50/40 text-rose-900' : 'border-gray-300 text-gray-900'"
                    />
                  </div>
                  <p v-if="programDateViolation" class="text-[11px] font-bold text-rose-600 mt-1 flex items-center gap-1">
                    <AlertCircle class="w-3.5 h-3.5 shrink-0" />
                    <span>{{ $l(programDateViolation.en, programDateViolation.id) }}</span>
                  </p>
                </div>
              </div>

            </div>

            <!-- Right Column: Program ID, Program Type, Unit Initiator, Activity Type, BI Category -->
            <div class="flex flex-col gap-4">
              
              <!-- Program ID -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                  {{ $l('Program ID', 'Kode Program') }}
                </label>
                <input
                  v-model="form.program_code"
                  type="text"
                  placeholder="D24_001"
                  class="w-full bg-white text-xs font-extrabold text-[#0067AC] rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs font-mono"
                />
              </div>

              <!-- Program Type -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                  {{ $l('Program Type', 'Tipe Program') }}
                </label>
                <AppSearchableSelect
                  v-model="form.program_type"
                  :options="programTypeSelectOptions"
                  :placeholder="$l('-- Select Program Type --', '-- Pilih Tipe Program --')"
                  :search-placeholder="$l('Search program type...', 'Cari tipe program...')"
                  input-class="bg-white text-xs font-semibold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                />
              </div>

              <!-- Execution Mode: Batch vs Open for All -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                  <span>{{ $l('Class & Enrollment Type', 'Tipe Kelas & Kepesertaan') }}</span>
                  <span class="text-[10px] font-bold text-[#0067AC]">{{ form.execution_type === 'OPEN_FOR_ALL' ? $l('Multi-Class • Open Quota • Custom Materials', 'Multi-Kelas • Bebas Peserta • Materi Per Kelas') : $l('Multi-Batch', 'Multi-Angkatan') }}</span>
                </label>
                <div class="grid grid-cols-2 gap-2.5">
                  <button
                    type="button"
                    @click="form.execution_type = 'BATCH'"
                    class="p-2.5 rounded-xl border text-left transition cursor-pointer"
                    :class="form.execution_type !== 'OPEN_FOR_ALL' ? 'bg-[#EBF4FC] border-[#0067AC] ring-1 ring-[#0067AC]/30' : 'bg-white border-gray-300 hover:border-gray-400'"
                  >
                    <p class="text-xs font-extrabold text-gray-900">{{ $l('Batch', 'Batch (Per Angkatan)') }}</p>
                    <p class="text-[10px] text-gray-500 mt-0.5 leading-snug">
                      {{ $l('Multiple classes with quota & custom class schedule', 'Bisa banyak kelas dengan kuota & jadwal per angkatan') }}
                    </p>
                  </button>
                  <button
                    type="button"
                    @click="form.execution_type = 'OPEN_FOR_ALL'"
                    class="p-2.5 rounded-xl border text-left transition cursor-pointer"
                    :class="form.execution_type === 'OPEN_FOR_ALL' ? 'bg-indigo-50 border-indigo-600 ring-1 ring-indigo-600/30' : 'bg-white border-gray-300 hover:border-gray-400'"
                  >
                    <p class="text-xs font-extrabold text-indigo-950">{{ $l('Open for All', 'Open for All') }}</p>
                    <p class="text-[10px] text-gray-500 mt-0.5 leading-snug">
                      {{ $l('Multiple classes allowed, participants unlocked (unlimited), materials can differ per class', 'Bisa tambah banyak kelas, peserta tidak dikunci (unlimited), materi bisa beda per kelas') }}
                    </p>
                  </button>
                </div>
              </div>

              <!-- Unit Initiator -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                  {{ $l('Unit Initiator', 'Unit Pengusul') }}
                </label>
                <input
                  v-model="form.unit_initiator"
                  type="text"
                  :placeholder="$l('Operations & Services Division / Initiating Unit', 'Divisi Operasional & Layanan / Unit Pengusul')"
                  class="w-full bg-white text-xs font-semibold text-gray-900 rounded-xl px-3.5 py-2.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
                />
              </div>

              <!-- Activity Type -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">
                  {{ $l('Activity Type', 'Jenis Aktivitas') }}
                </label>
                <AppSearchableSelect
                  v-model="form.activity_type"
                  :options="activityTypeSelectOptions"
                  :placeholder="$l('-- Select Activity Type --', '-- Pilih Jenis Aktivitas --')"
                  :search-placeholder="$l('Search activity type...', 'Cari jenis aktivitas...')"
                  input-class="bg-white text-xs font-semibold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                />
              </div>

              <!-- BI Category (Bank Indonesia Regulatory Category) -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1 flex items-center justify-between">
                  <span>{{ $l('BI Category', 'Kategori BI') }}</span>
                  <span class="text-[10px] text-[#0067AC] font-bold">{{ $l('BI Regulation', 'Regulasi BI') }}</span>
                </label>
                <AppSearchableSelect
                  v-model="form.bi_category"
                  :options="biCategorySelectOptions"
                  :placeholder="$l('-- Select BI Regulatory Category --', '-- Pilih Kategori Regulasi BI --')"
                  :search-placeholder="$l('Search BI regulation code or category...', 'Cari kode atau kategori regulasi BI...')"
                  input-class="bg-white text-xs font-semibold text-gray-900 py-2.5 border-gray-300 shadow-2xs"
                />
              </div>

            </div>

          </div>
        </div>

        <!-- SECTION 1A: TARGET JABATAN (MASTER KARYAWAN) & KOMPETENSI (MASTER KOMPETENSI) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <!-- Multiple Target Jabatan -->
          <div class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-4">
            <div class="pb-3 border-b border-gray-200">
              <h3 class="text-sm font-extrabold text-gray-900 flex items-center gap-2">
                <Briefcase class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Target Job Positions (Master Employees)', 'Sasaran Jabatan (Master Karyawan)') }}</span>
              </h3>
              <p class="text-[11px] text-gray-500 mt-0.5">
                {{ $l('Select one or multiple job titles from Employee Master targeted by this training program.', 'Pilih satu atau beberapa jabatan dari Master Karyawan yang menjadi sasaran program pelatihan ini.') }}
              </p>
            </div>

            <div class="space-y-2.5">
              <AppSearchableSelect
                :model-value="positionPicker"
                :options="masterPositionOptions"
                allow-custom
                :custom-action-label="$l('Add position', 'Tambah jabatan')"
                :placeholder="$l('-- Select or Type Target Position (Jabatan) --', '-- Pilih atau Ketik Jabatan Sasaran --')"
                :search-placeholder="$l('Search or type new job title...', 'Cari atau ketik nama jabatan baru...')"
                input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-2"
                @update:model-value="onPositionSelected"
              />

              <div class="flex items-center gap-2">
                <input
                  v-model="manualPositionInput"
                  type="text"
                  @keydown.enter.prevent="addManualPosition"
                  :placeholder="$l('Or type custom job position manually...', 'Atau ketik jabatan manual jika belum ada di master...')"
                  class="flex-1 bg-white text-xs text-gray-800 font-medium rounded-xl px-3 py-2 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs"
                />
                <button
                  type="button"
                  @click="addManualPosition"
                  :disabled="!manualPositionInput.trim()"
                  class="px-3.5 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00528c] text-white text-xs font-bold flex items-center gap-1 transition cursor-pointer disabled:opacity-40 disabled:cursor-not-allowed shrink-0"
                >
                  <Plus class="w-3.5 h-3.5" />
                  <span>{{ $l('Add', 'Tambah') }}</span>
                </button>
              </div>
            </div>

            <div class="flex flex-wrap gap-2 min-h-[44px] items-start">
              <span
                v-if="selectedPositions.length === 0"
                class="text-xs text-gray-400 italic py-1"
              >
                {{ $l('No target positions selected yet.', 'Belum ada jabatan sasaran dipilih.') }}
              </span>
              <span
                v-for="(pos, idx) in selectedPositions"
                :key="pos"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full bg-[#EBF4FC] text-[#002855] border border-blue-200 text-xs font-bold shadow-2xs"
              >
                <span>{{ pos }}</span>
                <button
                  type="button"
                  @click="removeSelectedPosition(idx)"
                  class="text-[#0067AC] hover:text-rose-600 transition cursor-pointer"
                  :title="$l('Remove position', 'Hapus jabatan')"
                >
                  <X class="w-3.5 h-3.5" />
                </button>
              </span>
            </div>
          </div>

          <!-- Multiple Kompetensi (Master Kompetensi + Level) -->
          <div class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-4">
            <div class="pb-3 border-b border-gray-200">
              <h3 class="text-sm font-extrabold text-gray-900 flex items-center gap-2">
                <Award class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Target Competencies & Levels', 'Kompetensi & Level Target') }}</span>
              </h3>
              <p class="text-[11px] text-gray-500 mt-0.5">
                {{ $l('Add one or multiple competencies along with their proficiency level from Competency Master.', 'Tambahkan satu atau beberapa kompetensi beserta levelnya dari Master Kompetensi.') }}
              </p>
            </div>

            <div>
              <AppSearchableSelect
                :model-value="competencyPicker"
                :options="competencySelectOptions"
                :placeholder="$l('-- Add Competency from Master --', '-- Tambah Kompetensi dari Master --')"
                :search-placeholder="$l('Search competency code, name, or level...', 'Cari kode, nama kompetensi, atau level...')"
                input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-2"
                @update:model-value="onCompetencySelected"
              />
            </div>

            <div class="space-y-2 min-h-[44px]">
              <p
                v-if="selectedCompetencies.length === 0"
                class="text-xs text-gray-400 italic py-1"
              >
                {{ $l('No competencies added yet.', 'Belum ada kompetensi ditambahkan.') }}
              </p>
              <div
                v-for="(comp, idx) in selectedCompetencies"
                :key="comp.id || comp.code || idx"
                class="flex items-center justify-between gap-3 bg-white px-3.5 py-2.5 rounded-xl border border-gray-200 shadow-2xs"
              >
                <div class="min-w-0 flex-1">
                  <div class="flex flex-wrap items-center gap-2">
                    <span v-if="comp.code" class="font-mono text-[11px] font-bold text-[#0067AC]">{{ comp.code }}</span>
                    <span
                      class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border"
                      :class="competencyLevelBadgeClass(comp.level)"
                    >
                      {{ comp.level_label || `Level ${comp.level}` }}
                    </span>
                  </div>
                  <p class="text-xs font-bold text-gray-900 mt-0.5 truncate">{{ comp.name }}</p>
                </div>
                <div class="flex items-center gap-1.5 shrink-0">
                  <label class="text-[10px] font-bold text-gray-500 uppercase">{{ $l('Weight', 'Bobot') }}</label>
                  <div class="relative flex items-center">
                    <input
                      v-model.number="comp.weight"
                      type="number"
                      min="1"
                      max="100"
                      class="w-16 pl-2 pr-5 py-1 rounded-lg border border-gray-300 text-xs font-mono font-bold text-right text-[#002855] focus:border-[#0067AC] focus:outline-none"
                    />
                    <span class="absolute right-1.5 text-[10px] font-bold text-gray-400">%</span>
                  </div>
                </div>
                <button
                  type="button"
                  @click="removeSelectedCompetency(idx)"
                  class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer shrink-0"
                  :title="$l('Remove competency', 'Hapus kompetensi')"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </div>
            </div>
          </div>
        </div>

        <!-- SECTION 1B: PROGRAM MATERIALS (Hidden on OPEN_FOR_ALL create; split per class on OPEN_FOR_ALL edit) -->
        <div
          v-if="form.execution_type === 'OPEN_FOR_ALL' && !isEditMode"
          class="bg-blue-50/70 p-5 rounded-2xl border border-blue-200 flex items-start gap-3"
        >
          <BookOpen class="w-5 h-5 text-[#0067AC] shrink-0 mt-0.5" />
          <div class="text-xs text-blue-950 space-y-1">
            <p class="font-extrabold">
              {{ $l('Open for All Mode — Materials Configured Per Class', 'Mode Open for All — Materi Diatur per Kelas') }}
            </p>
            <p class="text-[11px] text-blue-800 leading-relaxed">
              {{ $l('No need to add program-level materials while creating an Open for All program. After saving, you will enter Edit Mode where you can create classes and configure independent materials for each class.', 'Tidak perlu menambah materi di tahap pembuatan program Open for All. Setelah disimpan, Anda akan langsung masuk ke Mode Edit dan dapat membuat kelas serta mengatur materi masing-masing kelas.') }}
            </p>
          </div>
        </div>

        <div
          v-else-if="form.execution_type === 'OPEN_FOR_ALL' && isEditMode"
          class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-5"
        >
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-gray-200">
            <div>
              <h3 class="text-sm font-extrabold text-gray-900 flex items-center gap-2">
                <BookOpen class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Materials Split by Class (Open for All)', 'Materi per Kelas (Open for All)') }}</span>
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ $l('Each class under this Open for All program maintains its own materials, schedule dates, facilitators, and module files.', 'Setiap kelas pada program Open for All memiliki materi, tanggal sesi, fasilitator, dan file modul masing-masing.') }}
              </p>
            </div>
            <div class="flex items-center gap-2 self-start sm:self-auto">
              <span class="px-2.5 py-1 rounded-full text-[11px] font-bold bg-[#EBF4FC] text-[#0067AC] font-mono">
                {{ openClassMaterialGroups.length }} {{ $l('Classes', 'Kelas') }}
              </span>
              <button
                type="button"
                @click="activeEditTab = 'class'"
                class="px-3.5 py-2 bg-white hover:bg-gray-100 border border-gray-300 text-gray-800 text-xs font-bold rounded-xl shadow-2xs transition flex items-center gap-1.5 cursor-pointer"
              >
                <GraduationCap class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Manage Classes', 'Kelola Kelas') }}</span>
              </button>
            </div>
          </div>

          <div v-if="openClassMaterialGroups.length === 0" class="bg-white rounded-2xl border border-dashed border-gray-300 p-8 text-center space-y-3">
            <p class="text-xs font-semibold text-gray-500">
              {{ $l('No classes found for this program yet. Create a class first to configure its materials.', 'Belum ada kelas pada program ini. Buat kelas terlebih dahulu untuk mengatur materinya.') }}
            </p>
            <button
              type="button"
              @click="activeEditTab = 'class'"
              class="px-4 py-2 rounded-xl bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold inline-flex items-center gap-1.5 cursor-pointer"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ $l('Open Class & Students Tab', 'Buka Tab Class') }}</span>
            </button>
          </div>

          <div v-else class="flex flex-col gap-4">
            <div
              v-for="clsGroup in openClassMaterialGroups"
              :key="clsGroup.id"
              class="bg-white rounded-2xl border border-gray-200 shadow-2xs overflow-hidden"
            >
              <div class="px-4 py-3 bg-[#F8FAFC] border-b border-gray-200 flex flex-col md:flex-row md:items-center justify-between gap-3">
                <div class="space-y-0.5">
                  <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2 py-0.5 rounded-md bg-[#EBF4FC] text-[#0067AC] font-mono text-[11px] font-bold">
                      {{ clsGroup.class_code }}
                    </span>
                    <h4 class="text-xs font-extrabold text-gray-900">{{ clsGroup.batch_name }}</h4>
                    <span class="px-2 py-0.5 rounded-full bg-gray-100 text-gray-600 text-[10px] font-bold font-mono">
                      {{ clsGroup.sessions.length }} {{ $l('Materials', 'Materi') }}
                    </span>
                  </div>
                  <p class="text-[11px] text-gray-500 font-mono">
                    {{ clsGroup.start_date || '-' }}{{ clsGroup.end_date && clsGroup.end_date !== clsGroup.start_date ? ' ~ ' + clsGroup.end_date : '' }}
                    <span v-if="clsGroup.trainer_name"> • {{ clsGroup.trainer_name }}</span>
                  </p>
                </div>

                <div class="flex items-center gap-2 self-start md:self-auto">
                  <button
                    type="button"
                    @click="addSplitClassMaterialRow(clsGroup)"
                    class="px-3 py-1.5 bg-white hover:bg-gray-100 border border-gray-300 text-gray-800 text-[11px] font-bold rounded-xl transition flex items-center gap-1 cursor-pointer"
                  >
                    <Plus class="w-3.5 h-3.5 text-[#0067AC]" />
                    <span>{{ $l('Add Material', 'Tambah Materi') }}</span>
                  </button>
                  <button
                    type="button"
                    @click="saveSplitClassMaterials(clsGroup)"
                    :disabled="savingClassMaterialsId === clsGroup.id"
                    class="px-3.5 py-1.5 bg-[#0067AC] hover:bg-[#00558F] disabled:opacity-50 text-white text-[11px] font-bold rounded-xl shadow-xs transition flex items-center gap-1.5 cursor-pointer"
                  >
                    <Save class="w-3.5 h-3.5" />
                    <span>{{ savingClassMaterialsId === clsGroup.id ? $l('Saving...', 'Menyimpan...') : $l('Save Class Materials', 'Simpan Materi Kelas') }}</span>
                  </button>
                </div>
              </div>

              <div
                v-if="clsGroup.feedbackMessage"
                class="mx-4 mt-3 px-3 py-2 rounded-xl text-[11px] font-semibold flex items-center justify-between"
                :class="clsGroup.feedbackType === 'error' ? 'bg-rose-50 text-rose-800 border border-rose-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200'"
              >
                <span>{{ clsGroup.feedbackMessage }}</span>
                <button type="button" @click="clsGroup.feedbackMessage = ''" class="hover:opacity-75">
                  <X class="w-3.5 h-3.5" />
                </button>
              </div>

              <div class="overflow-x-auto lg:overflow-visible p-3">
                <table class="w-full text-left border-collapse text-xs">
                  <thead>
                    <tr class="bg-gray-50 text-[10px] font-extrabold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                      <th class="py-2 px-2 w-10 text-center">No</th>
                      <th class="py-2 px-2 min-w-[210px]">{{ $l('Material', 'Materi') }}</th>
                      <th class="py-2 px-2 w-20 text-center">{{ $l('Day', 'Hari') }}</th>
                      <th class="py-2 px-2 w-36">{{ $l('Session Date', 'Tanggal') }}</th>
                      <th class="py-2 px-2 w-20 text-center">{{ $l('Hours', 'Jam') }}</th>
                      <th class="py-2 px-2 w-44">{{ $l('Facilitator', 'Fasilitator') }}</th>
                      <th class="py-2 px-2 w-48">{{ $l('Module File', 'File Modul') }}</th>
                      <th class="py-2 px-2 w-12 text-center">{{ $l('Action', 'Aksi') }}</th>
                    </tr>
                  </thead>
                  <tbody class="divide-y divide-gray-100">
                    <tr v-if="clsGroup.sessions.length === 0">
                      <td colspan="8" class="py-5 text-center text-gray-400 font-semibold">
                        {{ $l('No materials in this class yet. Click "Add Material" above.', 'Belum ada materi di kelas ini. Klik "Tambah Materi" di atas.') }}
                      </td>
                    </tr>
                    <tr
                      v-for="(row, idx) in clsGroup.sessions"
                      :key="idx"
                      class="hover:bg-blue-50/20 transition"
                    >
                      <td class="py-2 px-2 text-center font-mono font-bold text-gray-500">{{ idx + 1 }}</td>
                      <td class="py-2 px-2">
                        <AppSearchableSelect
                          :model-value="row.training_material_id ? row.training_material_id : (row.topic || '')"
                          :options="programMaterialSelectOptions"
                          allow-custom
                          :custom-action-label="$l('Add material', 'Tambah materi')"
                          :placeholder="$l('-- Select or Type Material --', '-- Pilih atau Ketik Materi --')"
                          :search-placeholder="$l('Search or type new material title...', 'Cari atau ketik nama materi baru...')"
                          input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-1.5"
                          @update:model-value="onSplitClassMaterialSelected(row, $event)"
                        />
                      </td>
                      <td class="py-2 px-2 text-center">
                        <input
                          v-model.number="row.day"
                          type="number"
                          step="1"
                          min="1"
                          inputmode="numeric"
                          @keydown="sanitizeDayKeydown"
                          @blur="normalizeDayValue(row)"
                          class="w-16 bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-center font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                        />
                      </td>
                      <td class="py-2 px-2">
                        <input
                          v-model="row.session_date"
                          type="date"
                          class="w-full bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-xs font-mono text-gray-900 focus:border-[#0067AC] focus:outline-none"
                        />
                      </td>
                      <td class="py-2 px-2 text-center">
                        <input
                          v-model.number="row.duration_hours"
                          type="number"
                          step="0.5"
                          min="0.5"
                          class="w-16 bg-white rounded-xl px-2 py-1.5 border border-gray-300 text-center font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                        />
                      </td>
                      <td class="py-2 px-2">
                        <input
                          v-model="row.trainer_name"
                          type="text"
                          list="open-class-facilitator-options"
                          :placeholder="$l('Facilitator name', 'Nama fasilitator')"
                          class="w-full bg-white rounded-xl px-2.5 py-1.5 border border-gray-300 text-xs font-medium text-gray-900 focus:border-[#0067AC] focus:outline-none"
                        />
                      </td>
                      <td class="py-2 px-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                          <label class="px-2 py-1 rounded-lg bg-gray-100 hover:bg-gray-200 text-gray-700 text-[11px] font-semibold cursor-pointer inline-flex items-center gap-1">
                            <Upload class="w-3 h-3" />
                            <span>{{ uploadingClassMaterialKey === `${clsGroup.id}-${idx}` ? $l('Uploading...', 'Mengunggah...') : $l('Upload', 'Unggah') }}</span>
                            <input
                              type="file"
                              accept=".pdf,.ppt,.pptx,.doc,.docx,.xls,.xlsx,.zip"
                              class="hidden"
                              @change="uploadSplitClassMaterialFile(clsGroup, idx, $event)"
                            />
                          </label>
                          <button
                            v-if="row.location_or_url"
                            type="button"
                            @click="downloadClassAttachment(row.location_or_url, row.material_file_name)"
                            class="px-2 py-1 rounded-lg bg-blue-50 hover:bg-blue-100 text-[#0067AC] text-[11px] font-semibold inline-flex items-center gap-1 max-w-[120px] truncate cursor-pointer"
                            :title="row.material_file_name || $l('Download Module', 'Unduh Modul')"
                          >
                            <Download class="w-3 h-3 shrink-0" />
                            <span class="truncate">{{ row.material_file_name || $l('Module', 'Modul') }}</span>
                          </button>
                          <button
                            v-if="row.location_or_url"
                            type="button"
                            @click="clearSplitClassMaterialFile(row)"
                            class="text-gray-400 hover:text-rose-600 cursor-pointer"
                            :title="$l('Clear module file', 'Hapus file modul')"
                          >
                            <X class="w-3.5 h-3.5" />
                          </button>
                        </div>
                      </td>
                      <td class="py-2 px-2 text-center">
                        <button
                          type="button"
                          @click="removeSplitClassMaterialRow(clsGroup, idx)"
                          class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer"
                          :title="$l('Delete Material', 'Hapus Materi')"
                        >
                          <Trash2 class="w-4 h-4" />
                        </button>
                      </td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <datalist id="open-class-facilitator-options">
            <option v-for="fac in masterFacilitators" :key="fac.id" :value="fac.name" />
          </datalist>
        </div>

        <div v-else class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-4">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-gray-200">
            <div>
              <h3 class="text-sm font-extrabold text-gray-900 flex items-center gap-2">
                <BookOpen class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Program Materials', 'Materi Program') }}</span>
              </h3>
              <p class="text-[11px] text-gray-500">
                {{ $l('Select training materials from Master Data and numeric day.', 'Pilih materi dari Data Master dan tentukan hari (angka bulat).') }}
              </p>
            </div>
            <button
              type="button"
              @click="addProgramMaterialRow"
              class="px-3.5 py-2 bg-[#0067AC] hover:bg-[#00558F] text-white text-xs font-bold rounded-xl shadow-xs transition flex items-center gap-1.5 cursor-pointer self-start sm:self-auto"
            >
              <Plus class="w-3.5 h-3.5" />
              <span>{{ $l('Add Material', 'Tambah Materi') }}</span>
            </button>
          </div>

          <div class="overflow-x-auto lg:overflow-visible rounded-2xl border border-gray-200 bg-white">
            <table class="w-full table-fixed text-left border-collapse text-xs">
              <thead>
                <tr class="bg-gray-50 text-[11px] font-extrabold text-gray-600 uppercase tracking-wider border-b border-gray-200">
                  <th class="py-3 px-2.5 w-12 text-center">No</th>
                  <th class="py-3 px-3">{{ $l('Material', 'Materi') }}</th>
                  <th class="py-3 px-3 w-28 text-center">{{ $l('Day', 'Hari') }}</th>
                  <th class="py-3 px-2.5 w-14 text-center">{{ $l('Action', 'Aksi') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100">
                <tr v-if="programMaterials.length === 0">
                  <td colspan="4" class="py-6 text-center text-gray-400 font-semibold">
                    {{ $l('No materials added yet. Click "Add Material" above.', 'Belum ada materi. Klik "Tambah Materi" di atas.') }}
                  </td>
                </tr>
                <tr
                  v-for="(mat, idx) in programMaterials"
                  :key="idx"
                  class="hover:bg-blue-50/20 transition"
                >
                  <td class="py-2.5 px-2.5 text-center font-mono font-bold text-gray-500">
                    {{ idx + 1 }}
                  </td>
                  <td class="py-2.5 px-3">
                    <AppSearchableSelect
                      :model-value="mat.training_material_id ? mat.training_material_id : (mat.material_name || '')"
                      :options="programMaterialSelectOptions"
                      allow-custom
                      :custom-action-label="$l('Add material', 'Tambah materi')"
                      :placeholder="$l('-- Select or Type Material --', '-- Pilih atau Ketik Materi --')"
                      :search-placeholder="$l('Search or type new material title...', 'Cari atau ketik nama materi baru...')"
                      input-class="bg-white border-gray-300 text-xs font-semibold text-gray-900 py-1.5"
                      @update:model-value="onProgramMaterialSelected(mat, $event)"
                    />
                  </td>
                  <td class="py-2.5 px-3 text-center">
                    <input
                      v-model.number="mat.day"
                      type="number"
                      step="1"
                      min="1"
                      inputmode="numeric"
                      @keydown="sanitizeDayKeydown"
                      @blur="normalizeDayValue(mat)"
                      class="w-20 bg-white rounded-xl px-2.5 py-1.5 border border-gray-300 text-center font-mono font-bold text-gray-900 focus:border-[#0067AC] focus:outline-none"
                    />
                  </td>
                  <td class="py-2.5 px-2.5 text-center">
                    <button
                      type="button"
                      @click="removeProgramMaterialRow(idx)"
                      class="p-1.5 text-gray-400 hover:text-rose-600 rounded-lg transition cursor-pointer"
                      :title="$l('Delete Material', 'Hapus Materi')"
                    >
                      <Trash2 class="w-4 h-4" />
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <!-- SECTION 2: BUDGET (10 Default Components + Flexible Custom Additional Items) -->
        <div class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-6">
          <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 pb-3 border-b border-gray-200">
            <div>
              <h3 class="text-sm font-extrabold text-gray-900 flex items-center gap-2">
                <Wallet class="w-4 h-4 text-[#0067AC]" />
                <span>{{ $l('Program Budget Plan (RAB)', 'Rancangan Anggaran Biaya (RAB) Program') }}</span>
              </h3>
              <p class="text-[11px] text-gray-500">{{ $l('Split clearly between Company/Vendor (Bulky) and Employee/Reimburse allocations', 'Rincian anggaran Perusahaan/Vendor (Bulky) dan Karyawan/Reimburse') }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-2 sm:justify-end">
              <div class="px-3 py-1.5 rounded-xl bg-white border border-gray-200 text-right">
                <span class="text-[9px] text-gray-400 font-bold uppercase block">{{ $l('Company / Vendor (BULKY)', 'Perusahaan / Vendor (BULKY)') }}</span>
                <span class="text-xs font-extrabold font-mono text-gray-900">{{ formatRupiah(totalBudgetCalculated) }}</span>
              </div>
              <div class="px-3 py-1.5 rounded-xl bg-emerald-50 border border-emerald-200 text-right">
                <span class="text-[9px] text-emerald-700 font-bold uppercase block">{{ $l('Employee / Reimburse (EMPLOYEE)', 'Karyawan / Reimburse (EMPLOYEE)') }}</span>
                <span class="text-xs font-extrabold font-mono text-emerald-700">{{ formatRupiah(totalEmployeeBudgetSum) }}</span>
              </div>
              <div class="px-3.5 py-1.5 rounded-xl bg-[#EBF4FC] border border-blue-200 text-right">
                <span class="text-[9px] text-[#0067AC] font-bold uppercase block">{{ $l('Total Budget (RAB)', 'Total Budget Program (RAB)') }}</span>
                <span class="text-sm font-extrabold font-mono text-[#0067AC]">{{ formatRupiah(grandTotalBudgetSummary) }}</span>
              </div>
            </div>
          </div>

          <!-- 1. 10 Default Standard BWS Items -->
          <div>
            <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
              <span class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                <span class="w-2 h-2 rounded-full bg-[#0067AC]"></span>
                <span>{{ $l('Standard Components (10 Items)', 'Komponen Standar (10 Komponen)') }}</span>
              </span>
              <div class="flex flex-wrap items-center gap-3 text-[11px] font-mono">
                <span class="text-gray-500">{{ $l('Bulky:', 'Bulky:') }} <strong class="text-gray-900">{{ formatRupiah(standard10BudgetSum) }}</strong></span>
                <span class="text-emerald-700">{{ $l('Employee:', 'Karyawan:') }} <strong>{{ formatRupiah(standard10EmployeeSum) }}</strong></span>
                <span class="text-[#0067AC]">{{ $l('Total Standard:', 'Total Standar:') }} <strong class="font-extrabold">{{ formatRupiah(standard10CombinedSum) }}</strong></span>
              </div>
            </div>

            <!-- 10 Standard Budget Items with Bulky Input + Employee & Combined Total Breakdown -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 bg-white p-5 rounded-2xl border border-gray-200 shadow-2xs">
              <div
                v-for="comp in standardBudgetComponents"
                :key="comp.key"
                class="flex flex-col gap-1.5 p-3 rounded-xl border border-gray-100 bg-[#F8FAFC]/70"
              >
                <div class="flex items-center justify-between gap-3">
                  <label class="text-xs font-bold text-gray-800 w-44 shrink-0">{{ $l(comp.en, comp.id) }}</label>
                  <div class="flex-1">
                    <AppNumberInput
                      v-model="form[comp.key]"
                      prefix="Rp"
                      size="sm"
                      align="right"
                      placeholder="0"
                    />
                  </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-[10px] font-mono pt-1 border-t border-gray-200/70">
                  <span class="text-gray-500">
                    {{ $l('Company (Bulky):', 'Perusahaan (Bulky):') }}
                    <strong class="text-gray-800">{{ formatRupiah(Number(form[comp.key] || 0)) }}</strong>
                  </span>
                  <span :class="empAmountForKey(comp.key) > 0 ? 'text-emerald-700 font-bold' : 'text-gray-400'">
                    {{ $l('Employee:', 'Karyawan:') }} {{ formatRupiah(empAmountForKey(comp.key)) }}
                  </span>
                  <span class="text-[#0067AC] font-extrabold">
                    {{ $l('Total:', 'Total:') }} {{ formatRupiah(Number(form[comp.key] || 0) + empAmountForKey(comp.key)) }}
                  </span>
                </div>
              </div>
            </div>
          </div>

          <!-- 2. Additional Flexible Items Section -->
          <div class="border-t border-gray-200 pt-5">
            <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
              <div class="flex items-center gap-2">
                <span class="text-xs font-bold text-gray-800 flex items-center gap-1.5">
                  <span class="w-2 h-2 rounded-full bg-emerald-500"></span>
                  <span>{{ $l('Additional Costs', 'Biaya Tambahan') }}</span>
                </span>
                <span v-if="customBudgetItems.length > 0" class="px-2 py-0.5 rounded-full bg-emerald-50 text-emerald-700 text-[10px] font-bold border border-emerald-200">
                  {{ customBudgetItems.length }}
                </span>
              </div>

              <div class="flex items-center gap-3">
                <span v-if="customBudgetSum > 0" class="text-[11px] font-mono font-semibold text-gray-500">
                  {{ $l('Subtotal:', 'Subtotal:') }} <strong class="text-emerald-700">{{ formatRupiah(customBudgetSum) }}</strong>
                </span>
                <button
                  type="button"
                  @click="addCustomBudgetItem"
                  class="bg-[#0067AC] hover:bg-[#00528c] text-white px-3.5 py-1.5 rounded-xl text-xs font-bold flex items-center gap-1.5 shadow-2xs transition cursor-pointer"
                >
                  <Plus class="w-3.5 h-3.5" />
                  <span>{{ $l('Add Cost Item', 'Tambah Biaya') }}</span>
                </button>
              </div>
            </div>

            <!-- List of Custom Additional Budget Items -->
            <div v-if="customBudgetItems.length > 0" class="space-y-2.5">
              <div
                v-for="(item, idx) in customBudgetItems"
                :key="item.id || idx"
                class="flex flex-col sm:flex-row items-stretch sm:items-center gap-3 bg-white p-3.5 rounded-2xl border border-gray-200 shadow-2xs transition hover:border-blue-200"
              >
                <div class="w-7 h-7 rounded-lg bg-emerald-50 text-emerald-700 font-bold text-xs flex items-center justify-center shrink-0">
                  {{ idx + 1 }}
                </div>
                
                <!-- Nama Komponen -->
                <div class="flex-1 min-w-[200px]">
                  <input
                    v-model="item.name"
                    type="text"
                    :placeholder="$l('Additional cost item name', 'Nama biaya tambahan')"
                    class="w-full bg-[#f8faf9] text-xs font-semibold text-gray-900 rounded-xl px-3 py-2 border border-transparent focus:border-[#0067AC] focus:bg-white focus:outline-none transition"
                  />
                </div>

                <!-- Nominal Biaya (AppNumberInput) -->
                <div class="w-full sm:w-56">
                  <AppNumberInput
                    v-model="item.amount"
                    prefix="Rp"
                    size="sm"
                    align="right"
                    placeholder="0"
                  />
                  <p class="text-[10px] font-mono text-right mt-1 space-x-2">
                    <span class="text-gray-500">{{ $l('Bulky:', 'Bulky:') }} {{ formatRupiah(Number(item.amount || 0)) }}</span>
                    <span v-if="item.dbId && empAmountForKey(`custom_${item.dbId}`) > 0" class="text-emerald-700 font-bold">
                      + {{ $l('Emp:', 'Kary:') }} {{ formatRupiah(empAmountForKey(`custom_${item.dbId}`)) }}
                      = <strong class="text-[#0067AC]">{{ formatRupiah(Number(item.amount || 0) + empAmountForKey(`custom_${item.dbId}`)) }}</strong>
                    </span>
                  </p>
                </div>

                <!-- Tombol Hapus Baris -->
                <button
                  type="button"
                  @click="removeCustomBudgetItem(idx)"
                  class="p-2 rounded-xl text-gray-400 hover:text-rose-600 hover:bg-rose-50 transition cursor-pointer shrink-0 self-end sm:self-auto"
                  :title="$l('Remove this cost row', 'Hapus baris biaya ini')"
                >
                  <Trash2 class="w-4 h-4" />
                </button>
              </div>
            </div>
            <div v-else class="text-[11px] text-gray-400 italic py-2 px-3 rounded-xl bg-white border border-dashed border-gray-200">
              {{ $l('No additional costs added. Click "+ Add Cost Item" above to add flexible cost rows.', 'Belum ada biaya tambahan. Klik tombol "+ Tambah Biaya" di atas untuk menambahkan komponen biaya lain.') }}
            </div>
          </div>

          <!-- Total Footer Summary Card (Bulky Tab 1 + Per-Employee Tab 3) -->
          <div class="bg-[#EBF4FC] p-4 rounded-2xl border border-blue-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3 text-xs">
            <div class="space-y-1 text-gray-700">
              <div class="flex items-center gap-2">
                <CheckCircle2 class="w-4 h-4 text-[#0067AC] shrink-0" />
                <span>
                  {{ $l('Total Program Budget (RAB) combines Company/Vendor (Bulky) and Employee/Reimburse allocations.', 'Total Anggaran Program (RAB) menggabungkan Budget Perusahaan/Vendor (Bulky) dan Budget Karyawan/Reimburse.') }}
                </span>
              </div>
              <div class="flex flex-wrap items-center gap-3 pl-6 text-[11px] font-mono">
                <span>{{ $l('Company / Vendor (BULKY):', 'Perusahaan / Vendor (BULKY):') }} <strong class="text-gray-900">{{ formatRupiah(totalBudgetCalculated) }}</strong></span>
                <span class="text-gray-400">+</span>
                <span>{{ $l('Employee / Reimburse (EMPLOYEE):', 'Karyawan / Reimburse (EMPLOYEE):') }} <strong class="text-emerald-700">{{ formatRupiah(totalEmployeeBudgetSum) }}</strong></span>
              </div>
            </div>
            <div class="text-right shrink-0">
              <span class="text-[10px] text-[#0067AC] font-bold uppercase tracking-wider block">{{ $l('Total Program Budget (RAB)', 'Total Budget Program (RAB)') }}</span>
              <span class="text-lg font-mono font-extrabold text-[#002855]">{{ formatRupiah(grandTotalBudgetSummary) }}</span>
            </div>
          </div>
        </div>

        <!-- SECTION 3: UPLOAD DOKUMEN & REMARKS (Matching Excel Mockup) -->
        <div class="bg-gray-50/70 p-6 rounded-2xl border border-gray-200 flex flex-col gap-4">
          <h3 class="text-xs font-extrabold text-gray-900 uppercase tracking-wider flex items-center gap-2">
            <FileText class="w-4 h-4 text-[#0067AC]" />
            <span>{{ $l('Upload Documents', 'Unggah Dokumen') }}</span>
          </h3>

          <!-- Dokumen 1 + Remarks -->
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 items-center">
            <div class="flex items-center gap-3">
              <label class="text-xs font-bold text-gray-700 w-24">{{ $l('Document 1', 'Dokumen 1') }}</label>
              <input ref="doc1InputRef" type="file" @change="onDoc1Change" class="hidden" />
              <button
                type="button"
                @click="doc1InputRef?.click()"
                class="px-3.5 py-1.5 rounded-xl bg-white hover:bg-gray-100 border border-gray-300 text-xs font-bold text-gray-700 transition shadow-2xs flex items-center gap-1 cursor-pointer shrink-0"
              >
                <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Browse', 'Pilih Berkas') }}</span>
              </button>
              <span class="text-xs text-gray-600 truncate font-semibold">
                {{ doc1File ? doc1File.name : (existingDoc1 || $l('No file selected', 'Belum ada berkas')) }}
              </span>
            </div>

            <div class="flex items-center gap-3">
              <label class="text-xs font-bold text-gray-700 w-20">{{ $l('Remarks', 'Keterangan') }}</label>
              <input
                v-model="form.doc1_remarks"
                type="text"
                :placeholder="$l('Document remarks (e.g. Approval Memo / TOR)', 'Keterangan dokumen (mis. Memo Persetujuan / TOR)')"
                class="flex-1 bg-white text-xs text-gray-900 rounded-xl px-3 py-1.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none"
              />
            </div>
          </div>

          <!-- Dokumen 2 -->
          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 items-center">
            <div class="flex items-center gap-3">
              <label class="text-xs font-bold text-gray-700 w-24">{{ $l('Document 2', 'Dokumen 2') }}</label>
              <input ref="doc2InputRef" type="file" @change="onDoc2Change" class="hidden" />
              <button
                type="button"
                @click="doc2InputRef?.click()"
                class="px-3.5 py-1.5 rounded-xl bg-white hover:bg-gray-100 border border-gray-300 text-xs font-bold text-gray-700 transition shadow-2xs flex items-center gap-1 cursor-pointer shrink-0"
              >
                <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Browse', 'Pilih Berkas') }}</span>
              </button>
              <span class="text-xs text-gray-600 truncate font-semibold">
                {{ doc2File ? doc2File.name : (existingDoc2 || $l('No file selected', 'Belum ada berkas')) }}
              </span>
            </div>
          </div>
        </div>

        <!-- SECTION 4: NOTE (Matching Excel Mockup Big Box) -->
        <div>
          <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1.5">
            {{ $l('Notes', 'Catatan') }}
          </label>
          <textarea
            v-model="form.notes"
            rows="3"
            :placeholder="$l('Additional notes, execution urgency, or approval disposition...', 'Catatan tambahan, urgensi pelaksanaan, atau disposisi persetujuan...')"
            class="w-full bg-white text-xs text-gray-900 rounded-2xl p-3.5 border border-gray-300 focus:border-[#0067AC] focus:outline-none transition shadow-2xs leading-relaxed"
          ></textarea>
        </div>

        <!-- SECTION 5: APPROVAL SCENARIOS (Matching Excel Mockup 3 Tables) -->
        <div class="flex flex-col gap-4 bg-gray-50/70 p-6 rounded-2xl border border-gray-200">
          <div>
            <h3 class="text-xs font-extrabold text-gray-900 uppercase tracking-wider flex items-center gap-2">
              <ShieldCheck class="w-4 h-4 text-[#0067AC]" />
              <span>{{ $l('Approval Workflow & Disposition', 'Alur Persetujuan & Disposisi') }}</span>
            </h3>
            <p class="text-[11px] text-gray-500 mt-0.5">
              {{ $l('Select the approval workflow scenario according to BWS governance standards', 'Pilih skenario alur persetujuan sesuai ketentuan tata kelola BWS') }}
            </p>
          </div>

          <!-- Scenario Switcher Pills -->
          <div class="flex items-center gap-2 flex-wrap">
            <button
              type="button"
              @click="form.approval_scenario = 'WITHOUT_BUDGET'"
              class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer border"
              :class="form.approval_scenario === 'WITHOUT_BUDGET' ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-sm' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
            >
              {{ $l('Approved Without Budget', 'Disetujui Tanpa Anggaran') }}
            </button>

            <button
              type="button"
              @click="form.approval_scenario = 'WITH_BUDGET'"
              class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer border"
              :class="form.approval_scenario === 'WITH_BUDGET' ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-sm' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
            >
              {{ $l('Approved With Budget (Hierarchical EHR)', 'Disetujui Dengan Anggaran (EHR Berjenjang)') }}
            </button>

            <button
              type="button"
              @click="form.approval_scenario = 'WITH_APPROVAL_DOC'"
              class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition cursor-pointer border"
              :class="form.approval_scenario === 'WITH_APPROVAL_DOC' ? 'bg-[#0067AC] text-white border-[#0067AC] shadow-sm' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'"
            >
              {{ $l('Approved With Approval Document', 'Disetujui Dengan Dokumen Pengesahan') }}
            </button>
          </div>

          <!-- Table Variant 1: Approved Without Budget -->
          <div v-if="form.approval_scenario === 'WITHOUT_BUDGET'" class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs">
            <div class="bg-gray-100 px-4 py-2 text-xs font-bold text-gray-700">{{ $l('Approved Without Budget', 'Disetujui Tanpa Anggaran') }}</div>
            <table class="w-full text-left text-xs border-collapse">
              <thead>
                <tr class="bg-[#f8faf9] border-b border-gray-200 text-gray-700 font-semibold text-xs uppercase tracking-wider">
                  <th class="py-2.5 px-3">{{ $l('Approval Level', 'Tingkat Persetujuan') }}</th>
                  <th class="py-2.5 px-3">NIK</th>
                  <th class="py-2.5 px-3">{{ $l('Name', 'Nama') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Position', 'Jabatan') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Remarks / Disposition', 'Keterangan / Disposisi') }}</th>
                  <th class="py-2.5 px-3 text-center">{{ $l('Status', 'Status') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr class="bg-white">
                  <td class="py-2.5 px-3 font-semibold text-gray-900">Learning &amp; Development Division Head</td>
                  <td class="py-2.5 px-3 font-mono text-gray-500">990012</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">Budi Setiawan</td>
                  <td class="py-2.5 px-3 text-gray-600">Head of Learning &amp; Development</td>
                  <td class="py-2.5 px-3 text-gray-500 italic">{{ $l('Training Execution Disposition', 'Disposisi Pelaksanaan Diklat') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-[#0067AC] border border-blue-200">
                      {{ $l('Pending Disposition', 'Menunggu Disposisi') }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Table Variant 2: Approved With Budget (3 Levels Berjenjang) -->
          <div v-else-if="form.approval_scenario === 'WITH_BUDGET'" class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs">
            <div class="bg-gray-100 px-4 py-2 text-xs font-bold text-gray-700">{{ $l('Approved With Budget (3 Hierarchical Levels)', 'Disetujui Dengan Anggaran (3 Tahap Berjenjang)') }}</div>
            <table class="w-full text-left text-xs border-collapse">
              <thead>
                <tr class="bg-[#f8faf9] border-b border-gray-200 text-gray-700 font-semibold text-xs uppercase tracking-wider">
                  <th class="py-2.5 px-3">{{ $l('Approval Level', 'Tingkat Persetujuan') }}</th>
                  <th class="py-2.5 px-3">NIK</th>
                  <th class="py-2.5 px-3">{{ $l('Name', 'Nama') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Position', 'Jabatan') }}</th>
                  <th class="py-2.5 px-3">{{ $l('Remarks / Disposition', 'Keterangan / Disposisi') }}</th>
                  <th class="py-2.5 px-3 text-center">{{ $l('Role', 'Peran') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-gray-100 bg-white">
                <tr>
                  <td class="py-2.5 px-3 font-semibold text-gray-900">{{ $l('Level 1: Human Capital Div. Head', 'Tahap 1: Kepala Divisi Human Capital') }}</td>
                  <td class="py-2.5 px-3 font-mono text-gray-500">990008</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">Ahmad Fauzi</td>
                  <td class="py-2.5 px-3 text-gray-600">Division Head of Human Capital</td>
                  <td class="py-2.5 px-3 text-gray-500 italic">{{ $l('Authorizer 1 Approval', 'Persetujuan Otorisator 1') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-50 text-[#0067AC] border border-blue-200">
                      {{ $l('Reviewer 1', 'Peninjau 1') }}
                    </span>
                  </td>
                </tr>
                <tr>
                  <td class="py-2.5 px-3 font-semibold text-gray-900">{{ $l('Level 2: Learning & Development Div. Head', 'Tahap 2: Kepala Divisi L&D') }}</td>
                  <td class="py-2.5 px-3 font-mono text-gray-500">990012</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">Budi Setiawan</td>
                  <td class="py-2.5 px-3 text-gray-600">Head of Learning &amp; Development</td>
                  <td class="py-2.5 px-3 text-gray-500 italic">{{ $l('Authorizer 2 Approval', 'Persetujuan Otorisator 2') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                      {{ $l('Reviewer 2', 'Peninjau 2') }}
                    </span>
                  </td>
                </tr>
                <tr>
                  <td class="py-2.5 px-3 font-semibold text-gray-900">{{ $l('Level 3: People Development Dept. Head', 'Tahap 3: Kepala Departemen Pengembangan SDM') }}</td>
                  <td class="py-2.5 px-3 font-mono text-gray-500">990025</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">Siti Rahma</td>
                  <td class="py-2.5 px-3 text-gray-600">Dept Head People Development</td>
                  <td class="py-2.5 px-3 text-gray-500 italic">{{ $l('Technical & Syllabus Verification', 'Verifikasi Teknis & Silabus') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-50 text-gray-600 border border-gray-200">
                      {{ $l('Reviewer 3', 'Peninjau 3') }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Table Variant 3: Approved With Approval Document -->
          <div v-else class="border border-gray-200 rounded-xl overflow-hidden shadow-2xs flex flex-col gap-3 p-4 bg-white">
            <div class="text-xs font-bold text-gray-700">{{ $l('Approved With Approval Document', 'Disetujui Dengan Dokumen Pengesahan') }}</div>
            
            <div class="flex items-center gap-3">
              <label class="text-xs font-bold text-gray-700">{{ $l('Upload Approval Document:', 'Unggah Dokumen Persetujuan:') }}</label>
              <input ref="approvalDocInputRef" type="file" @change="onApprovalDocChange" class="hidden" />
              <button
                type="button"
                @click="approvalDocInputRef?.click()"
                class="px-3 py-1.5 rounded-xl bg-white hover:bg-gray-100 border border-gray-300 text-xs font-bold text-gray-700 transition flex items-center gap-1 cursor-pointer"
              >
                <FileUp class="w-3.5 h-3.5 text-[#0067AC]" />
                <span>{{ $l('Browse Document', 'Pilih Dokumen') }}</span>
              </button>
              <span class="text-xs text-gray-600 font-semibold truncate">
                {{ approvalDocFile ? approvalDocFile.name : $l('No document uploaded yet', 'Belum ada dokumen diunggah') }}
              </span>
            </div>

            <table class="w-full text-left text-xs border-collapse border border-gray-200 rounded-lg overflow-hidden mt-1">
              <thead>
                <tr class="bg-[#f8faf9] border-b border-gray-200 text-gray-700 font-semibold text-xs uppercase tracking-wider">
                  <th class="py-2 px-3">{{ $l('Approval Level', 'Tingkat Persetujuan') }}</th>
                  <th class="py-2 px-3">NIK</th>
                  <th class="py-2 px-3">{{ $l('Name', 'Nama') }}</th>
                  <th class="py-2 px-3">{{ $l('Position', 'Jabatan') }}</th>
                  <th class="py-2 px-3">{{ $l('Remarks / Disposition', 'Keterangan / Disposisi') }}</th>
                  <th class="py-2 px-3 text-center">{{ $l('Status', 'Status') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr class="bg-white">
                  <td class="py-2.5 px-3 font-semibold text-gray-900">Learning &amp; Development Division Head</td>
                  <td class="py-2.5 px-3 font-mono text-gray-500">990012</td>
                  <td class="py-2.5 px-3 font-bold text-gray-800">Budi Setiawan</td>
                  <td class="py-2.5 px-3 text-gray-600">Head of Learning &amp; Development</td>
                  <td class="py-2.5 px-3 text-gray-500 italic">{{ $l('Approval Document Disposition', 'Disposisi Dokumen Persetujuan') }}</td>
                  <td class="py-2.5 px-3 text-center">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                      {{ $l('Document Approved', 'Disahkan Dokumen') }}
                    </span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Bottom Note in Excel Template -->
          <div class="text-[11px] text-gray-500 leading-relaxed bg-amber-50/60 p-3 rounded-xl border border-amber-200 text-amber-900">
            <template v-if="$locale === 'en'">
              <strong>Workflow Notes:</strong><br />
              • If a signed approval document already exists, simply attach the approved document along with the L&amp;D Div. Head disposition.<br />
              • If submitting for new hierarchical EHR approval: Hierarchical (3 levels).
            </template>
            <template v-else>
              <strong>Catatan Alur:</strong><br />
              • Jika sudah tersedia dokumen persetujuan, cukup lampirkan dokumen yang telah disetujui beserta disposisi Kepala Divisi L&amp;D.<br />
              • Jika baru diajukan persetujuan berjenjang seperti di EHR: Berjenjang (3 tahap).
            </template>
          </div>
        </div>

        <!-- ACTION BUTTONS: SUBMIT & Cancel (Matching Excel Mockup) -->
        <div class="flex items-center justify-between pt-4 border-t border-gray-200">
          <button
            type="button"
            @click="emit('back')"
            class="px-5 py-2.5 rounded-xl border border-gray-300 text-gray-600 hover:bg-gray-100 font-bold text-xs transition cursor-pointer"
          >
            {{ $t('common.cancel') }}
          </button>

          <button
            type="button"
            @click="submitProgram"
            :disabled="isSubmitting"
            class="px-8 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-extrabold text-xs shadow-md hover:shadow-lg transition flex items-center gap-2 cursor-pointer disabled:opacity-50 uppercase tracking-wider"
          >
            <Save v-if="isEditMode" class="w-4 h-4" />
            <Send v-else class="w-4 h-4" />
            <span>{{ isSubmitting ? $l('PROCESSING...', 'MEMPROSES...') : (isEditMode ? $l('SAVE CHANGES', 'SIMPAN PERUBAHAN') : $l('SAVE & CONTINUE TO EDIT', 'SIMPAN & MASUK MODE EDIT')) }}</span>
          </button>
        </div>

      </div>

    </div>
    </template>

  </div>
</template>
